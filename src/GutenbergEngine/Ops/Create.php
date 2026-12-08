<?php
/**
 * gb_create: a document of any kind, optionally with content; navigation seeds (03 §7).
 *
 * Every kind follows the same steps, so content is written by the same pipeline as every other write:
 *  1. Checks before anything is inserted: capability (gb_forbidden), the post type is block-editable
 *     (gb_not_editable), templates and parts need a block theme (gb_block_theme_required), a template
 *     slug that exists for the theme is gb_invalid_input `reason: "exists"`, a page template the theme
 *     does not offer is gb_invalid_input, an unknown classic menu is gb_not_found. The content is turned
 *     into nodes (Build::contentNodes), so a converter that is missing refuses before the insert.
 *  2. The post is inserted as `draft` (wp_insert_post), with its kind's terms and meta: wp_template /
 *     wp_template_part with the theme's `wp_theme` term (and `wp_template_part_area`), wp_block with
 *     `wp_pattern_sync_status` and `wp_pattern_category` terms, wp_navigation.
 *  3. The content goes in as one gb_apply insert through the Writer (the draft is an unpublished
 *     document, so it lands on the main post: no autosave, no gb_wrote_live).
 *  4. The requested status is set (wp_update_post): `publish` / `private` need the type's publish
 *     capability; a template or part created as `publish` warns gb_wrote_live (03 §7); navigation is
 *     always published (it is used only once a core/navigation block references it).
 *  A refusal after step 2 deletes the new post (wp_delete_post, force), so nothing is left behind.
 *
 * - dry_run inserts nothing: steps 1 and the content's op checks run against an empty document, and the
 *   result is create_dry_run_result (no doc).
 * - `from` (patterns only, GB-PATTERNS-WRITE): the content is a copy of blocks of another document
 *   (Ops\Patterns::fromDocument), written like caller content.
 * - Synced patterns: 03 §7 publishes them at creation unless `status: "draft"`, but the contract's
 *   `status` defaults to `draft`, so the two are indistinguishable after defaults; `status` is followed
 *   (WORKPLAN gap P3-O1).
 *
 * Owner: GB-CREATE. Spec: 03 §7.
 *
 * @package WPOS\GutenbergEngine\Ops
 */

