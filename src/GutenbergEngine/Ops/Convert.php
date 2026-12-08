<?php
/**
 * gb_convert: HTML, classic, Markdown or Elementor → blocks, in place or into a new document (03 §9).
 *
 * The dispatcher:
 *  1. Checks the cross-field rules again (OpParser enforces them at the door; a library caller may not
 *     have gone through it): html/markdown need `content`, classic/elementor need the source `doc`,
 *     `into: same` needs `doc`, `into: doc` needs `target_doc`; `from: elementor` on a document that is
 *     not an Elementor document is gb_invalid_input `reason: "not_elementor"` (03 §9).
 *  2. Runs the converter of `from`; every converter answers `{blocks, unmapped, fidelity, warnings?}`
 *     where `blocks` are **node_input nodes** (common.json `node_input`: name, attrs with sourced
 *     attributes included, inner), the shape gb_build's `tree` takes, so the writer makes their markup
 *     (generators, else the materializer, 02 §1):
 *       html       Convert\HtmlToBlocks( content, css, snap_tokens, allow_html )
 *       classic    Convert\Classic( Sources::content( doc ), allow_html )          (GB-CLASSIC)
 *       markdown   Convert\Markdown( content )                                     (GB-MD)
 *       elementor  Convert\FromElementor( doc's post id, allow_html )              (GB-FROM-EL)
 *     A converter that is still a placeholder answers its gb_internal "not implemented" (the GB-FOUND
 *     convention, so the coordinator's "unbuilt" probes keep working until it lands).
 *     `sideload: true` marks every media node with an external URL `sideload` (03 §8), so the insert
 *     sideloads before the write.
 *  3. Writes through the shared path (03 §9 `into`, `mode`):
 *       new   Ops\Create: a `new_post_type` (default page) draft titled `new_title` (default: the source
 *             document's title, else "Converted page"), the nodes as its tree content. `dry_run` inserts
 *             nothing (create_dry_run_result).
 *       same  the source document (Engine resolved it with intent write; through its draft when
 *             published), one gb_apply batch: `replace` (default) clears the document first
 *             (ApplyExecutor::OP_CLEAR), then one insert at the end; `append` only inserts.
 *       doc   `target_doc`, resolved for a write here, then as `same`.
 *     The Elementor exception (04 §11.4, decision 16): `from: elementor, into: same` goes through
 *     Convert\FromElementor::inPlace(): the Elementor engine's mutex (`wpos_el_…_<id>`) first, the page
 *     re-resolved as a block document for that one write, the writer's own mutex (`wpos_gb_`) inside, so an
 *     `el_*` write in between answers el_busy (here gb_busy); then the conversion marker gb_publish needs
 *     (03 §9.2). Every other write to an Elementor document is refused before any lock (the resolver and
 *     the writer).
 *  4. The result is the write's (outcome, doc, source, base_hash, counts, warnings, undo, runtime, verify) plus
 *     `fidelity` and `unmapped`. Warnings: the converter's (gb_raw_value, gb_custom_css, …),
 *     gb_convert_unmapped when regions were left out, gb_html_block when core/html blocks were written.
 *
 * Owner: GB-HTML. Spec: 03 §9, 04 §11.4.
 *
 * @package WPOS\GutenbergEngine\Ops
 */

