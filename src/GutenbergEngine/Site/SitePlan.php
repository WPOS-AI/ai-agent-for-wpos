<?php
/**
 * gb_site: kit + patterns + parts + navigation + templates + pages from one plan, staged until one
 * publish (03 §11).
 *
 * The plan is applied by composing the other tools, never by writing posts itself: the kit through
 * Kit\KitOps (one gb_kit batch), new documents through Ops\Create, content through Ops\Build (one gb_apply
 * batch per document, through the Writer), settings of existing documents through Ops\Settings.
 *
 * One run, in four steps:
 *  1. Checks before anything is written (a refusal here leaves nothing behind and is the call's error):
 *     refs unique and non-empty, at most one `front_page`, slugs unique per section, admin scope when the plan has
 *     kit ops (06 §4), templates and parts need a block theme (the whole plan is refused with
 *     gb_block_theme_required on a classic theme, before any write: a plan with parts or templates cannot be half
 *     applied there), every content converted to nodes (Ops\Build::contentNodes, so gbx/html/markdown converter
 *     refusals come first), and each item matched to an existing document or marked new: templates and parts by
 *     slug (get_block_template(), theme file or stored), pages by `slug` among the type's non-trashed posts;
 *     patterns and navigation are always new.
 *  2. Reserve: every new document is created empty, in plan order, with gb_create (draft; navigation is published
 *     by gb_create as 03 §7 says). This gives every plan `ref` its id before any content is written, so content may
 *     reference items that come later in the order (the header part names the navigation, the navigation the
 *     pages). A refused reservation deletes the documents reserved so far and is the call's error.
 *  3. The kit batch (staged, KitOps). A refusal deletes the reservations and is the call's error.
 *  4. Fill, in plan order (03 §11: patterns, parts, navigation, templates, pages): the item's `{ref}` placeholders
 *     are resolved (below), then the content replaces the document's content through gb_build (`replace_children`
 *     of the whole document): unpublished new documents on their main post, existing published ones in their
 *     autosave draft, theme-file templates and parts in an override draft (04 §2). New patterns are published once
 *     filled (03 §7: synced patterns are published at creation; a draft wp_block renders nothing, also in a
 *     preview, P5-T 7); a new navigation is written live (as gb_create with content does: it is used only once a
 *     core/navigation block references it, and here only staged documents do). Settings given for an existing
 *     document (title, description, area, page template) go through gb_settings (pending until publish).
 *     The first failing item stops the plan: earlier items stay staged, the failing one is `failed` with its error,
 *     the rest `skipped`, and the reservations of the failing and later items are deleted, so nothing is left
 *     half-written beyond what the rows report. Outcome `partial` when something was saved before; otherwise the
 *     item's error is the call's error (as gb_publish, WORKPLAN P3-O2 70).
 *
 * References (`{ref}` placeholders, 03 §11): a string that is exactly `{name}`, `name` being a plan item's `ref`
 * (a template's or part's ref too), anywhere in a node's attributes is replaced by:
 *  - a page: its post id under the keys `id`, `ref` and `*Id`, else its permalink (get_permalink(); a draft's is the
 *    `?page_id=` form, which keeps working after publish through redirect_canonical);
 *  - a pattern or navigation: its post id (core/block `ref`, core/navigation `ref`);
 *  - a template or part: its slug (core/template-part `slug`; `theme` is added as the active stylesheet when
 *    missing, render_block_core_template_part() renders only the active theme's parts, blocks/template-part.php:25-27).
 * `{name}` inside a longer string (attributes and caller html, e.g. `href="{about}"`) becomes the permalink (pages,
 * esc_url() in html), the id (patterns, navigation) or the slug. A core/navigation-link or -submenu whose `url` is a
 * page placeholder also gets `id`, `type` and `kind: post-type` when missing, so core hides it while the page is a
 * draft and marks it current (blocks/navigation-link/shared/item-should-render.php, navigation-link.php:214).
 * Only declared refs are replaced; other braces are content.
 *
 * Media (README, 03 §8): external media is sideloaded per node with `sideload: true` by the writer (Media::sideload,
 * 03 §8). The Template Library helper `Templates\Builders\Gutenberg\Blocks` remaps this site's own uploads written
 * with another host (a tunnel, www or not): Blocks::uploadUrls() finds them, Blocks::onThisSite() gives this site's
 * address. Attachment-id remapping (Blocks::mediaIds/remap with an id map) is for content imported from another
 * site with its own ids; a plan is written for this site, so ids are taken as given.
 *
 * dry_run checks the whole plan and creates nothing: the kit as gb_kit dry_run, new documents as gb_create
 * dry_run, existing ones as gb_build dry_run; every item is checked (one failure does not stop the others) and
 * reports `dry_run` or `failed`. References to items the plan would create cannot be checked against posts: a
 * core/block placeholder is checked as the pattern's own content in its place, other id references are left out,
 * page links become `#<ref>`, and a page template the plan would create is not checked against the theme.
 *
 * The plan record (option wpos_gb_site_plans, the newest KEEP plans): its items in plan order (documents and
 * "kit"), the documents it created and the front page. gb_publish / gb_discard `site: <plan_id>` read it
 * (itemsOf()); gb_publish publishes the documents the plan created (status publish, P5-T 9: a new custom template or
 * page is an unpublished document, not a draft, so `keep` would leave it a draft) and sets the front page
 * (publishFrontPage(): show_on_front/page_on_front, 03 §11 "at publish, not before"). Undo: every write of the run
 * goes through the WPOS undo ledger of the request, so undo of the run reverts all of it (04 §5).
 *
 * Owner: GB-SITE. Spec: 03 §11, 04 §3, §5.
 *
 * @package WPOS\GutenbergEngine\Site
 */