namespace WPOS\GutenbergEngine\Ops;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\Document\DocumentRef;
use WPOS\GutenbergEngine\Document\DocumentResolver;
use WPOS\GutenbergEngine\Document\Sources;
use WPOS\GutenbergEngine\EngineError;
use WPOS\GutenbergEngine\Result;
use WPOS\GutenbergEngine\Tree\Tree;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Create
{
    /** Hash of the empty document a dry run checks against (no source exists yet). */
    private const DRY_HASH = '0000000000000000';

    private const UNDO_RECORDER = '\\WPOS\\Undo\\UndoRecorder';

    public function __construct(
        private readonly ?ApplyExecutor $executor = null,
        private readonly ?DocumentResolver $documents = null,
        private readonly ?\Closure $convert = null,
    ) {
    }

    /**
     * The gb_create result (write_result, or create_dry_run_result for dry_run).
     */
    /** Draft marker key of a template or part the engine created as a draft (Publish promotes it with `keep`). */
    public const CREATED_KEY = 'created';

    public function create(array $in, WriteOptions $opts): array
    {
        $kind = (string) $in['kind'];
        $plan = $this->plan($kind, $in);
        $nodes = $plan['nodes'];

        if ($opts->dryRun) {
            return $this->dryRun($plan, $nodes, $opts);
        }

        $postId = $this->insert($plan, $in);
        try {
            $this->afterInsert($plan, $postId, $in);
            $doc = $this->resolver()->resolve($plan['ref']($postId), DocumentResolver::INTENT_WRITE);
            $result = null;
            if ($nodes !== []) {
                $write = new WriteOptions(null, WriteOptions::TARGET_AUTO, null, false, false, $opts->allowHtml, false, false);
                $result = ($this->executor ?? new ApplyExecutor())->apply($doc, [['op' => 'insert', 'nodes' => $nodes, 'parent' => null, 'position' => 'last']], $write);
            }
            $warnings = $this->publish($plan, $postId);
        } catch (\Throwable $e) {
            // Nothing of a refused create is left behind (03 §4.1).
            wp_delete_post($postId, true);
            throw $e;
        }

        $doc = $this->resolver()->resolve($plan['ref']($postId), DocumentResolver::INTENT_WRITE);
        $verify = null;
        if ($opts->verify && class_exists('\\WPOS\\GutenbergEngine\\Validate\\RenderCheck')) {
            try {
                $verify = (new \WPOS\GutenbergEngine\Validate\RenderCheck())->check($doc, Tree::parse((new Sources())->content($doc)));
                // Hidden and conditional blocks are not failures (04 §8).
                array_push($warnings, ...\WPOS\GutenbergEngine\Validate\RenderCheck::warnings($verify));
            } catch (EngineError $e) {
                if (!$e->isNotImplemented()) {
                    throw $e;
                }
                $verify = null;
            }
        }
        $ops = (array) ($result['ops'] ?? []);
        return Result::documentWrite(
            'saved',
            $doc->doc,
            $doc->source,
            (new Sources())->baseHash($doc),
            $doc->hasDraft,
            $ops,
            (array) ($result['refs'] ?? []),
            is_array($result['counts'] ?? null) ? $result['counts'] : Tree::parse((new Sources())->content($doc))->counts(),
            array_merge((array) ($result['warnings'] ?? []), $warnings),
            self::runId(),
            $verify,
            is_array($result['runtime'] ?? null) ? $result['runtime'] : null,
            $doc->editUrl
        );
    }

    // ------------------------------------------------------------------
    // Steps
    // ------------------------------------------------------------------

    /**
     * Step 1: the checks, the post fields and the content nodes.
     *
     * @return array{kind:string,post_type:string,status:string,nodes:list<array>,post:array<string,mixed>,ref:\Closure(int):string,theme:?string,warn_live:bool}
     */
    private function plan(string $kind, array $in): array
    {
        $status = (string) ($in['status'] ?? 'draft');
        $title = (string) $in['title'];
        $theme = null;
        $warnLive = false;

        switch ($kind) {
            case DocumentRef::KIND_POST:
                $type = (string) ($in['post_type'] ?? 'page');
                $refusal = $this->typeRefusal($type);
                if ($refusal !== null) {
                    throw new EngineError(ErrorCodes::GB_NOT_EDITABLE, ['doc' => "a new {$type}", 'reason' => $refusal, 'post_type' => $type]);
                }
                $this->needCap(self::typeCap($type, 'create_posts'), $type);
                if (in_array($status, ['publish', 'private'], true)) {
                    $this->needCap(self::typeCap($type, 'publish_posts'), $type);
                }
                if (isset($in['template']) && !Settings::templateOffered((string) $in['template'], $type)) {
                    throw EngineError::invalidInput("template \"{$in['template']}\" is not a page template or block template the theme offers for {$type}", ['template' => $in['template']]);
                }
                $ref = static fn (int $id): string => DocumentRef::format(DocumentRef::KIND_POST, (string) $id);
                break;

            case DocumentRef::KIND_TEMPLATE:
            case DocumentRef::KIND_TEMPLATE_PART:
                $type = (string) DocumentRef::postTypeOfKind($kind);
                $this->needBlockTheme($kind);
                $this->needCap('edit_theme_options', $type);
                $theme = (string) get_stylesheet();
                $slug = (string) $in['slug'];
                // get_block_template() finds the theme file or a stored post (wp-includes/block-template-utils.php).
                if (get_block_template($theme . '//' . $slug, $type) !== null) {
                    throw EngineError::invalidInput('exists', ['doc' => DocumentRef::format($kind, $theme . '//' . $slug), 'detail' => "{$kind} {$theme}//{$slug} exists; edit it instead"]);
                }
                if ($kind === DocumentRef::KIND_TEMPLATE_PART && isset($in['area'])) {
                    $problem = self::areaProblem((string) $in['area']);
                    if ($problem !== null) {
                        throw EngineError::invalidInput("area {$problem}", ['area' => $in['area']]);
                    }
                }
                $warnLive = $status === 'publish';
                $ref = static fn (int $id): string => DocumentRef::format($kind, $theme . '//' . $slug);
                break;

            case DocumentRef::KIND_PATTERN:
                $type = 'wp_block';
                $this->needCap(self::typeCap($type, 'create_posts'), $type);
                if (in_array($status, ['publish', 'private'], true)) {
                    $this->needCap(self::typeCap($type, 'publish_posts'), $type);
                }
                $ref = static fn (int $id): string => DocumentRef::format(DocumentRef::KIND_PATTERN, (string) $id);
                break;

            case DocumentRef::KIND_NAVIGATION:
                $type = 'wp_navigation';
                $this->needCap('edit_theme_options', $type);
                $status = 'publish';
                $ref = static fn (int $id): string => DocumentRef::format(DocumentRef::KIND_NAVIGATION, (string) $id);
                break;

            default:
                throw EngineError::invalidInput("unknown kind \"{$kind}\"");
        }

        $nodes = [];
        if ($kind === DocumentRef::KIND_PATTERN && isset($in['from']) && is_array($in['from'])) {
            $nodes = Patterns::fromDocument($in['from'], $this->resolver());
        } elseif (isset($in['content']) && is_array($in['content'])) {
            $c = $in['content'];
            $nodes = Build::contentNodes((string) $c['format'], $c['content'], (string) ($c['css'] ?? ''), !empty($in['allow_html']), $this->convert);
        } elseif ($kind === DocumentRef::KIND_NAVIGATION) {
            $seed = $this->seed((string) ($in['seed'] ?? 'none'), isset($in['menu_id']) ? (int) $in['menu_id'] : null);
            $nodes = $seed === '' ? [] : ApplyExecutor::nodesOfBlocks(Tree::parse($seed)->blocks());
        }

        $post = ['post_type' => $type, 'post_title' => $title, 'post_status' => 'draft', 'post_content' => ''];
        if (isset($in['slug'])) {
            $post['post_name'] = (string) $in['slug'];
        }
        if (isset($in['description'])) {
            $post['post_excerpt'] = (string) $in['description'];
        }

        return ['kind' => $kind, 'post_type' => $type, 'status' => $status, 'nodes' => $nodes, 'post' => $post, 'ref' => $ref, 'theme' => $theme, 'warn_live' => $warnLive];
    }

    /** Step 2: the post, as a draft. */
    private function insert(array $plan, array $in): int
    {
        // wp_insert_post() unslashes its input (wp-includes/post.php).
        $id = wp_insert_post(wp_slash($plan['post']), true);
        if (is_wp_error($id) || (int) $id <= 0) {
            throw EngineError::ofRole(EngineError::ROLE_INTERNAL, ['reason' => 'wp_insert_post failed', 'error' => is_wp_error($id) ? $id->get_error_message() : null]);
        }
        return (int) $id;
    }

    /** Step 2: the kind's terms and meta. */
    private function afterInsert(array $plan, int $postId, array $in): void
    {
        switch ($plan['kind']) {
            case DocumentRef::KIND_POST:
                if (isset($in['template']) && !in_array($in['template'], ['', 'default'], true)) {
                    update_post_meta($postId, '_wp_page_template', (string) $in['template']);
                }
                break;
            case DocumentRef::KIND_TEMPLATE:
            case DocumentRef::KIND_TEMPLATE_PART:
                // The terms WP_REST_Templates_Controller::prepare_item_for_database sets (tax_input).
                wp_set_object_terms($postId, (string) $plan['theme'], 'wp_theme');
                if ($plan['kind'] === DocumentRef::KIND_TEMPLATE_PART) {
                    $area = (string) ($in['area'] ?? 'uncategorized');
                    wp_set_object_terms($postId, function_exists('_filter_block_template_part_area') ? _filter_block_template_part_area($area) : $area, 'wp_template_part_area');
                }
                if ($plan['status'] === 'draft') {
                    // 03 §7: a template or part the engine creates becomes live at gb_publish, also with `status:
                    // "keep"` (Publish::createdDraft). The draft marker says so; the Writer keeps the key.
                    update_metadata('post', $postId, DocumentResolver::DRAFT_META, [self::CREATED_KEY => ['by' => 'gb_create', 'status' => 'draft', 'at' => gmdate('Y-m-d\TH:i:s\Z'), 'run_id' => self::runId()]]);
                }
                break;
            case DocumentRef::KIND_PATTERN:
                if (($in['sync'] ?? 'synced') === 'unsynced') {
                    // wp_pattern_sync_status: "unsynced", or absent for synced (wp-includes/post.php).
                    update_post_meta($postId, 'wp_pattern_sync_status', 'unsynced');
                }
                $terms = [];
                foreach ((array) ($in['categories'] ?? []) as $name) {
                    $name = (string) $name;
                    $term = term_exists($name, 'wp_pattern_category');
                    if (!$term) {
                        $term = wp_insert_term($name, 'wp_pattern_category');
                    }
                    if (is_array($term) && isset($term['term_id'])) {
                        $terms[] = (int) $term['term_id'];
                    }
                }
                if ($terms !== []) {
                    wp_set_object_terms($postId, $terms, 'wp_pattern_category');
                }
                break;
        }
    }

    /**
     * Step 4: the requested status.
     *
     * @return list<array<string,mixed>> warnings
     */
    private function publish(array $plan, int $postId): array
    {
        if ($plan['status'] === 'draft') {
            return [];
        }
        // A draft custom template assigned in step 2 is not re-validated (Writer::keepPageTemplate, P5-S 8).
        $done = wp_update_post(\WPOS\GutenbergEngine\Writer::keepPageTemplate(['ID' => $postId, 'post_status' => $plan['status']]), true);
        if (is_wp_error($done)) {
            throw EngineError::ofRole(EngineError::ROLE_INTERNAL, ['reason' => 'wp_update_post failed', 'error' => $done->get_error_message()]);
        }
        clean_post_cache($postId);
        return $plan['warn_live'] ? [Result::blockWarning(ErrorCodes::GB_WROTE_LIVE, [], null, null, null, $plan['ref']($postId))] : [];
    }

    /** dry_run: the content's ops on an empty document, nothing inserted (create_dry_run_result). */
    private function dryRun(array $plan, array $nodes, WriteOptions $opts): array
    {
        if ($nodes === []) {
            return ['outcome' => 'dry_run', 'counts' => (new Tree())->counts(), 'warnings' => []];
        }
        $doc = new DocumentRef(DocumentRef::format($plan['kind'], '1'), $plan['kind'], '1', null, $plan['post_type'], 'draft', (string) $plan['post']['post_title'], DocumentRef::SOURCE_UNPUBLISHED, null);
        if ($plan['kind'] === DocumentRef::KIND_TEMPLATE || $plan['kind'] === DocumentRef::KIND_TEMPLATE_PART) {
            $doc = new DocumentRef($plan['ref'](0), $plan['kind'], $plan['theme'] . '//' . $plan['post']['post_name'], null, $plan['post_type'], 'draft', (string) $plan['post']['post_title'], DocumentRef::SOURCE_UNPUBLISHED, null);
        }
        $run = ($this->executor ?? new ApplyExecutor(baseHash: static fn (): string => self::DRY_HASH))
            ->run($doc, new Tree(), [['op' => 'insert', 'nodes' => $nodes, 'parent' => null, 'position' => 'last']], $opts, self::DRY_HASH);
        $tree = $run['tree'];
        $warnings = $run['warnings'];
        if (class_exists('\\WPOS\\GutenbergEngine\\Validate\\Structural')) {
            // The writer's L0 over the made blocks (03 §5.1), as the save would run it.
            $made = [];
            foreach (Tree::preorder($tree->blocks()) as $e) {
                if (isset($e['block'][\WPOS\GutenbergEngine\Writer::KEY_MAKE])) {
                    $made[] = $e['path'];
                }
            }
            $warnings = array_merge($warnings, (new \WPOS\GutenbergEngine\Validate\Structural(null, $doc))->check($tree, $made, $opts->allowHtml));
        }
        $refs = \WPOS\GutenbergEngine\Document\Addressing::refs($tree);
        return ['outcome' => 'dry_run', 'counts' => $tree->counts()] + ($refs !== [] ? ['refs' => $refs] : []) + ['warnings' => Result::dedupe($warnings)];
    }

    // ------------------------------------------------------------------
    // Checks and seeds
    // ------------------------------------------------------------------

    /**
     * Navigation seed content (03 §7).
     */
    private function seed(string $seed, ?int $menuId): string
    {
        switch ($seed) {
            case 'page_list':
                return '<!-- wp:page-list /-->';
            case 'classic_menu':
                // wp-includes/nav-menu.php wp_get_nav_menu_object().
                $menu = $menuId !== null ? wp_get_nav_menu_object($menuId) : false;
                if (!$menu) {
                    throw new EngineError(ErrorCodes::GB_NOT_FOUND, ['what' => 'menu', 'id' => (string) $menuId]);
                }
                return $this->converted($menu);
            case 'fallback':
                return $this->fallback();
        }
        return '';
    }

    /** WP_Classic_To_Block_Menu_Converter::convert() (wp-includes/class-wp-classic-to-block-menu-converter.php, 6.3+). */
    private function converted(object $menu): string
    {
        if (!class_exists('\WP_Classic_To_Block_Menu_Converter')) {
            throw new EngineError(ErrorCodes::GB_UNSUPPORTED_FEATURE, ['feature' => 'WP_Classic_To_Block_Menu_Converter']);
        }
        $content = \WP_Classic_To_Block_Menu_Converter::convert($menu);
        if (is_wp_error($content)) {
            throw EngineError::invalidInput('the classic menu cannot be converted: ' . $content->get_error_message(), ['menu_id' => $menu->term_id ?? null]);
        }
        return (string) $content;
    }

    /**
     * The content WP_Navigation_Fallback::get_fallback() would give (wp-includes/class-wp-navigation-fallback.php,
     * 6.3+), without its side effect of creating a navigation post: the newest published wp_navigation's
     * content, else the newest classic menu converted, else a page list.
     */
    private function fallback(): string
    {
        $posts = get_posts(['post_type' => 'wp_navigation', 'post_status' => 'publish', 'numberposts' => 1, 'orderby' => 'date', 'order' => 'DESC']);
        if ($posts !== [] && $posts[0] instanceof \WP_Post && trim((string) $posts[0]->post_content) !== '') {
            return (string) $posts[0]->post_content;
        }
        $menus = wp_get_nav_menus(['orderby' => 'term_id', 'order' => 'DESC']);
        if (is_array($menus) && $menus !== []) {
            return $this->converted($menus[0]);
        }
        return '<!-- wp:page-list /-->';
    }

    private function typeRefusal(string $type): ?string
    {
        if (DocumentRef::kindOfPostType($type) !== null) {
            return 'kind_type';
        }
        if (!post_type_exists($type)) {
            return 'unknown_type';
        }
        return in_array($type, $this->resolver()->postTypes(), true) ? null : 'not_block_editable';
    }

    private static function typeCap(string $type, string $cap): string
    {
        $object = get_post_type_object($type);
        return $object !== null && isset($object->cap->{$cap}) ? (string) $object->cap->{$cap} : 'edit_posts';
    }

    private function needCap(string $cap, string $type): void
    {
        if (!current_user_can($cap)) {
            throw new EngineError(ErrorCodes::GB_FORBIDDEN, ['doc' => "a new {$type}", 'capability' => $cap]);
        }
    }

    /** Templates need block-template support, parts block-template-part support (wp-includes/theme.php). */
    private function needBlockTheme(string $kind): void
    {
        $support = $kind === DocumentRef::KIND_TEMPLATE ? 'block-templates' : 'block-template-parts';
        if (!(function_exists('wp_is_block_theme') && wp_is_block_theme()) && !current_theme_supports($support)) {
            throw new EngineError(ErrorCodes::GB_BLOCK_THEME_REQUIRED, ['kind' => $kind, 'support' => $support]);
        }
    }

    private static function areaProblem(string $area): ?string
    {
        // wp-includes/block-template-utils.php get_allowed_block_template_part_areas().
        $areas = function_exists('get_allowed_block_template_part_areas')
            ? array_column(get_allowed_block_template_part_areas(), 'area')
            : ['header', 'footer', 'uncategorized'];
        return in_array($area, $areas, true) ? null : '"' . $area . '" is not a template part area (' . implode(', ', $areas) . ')';
    }

    private function resolver(): DocumentResolver
    {
        return $this->documents ?? new DocumentResolver();
    }

    private static function runId(): ?string
    {
        if (class_exists(self::UNDO_RECORDER) && method_exists(self::UNDO_RECORDER, 'currentRunId')) {
            $id = call_user_func([self::UNDO_RECORDER, 'currentRunId']);
            return is_string($id) && $id !== '' ? $id : null;
        }
        return null;
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