namespace WPOS\GutenbergEngine\Ops;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\Convert\Classic;
use WPOS\GutenbergEngine\Convert\FromElementor;
use WPOS\GutenbergEngine\Convert\HtmlToBlocks;
use WPOS\GutenbergEngine\Convert\Markdown;
use WPOS\GutenbergEngine\Document\DocumentRef;
use WPOS\GutenbergEngine\Document\DocumentResolver;
use WPOS\GutenbergEngine\Document\Sources;
use WPOS\GutenbergEngine\EngineError;
use WPOS\GutenbergEngine\Result;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Convert
{
    public const FROM = ['html', 'classic', 'markdown', 'elementor'];
    public const INTO = ['new', 'same', 'doc'];

    /** Title of a new document when neither `new_title` nor a source title is given. */
    public const DEFAULT_TITLE = 'Converted page';

    /** Keys of the gb_convert output (contracts/tools/gb_convert.json output_schema) a write result supplies. */
    private const RESULT_KEYS = ['outcome', 'doc', 'source', 'base_hash', 'counts', 'warnings', 'undo', 'runtime', 'verify'];

    /** Elementor's page templates (elementor/includes/page-templates.php, 3.x-4.3). */
    public const ELEMENTOR_TEMPLATES = ['elementor_header_footer', 'elementor_canvas', 'elementor_theme'];

    /** The block theme template for a page with its own H1 (Twenty Twenty-Five and others). */
    public const NO_TITLE_TEMPLATE = 'page-no-title';

    /** Node attributes holding an external media URL (03 §8). */
    private const MEDIA_URL_ATTRS = ['url', 'src', 'mediaUrl'];

    /**
     * Every seam defaults to the real component; tests pass closures.
     *
     * @param \Closure|null $converter fn(string $from, array $in, ?DocumentRef $source): array{blocks:list<array>,unmapped?:list,fidelity?:float,warnings?:list}
     * @param \Closure|null $apply fn(DocumentRef $target, array $ops, WriteOptions $opts): array (ApplyExecutor::apply)
     * @param \Closure|null $create fn(array $createInput, WriteOptions $opts): array (Create::create)
     * @param \Closure|null $resolve fn(string $doc): DocumentRef, a document resolved for a write (target_doc; the
     *                               Elementor page re-resolved by FromElementor::inPlace)
     * @param \Closure|null $elementorLock fn(int $postId, callable $fn): mixed, the wpos_el_ mutex
     * @param \Closure|null $content fn(DocumentRef $doc): string, the source's content (Sources::content)
     * @param \Closure|null $site fn(string $what, int $postId): mixed, site facts (tests): "template" (the page's
     *                            _wp_page_template), "no_title" (does the theme offer page-no-title), "theme_builder"
     *                            (Elementor Pro theme-builder parts that apply, as text, or '')
     */
    public function __construct(
        private readonly ?\Closure $converter = null,
        private readonly ?\Closure $apply = null,
        private readonly ?\Closure $create = null,
        private readonly ?\Closure $resolve = null,
        private readonly ?\Closure $elementorLock = null,
        private readonly ?\Closure $content = null,
        private readonly ?\Closure $site = null,
    ) {
    }

    /**
     * The gb_convert result. $source is the resolved doc when given (Elementor documents allowed for
     * from=elementor).
     */
    public function convert(?DocumentRef $source, array $in, WriteOptions $opts): array
    {
        $from = (string) ($in['from'] ?? '');
        $into = (string) ($in['into'] ?? 'new');
        self::checkInput($from, $into, $source, $in);

        $converted = $this->converted($from, $in, $source, $opts->allowHtml);
        $nodes = array_values((array) ($converted['blocks'] ?? []));
        if (!empty($in['sideload'])) {
            $nodes = self::markSideload($nodes);
        }
        $unmapped = array_values((array) ($converted['unmapped'] ?? []));
        $fidelity = self::clampFidelity($converted['fidelity'] ?? null, $nodes, $unmapped);
        if ($nodes === []) {
            throw EngineError::invalidInput('the source holds nothing that converts to blocks', ['from' => $from, 'unmapped' => count($unmapped)]);
        }

        // The page title is not repeated by the content (03 §9): a first heading equal to it is left out.
        $target = $into === 'same' ? $source : ($into === 'doc' ? $this->resolveTarget((string) $in['target_doc']) : null);
        $title = $into === 'new' ? self::newTitle($source, $in, $nodes, $from) : ($target?->kind === DocumentRef::KIND_POST ? $target->title : '');
        $titleWarnings = [];
        if ($title !== '') {
            [$nodes, $heading] = self::withoutTitleHeading($nodes, $title);
            if ($heading !== null) {
                $titleWarnings[] = Result::blockWarning(ErrorCodes::GB_CONVERT_TITLE_HEADING, ['heading' => $heading, 'title' => $title]);
            }
        }

        $write = $into === 'new'
            ? $this->intoNew($title, $in, $nodes, $opts)
            : $this->intoDocument($from, $into, $target, $in, $nodes, $opts);

        $out = [];
        foreach (self::RESULT_KEYS as $k) {
            if (array_key_exists($k, $write)) {
                $out[$k] = $write[$k];
            }
        }
        $out['fidelity'] = $fidelity;
        $out['unmapped'] = $unmapped;
        $parts = $from === 'elementor' && !$opts->dryRun ? (string) $this->site('theme_builder', (int) ($source?->postId ?? 0)) : '';
        $out['warnings'] = Result::dedupe(array_merge(
            (array) ($converted['warnings'] ?? []),
            $titleWarnings,
            // EVAL2: Elementor Pro's header/footer keep loading Elementor on the converted page until retired.
            $parts !== '' ? [Result::blockWarning(ErrorCodes::GB_CONVERT_THEME_BUILDER, ['parts' => $parts])] : [],
            (array) ($write['warnings'] ?? []),
            self::conversionWarnings($nodes, $unmapped, (array) ($write['warnings'] ?? []), (string) ($write['doc'] ?? ''))
        ));
        return $out;
    }

    // ------------------------------------------------------------------
    // Pure static helpers
    // ------------------------------------------------------------------

    /**
     * The cross-field rules of 03 §9 (also OpParser's), plus `not_elementor`.
     *
     * @param array<string,mixed> $in
     */
    public static function checkInput(string $from, string $into, ?DocumentRef $source, array $in): void
    {
        if (!in_array($from, self::FROM, true)) {
            throw EngineError::invalidInput("unknown source format \"{$from}\"", ['from' => $from]);
        }
        if (!in_array($into, self::INTO, true)) {
            throw EngineError::invalidInput("unknown into \"{$into}\"", ['into' => $into]);
        }
        if (in_array($from, ['html', 'markdown'], true) && !is_string($in['content'] ?? null)) {
            throw EngineError::invalidInput("content is required for from={$from}", ['path' => 'content']);
        }
        if (in_array($from, ['classic', 'elementor'], true) && $source === null) {
            throw EngineError::invalidInput("doc is required for from={$from}", ['path' => 'doc']);
        }
        if ($into === 'same' && $source === null) {
            throw EngineError::invalidInput('doc is required for into=same', ['path' => 'doc']);
        }
        if ($into === 'doc' && !is_string($in['target_doc'] ?? null)) {
            throw EngineError::invalidInput('target_doc is required for into=doc', ['path' => 'target_doc']);
        }
        if ($from === 'elementor' && $source !== null && !$source->isElementor) {
            throw EngineError::invalidInput('not_elementor', ['doc' => $source->doc, 'detail' => "{$source->doc} is not an Elementor document"]);
        }
    }

    /**
     * The title of a new document: `new_title`, else the source document's title, else (html/markdown) the
     * text of the content's first heading, else DEFAULT_TITLE.
     *
     * @param array<string,mixed> $in
     * @param list<array<string,mixed>> $nodes
     */
    public static function newTitle(?DocumentRef $source, array $in, array $nodes, string $from = 'html'): string
    {
        if (isset($in['new_title']) && (string) $in['new_title'] !== '') {
            return (string) $in['new_title'];
        }
        if ($source !== null && $source->title !== '') {
            return $source->title;
        }
        $first = self::firstLeaf($nodes);
        if ($first !== null && ($first['name'] ?? null) === 'core/heading' && in_array($from, ['html', 'markdown'], true)) {
            $text = self::plain((string) ($first['attrs']['content'] ?? ''));
            if ($text !== '') {
                return $text;
            }
        }
        return self::DEFAULT_TITLE;
    }

    /**
     * $nodes without a first heading that repeats $title (03 §9), and that heading's text (null when kept).
     * The first heading is the first leaf in pre-order; groups it leaves empty go too. A heading as the only
     * content of another container (a cover, a column) is kept.
     *
     * @param list<array<string,mixed>> $nodes
     * @return array{0:list<array<string,mixed>>,1:?string}
     */
    public static function withoutTitleHeading(array $nodes, string $title): array
    {
        $first = self::firstLeaf($nodes);
        if ($first === null || ($first['name'] ?? null) !== 'core/heading') {
            return [$nodes, null];
        }
        $text = self::plain((string) ($first['attrs']['content'] ?? ''));
        if ($text === '' || self::sameText($text, $title) === false) {
            return [$nodes, null];
        }
        // The document's only heading stays (EVAL2, brief 18): the content keeps a heading of its own (a template
        // without the title, a brief that asks for one); the title is repeated only where there are others.
        if (self::headingCount($nodes) < 2) {
            return [$nodes, null];
        }
        $out = self::dropFirstLeaf($nodes);
        // Content that is only the title keeps it.
        return $out === null || $out === [] ? [$nodes, null] : [$out, $text];
    }

    /** @param list<array<string,mixed>> $nodes */
    private static function headingCount(array $nodes): int
    {
        $n = 0;
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $n += ($node['name'] ?? null) === 'core/heading' ? 1 : 0;
            $n += self::headingCount(array_values((array) ($node['inner'] ?? [])));
        }
        return $n;
    }

    /** @param list<array<string,mixed>> $nodes */
    private static function firstLeaf(array $nodes): ?array
    {
        $n = $nodes[0] ?? null;
        while (is_array($n) && !empty($n['inner'])) {
            $n = $n['inner'][0];
        }
        return is_array($n) ? $n : null;
    }

    /**
     * $nodes without their first leaf, pruning groups left empty; null when that would empty another container.
     *
     * @param list<array<string,mixed>> $nodes
     * @return list<array<string,mixed>>|null
     */
    private static function dropFirstLeaf(array $nodes): ?array
    {
        $head = $nodes[0];
        if (empty($head['inner'])) {
            return array_slice($nodes, 1);
        }
        $inner = self::dropFirstLeaf(array_values($head['inner']));
        if ($inner === null) {
            return null;
        }
        if ($inner === []) {
            if (($head['name'] ?? null) !== 'core/group' || !empty($head['html'])) {
                return null;
            }
            return array_slice($nodes, 1);
        }
        $head['inner'] = $inner;
        return array_merge([$head], array_slice($nodes, 1));
    }

    /** Rich text as plain text: tags out, entities decoded, white space collapsed. */
    private static function plain(string $html): string
    {
        $t = html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />'], ' ', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8'); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- plain text/emptiness test; wp_strip_all_tags() would also drop script/style text and trim, changing conversion results.
        return trim((string) preg_replace('/\s+/u', ' ', $t));
    }

    /** Equal texts ignoring case, white space, tags and trailing punctuation. */
    public static function sameText(string $a, string $b): bool
    {
        $norm = static fn (string $s): string => mb_strtolower((string) preg_replace('/[\s.:!?\x{2026}]+$/u', '', self::plain($s)), 'UTF-8');
        return $norm($a) !== '' && $norm($a) === $norm($b);
    }

    /**
     * Nodes with `sideload: true` on every media block whose URL is external (http/https), recursively.
     *
     * @param list<array<string,mixed>> $nodes
     * @return list<array<string,mixed>>
     */
    public static function markSideload(array $nodes): array
    {
        foreach ($nodes as $k => $node) {
            $attrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];
            foreach (self::MEDIA_URL_ATTRS as $a) {
                if (is_string($attrs[$a] ?? null) && preg_match('~^https?://~i', $attrs[$a]) === 1) {
                    $nodes[$k]['sideload'] = true;
                    break;
                }
            }
            if (isset($node['inner']) && is_array($node['inner'])) {
                $nodes[$k]['inner'] = self::markSideload(array_values($node['inner']));
            }
        }
        return array_values($nodes);
    }

    /**
     * gb_convert_unmapped and gb_html_block (when the write did not report it already).
     *
     * @param list<array<string,mixed>> $nodes
     * @param list<array<string,mixed>> $unmapped
     * @param list<array<string,mixed>> $writeWarnings
     * @return list<array<string,mixed>>
     */
    public static function conversionWarnings(array $nodes, array $unmapped, array $writeWarnings, string $doc = ''): array
    {
        $out = [];
        if ($unmapped !== []) {
            $regions = [];
            foreach (array_slice($unmapped, 0, 5) as $u) {
                $regions[] = (string) ($u['selector'] ?? '?') . (isset($u['reason']) ? ' (' . $u['reason'] . ')' : '');
            }
            $out[] = Result::blockWarning(ErrorCodes::GB_CONVERT_UNMAPPED, [
                'count' => count($unmapped),
                'regions' => implode(', ', $regions) . (count($unmapped) > 5 ? ', …' : ''),
            ]);
        }
        $html = self::countHtml($nodes);
        if ($html > 0) {
            foreach ($writeWarnings as $w) {
                if (($w['code'] ?? null) === ErrorCodes::GB_HTML_BLOCK) {
                    return $out;
                }
            }
            $out[] = Result::blockWarning(ErrorCodes::GB_HTML_BLOCK, ['count' => $html, 'doc' => $doc !== '' ? $doc : 'the converted content']);
        }
        return $out;
    }

    /**
     * core/html and core/freeform nodes in a node list.
     *
     * @param list<array<string,mixed>> $nodes
     */
    public static function countHtml(array $nodes): int
    {
        $n = 0;
        foreach ($nodes as $node) {
            if (in_array($node['name'] ?? null, ['core/html', 'core/freeform'], true)) {
                $n++;
            }
            if (isset($node['inner']) && is_array($node['inner'])) {
                $n += self::countHtml($node['inner']);
            }
        }
        return $n;
    }

    /**
     * The converter's fidelity in [0, 1]; when it gave none, 1 with nothing unmapped, else the share of
     * unmapped bytes left out.
     *
     * @param mixed $fidelity
     * @param list<array<string,mixed>> $nodes
     * @param list<array<string,mixed>> $unmapped
     */
    public static function clampFidelity($fidelity, array $nodes, array $unmapped): float
    {
        if (is_int($fidelity) || is_float($fidelity)) {
            return round(max(0.0, min(1.0, (float) $fidelity)), 4);
        }
        if ($unmapped === []) {
            return $nodes === [] ? 0.0 : 1.0;
        }
        $lost = 0;
        foreach ($unmapped as $u) {
            $lost += (int) ($u['bytes'] ?? 0);
        }
        $kept = strlen((string) json_encode($nodes));
        return $kept + $lost > 0 ? round($kept / ($kept + $lost), 4) : 0.0;
    }

    // ------------------------------------------------------------------
    // Steps
    // ------------------------------------------------------------------

    /**
     * Step 2: the converter of $from.
     *
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    private function converted(string $from, array $in, ?DocumentRef $source, bool $allowHtml): array
    {
        if ($this->converter !== null) {
            return ($this->converter)($from, $in, $source);
        }
        switch ($from) {
            case 'html':
                return (new HtmlToBlocks())->convert((string) $in['content'], (string) ($in['css'] ?? ''), ($in['snap_tokens'] ?? true) !== false, $allowHtml);
            case 'markdown':
                return (new Markdown())->convert((string) $in['content']);
            case 'classic':
                return (new Classic())->convert($this->sourceContent($source), $allowHtml);
            case 'elementor':
                return (new FromElementor())->convert((int) $source->postId, $allowHtml);
        }
        throw EngineError::invalidInput("unknown source format \"{$from}\"");
    }

    private function sourceContent(DocumentRef $source): string
    {
        return $this->content !== null ? (string) ($this->content)($source) : (new Sources())->content($source);
    }

    /**
     * Step 3, into new: Ops\Create with the nodes as tree content.
     *
     * @param array<string,mixed> $in
     * @param list<array<string,mixed>> $nodes
     * @return array<string,mixed>
     */
    private function intoNew(string $title, array $in, array $nodes, WriteOptions $opts): array
    {
        $create = [
            'kind' => DocumentRef::KIND_POST,
            'post_type' => (string) ($in['new_post_type'] ?? 'page'),
            'title' => $title,
            'status' => 'draft',
            'content' => ['format' => 'tree', 'content' => $nodes],
            'allow_html' => $opts->allowHtml,
        ];
        if ($this->create !== null) {
            return ($this->create)($create, $opts);
        }
        return (new Create())->create($create, $opts);
    }

    /**
     * Step 3, into same / doc: one gb_apply batch on the target; the Elementor exception's mutex.
     *
     * @param array<string,mixed> $in
     * @param list<array<string,mixed>> $nodes
     * @return array<string,mixed>
     */
    private function intoDocument(string $from, string $into, ?DocumentRef $target, array $in, array $nodes, WriteOptions $opts): array
    {
        if (!$target instanceof DocumentRef) {
            throw EngineError::invalidInput('no target document', ['into' => $into]);
        }
        $ops = self::opsFor((string) ($in['mode'] ?? 'replace'), $nodes);
        $inPlace = $from === 'elementor' && $into === 'same' && $target->isElementor && $target->postId !== null;
        // EVAL2: an Elementor page template (its header/footer or canvas) goes with the conversion (03 §9.2).
        $template = null;
        if ($inPlace && $target->kind === DocumentRef::KIND_POST) {
            $current = (string) $this->site('template', (int) $target->postId);
            $template = in_array($current, self::ELEMENTOR_TEMPLATES, true)
                ? self::templateSwitch($current, self::hasH1($nodes), (bool) $this->site('no_title', (int) $target->postId))
                : null;
        }
        $settings = $template === null ? [] : ['template' => $template['to']];
        $apply = fn (DocumentRef $t): array => $this->apply !== null
            ? ($this->apply)($t, $ops, $opts, $settings)
            : (new ApplyExecutor())->apply($t, $ops, $opts, $settings);

        if ($inPlace) {
            // 04 §11.4: FromElementor::inPlace takes the Elementor mutex first, re-resolves the page as a block
            // document for this one write (the writer takes the gb mutex inside) and marks the conversion for
            // gb_publish (03 §9.2); el_busy is gb_busy.
            $result = FromElementor::inPlace($target, $apply, $this->elementorLock, $this->resolve);
            if ($template !== null && in_array($result['outcome'] ?? null, ['saved', 'dry_run'], true)) {
                $result['warnings'] = array_merge((array) ($result['warnings'] ?? []), [Result::blockWarning(ErrorCodes::GB_CONVERT_PAGE_TEMPLATE, [
                    'from' => $template['from'],
                    'to' => $template['to'],
                    'when' => in_array($target->status, ['publish', 'private', 'future'], true) ? 'applied by gb_publish' : 'set on the draft page',
                ])]);
            }
            return $result;
        }
        return $apply($target);
    }

    /**
     * The theme template an Elementor page template is switched to (03 §9.2): page-no-title when the content has
     * its own H1 and the theme offers it, else the default. Null when $current is not Elementor's.
     *
     * @return array{from:string,to:string}|null
     */
    public static function templateSwitch(string $current, bool $hasH1, bool $noTitleOffered): ?array
    {
        if (!in_array($current, self::ELEMENTOR_TEMPLATES, true)) {
            return null;
        }
        return ['from' => $current, 'to' => $hasH1 && $noTitleOffered ? self::NO_TITLE_TEMPLATE : 'default'];
    }

    /** @param list<array<string,mixed>> $nodes Does the content hold a level-1 heading? */
    public static function hasH1(array $nodes): bool
    {
        foreach ($nodes as $n) {
            if (($n['name'] ?? '') === 'core/heading' && (int) ($n['attrs']['level'] ?? 2) === 1) {
                return true;
            }
            if (self::hasH1((array) ($n['inner'] ?? []))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Elementor Pro theme-builder parts whose conditions apply (the conditions cache option
     * elementor_pro_theme_builder_conditions, elementor-pro/modules/theme-builder/classes/conditions-cache.php):
     * "header #19 Site header (include/general), …", or '' without Pro or parts.
     *
     * @param array<string,mixed> $cache location => [post id => list of conditions]
     */
    public static function themeBuilderParts(array $cache, ?\Closure $title = null): string
    {
        $rows = [];
        foreach ($cache as $location => $parts) {
            if (!is_array($parts)) {
                continue;
            }
            foreach ($parts as $id => $conditions) {
                $conditions = array_values(array_filter((array) $conditions, static fn ($c) => is_string($c) && str_starts_with($c, 'include/')));
                if ($conditions === []) {
                    continue;
                }
                $name = $title !== null ? trim((string) $title((int) $id)) : '';
                $rows[] = $location . ' #' . (int) $id . ($name !== '' ? ' "' . $name . '"' : '') . ' (' . implode(', ', $conditions) . ')';
            }
        }
        return implode(', ', $rows);
    }

    private function site(string $what, int $postId): mixed
    {
        if ($this->site !== null) {
            return ($this->site)($what, $postId);
        }
        switch ($what) {
            case 'template':
                // wp-includes/post-template.php get_page_template_slug() reads _wp_page_template.
                return $postId > 0 && function_exists('get_post_meta') ? (string) get_post_meta($postId, '_wp_page_template', true) : '';
            case 'no_title':
                return Settings::templateOffered(self::NO_TITLE_TEMPLATE, (string) get_post_type($postId), get_post($postId) ?: null);
            case 'theme_builder':
                if (!defined('ELEMENTOR_PRO_VERSION') || !function_exists('get_option')) {
                    return '';
                }
                $cache = get_option('elementor_pro_theme_builder_conditions', []);
                return self::themeBuilderParts(is_array($cache) ? $cache : [], static function (int $id): string {
                    $p = get_post($id);
                    return $p instanceof \WP_Post && $p->post_status === 'publish' ? $p->post_title : '';
                });
        }
        return null;
    }

    /**
     * The batch for `mode`: replace clears the document first; both insert at the end.
     *
     * @param list<array<string,mixed>> $nodes
     * @return list<array<string,mixed>>
     */
    public static function opsFor(string $mode, array $nodes): array
    {
        $ops = [];
        if ($mode !== 'append') {
            $ops[] = ['op' => ApplyExecutor::OP_CLEAR, 'parent' => null];
        }
        $ops[] = ['op' => 'insert', 'nodes' => $nodes, 'parent' => null, 'position' => 'last'];
        return $ops;
    }

    private function resolveTarget(string $doc): DocumentRef
    {
        if ($this->resolve !== null) {
            return ($this->resolve)($doc);
        }
        // An Elementor target_doc is refused here (gb_not_editable, decision 16): only into=same converts one.
        return (new DocumentResolver())->resolve($doc, DocumentResolver::INTENT_WRITE);
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