namespace WPOS\GutenbergEngine\Site;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\Document\DocumentRef;
use WPOS\GutenbergEngine\Document\DocumentResolver;
use WPOS\GutenbergEngine\Document\Sources;
use WPOS\GutenbergEngine\EngineError;
use WPOS\GutenbergEngine\Kit\KitOps;
use WPOS\GutenbergEngine\Limits;
use WPOS\GutenbergEngine\Ops\Build;
use WPOS\GutenbergEngine\Ops\Create;
use WPOS\GutenbergEngine\Ops\Settings;
use WPOS\GutenbergEngine\Ops\WriteOptions;
use WPOS\GutenbergEngine\Publish;
use WPOS\GutenbergEngine\Result;
use WPOS\Templates\Builders\Gutenberg\Blocks;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class SitePlan
{
    /** The plan records: plan_id => record (see the class comment). */
    public const OPTION = 'wpos_gb_site_plans';

    /** Plan records kept (oldest dropped first). */
    public const KEEP = 50;

    /** 03 §11 order. */
    public const SECTIONS = ['kit', 'patterns', 'parts', 'navigation', 'templates', 'pages'];

    /** Section => document kind. */
    private const KINDS = [
        'patterns' => DocumentRef::KIND_PATTERN,
        'parts' => DocumentRef::KIND_TEMPLATE_PART,
        'navigation' => DocumentRef::KIND_NAVIGATION,
        'templates' => DocumentRef::KIND_TEMPLATE,
        'pages' => DocumentRef::KIND_POST,
    ];

    /** Attribute keys under which a page placeholder is its post id (else its permalink). */
    private const ID_KEYS = ['id', 'ref'];

    public function __construct(
        private readonly ?KitOps $kit = null,
        private readonly ?Create $create = null,
        private readonly ?Build $build = null,
        private readonly ?Settings $settings = null,
        private readonly ?DocumentResolver $documents = null,
    ) {
    }

    /**
     * The gb_site result.
     */
    public function apply(array $plan, bool $dryRun, bool $allowHtml, bool $verify): array
    {
        $entries = self::entries($plan);
        if ($entries === []) {
            throw EngineError::invalidInput('the plan is empty: give at least one of kit, patterns, parts, navigation, templates, pages');
        }
        self::checkPlan($entries);
        $kitOps = self::planKitOps($entries);
        $limits = new Limits();
        if ($kitOps !== null) {
            $limits->checkOps(count($kitOps), 'gb_kit');
            // 06 §4: gb_site is admin when the plan has kit ops (the site-MCP door asks only write).
            Publish::requireAdminScope('gb_site with kit ops');
        }
        $limits->checkOps(count($entries), 'gb_publish');
        $this->needBlockTheme($entries);

        $entries = $this->prepare($entries, $allowHtml);
        $planId = 'site-' . self::randomHex(16);

        return $dryRun
            ? $this->dryRun($planId, $entries, $allowHtml)
            : $this->run($planId, $entries, $allowHtml, $verify);
    }

    // =================================================================
    // Plan record (read by Publish / Discard)
    // =================================================================

    /**
     * The stored plan, or gb_not_found.
     *
     * @return array{id:string,items:list<string>,created:list<string>,front_page:?string,user:int,at:int,theme:string}
     */
    public static function stored(string $planId): array
    {
        $plans = function_exists('get_option') ? get_option(self::OPTION, []) : [];
        $record = is_array($plans) ? ($plans[$planId] ?? null) : null;
        if (!is_array($record) || !isset($record['items']) || !is_array($record['items'])) {
            throw new EngineError(ErrorCodes::GB_NOT_FOUND, ['what' => 'Site plan', 'id' => $planId]);
        }
        return [
            'id' => $planId,
            'items' => array_values(array_map('strval', $record['items'])),
            'created' => array_values(array_map('strval', (array) ($record['created'] ?? []))),
            'front_page' => isset($record['front_page']) && is_string($record['front_page']) ? $record['front_page'] : null,
            'user' => (int) ($record['user'] ?? 0),
            'at' => (int) ($record['at'] ?? 0),
            'theme' => (string) ($record['theme'] ?? ''),
        ];
    }

    /**
     * The items of a stored plan in plan order (gb_publish / gb_discard `site`).
     *
     * @return list<string>
     */
    public static function itemsOf(string $planId): array
    {
        $items = self::stored($planId)['items'];
        if ($items === []) {
            throw new EngineError(ErrorCodes::GB_NOT_FOUND, ['what' => 'Site plan', 'id' => $planId, 'reason' => 'nothing_saved']);
        }
        return $items;
    }

    /**
     * The status gb_publish gives an item of a site publish: a document the plan created goes live (`publish`),
     * whatever `status` says; anything else keeps the call's status (P5-T 9).
     */
    public static function publishStatus(?array $record, string $item, string $status): string
    {
        return $record !== null && in_array($item, $record['created'], true) ? Publish::STATUS_PUBLISH : $status;
    }

    /**
     * 03 §11: the plan's front page is set at publish, not before: show_on_front = page, page_on_front = its id,
     * once the page is published (options read by get_option( 'page_on_front' ), wp-includes/template.php and
     * class-wp-query.php). Returns whether the options were set.
     */
    public static function publishFrontPage(?array $record): bool
    {
        $doc = $record['front_page'] ?? null;
        if (!is_string($doc) || preg_match('~^post:(\d+)$~', $doc, $m) !== 1) {
            return false;
        }
        $id = (int) $m[1];
        clean_post_cache($id);
        if (get_post_status($id) !== 'publish' || get_post_type($id) !== 'page') {
            return false;
        }
        update_option('show_on_front', 'page');
        update_option('page_on_front', $id);
        return true;
    }

    // =================================================================
    // Pure helpers
    // =================================================================

    /**
     * The plan's items in 03 §11 order: {section, i, ref?, item}. The kit is one entry.
     *
     * @return list<array{section:string,i:int,ref:?string,item:array<string,mixed>}>
     */
    public static function entries(array $plan): array
    {
        $unknown = array_diff(array_keys($plan), self::SECTIONS);
        if ($unknown !== []) {
            throw EngineError::invalidInput('unknown plan section "' . implode('", "', $unknown) . '"', ['sections' => array_values($unknown)]);
        }
        $out = [];
        if (isset($plan['kit'])) {
            $out[] = ['section' => 'kit', 'i' => 0, 'ref' => null, 'item' => (array) $plan['kit']];
        }
        foreach (array_slice(self::SECTIONS, 1) as $section) {
            foreach (array_values((array) ($plan[$section] ?? [])) as $i => $item) {
                $item = (array) $item;
                $ref = isset($item['ref']) && is_string($item['ref']) ? $item['ref'] : null;
                $out[] = ['section' => $section, 'i' => $i, 'ref' => $ref, 'item' => $item];
            }
        }
        return $out;
    }

    /**
     * Plan-level rules the contract cannot state: refs non-empty and unique across the plan, slugs unique per
     * section, at most one front page (and only on a page).
     */
    public static function checkPlan(array $entries): void
    {
        $refs = [];
        $slugs = [];
        $front = 0;
        foreach ($entries as $e) {
            $where = $e['section'] . '[' . $e['i'] . ']';
            if ($e['ref'] !== null) {
                if (trim($e['ref']) === '' || strpbrk($e['ref'], '{}') !== false) {
                    throw EngineError::invalidInput("{$where}: ref must be a non-empty name without braces", ['path' => $where, 'ref' => $e['ref']]);
                }
                if (isset($refs[$e['ref']])) {
                    throw EngineError::invalidInput("ref \"{$e['ref']}\" is used by {$refs[$e['ref']]} and {$where}", ['ref' => $e['ref'], 'path' => $where]);
                }
                $refs[$e['ref']] = $where;
            }
            $slug = $e['item']['slug'] ?? null;
            if (is_string($slug) && $slug !== '' && $e['section'] !== 'kit') {
                $key = $e['section'] . '|' . ($e['section'] === 'pages' ? (string) ($e['item']['post_type'] ?? 'page') . '|' : '') . $slug;
                if (isset($slugs[$key])) {
                    throw EngineError::invalidInput("slug \"{$slug}\" is used twice in {$e['section']}", ['slug' => $slug, 'path' => $where]);
                }
                $slugs[$key] = true;
            }
            if (!empty($e['item']['front_page'])) {
                $front++;
                if (($e['item']['post_type'] ?? 'page') !== 'page') {
                    throw EngineError::invalidInput("{$where}: front_page needs post_type page", ['path' => $where]);
                }
            }
        }
        if ($front > 1) {
            throw EngineError::invalidInput('at most one page may be the front page', ['front_page' => $front]);
        }
    }

    /** @return list<array<string,mixed>>|null the kit ops, or null when the plan has none */
    private static function planKitOps(array $entries): ?array
    {
        foreach ($entries as $e) {
            if ($e['section'] === 'kit') {
                $ops = array_values((array) ($e['item']['ops'] ?? []));
                return $ops === [] ? null : $ops;
            }
        }
        return null;
    }

    /**
     * Resolve `{ref}` placeholders and remap upload URLs in node_input nodes.
     *
     * @param list<array<string,mixed>> $nodes
     * @param array<string,array{kind:string,id:?int,slug:?string,url:?string,post_type:?string,nodes?:list<array>}> $targets
     * @param array<string,string> $urlMap this site's uploads written with another host => this site's address
     * @return list<array<string,mixed>>
     */
    public static function resolveNodes(array $nodes, array $targets, array $urlMap = [], int $depth = 0): array
    {
        $out = [];
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $name = (string) ($node['name'] ?? '');
            $attrs = isset($node['attrs']) && is_array($node['attrs']) ? $node['attrs'] : [];

            // A core/block placeholder to a pattern that does not exist yet (dry run): checked as its content.
            if ($name === 'core/block' && is_string($attrs['ref'] ?? null)) {
                $t = self::targetOf($attrs['ref'], $targets);
                if ($t !== null && $t['id'] === null) {
                    if ($depth < 3) {
                        array_push($out, ...self::resolveNodes((array) ($t['nodes'] ?? []), $targets, $urlMap, $depth + 1));
                    }
                    continue;
                }
            }

            $pageLink = in_array($name, ['core/navigation-link', 'core/navigation-submenu'], true) && is_string($attrs['url'] ?? null)
                ? self::targetOf($attrs['url'], $targets) : null;
            $attrs = self::resolveValue($attrs, null, $targets, $urlMap);
            if ($pageLink !== null && $pageLink['kind'] === DocumentRef::KIND_POST && $pageLink['id'] !== null) {
                $attrs += ['id' => $pageLink['id'], 'type' => (string) $pageLink['post_type'], 'kind' => 'post-type'];
            }
            if ($name === 'core/template-part' && isset($attrs['slug']) && !isset($attrs['theme']) && function_exists('get_stylesheet')) {
                $attrs['theme'] = (string) get_stylesheet();
            }
            if ($attrs !== [] || isset($node['attrs'])) {
                $node['attrs'] = $attrs;
            }
            if (isset($node['html']) && is_string($node['html'])) {
                $node['html'] = self::resolveString($node['html'], $targets, $urlMap, true);
            }
            if (isset($node['inner']) && is_array($node['inner'])) {
                $node['inner'] = self::resolveNodes($node['inner'], $targets, $urlMap, $depth);
            }
            $out[] = $node;
        }
        return $out;
    }

    /** The target a value that is exactly `{name}` names, or null. */
    private static function targetOf(string $value, array $targets): ?array
    {
        if (strlen($value) < 3 || $value[0] !== '{' || substr($value, -1) !== '}') {
            return null;
        }
        return $targets[substr($value, 1, -1)] ?? null;
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function resolveValue($value, ?string $key, array $targets, array $urlMap, int $depth = 0)
    {
        if (is_array($value)) {
            if ($depth > 32) {
                return $value;
            }
            $out = [];
            foreach ($value as $k => $v) {
                $r = self::resolveValue($v, is_string($k) ? $k : $key, $targets, $urlMap, $depth + 1);
                if ($r === self::DROP) {
                    continue;
                }
                $out[$k] = $r;
            }
            return $out;
        }
        if (!is_string($value)) {
            return $value;
        }
        $t = self::targetOf($value, $targets);
        if ($t === null) {
            return self::resolveString($value, $targets, $urlMap, false);
        }
        switch ($t['kind']) {
            case DocumentRef::KIND_TEMPLATE:
            case DocumentRef::KIND_TEMPLATE_PART:
                return (string) $t['slug'];
            case DocumentRef::KIND_POST:
                $wantsId = $key !== null && (in_array($key, self::ID_KEYS, true) || str_ends_with($key, 'Id'));
                if ($wantsId) {
                    return $t['id'] ?? self::DROP;
                }
                return (string) ($t['url'] ?? '');
            default:
                return $t['id'] ?? self::DROP;
        }
    }

    /** Marks an attribute left out (a dry-run id of an item not created). */
    private const DROP = "\0wpos-drop";

    /** `{name}` inside a longer string; upload URLs of another host. */
    private static function resolveString(string $s, array $targets, array $urlMap, bool $html): string
    {
        if (strpos($s, '{') !== false) {
            $pairs = [];
            foreach ($targets as $name => $t) {
                $needle = '{' . $name . '}';
                if (strpos($s, $needle) === false) {
                    continue;
                }
                switch ($t['kind']) {
                    case DocumentRef::KIND_POST:
                        $url = (string) ($t['url'] ?? '');
                        $pairs[$needle] = $html && function_exists('esc_url') ? esc_url($url) : $url;
                        break;
                    case DocumentRef::KIND_TEMPLATE:
                    case DocumentRef::KIND_TEMPLATE_PART:
                        $pairs[$needle] = (string) $t['slug'];
                        break;
                    default:
                        $pairs[$needle] = (string) ($t['id'] ?? '');
                }
            }
            if ($pairs !== []) {
                $s = strtr($s, $pairs);
            }
        }
        if ($urlMap !== [] && strpos($s, '/') !== false) {
            $s = strtr($s, $urlMap);
        }
        return $s;
    }

    /**
     * Upload URLs of this site written with another host => this site's address (Template Library helper).
     *
     * @param list<array<string,mixed>> $nodes
     * @return array<string,string>
     */
    public static function uploadUrlMap(array $nodes, string $uploadsUrl): array
    {
        if ($uploadsUrl === '') {
            return [];
        }
        $map = [];
        foreach (Blocks::uploadUrls(self::parsedShape($nodes), $uploadsUrl) as $url) {
            $mine = Blocks::onThisSite($url, $uploadsUrl);
            if ($mine !== $url) {
                $map[$url] = $mine;
            }
        }
        return $map;
    }

    /** node_input nodes in parse_blocks() shape (what the Template Library helper walks). */
    private static function parsedShape(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $n) {
            if (!is_array($n)) {
                continue;
            }
            $html = (string) ($n['html'] ?? '');
            $out[] = [
                'blockName' => (string) ($n['name'] ?? ''),
                'attrs' => is_array($n['attrs'] ?? null) ? $n['attrs'] : [],
                'innerHTML' => $html,
                'innerContent' => [$html],
                'innerBlocks' => self::parsedShape((array) ($n['inner'] ?? [])),
            ];
        }
        return $out;
    }

    private static function randomHex(int $n): string
    {
        return substr(bin2hex(random_bytes((int) ceil($n / 2))), 0, $n);
    }

    // =================================================================
    // Steps
    // =================================================================

    /** Templates and parts need a block theme: the whole plan is refused before anything is written. */
    private function needBlockTheme(array $entries): void
    {
        foreach ($entries as $e) {
            if ($e['section'] !== 'templates' && $e['section'] !== 'parts') {
                continue;
            }
            $support = $e['section'] === 'templates' ? 'block-templates' : 'block-template-parts';
            // wp-includes/theme.php wp_is_block_theme(), current_theme_supports() (as Ops\Create checks).
            if (!(function_exists('wp_is_block_theme') && wp_is_block_theme()) && !current_theme_supports($support)) {
                throw new EngineError(ErrorCodes::GB_BLOCK_THEME_REQUIRED, [
                    'kind' => self::KINDS[$e['section']], 'support' => $support, 'path' => $e['section'] . '[' . $e['i'] . ']',
                ]);
            }
        }
    }

    /**
     * Step 1: each document entry gets its nodes and, when it exists, its document reference.
     *
     * @return list<array<string,mixed>>
     */
    private function prepare(array $entries, bool $allowHtml): array
    {
        $uploads = function_exists('wp_get_upload_dir') ? (string) (wp_get_upload_dir()['baseurl'] ?? '') : '';
        foreach ($entries as $k => $e) {
            if ($e['section'] === 'kit') {
                continue;
            }
            $item = $e['item'];
            $nodes = [];
            if (isset($item['content']) && is_array($item['content'])) {
                $c = $item['content'];
                $nodes = Build::contentNodes((string) ($c['format'] ?? ''), $c['content'] ?? '', (string) ($c['css'] ?? ''), $allowHtml);
            }
            $entries[$k]['nodes'] = $nodes;
            $entries[$k]['urls'] = self::uploadUrlMap($nodes, $uploads);
            $entries[$k]['existing'] = $this->existing($e['section'], $item);
            $entries[$k]['kind'] = self::KINDS[$e['section']];
        }
        return $entries;
    }

    /** The reference of the document an item edits, or null when the item creates one. */
    private function existing(string $section, array $item): ?string
    {
        switch ($section) {
            case 'templates':
            case 'parts':
                $kind = self::KINDS[$section];
                $theme = (string) get_stylesheet();
                $slug = (string) $item['slug'];
                // Theme file or stored post (wp-includes/block-template-utils.php get_block_template()).
                return get_block_template($theme . '//' . $slug, (string) DocumentRef::postTypeOfKind($kind)) !== null
                    ? DocumentRef::format($kind, $theme . '//' . $slug) : null;
            case 'pages':
                if (!isset($item['slug']) || !is_string($item['slug']) || $item['slug'] === '') {
                    return null;
                }
                $found = get_posts([
                    'post_type' => (string) ($item['post_type'] ?? 'page'), 'name' => sanitize_title($item['slug']),
                    'post_status' => ['publish', 'draft', 'pending', 'private', 'future'], 'numberposts' => 1,
                    'fields' => 'ids', 'suppress_filters' => true,
                ]);
                return $found !== [] ? DocumentRef::format(DocumentRef::KIND_POST, (string) (int) $found[0]) : null;
        }
        return null;
    }

    /** The gb_create input that reserves (step 2) or dry-runs a new document. */
    private static function createInput(array $e, array $plannedTemplates, bool $dryRun): array
    {
        $item = $e['item'];
        $in = ['kind' => $e['kind'], 'title' => (string) ($item['title'] ?? $item['slug'] ?? $e['ref'] ?? 'Untitled')];
        switch ($e['section']) {
            case 'patterns':
                foreach (['sync', 'categories'] as $k) {
                    if (isset($item[$k])) {
                        $in[$k] = $item[$k];
                    }
                }
                break;
            case 'parts':
                $in['slug'] = $item['slug'];
                if (isset($item['area'])) {
                    $in['area'] = $item['area'];
                }
                break;
            case 'templates':
                $in['slug'] = $item['slug'];
                if (isset($item['description'])) {
                    $in['description'] = $item['description'];
                }
                break;
            case 'navigation':
                if (!isset($item['content'])) {
                    foreach (['seed', 'menu_id'] as $k) {
                        if (isset($item[$k])) {
                            $in[$k] = $item[$k];
                        }
                    }
                }
                break;
            case 'pages':
                foreach (['post_type', 'slug'] as $k) {
                    if (isset($item[$k])) {
                        $in[$k] = $item[$k];
                    }
                }
                // The run assigns the template after the content (fill()); a dry run checks it here unless the plan
                // creates it.
                if ($dryRun && isset($item['template']) && !in_array($item['template'], $plannedTemplates, true)) {
                    $in['template'] = $item['template'];
                }
                break;
        }
        return $in;
    }

    // ----------------------------------------------------------------- run

    private function run(string $planId, array $entries, bool $allowHtml, bool $verify): array
    {
        $targets = [];
        $reserved = [];                         // entry index => doc of a document this run created
        // Step 2: reserve every new document in plan order.
        try {
            foreach ($entries as $k => $e) {
                if ($e['section'] === 'kit') {
                    continue;
                }
                if ($e['existing'] === null) {
                    $tpl = $e['section'] === 'pages' ? ($e['item']['template'] ?? null) : null;
                    if (is_string($tpl) && !in_array($tpl, ['', 'default'], true) && !Settings::templateOffered($tpl, (string) ($e['item']['post_type'] ?? 'page'))) {
                        throw EngineError::invalidInput("template \"{$tpl}\" is not a page template or block template the theme offers", ['template' => $tpl, 'path' => 'pages[' . $e['i'] . ']']);
                    }
                    $r = $this->creator()->create(self::createInput($e, [], false), new WriteOptions());
                    $reserved[$k] = (string) $r['doc'];
                }
                if ($e['ref'] !== null) {
                    $targets[$e['ref']] = $this->target($e, $reserved[$k] ?? (string) $e['existing']);
                }
            }
        } catch (\Throwable $t) {
            $this->unreserve($reserved, array_keys($reserved));
            throw $t;
        }

        $rows = [];
        $warnings = [];
        $runtime = [];
        $saved = 0;
        $record = ['items' => [], 'created' => [], 'front_page' => null];

        foreach ($entries as $k => $e) {
            $doc = $e['section'] === 'kit' ? null : ($reserved[$k] ?? (string) $e['existing']);
            $row = ['section' => $e['section']] + ($e['ref'] !== null ? ['ref' => $e['ref']] : []) + ($doc !== null ? ['doc' => $doc] : []);
            try {
                if ($e['section'] === 'kit') {
                    $result = $this->kitOps()->apply((array) $e['item']['ops'], null, null, false);
                    $row['doc'] = 'kit';
                } else {
                    $result = $this->fill($e, (string) $doc, isset($reserved[$k]), $targets, $allowHtml, $verify);
                }
            } catch (EngineError $err) {
                $later = array_values(array_filter(array_keys($reserved), static fn (int $i): bool => $i >= $k));
                $this->unreserve($reserved, $later);
                if ($saved === 0) {
                    throw $err;
                }
                if (isset($reserved[$k])) {
                    unset($row['doc']);         // its reservation is gone again
                }
                $rows[] = $row + ['outcome' => 'failed', 'error' => $err->envelope()['error'] ?? ['code' => $err->errorCode()]];
                foreach (array_slice($entries, $k + 1, null, true) as $rest) {
                    $rows[] = ['section' => $rest['section']] + ($rest['ref'] !== null ? ['ref' => $rest['ref']] : []) + ['outcome' => 'skipped'];
                }
                $this->save($planId, $record);
                return $this->result('partial', $planId, $rows, $targets, $warnings, $runtime);
            }

            $outcome = (string) ($result['outcome'] ?? 'saved');
            $outcome = in_array($outcome, ['saved', 'noop'], true) ? $outcome : 'saved';
            if (isset($reserved[$k])) {
                $outcome = 'saved';             // the document itself is new
                $row['created'] = true;
                $record['created'][] = (string) $doc;
            }
            if ($e['section'] !== 'kit') {
                $row['matched'] = isset($reserved[$k]) ? 'created' : 'existing';
                if (!isset($reserved[$k]) && ($w = self::existingWarning($e)) !== null) {
                    $warnings[] = $w;
                }
            }
            $row['outcome'] = $outcome;
            foreach (['base_hash', 'kit_hash', 'source'] as $f) {
                if (isset($result[$f]) && is_string($result[$f])) {
                    $row[$f] = $result[$f];
                }
            }
            if (is_array($result['runtime'] ?? null)) {
                $row['runtime'] = $result['runtime'];
                $runtime[] = $result['runtime'];
            }
            foreach ((array) ($result['warnings'] ?? []) as $w) {
                if (is_array($w)) {
                    $warnings[] = self::named($w + ['doc' => (string) $row['doc']], $e);
                }
            }
            $rows[] = $row;
            $record['items'][] = (string) $row['doc'];
            if ($e['section'] === 'pages' && !empty($e['item']['front_page'])) {
                $record['front_page'] = (string) $doc;
            }
            $saved++;
        }

        $this->save($planId, $record);
        return $this->result('saved', $planId, $rows, $targets, $warnings, $runtime);
    }

    /**
     * gb_site_existing (EVAL2): a page item whose slug is an existing page's edits that page instead of creating one.
     * Templates and parts matching the theme's are the plan's intent (an override); only pages are warned about.
     *
     * @return array<string,mixed>|null
     */
    private static function existingWarning(array $e): ?array
    {
        if ($e['section'] !== 'pages' || $e['existing'] === null) {
            return null;
        }
        $doc = (string) $e['existing'];
        $title = (string) get_the_title((int) DocumentRef::parse($doc)['id']);
        return Result::blockWarning(ErrorCodes::GB_SITE_EXISTING, [
            'ref' => (string) ($e['ref'] ?? ('pages[' . $e['i'] . ']')),
            'slug' => (string) ($e['item']['slug'] ?? ''),
            'title' => $title,
        ], null, null, null, $doc);
    }

    /**
     * A warning of one plan item, naming the item (EVAL2: a dry run's gb_layout_mismatch of a new page had no doc):
     * `ref` set, and the message prefixed with the item when there is no doc yet.
     *
     * @param array<string,mixed> $w
     * @return array<string,mixed>
     */
    private static function named(array $w, array $e): array
    {
        if ($e['ref'] !== null && !isset($w['ref'])) {
            $w['ref'] = (string) $e['ref'];
        }
        if (!isset($w['doc']) && isset($w['message'])) {
            $title = (string) ($e['item']['title'] ?? $e['item']['slug'] ?? '');
            $name = rtrim($e['section'], 's') . ($e['ref'] !== null ? ' {' . $e['ref'] . '}' : ' #' . $e['i']) . ($title !== '' ? ' "' . $title . '"' : '');
            $w['message'] = 'New ' . $name . ': ' . $w['message'];
        }
        return $w;
    }

    /** What `{ref}` resolves to for an entry whose document is $doc. */
    private function target(array $e, string $doc): array
    {
        $t = ['kind' => $e['kind'], 'id' => null, 'slug' => null, 'url' => null, 'post_type' => null, 'doc' => $doc];
        ['kind' => $kind, 'id' => $id] = DocumentRef::parse($doc);
        if ($kind === DocumentRef::KIND_TEMPLATE || $kind === DocumentRef::KIND_TEMPLATE_PART) {
            $t['slug'] = (string) substr($id, (int) strpos($id, '//') + 2);
            return $t;
        }
        $t['id'] = (int) $id;
        if ($kind === DocumentRef::KIND_POST) {
            $t['post_type'] = (string) get_post_type((int) $id);
            // wp-includes/link-template.php get_permalink(): a draft's is the ?page_id= / ?p= form.
            $t['url'] = (string) get_permalink((int) $id);
        }
        return $t;
    }

    /**
     * Step 4 for one document: content through gb_build, settings of an existing document through gb_settings,
     * a new pattern published.
     *
     * @return array<string,mixed> the last write result
     */
    private function fill(array $e, string $doc, bool $new, array $targets, bool $allowHtml, bool $verify): array
    {
        $nodes = self::resolveNodes($e['nodes'], $targets, $e['urls']);
        $result = null;
        $warnings = [];
        $tpl = $e['item']['template'] ?? null;
        if ($new && $e['section'] === 'pages' && is_string($tpl) && !in_array($tpl, ['', 'default'], true)) {
            ['id' => $id] = DocumentRef::parse($doc);
            // Before the content (EVAL2, brief 05): base_hash covers the template, so the build's base_hash and
            // runtime job are those of the page as the plan leaves it (set after, the next write got gb_conflict).
            // Set as meta: wp_update_post() re-validates page_template against get_page_templates(), which offers
            // only published custom templates (wp-includes/post.php wp_insert_post, class-wp-theme.php
            // get_post_templates), and a draft custom template of the plan goes live with the plan's publish
            // (templates are published before posts, 04 §3); the Writer passes page_template '' so the build does
            // not re-validate it (get_page_template_slug() reads _wp_page_template).
            update_post_meta((int) $id, '_wp_page_template', $tpl);
        }
        if ($nodes !== []) {
            // A new navigation is written live, as gb_create with content does (03 §7).
            $target = $new && $e['section'] === 'navigation' ? WriteOptions::TARGET_LIVE : WriteOptions::TARGET_AUTO;
            $opts = new WriteOptions(null, $target, null, false, $verify, $allowHtml);
            $ref = $this->resolver()->resolve($doc, DocumentResolver::INTENT_WRITE);
            $result = $this->builder()->build($ref, ['format' => 'tree', 'content' => $nodes, 'mode' => 'replace_children'], $opts);
            if ($new) {
                // Nothing live shows a document only this plan references.
                $result['warnings'] = array_values(array_filter((array) ($result['warnings'] ?? []), static fn ($w) => ($w['code'] ?? null) !== ErrorCodes::GB_WROTE_LIVE));
            }
            $warnings = (array) ($result['warnings'] ?? []);
        }
        $built = $result;
        if (!$new) {
            $patch = self::settingsPatch($e);
            if ($patch !== []) {
                $ref = $this->resolver()->resolve($doc, DocumentResolver::INTENT_WRITE);
                $s = $this->settingsTool()->patch($ref, ['doc' => $doc] + $patch, new WriteOptions());
                // The build result's runtime job stays (EVAL-F1: array_merge( $s, … ) dropped it); the settings
                // result's base_hash is the newer one.
                $result = $result === null ? $s : array_merge($result, $s, ['outcome' => ($result['outcome'] ?? 'noop') === 'saved' || ($s['outcome'] ?? '') === 'saved' ? 'saved' : 'noop']);
                if (!is_array($s['runtime'] ?? null) && is_array($built['runtime'] ?? null)) {
                    $result['runtime'] = $built['runtime'];
                }
                $warnings = array_merge($warnings, (array) ($s['warnings'] ?? []));
            }
        }
        if ($new && $e['section'] === 'patterns') {
            ['id' => $id] = DocumentRef::parse($doc);
            // 03 §7: synced patterns are published at creation (wp-includes/post.php wp_update_post()).
            $done = wp_update_post(['ID' => (int) $id, 'post_status' => 'publish'], true);
            if (is_wp_error($done)) {
                throw EngineError::ofRole(EngineError::ROLE_INTERNAL, ['reason' => 'wp_update_post failed', 'doc' => $doc]);
            }
            clean_post_cache((int) $id);
        }
        $result ??= ['outcome' => $new ? 'saved' : 'noop'];
        if (isset($result['base_hash'])) {
            // The hash of the document as the plan leaves it (EVAL2): a new pattern is published after its build.
            $result['base_hash'] = (new Sources())->baseHash($this->resolver()->resolve($doc, DocumentResolver::INTENT_WRITE));
        }
        $result['warnings'] = $warnings;
        return $result;
    }

    /** The gb_settings fields an item gives for an existing document. */
    private static function settingsPatch(array $e): array
    {
        $item = $e['item'];
        $patch = [];
        switch ($e['section']) {
            case 'templates':
                foreach (['title', 'description'] as $k) {
                    if (isset($item[$k])) {
                        $patch[$k] = $item[$k];
                    }
                }
                break;
            case 'parts':
                foreach (['title', 'area'] as $k) {
                    if (isset($item[$k])) {
                        $patch[$k] = $item[$k];
                    }
                }
                break;
            case 'pages':
                foreach (['title', 'template'] as $k) {
                    if (isset($item[$k])) {
                        $patch[$k] = $item[$k];
                    }
                }
                break;
        }
        return $patch;
    }

    /**
     * Delete the documents reserved by this run at the given entry indexes (force: they were never anything but
     * this run's empty or refused drafts).
     *
     * @param array<int,string> $reserved
     * @param list<int> $which
     */
    private function unreserve(array $reserved, array $which): void
    {
        foreach ($which as $k) {
            $doc = $reserved[$k] ?? null;
            if ($doc === null) {
                continue;
            }
            ['kind' => $kind, 'id' => $id] = DocumentRef::parse($doc);
            $postId = 0;
            if ($kind === DocumentRef::KIND_TEMPLATE || $kind === DocumentRef::KIND_TEMPLATE_PART) {
                $template = get_block_template($id, (string) DocumentRef::postTypeOfKind($kind));
                $postId = $template !== null ? (int) ($template->wp_id ?? 0) : 0;
            } else {
                $postId = (int) $id;
            }
            if ($postId > 0) {
                wp_delete_post($postId, true);
            }
        }
    }

    /** Store the plan record (the newest KEEP). */
    private function save(string $planId, array $record): void
    {
        $plans = get_option(self::OPTION, []);
        $plans = is_array($plans) ? $plans : [];
        $plans[$planId] = $record + ['user' => (int) get_current_user_id(), 'at' => time(), 'theme' => (string) get_stylesheet()];
        if (count($plans) > self::KEEP) {
            uasort($plans, static fn ($a, $b): int => ((int) ($a['at'] ?? 0)) <=> ((int) ($b['at'] ?? 0)));
            $plans = array_slice($plans, -self::KEEP, null, true);
        }
        update_option(self::OPTION, $plans, false);
    }

    private function result(string $outcome, string $planId, array $rows, array $targets, array $warnings, ?array $runtime): array
    {
        $refs = [];
        foreach ($targets as $name => $t) {
            foreach ($rows as $r) {
                if (($r['ref'] ?? null) === $name && isset($r['doc']) && in_array($r['outcome'], ['saved', 'noop', 'dry_run'], true)) {
                    $refs[(string) $name] = (string) $r['doc'];
                }
            }
        }
        $out = ['outcome' => $outcome, 'plan_id' => $planId, 'items' => array_values($rows)];
        if ($refs !== []) {
            $out['refs'] = $refs;
        }
        if ($runtime !== null && $runtime !== []) {
            // Every item's job (EVAL-F1: only the first was kept); `runtime` stays the first for older callers.
            $out['runtime'] = $runtime[0];
            $out['runtime_jobs'] = array_values($runtime);
        }
        $out['warnings'] = Result::dedupe($warnings);
        $run = Publish::runId();
        if ($run !== null) {
            $out['undo'] = ['run_id' => $run];
        }
        return $out;
    }

    // ------------------------------------------------------------- dry run

    private function dryRun(string $planId, array $entries, bool $allowHtml): array
    {
        // Targets: existing documents resolve; new ones keep their slug, no id, `#<ref>` as their link.
        $targets = [];
        $plannedTemplates = [];
        foreach ($entries as $e) {
            if ($e['section'] === 'templates' && $e['existing'] === null) {
                $plannedTemplates[] = (string) $e['item']['slug'];
            }
            if ($e['ref'] === null || $e['section'] === 'kit') {
                continue;
            }
            if ($e['existing'] !== null) {
                $targets[$e['ref']] = $this->target($e, (string) $e['existing']);
                continue;
            }
            $targets[$e['ref']] = [
                'kind' => $e['kind'], 'id' => null, 'post_type' => (string) ($e['item']['post_type'] ?? 'page'),
                'slug' => isset($e['item']['slug']) ? (string) $e['item']['slug'] : null,
                'url' => '#' . $e['ref'], 'nodes' => $e['nodes'], 'doc' => null,
            ];
        }

        $rows = [];
        $warnings = [];
        foreach ($entries as $e) {
            $row = ['section' => $e['section']] + ($e['ref'] !== null ? ['ref' => $e['ref']] : []);
            try {
                if ($e['section'] === 'kit') {
                    $row['doc'] = 'kit';
                    $result = $this->kitOps()->apply((array) $e['item']['ops'], null, null, true);
                } elseif ($e['existing'] !== null) {
                    $row['doc'] = (string) $e['existing'];
                    $row['matched'] = 'existing';
                    if (($w = self::existingWarning($e)) !== null) {
                        $warnings[] = $w;
                    }
                    $nodes = self::resolveNodes($e['nodes'], $targets, $e['urls']);
                    $result = ['warnings' => []];
                    $ref = $this->resolver()->resolve((string) $e['existing'], DocumentResolver::INTENT_WRITE);
                    if ($nodes !== []) {
                        $result = $this->builder()->build($ref, ['format' => 'tree', 'content' => $nodes, 'mode' => 'replace_children'], new WriteOptions(null, WriteOptions::TARGET_AUTO, null, true, false, $allowHtml));
                    }
                    $patch = self::settingsPatch($e);
                    if ($patch !== []) {
                        Settings::fieldsFor($ref->kind, $patch);     // a field the kind does not take
                    }
                } else {
                    $nodes = self::resolveNodes($e['nodes'], $targets, $e['urls']);
                    $in = self::createInput($e, $plannedTemplates, true);
                    if ($nodes !== []) {
                        $in['content'] = ['format' => 'tree', 'content' => $nodes];
                    }
                    $result = $this->creator()->create($in, new WriteOptions(null, WriteOptions::TARGET_AUTO, null, true, false, $allowHtml));
                    $row['created'] = true;
                    $row['matched'] = 'created';
                }
                $row['outcome'] = 'dry_run';
                foreach ((array) ($result['warnings'] ?? []) as $w) {
                    if (is_array($w)) {
                        // A new item has no doc yet: the warning names the plan item (EVAL2).
                        $warnings[] = self::named(isset($row['doc']) ? $w + ['doc' => $row['doc']] : $w, $e);
                    }
                }
            } catch (EngineError $err) {
                $row['outcome'] = 'failed';
                $row['error'] = $err->envelope()['error'] ?? ['code' => $err->errorCode()];
            }
            $rows[] = $row;
        }
        $out = ['outcome' => 'dry_run', 'plan_id' => $planId, 'items' => $rows];
        $refs = [];
        foreach ($targets as $name => $t) {
            if (is_string($t['doc'] ?? null)) {
                $refs[(string) $name] = $t['doc'];
            }
        }
        if ($refs !== []) {
            $out['refs'] = $refs;
        }
        $out['warnings'] = Result::dedupe($warnings);
        return $out;
    }

    // ------------------------------------------------------------- seams

    private function kitOps(): KitOps
    {
        return $this->kit ?? new KitOps();
    }

    private function creator(): Create
    {
        return $this->create ?? new Create();
    }

    private function builder(): Build
    {
        return $this->build ?? new Build();
    }

    private function settingsTool(): Settings
    {
        return $this->settings ?? new Settings();
    }

    private function resolver(): DocumentResolver
    {
        return $this->documents ?? new DocumentResolver();
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
