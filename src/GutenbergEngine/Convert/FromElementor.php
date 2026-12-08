<?php
/**
 * An Elementor document → blocks, read through the Elementor engine; `_elementor_data` kept (03 §9).
 *
 * Reading (never writing) the Elementor tree:
 * - Elementor active: the Elementor engine's el_get `view: tree` path (ElementorEngine\Document\ReadShapes::get
 *   on ElementorEngine\Document\DocumentResolver::resolve( id, read, auto )), so the tree is the one el_get
 *   returns: the acting user's live Elementor draft when there is one, else the live data.
 * - Elementor not active: the same resolver's read-only decode of `_elementor_data`
 *   (DocumentResolver::elements(), as Elementor's Document::get_elements_data() reads it); nothing of
 *   Elementor is needed.
 * A post that is not an Elementor document is gb_invalid_input `reason: "not_elementor"` (03 §9).
 *
 * Mapping (03 §9; the full table is spec/gutenberg-engine/03-operations.md §9.1):
 * - section (3.x) → core/group (align full; layout constrained when boxed, contentSize from content_width) holding
 *   core/columns of core/column (width from _inline_size / _column_size), a single 100% column unwrapped;
 *   inner sections nest the same way.
 * - container (3.6+/4.x flexbox) and v4 e-flexbox / e-div-block → core/group: flex_direction row → layout flex
 *   (flexWrap, justifyContent), column → constrained for a boxed top-level container, else flow; container_type
 *   grid → layout grid (columnCount); a row whose children are all containers → core/columns with their widths;
 *   flex_gap → blockGap; background image → core/cover; background colour, padding, min-height, border radius
 *   → supports.
 * - widgets: heading, text-editor (its HTML through the HTML step), image, button, icon-list → list,
 *   spacer, divider → separator, video → embed (YouTube, Vimeo, Dailymotion) or video (hosted), image-box →
 *   media-text (image left/right) or group, icon-box → group, testimonial → quote, accordion / toggle /
 *   nested-accordion → details, social-icons → social-links, image-gallery / image-carousel → gallery,
 *   shortcode → shortcode, html → the HTML step; v4 e-heading, e-paragraph, e-image, e-button, e-divider.
 *   icon is skipped and reported; anything else is reported (gb_convert_unmapped), and becomes core/html of
 *   the widget as Elementor renders it when allow_html is set and Elementor is active.
 * - Colours: Elementor global colours (`__globals__`) resolve through the active kit; a value equal to a kit
 *   (theme.json) palette colour becomes that preset, else the raw value goes to `style` with a gb_raw_value
 *   warning for a global. Fonts likewise (font families by name, sizes by value).
 *
 * In place (`gb_convert from: "elementor" into: "same"`, 04 §11.4): inPlace() takes the Elementor engine's mutex
 * (`wpos_el_…`) and runs the caller's gb write under it (the writer takes `wpos_gb_…`, so the order is el then gb),
 * with the document treated as a block document for that write only (the `_elementor_edit_mode` read is hidden
 * for this post while the write runs, so neither the gb writer nor Elementor's revision hooks see a builder
 * page), then marks the post with MARKER_META. `_elementor_data` and `_elementor_edit_mode` are left in place:
 * the page still renders with Elementor and undo restores it; gb_publish of the converted document
 * (Publish::publishDocument, pendingConversion()/finishConversion()) takes both mutexes and deletes
 * `_elementor_edit_mode`, so the blocks render.
 *
 * Owner: GB-FROM-EL. Spec: 03 §9, 04 §3.1 step 4, 04 §11.4.
 *
 * @package WPOS\GutenbergEngine\Convert
 */

namespace WPOS\GutenbergEngine\Convert;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Concurrency\Mutex as ElementorMutex;
use WPOS\ElementorEngine\Document\DocumentResolver as ElementorResolver;
use WPOS\ElementorEngine\Document\ReadShapes as ElementorReadShapes;
use WPOS\ElementorEngine\EngineError as ElementorError;
use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\Document\DocumentRef;
use WPOS\GutenbergEngine\Document\DocumentResolver;
use WPOS\GutenbergEngine\EngineError;
use WPOS\GutenbergEngine\Kit\GlobalStyles;
use WPOS\GutenbergEngine\Kit\StyleCheck;
use WPOS\GutenbergEngine\Result;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class FromElementor
{
    /**
     * The conversion marker on the main post: {from: "elementor", storage: "autosave"|"main", draft_id: ?int,
     * user: int, at: string, run_id: ?string}. Set by inPlace(), read and deleted by gb_publish (04 §3.1 step 4).
     */
    public const MARKER_META = '_wpos_gb_converted';

    /** Elementor's "built with Elementor" meta (core/base/document.php BUILT_WITH_ELEMENTOR_META_KEY). */
    public const EDIT_MODE_META = '_elementor_edit_mode';

    /** Defaults Elementor leaves out of `_elementor_data` (widgets' register_controls, Elementor 3.x-4.3). */
    private const DEFAULTS = [
        'heading' => ['title' => 'Add Your Heading Text Here', 'header_size' => 'h2'],
        // The button's text colour is #fff in Elementor's frontend CSS (.elementor-button), not a control default.
        'button' => ['text' => 'Click here', 'button_text_color' => '#FFFFFF'],
        'spacer' => ['space' => ['unit' => 'px', 'size' => 50]],
        'video' => ['video_type' => 'youtube', 'youtube_url' => 'https://www.youtube.com/watch?v=XHOmBV4js_E', 'vimeo_url' => 'https://vimeo.com/235215203', 'dailymotion_url' => 'https://www.dailymotion.com/video/x6tqhqb'],
        'image-box' => ['title_text' => 'This is the heading', 'position' => 'top', 'title_size' => 'h3'],
        'icon-box' => ['title_text' => 'This is the heading', 'title_size' => 'h3'],
    ];

    /**
     * The global each widget control falls back to when it is empty (`'global' => ['default' => …]` in the widget's
     * register_controls, Elementor 3.0-4.3: includes/widgets/heading.php, text-editor.php, icon-list.php,
     * icon-box.php, image-box.php, traits/button-trait.php, divider.php). Elementor prints them unless the site
     * disabled default colours / fonts (core/kits/manager.php is_custom_colors_enabled / is_custom_typography_enabled,
     * core/files/css/base.php get_control_global_default_value), so a heading without a colour is the kit's Primary.
     * colors: setting => global colour id; typography: group control prefix => global typography id.
     */
    private const DEFAULT_GLOBALS = [
        'heading' => ['colors' => ['title_color' => 'primary'], 'typography' => ['typography' => 'primary']],
        'text-editor' => ['colors' => ['text_color' => 'text'], 'typography' => ['typography' => 'text']],
        'icon-list' => ['colors' => ['icon_color' => 'primary', 'text_color' => 'secondary'], 'typography' => ['icon_typography' => 'text']],
        'button' => ['colors' => ['background_color' => 'accent'], 'typography' => ['typography' => 'accent']],
        'icon-box' => ['colors' => ['primary_color' => 'primary', 'title_color' => 'primary', 'description_color' => 'text'], 'typography' => ['title_typography' => 'primary', 'description_typography' => 'text']],
        'image-box' => ['colors' => ['title_color' => 'primary', 'description_color' => 'text'], 'typography' => ['title_typography' => 'primary', 'description_typography' => 'text']],
        'divider' => ['colors' => ['color' => 'secondary']],
    ];

    /** Kit Content Width default (core/kits/documents/tabs/settings-layout.php `container_width`). */
    private const DEFAULT_CONTAINER_WIDTH = '1140px';

    /**
     * Font Awesome icons of an icon list as a list marker (CSS `list-style-type` string); other icons are reported.
     */
    private const LIST_MARKERS = [
        'check' => '✓', 'check-circle' => '✓', 'circle-check' => '✓', 'check-square' => '✓', 'square-check' => '✓',
        'check-double' => '✓', 'arrow-right' => '→', 'long-arrow-alt-right' => '→', 'chevron-right' => '›',
        'angle-right' => '›', 'angle-double-right' => '»', 'caret-right' => '▸', 'star' => '★', 'times' => '✕',
        'xmark' => '✕', 'minus' => '–', 'plus' => '+', 'circle' => '●', 'dot-circle' => '◉', 'heart' => '♥',
    ];

    /** Font Awesome icon → core/social-link service (block-library/src/social-link/variations.js). */
    private const SOCIAL = [
        'facebook' => 'facebook', 'twitter' => 'twitter', 'x-twitter' => 'x', 'instagram' => 'instagram',
        'linkedin' => 'linkedin', 'youtube' => 'youtube', 'pinterest' => 'pinterest', 'tiktok' => 'tiktok',
        'github' => 'github', 'whatsapp' => 'whatsapp', 'telegram' => 'telegram', 'reddit' => 'reddit',
        'tumblr' => 'tumblr', 'vimeo' => 'vimeo', 'spotify' => 'spotify', 'envelope' => 'mail', 'wordpress' => 'wordpress',
        'dribbble' => 'dribbble', 'behance' => 'behance', 'medium' => 'medium', 'snapchat' => 'snapchat',
        'twitch' => 'twitch', 'discord' => 'discord', 'mastodon' => 'mastodon', 'threads' => 'threads', 'yelp' => 'yelp',
        'soundcloud' => 'soundcloud', 'skype' => 'skype', 'vk' => 'vk', 'etsy' => 'etsy', 'flickr' => 'flickr',
        'rss' => 'feed', 'amazon' => 'amazon', 'bandcamp' => 'bandcamp', 'deviantart' => 'deviantart', 'foursquare' => 'foursquare',
        'google' => 'google', 'meetup' => 'meetup', 'patreon' => 'patreon', 'tripadvisor' => 'tripadvisor',
    ];

    /** @var list<array<string,mixed>> */
    private array $unmapped = [];

    /** @var list<array<string,mixed>> */
    private array $warnings = [];

    private int $lost = 0;

    /** @var array<string,true> globals already reported by rawGlobal() in this conversion */
    private array $rawSeen = [];

    private int $total = 0;

    private bool $allowHtml = false;

    /** The element being converted (its selector names the source of a gb_raw_value warning). */
    private array $current = [];

    private ?array $tokensCache = null;

    private ?array $kitCache = null;

    /** @var array<int,true> posts whose _elementor_edit_mode is hidden for an in-place write */
    private static array $exempt = [];

    /**
     * @param \Closure|null $read fn(int $postId): array{elements:list<array>,elementor:bool} (tests); default the Elementor engine
     * @param \Closure|null $tokens fn(): array GlobalStyles::tokensOf() of the merged kit (tests)
     * @param \Closure|null $kit fn(): array the Elementor kit's settings (system_colors, custom_colors, system_typography, …)
     * @param \Closure|null $render fn(array $element): ?string the element as Elementor renders it (allow_html)
     * @param BasicHtml|null $html the HTML step
     * @param \Closure|null $defaults fn(): array{colors:bool,typography:bool} whether Elementor applies the widgets'
     *                               default global colours / fonts (default: the elementor_disable_*_schemes options)
     * @param bool|null $customCss whether the site has per-block custom CSS (default: wp_render_custom_css_support_styles, 7.0)
     * @param \Closure|null $menu fn(string $menu): ?list<array> the navigation-link nodes of a WordPress menu (slug, name
     *                           or id; '' = the first menu), null when there is none (tests; default menuLinks())
     */
    public function __construct(
        private readonly ?\Closure $read = null,
        private readonly ?\Closure $tokens = null,
        private readonly ?\Closure $kit = null,
        private readonly ?\Closure $render = null,
        private readonly ?BasicHtml $html = null,
        private readonly ?\Closure $defaults = null,
        private readonly ?bool $customCss = null,
        private readonly ?\Closure $menu = null,
    ) {
    }

    /**
     * {blocks, unmapped, fidelity, warnings} for the Elementor document $postId.
     */
    public function convert(int $postId, bool $allowHtml = false): array
    {
        $this->unmapped = [];
        $this->warnings = [];
        $this->rawSeen = [];
        $this->lost = 0;
        $this->total = 0;
        $this->allowHtml = $allowHtml;

        $read = $this->read !== null ? ($this->read)($postId) : self::readElementor($postId);
        if (!($read['elementor'] ?? false)) {
            throw EngineError::invalidInput('not_elementor', ['doc' => 'post:' . $postId, 'detail' => "post:{$postId} is not an Elementor document"]);
        }
        return $this->convertElements((array) ($read['elements'] ?? []), $allowHtml);
    }

    /**
     * {blocks, unmapped, fidelity, warnings} for an Elementor element tree (the pure part of convert()).
     *
     * @param list<array<string,mixed>> $elements
     */
    public function convertElements(array $elements, bool $allowHtml = false): array
    {
        $this->unmapped = [];
        $this->warnings = [];
        $this->rawSeen = [];
        $this->lost = 0;
        $this->total = 0;
        $this->allowHtml = $allowHtml;
        $blocks = [];
        foreach ($elements as $el) {
            if (is_array($el)) {
                array_push($blocks, ...$this->element($el, true));
            }
        }
        $total = BasicHtml::nodeBytes($blocks) + $this->lost;
        $fidelity = BasicHtml::fidelity($this->lost, max($total, $this->total));
        if ($this->unmapped !== [] && $fidelity > 0.999) {
            // Something reported is something lost (EVAL2: icon-box icons read as fidelity 1).
            $fidelity = 0.999;
        }
        return [
            'blocks' => $blocks,
            'unmapped' => $this->unmapped,
            'fidelity' => $fidelity,
            'warnings' => Result::dedupe($this->warnings),
        ];
    }

    // ------------------------------------------------------------------
    // In place (04 §11.4) and publish (04 §3.1 step 4)
    // ------------------------------------------------------------------

    /**
     * gb_convert from=elementor into=same (04 §11.4): under the Elementor engine's mutex, re-resolve $doc as a
     * block document (asBlockDocument) and run $write on it — the gb write of the converted blocks (one
     * gb_apply batch; the writer takes the gb mutex inside, so the order is el then gb) — then, when it saved,
     * mark the conversion (MARKER_META) for gb_publish. el_busy is gb_busy (`holder: "elementor"`).
     *
     * @param callable(DocumentRef): array $write the write on the re-resolved document; returns write_result
     * @param \Closure|null $lock fn(int $postId, callable $fn): mixed, the wpos_el_ mutex (tests)
     * @param \Closure|null $resolve fn(string $doc): DocumentRef, a write resolve (tests)
     * @return array<string,mixed> $write's result
     */
    public static function inPlace(DocumentRef $doc, callable $write, ?\Closure $lock = null, ?\Closure $resolve = null): array
    {
        $postId = (int) $doc->postId;
        $run = static function () use ($postId, $doc, $write, $resolve): array {
            // The main post's content before the write, for gb_discard of a conversion written to it (dropConversion).
            $prior = function_exists('get_post_field') ? (string) get_post_field('post_content', $postId, 'raw') : '';
            $result = self::asBlockDocument($postId, static function () use ($doc, $write, $resolve): array {
                $fresh = $resolve !== null
                    ? $resolve($doc->doc)
                    : (new DocumentResolver())->resolve($doc->doc, DocumentResolver::INTENT_WRITE);
                return $write($fresh);
            });
            if (($result['outcome'] ?? null) === 'saved') {
                self::mark($postId, $prior);
            }
            return $result;
        };
        return $lock !== null ? $lock($postId, $run) : self::withElementorLock($postId, $run);
    }

    /**
     * Run $fn under the Elementor engine's mutex of $postId (`wpos_el_…`, 04 §11.4); el_busy is gb_busy
     * (`holder: "elementor"`, retryable).
     */
    public static function withElementorLock(int $postId, callable $fn): mixed
    {
        try {
            return (new ElementorMutex())->withLock($postId, $fn);
        } catch (ElementorError $e) {
            if ($e->errorCode() === 'el_busy') {
                throw new EngineError(ErrorCodes::GB_BUSY, ['doc' => 'post:' . $postId, 'holder' => 'elementor']);
            }
            throw $e;
        }
    }

    /**
     * Run $fn with $postId treated as a block document:
     * - `_elementor_edit_mode` of $postId is hidden from meta reads (the `get_post_metadata` filter,
     *   wp-includes/meta.php get_metadata_raw()), so the gb resolver and writer see a block document;
     * - no `_elementor*` meta is written to a revision or autosave of $postId (the `add_post_metadata` /
     *   `update_post_metadata` short-circuits, meta.php add_metadata()/update_metadata()): Elementor's
     *   Revisions_Manager::save_revision → db->safe_copy_elementor_meta (includes/db.php, Elementor 4.3) copies
     *   the parent's Elementor meta into every new revision once any Elementor save ran in the request, which
     *   would make the converted draft an Elementor draft again.
     * Writes of the main post's own meta are not affected.
     */
    public static function asBlockDocument(int $postId, callable $fn): mixed
    {
        self::$exempt[$postId] = true;
        $hooks = function_exists('add_filter') && function_exists('remove_filter');
        if ($hooks) {
            add_filter('get_post_metadata', [self::class, 'hideEditMode'], 1, 4);
            add_filter('add_post_metadata', [self::class, 'keepDraftBlocks'], 0, 3);
            add_filter('update_post_metadata', [self::class, 'keepDraftBlocks'], 0, 3);
        }
        try {
            return $fn();
        } finally {
            unset(self::$exempt[$postId]);
            if ($hooks && self::$exempt === [] && function_exists('remove_filter')) {
                remove_filter('get_post_metadata', [self::class, 'hideEditMode'], 1);
                remove_filter('add_post_metadata', [self::class, 'keepDraftBlocks'], 0);
                remove_filter('update_post_metadata', [self::class, 'keepDraftBlocks'], 0);
            }
        }
    }

    /** @internal the get_post_metadata filter of asBlockDocument() */
    public static function hideEditMode(mixed $value, mixed $objectId, mixed $key, mixed $single = false): mixed
    {
        if ($key === self::EDIT_MODE_META && isset(self::$exempt[(int) $objectId])) {
            return $single ? '' : [];
        }
        return $value;
    }

    /** @internal the add/update_post_metadata short-circuit of asBlockDocument(): true skips the write */
    public static function keepDraftBlocks(mixed $check, mixed $objectId, mixed $key): mixed
    {
        if ($check !== null || !is_string($key) || !str_starts_with($key, '_elementor') || self::$exempt === []) {
            return $check;
        }
        $post = function_exists('get_post') ? get_post((int) $objectId) : null;
        if ($post instanceof \WP_Post && $post->post_type === 'revision' && isset(self::$exempt[(int) $post->post_parent])) {
            return true;
        }
        return $check;
    }

    /** The conversion marker of $postId, or null. */
    public static function marker(int $postId): ?array
    {
        if ($postId <= 0 || !function_exists('get_post_meta')) {
            return null;
        }
        $m = get_post_meta($postId, self::MARKER_META, true);
        if (is_string($m) && $m !== '') {
            $m = json_decode($m, true);
        }
        return is_array($m) && ($m['from'] ?? null) === 'elementor' ? $m : null;
    }

    /**
     * True when gb_publish of $doc (a document reference) is the publish of an in-place conversion that
     * clears `_elementor_edit_mode` (04 §3.1 step 4): the post is still an Elementor page, carries the marker,
     * and the converted content is still there (the acting user's autosave the marker names, or the main
     * post for a conversion written to it). A discarded or foreign draft is not.
     */
    public static function pendingConversion(string $doc): bool
    {
        if (preg_match('~^post:(\d+)$~', $doc, $m) !== 1 || !function_exists('get_post_meta')) {
            return false;
        }
        $postId = (int) $m[1];
        $marker = self::marker($postId);
        if ($marker === null || get_post_meta($postId, self::EDIT_MODE_META, true) !== 'builder') {
            return false;
        }
        if (($marker['storage'] ?? null) === 'main') {
            return true;
        }
        $draftId = (int) ($marker['draft_id'] ?? 0);
        if ($draftId <= 0 || (int) ($marker['user'] ?? 0) !== get_current_user_id() || !function_exists('wp_get_post_autosave')) {
            return false;
        }
        // wp-includes/revision.php wp_get_post_autosave().
        $autosave = wp_get_post_autosave($postId, get_current_user_id());
        return $autosave instanceof \WP_Post && (int) $autosave->ID === $draftId;
    }

    /**
     * After gb_publish promoted an in-place conversion: delete `_elementor_edit_mode` (so WordPress renders the
     * blocks; `_elementor_data` stays) and the marker. True when the page stopped being an Elementor page.
     */
    public static function finishConversion(int $postId): bool
    {
        $was = get_post_meta($postId, self::EDIT_MODE_META, true) === 'builder';
        // delete_post_meta() (wp-includes/post.php): the undo ledger's delete_post_metadata hook records it.
        delete_post_meta($postId, self::EDIT_MODE_META);
        delete_post_meta($postId, self::MARKER_META);
        if (function_exists('clean_post_cache')) {
            clean_post_cache($postId);
        }
        return $was;
    }

    /**
     * After gb_discard dropped the draft of an in-place conversion: delete the marker and, for a conversion written
     * to the main post (storage "main"), put its content before the conversion back (wp_update_post, recorded by
     * the undo ledger). `_elementor_data` and `_elementor_edit_mode` stay, so the page is the Elementor page again.
     * True when there was a marker.
     */
    public static function dropConversion(int $postId): bool
    {
        $marker = self::marker($postId);
        if ($marker === null) {
            return false;
        }
        if (($marker['storage'] ?? null) === 'main' && is_string($marker['prior_content'] ?? null)) {
            // wp-includes/post.php wp_update_post() expects slashed data.
            $r = wp_update_post(\WPOS\GutenbergEngine\Writer::keepPageTemplate(['ID' => $postId, 'post_content' => wp_slash($marker['prior_content'])]), true);
            if (is_wp_error($r)) {
                throw new EngineError(ErrorCodes::GB_INTERNAL, ['doc' => 'post:' . $postId, 'reason' => $r->get_error_message()]);
            }
        }
        // delete_post_meta() (wp-includes/post.php): the undo ledger's delete_post_metadata hook records it.
        delete_post_meta($postId, self::MARKER_META);
        if (function_exists('clean_post_cache')) {
            clean_post_cache($postId);
        }
        return true;
    }

    /**
     * Write the marker after an in-place write: where the converted content landed, and for a conversion written
     * to the main post (a draft page) its content before (`prior_content`, put back by gb_discard).
     */
    private static function mark(int $postId, string $prior = ''): void
    {
        if (!function_exists('update_post_meta')) {
            return;                     // no WordPress (unit tests of the conversion with injected writes)
        }
        $user = (int) get_current_user_id();
        $autosave = function_exists('wp_get_post_autosave') ? wp_get_post_autosave($postId, $user) : false;
        $status = (string) get_post_status($postId);
        $inDraft = in_array($status, ['publish', 'private'], true) && $autosave instanceof \WP_Post;
        $run = class_exists('\WPOS\Undo\UndoRecorder') ? \WPOS\Undo\UndoRecorder::currentRunId() : null;
        $marker = [
            'from' => 'elementor',
            'storage' => $inDraft ? 'autosave' : 'main',
            'draft_id' => $inDraft ? (int) $autosave->ID : null,
            'user' => $user,
            'at' => gmdate('c'),
            'run_id' => is_string($run) && $run !== '' ? $run : null,
        ];
        if (!$inDraft) {
            $marker['prior_content'] = $prior;
        }
        // update_post_meta() stores the array serialized; the undo ledger records the change.
        update_post_meta($postId, self::MARKER_META, wp_slash((string) wp_json_encode($marker)));
    }

    // ------------------------------------------------------------------
    // Reading the Elementor tree
    // ------------------------------------------------------------------

    /**
     * The document's elements through the Elementor engine (see the file comment).
     *
     * @return array{elements:list<array<string,mixed>>,elementor:bool}
     */
    public static function readElementor(int $postId): array
    {
        try {
            $resolver = new ElementorResolver();
            $doc = $resolver->resolve($postId, ElementorResolver::INTENT_READ, 'auto');
            if (!$doc->isElementor) {
                return ['elements' => [], 'elementor' => false];
            }
            if (self::elementorLoaded()) {
                // el_get view tree (ReadShapes::get → render, Elementor 3.0-4.3.5 data).
                $tree = (new ElementorReadShapes($resolver))->get($doc, ['view' => 'tree']);
                return ['elements' => self::plain((array) ($tree['elements'] ?? [])), 'elementor' => true];
            }
            // Document::get_elements_data() equivalent, read only (core/base/document.php).
            return ['elements' => $resolver->elements($doc), 'elementor' => true];
        } catch (ElementorError $e) {
            throw match ($e->errorCode()) {
                'el_not_found' => new EngineError(ErrorCodes::GB_NOT_FOUND, ['doc' => 'post:' . $postId]),
                'el_forbidden' => new EngineError(ErrorCodes::GB_FORBIDDEN, ['doc' => 'post:' . $postId, 'capability' => 'edit_post']),
                'el_corrupt_data' => EngineError::invalidInput('elementor_data_corrupt', ['doc' => 'post:' . $postId, 'detail' => 'the Elementor data of the post cannot be decoded']),
                default => new EngineError(ErrorCodes::GB_INTERNAL, ['doc' => 'post:' . $postId, 'elementor_error' => $e->errorCode()]),
            };
        }
    }

    /** True when the Elementor plugin is loaded (Elementor\Plugin, plugin.php). */
    public static function elementorLoaded(): bool
    {
        return class_exists('\Elementor\Plugin') && isset(\Elementor\Plugin::$instance);
    }

    /** el_get's wire objects (stdClass for empty settings) as arrays. */
    private static function plain(array $nodes): array
    {
        return json_decode((string) json_encode($nodes), true) ?: [];
    }

    // ------------------------------------------------------------------
    // Pure static helpers
    // ------------------------------------------------------------------

    /** A v4 prop value without its `$$type` wrappers ({"$$type": "string", "value": "x"} → "x"). */
    public static function unwrap(mixed $v): mixed
    {
        if (is_array($v) && array_key_exists('$$type', $v) && array_key_exists('value', $v)) {
            return self::unwrap($v['value']);
        }
        if (is_array($v)) {
            return array_map([self::class, 'unwrap'], $v);
        }
        return $v;
    }

    /** A slider / dimension value as CSS ({size: 20, unit: "px"} → "20px"), or null when empty. */
    public static function css(mixed $v, string $default = 'px'): ?string
    {
        if (is_array($v)) {
            $size = $v['size'] ?? null;
            if ($size === null || $size === '') {
                return null;
            }
            $unit = (string) ($v['unit'] ?? $default);
            return is_numeric($size) ? ((string) (0 + $size)) . ($unit === 'custom' ? '' : $unit) : (string) $size;
        }
        if (is_numeric($v)) {
            return $v . $default;
        }
        return is_string($v) && $v !== '' ? $v : null;
    }

    /**
     * A dimensions control ({top, right, bottom, left, unit}) as a supports box, or null when empty.
     *
     * @return array<string,string>|null
     */
    public static function box(mixed $v): ?array
    {
        if (!is_array($v)) {
            return null;
        }
        $unit = (string) ($v['unit'] ?? 'px');
        $out = [];
        foreach (['top', 'right', 'bottom', 'left'] as $side) {
            $s = $v[$side] ?? '';
            if ($s === '' || $s === null) {
                continue;
            }
            $out[$side] = is_numeric($s) ? ((string) (0 + $s)) . ($unit === 'custom' ? '' : $unit) : (string) $s;
        }
        return $out === [] ? null : $out;
    }

    /** The id of an Elementor global reference ("globals/colors?id=primary" → ["colors", "primary"]). */
    public static function globalRef(mixed $ref): ?array
    {
        if (is_string($ref) && preg_match('~^globals/(colors|typography)\?id=([A-Za-z0-9_-]+)$~', $ref, $m) === 1) {
            return [$m[1], $m[2]];
        }
        return null;
    }

    // ------------------------------------------------------------------
    // Elements
    // ------------------------------------------------------------------

    /**
     * @param array<string,mixed> $el
     * @return list<array<string,mixed>>
     */
    private function element(array $el, bool $top = false): array
    {
        $type = (string) ($el['elType'] ?? '');
        $this->current = $el;
        $s = is_array($el['settings'] ?? null) ? $el['settings'] : [];
        $kids = array_values(array_filter((array) ($el['elements'] ?? []), 'is_array'));
        switch ($type) {
            case 'section':
                return [$this->section($el, $s, $kids, $top)];
            case 'column':
                return $this->childrenOf($kids);
            case 'container':
            case 'e-flexbox':
            case 'e-div-block':
                return [$this->container($el, $type === 'container' ? $s : self::unwrap($s), $kids, $top)];
            case 'widget':
                return $this->widget($el, (string) ($el['widgetType'] ?? ''), $s);
        }
        if ($type !== '' && str_starts_with($type, 'e-') && $kids !== []) {
            return $this->childrenOf($kids);
        }
        return $this->unmapped($el, 'element type "' . $type . '" has no core block mapping');
    }

    /** @return list<array<string,mixed>> */
    private function childrenOf(array $kids): array
    {
        $out = [];
        foreach ($kids as $k) {
            array_push($out, ...$this->element($k));
        }
        return $out;
    }

    /** @return array<string,mixed> */
    private function section(array $el, array $s, array $kids, bool $top): array
    {
        $columns = [];
        $dropped = false;
        foreach ($kids as $col) {
            if (($col['elType'] ?? null) !== 'column') {
                continue;
            }
            $cs = is_array($col['settings'] ?? null) ? $col['settings'] : [];
            $width = $cs['_inline_size'] ?? null;
            $width = is_numeric($width) && $width > 0 ? $width : ($cs['_column_size'] ?? null);
            $src = array_values(array_filter((array) ($col['elements'] ?? []), 'is_array'));
            $inner = $this->childrenOf($src);
            if ($inner === [] && $src !== []) {
                $this->emptyColumn($col, $src);
                $dropped = true;
                continue;
            }
            $column = ['name' => 'core/column'];
            $cattrs = [];
            if (is_numeric($width)) {
                $cattrs['width'] = rtrim(rtrim(number_format((float) $width, 3, '.', ''), '0'), '.') . '%';
            }
            $cattrs = $this->boxStyles($cs, $cattrs);
            if ($cattrs !== []) {
                $column['attrs'] = $cattrs;
            }
            $column['inner'] = $inner;
            $columns[] = $column;
        }
        if ($dropped) {
            $columns = self::shareRow($columns);
        }

        $attrs = [];
        $boxed = ($s['layout'] ?? 'boxed') !== 'full_width';
        if ($top) {
            $attrs['align'] = 'full';
        }
        $layout = ['type' => $boxed ? 'constrained' : 'default'];
        $cw = self::css($s['content_width'] ?? null);
        if ($boxed && ($cw !== null || $top)) {
            // A boxed section is as wide as Elementor's container (the kit's Content Width), not the theme's text column.
            $layout['contentSize'] = $top ? $this->boxedWidth($s['content_width'] ?? null) : $cw;
        }
        $attrs['layout'] = $layout;
        $attrs = $this->boxStyles($s, $attrs);
        $attrs = $this->textColors($s, $attrs);
        $attrs = $this->metadata($el, $attrs, 'Section');

        $single = count($columns) === 1 && (float) rtrim((string) ($columns[0]['attrs']['width'] ?? '100%'), '%') >= 99.9;
        if ($single) {
            $inner = (array) ($columns[0]['inner'] ?? []);
        } elseif ($columns === []) {
            $inner = [];
        } else {
            $cols = ['name' => 'core/columns', 'inner' => $columns];
            $gap = match ((string) ($s['gap'] ?? 'default')) {
                'no' => '0px',
                'narrow' => '5px',
                'extended' => '15px',
                'wide' => '20px',
                'wider' => '30px',
                'custom' => self::css($s['gap_columns_custom'] ?? null),
                default => null,
            };
            if ($gap !== null) {
                $cols['attrs'] = ['style' => ['spacing' => ['blockGap' => ['left' => $gap]]]];
            }
            $inner = [$cols];
        }
        return $this->wrap($attrs, $inner, $s);
    }

    /** @return array<string,mixed> */
    private function container(array $el, array $s, array $kids, bool $top): array
    {
        $direction = (string) ($s['flex_direction'] ?? $s['flex-direction'] ?? '');
        $grid = ($s['container_type'] ?? '') === 'grid';
        $boxed = ($s['content_width'] ?? 'boxed') !== 'full';
        $isRow = in_array($direction, ['row', 'row-reverse'], true);

        // A row whose children are all containers is columns with their widths.
        if ($isRow && count($kids) > 1 && array_reduce($kids, static fn (bool $c, array $k): bool => $c && in_array($k['elType'] ?? '', ['container', 'e-div-block', 'e-flexbox'], true), true)) {
            $columns = [];
            $dropped = false;
            foreach ($kids as $k) {
                $ks = is_array($k['settings'] ?? null) ? $k['settings'] : [];
                $src = array_values(array_filter((array) ($k['elements'] ?? []), 'is_array'));
                $inner = $this->childrenOf($src);
                if ($inner === [] && $src !== []) {
                    $this->emptyColumn($k, $src);
                    $dropped = true;
                    continue;
                }
                $col = ['name' => 'core/column'];
                $cattrs = [];
                $w = $ks['width'] ?? null;
                $wcss = self::css($w, '%');
                if ($wcss !== null) {
                    $cattrs['width'] = $wcss;
                }
                $cattrs = $this->boxStyles($ks, $cattrs);
                if ($cattrs !== []) {
                    $col['attrs'] = $cattrs;
                }
                $col['inner'] = $inner;
                $columns[] = $col;
            }
            if ($dropped) {
                $columns = self::shareRow($columns);
            }
            $cols = ['name' => 'core/columns', 'inner' => $columns];
            $gap = $this->gap($s);
            if ($gap !== null) {
                $cols['attrs'] = ['style' => ['spacing' => ['blockGap' => ['left' => $gap]]]];
            }
            $attrs = $top ? ['align' => 'full'] : [];
            $attrs['layout'] = ['type' => $boxed ? 'constrained' : 'default'];
            if ($top && $boxed) {
                $attrs['layout']['contentSize'] = $this->boxedWidth($s['boxed_width'] ?? null);
            }
            $attrs = $this->boxStyles($s, $attrs);
            $attrs = $this->textColors($s, $attrs);
            $attrs = $this->metadata($el, $attrs, 'Container');
            // One column left after empty ones went: its content, without the row.
            $content = $dropped && count($columns) <= 1 ? (array) ($columns[0]['inner'] ?? []) : [$cols];
            return $this->wrap($attrs, $content, $s);
        }

        $attrs = $top ? ['align' => 'full'] : [];
        if ($grid) {
            $layout = ['type' => 'grid'];
            $n = $s['grid_columns_grid']['size'] ?? null;
            if (is_numeric($n) && (int) $n > 0) {
                $layout['columnCount'] = (int) $n;
            }
        } elseif ($isRow) {
            $layout = ['type' => 'flex', 'flexWrap' => ($s['flex_wrap'] ?? 'wrap') === 'nowrap' ? 'nowrap' : 'wrap'];
            $justify = self::justify((string) ($s['flex_justify_content'] ?? ''));
            if ($justify !== null) {
                $layout['justifyContent'] = $justify;
            }
            $align = (string) ($s['flex_align_items'] ?? '');
            $va = ['flex-start' => 'top', 'center' => 'center', 'flex-end' => 'bottom', 'stretch' => 'stretch'][$align] ?? null;
            if ($va !== null) {
                $layout['verticalAlignment'] = $va;
            }
        } elseif ($top && $boxed) {
            $layout = ['type' => 'constrained', 'contentSize' => $this->boxedWidth($s['boxed_width'] ?? null)];
        } else {
            $layout = ['type' => 'flex', 'orientation' => 'vertical'];
            $justify = self::justify((string) ($s['flex_align_items'] ?? ''));
            if ($justify !== null) {
                $layout['justifyContent'] = $justify;
            }
        }
        $attrs['layout'] = $layout;
        $gap = $this->gap($s);
        if ($gap !== null) {
            $attrs['style']['spacing']['blockGap'] = $gap;
        }
        if ($top && $boxed && ($grid || $isRow)) {
            // A boxed row/grid at the top: the full-width section (background, padding) holds the row at Elementor's
            // container width, as Elementor's .e-con-inner does.
            $outer = $this->textColors($s, $this->boxStyles($s, ['align' => 'full', 'layout' => ['type' => 'constrained', 'contentSize' => $this->boxedWidth($s['boxed_width'] ?? null)]]));
            $outer = $this->metadata($el, $outer, 'Container');
            $row = ['layout' => $layout];
            if ($gap !== null) {
                $row['style']['spacing']['blockGap'] = $gap;
            }
            return $this->wrap($outer, [['name' => 'core/group', 'attrs' => $row, 'inner' => $this->childrenOf($kids)]], $s);
        }
        $attrs = $this->boxStyles($s, $attrs);
        $attrs = $this->textColors($s, $attrs);
        $attrs = $this->metadata($el, $attrs, 'Container');
        return $this->wrap($attrs, $this->childrenOf($kids), $s);
    }

    /** flex justify-content → layout justifyContent. */
    private static function justify(string $v): ?string
    {
        return [
            'flex-start' => 'left', 'start' => 'left', 'center' => 'center', 'flex-end' => 'right', 'end' => 'right',
            'space-between' => 'space-between', 'space-around' => 'space-between', 'space-evenly' => 'space-between',
            'stretch' => 'stretch',
        ][$v] ?? null;
    }

    private function gap(array $s): ?string
    {
        $g = $s['flex_gap'] ?? $s['gap'] ?? null;
        if (is_array($g)) {
            if (isset($g['column']) && $g['column'] !== '') {
                $unit = (string) ($g['unit'] ?? 'px');
                return (0 + $g['column']) . $unit;
            }
            return self::css($g);
        }
        return is_string($g) && $g !== '' ? $g : null;
    }

    /**
     * core/group, or core/cover when the element has a classic background image.
     *
     * @return array<string,mixed>
     */
    private function wrap(array $attrs, array $inner, array $s): array
    {
        $bgImage = ($s['background_background'] ?? '') === 'classic' ? (string) ($s['background_image']['url'] ?? '') : '';
        if ($bgImage !== '') {
            $cover = ['url' => $bgImage];
            if (is_numeric($s['background_image']['id'] ?? null)) {
                $cover['id'] = (int) $s['background_image']['id'];
            }
            $overlay = ($s['background_overlay_background'] ?? '') === 'classic';
            $opacity = $s['background_overlay_opacity']['size'] ?? null;
            $cover['dimRatio'] = $overlay ? (is_numeric($opacity) ? (int) round(((float) $opacity) * 100) : 50) : 0;
            if ($overlay && ($s['background_overlay_color'] ?? '') !== '') {
                $cover['customOverlayColor'] = (string) $s['background_overlay_color'];
            }
            if (isset($attrs['align'])) {
                $cover['align'] = $attrs['align'];
            }
            foreach (['style', 'metadata'] as $k) {
                if (isset($attrs[$k])) {
                    $cover[$k] = $attrs[$k];
                }
            }
            unset($cover['style']['color']['background']);
            $minH = self::css($s['min_height'] ?? null);
            if ($minH !== null) {
                unset($cover['style']['dimensions']);
                if (preg_match('~^(\d+(?:\.\d+)?)(px|vh|vw|em|rem|%)$~', $minH, $m) === 1) {
                    $cover['minHeight'] = 0 + $m[1];
                    $cover['minHeightUnit'] = $m[2];
                }
            }
            $cover['layout'] = ['type' => 'constrained'];
            $this->total += strlen($bgImage);
            $cover = self::clean($cover);
            return ['name' => 'core/cover', 'attrs' => $cover, 'inner' => $inner !== [] ? $inner : [['name' => 'core/paragraph', 'attrs' => ['content' => '']]]];
        }
        $node = ['name' => 'core/group', 'attrs' => self::clean($attrs)];
        $node['inner'] = $inner;
        return $node;
    }

    /** Background colour, padding, margin, min-height, border radius of a section/column/container. */
    private function boxStyles(array $s, array $attrs): array
    {
        if (($s['background_background'] ?? '') === 'classic' || isset($s['__globals__']['background_color'])) {
            $attrs = $this->colorAttr($attrs, $s, 'background_color', 'backgroundColor', ['color', 'background']);
        }
        $pad = self::box($s['padding'] ?? null);
        if ($pad !== null) {
            $attrs['style']['spacing']['padding'] = $pad;
        }
        $margin = self::box($s['margin'] ?? null);
        if ($margin !== null) {
            $attrs['style']['spacing']['margin'] = array_intersect_key($margin, ['top' => 1, 'bottom' => 1]);
            if ($attrs['style']['spacing']['margin'] === []) {
                unset($attrs['style']['spacing']['margin']);
            }
        }
        $minH = self::css($s['min_height'] ?? null);
        if ($minH !== null) {
            $attrs['style']['dimensions']['minHeight'] = $minH;
        }
        $radius = self::box($s['border_radius'] ?? null);
        if ($radius !== null) {
            $attrs['style']['border']['radius'] = count(array_unique($radius)) === 1 ? reset($radius) : [
                'topLeft' => $radius['top'] ?? '0', 'topRight' => $radius['right'] ?? '0',
                'bottomRight' => $radius['bottom'] ?? '0', 'bottomLeft' => $radius['left'] ?? '0',
            ];
        }
        return $attrs;
    }

    /**
     * A section's / container's text colours (Style > Typography: `color_text`, `heading_color`, `color_link`) on
     * the group: text colour, and the heading and link element colours (style.elements, which group supports), so
     * its children inherit them as they do in Elementor.
     */
    private function textColors(array $s, array $attrs): array
    {
        $attrs = $this->colorAttr($attrs, $s, 'color_text', 'textColor', ['color', 'text']);
        foreach (['heading_color' => 'heading', 'color_link' => 'link'] as $key => $element) {
            $v = $this->colorValue($s, $key);
            if ($v === null) {
                continue;
            }
            $slug = $this->preset('color', $v);
            self::setPath($attrs, ['style', 'elements', $element, 'color', 'text'], $slug !== null ? 'var:preset|color|' . $slug : $v);
        }
        return $attrs;
    }

    /** metadata.name from the element's navigator title (`_title`), else none. */
    private function metadata(array $el, array $attrs, string $fallback): array
    {
        $title = $el['settings']['_title'] ?? null;
        if (is_string($title) && $title !== '') {
            $attrs['metadata'] = ['name' => $title];
        }
        return $attrs;
    }

    // ------------------------------------------------------------------
    // Widgets
    // ------------------------------------------------------------------

    /** @return list<array<string,mixed>> */
    private function widget(array $el, string $type, array $s): array
    {
        $s = $this->withDefaultGlobals($type, array_replace(self::DEFAULTS[$type] ?? [], $s));
        switch ($type) {
            case 'heading':
                return [$this->heading((string) $s['title'], (string) $s['header_size'], $s, $s['link']['url'] ?? null)];
            case 'text-editor':
                return $this->htmlBlocks((string) ($s['editor'] ?? ''), $s, $el);
            case 'image':
                $img = $this->image($s['image'] ?? null, $s);
                return $img === null ? $this->unmapped($el, 'image widget without an image', 0) : [$img];
            case 'button':
                return [$this->buttons([$this->button($s)], (string) ($s['align'] ?? ''))];
            case 'icon-list':
                return $this->iconList($el, $s);
            case 'spacer':
                return [['name' => 'core/spacer', 'attrs' => ['height' => self::css($s['space'] ?? null) ?? '50px']]];
            case 'divider':
                $attrs = [];
                $attrs = $this->colorAttr($attrs, $s, 'color', 'backgroundColor', ['color', 'background']);
                if (($s['width']['size'] ?? 100) >= 100 && ($s['width']['unit'] ?? '%') === '%') {
                    $attrs['className'] = 'is-style-wide';
                }
                return [$attrs === [] ? ['name' => 'core/separator'] : ['name' => 'core/separator', 'attrs' => $attrs]];
            case 'video':
                return $this->video($el, $s);
            case 'image-box':
            case 'icon-box':
                $icon = (string) ($s['selected_icon']['value'] ?? $s['icon'] ?? '');
                if ($type === 'icon-box' && $icon !== '') {
                    // No core icon block: the box keeps its title and text, the icon is reported.
                    $this->lost += strlen($icon);
                    $this->unmapped[] = BasicHtml::unmappedRow(self::selector($el), 'icon-box icon (' . $icon . ') has no core icon block', strlen($icon));
                }
                return [$this->box2($type, $s)];
            case 'testimonial':
                return [$this->testimonial($s)];
            case 'accordion':
            case 'toggle':
                $out = [];
                foreach ((array) ($s['tabs'] ?? []) as $tab) {
                    $inner = $this->htmlBlocks((string) ($tab['tab_content'] ?? ''), [], $el);
                    $node = ['name' => 'core/details', 'attrs' => ['summary' => BasicHtml::inline((string) ($tab['tab_title'] ?? ''))]];
                    if ($inner !== []) {
                        $node['inner'] = $inner;
                    }
                    $out[] = $node;
                }
                return $out;
            case 'nested-accordion':
                $out = [];
                $kids = array_values(array_filter((array) ($el['elements'] ?? []), 'is_array'));
                foreach ((array) ($s['items'] ?? []) as $i => $item) {
                    $inner = isset($kids[$i]) ? $this->childrenOf(array_values(array_filter((array) ($kids[$i]['elements'] ?? []), 'is_array'))) : [];
                    $node = ['name' => 'core/details', 'attrs' => ['summary' => BasicHtml::inline((string) ($item['item_title'] ?? ''))]];
                    if ($inner !== []) {
                        $node['inner'] = $inner;
                    }
                    $out[] = $node;
                }
                return $out;
            case 'social-icons':
                $links = [];
                foreach ((array) ($s['social_icon_list'] ?? []) as $row) {
                    $icon = (string) ($row['social_icon']['value'] ?? $row['social'] ?? '');
                    $service = 'chain';
                    if (preg_match('~fa-([a-z-]+)~', $icon, $m) === 1) {
                        $key = preg_replace('~-(f|square|in|p|alt|official)$~', '', $m[1]) ?? $m[1];
                        $service = self::SOCIAL[$m[1]] ?? self::SOCIAL[$key] ?? 'chain';
                    }
                    $link = ['service' => $service];
                    if (($row['link']['url'] ?? '') !== '') {
                        $link['url'] = (string) $row['link']['url'];
                    }
                    $links[] = ['name' => 'core/social-link', 'attrs' => $link];
                }
                return $links === [] ? [] : [['name' => 'core/social-links', 'inner' => $links]];
            case 'image-gallery':
            case 'image-carousel':
                $images = [];
                foreach ((array) ($s['wp_gallery'] ?? $s['carousel'] ?? []) as $img) {
                    $node = $this->image($img, []);
                    if ($node !== null) {
                        $images[] = $node;
                    }
                }
                if ($images === []) {
                    return $this->unmapped($el, 'gallery without images', 0);
                }
                $attrs = ['linkTo' => ($s['gallery_link'] ?? 'file') === 'none' ? 'none' : 'media'];
                if (is_numeric($s['gallery_columns'] ?? null)) {
                    $attrs['columns'] = (int) $s['gallery_columns'];
                }
                return [['name' => 'core/gallery', 'attrs' => $attrs, 'inner' => $images]];
            case 'shortcode':
                $code = trim((string) ($s['shortcode'] ?? ''));
                return $code === '' ? [] : [['name' => 'core/shortcode', 'attrs' => ['text' => $code], 'html' => $code]];
            case 'html':
                return $this->htmlBlocks((string) ($s['html'] ?? ''), [], $el);
            case 'icon':
                $icon = (string) ($s['selected_icon']['value'] ?? $s['icon'] ?? '');
                $this->lost += strlen($icon);
                $this->unmapped[] = BasicHtml::unmappedRow(self::selector($el), 'icon widgets are skipped (no core icon block)', strlen($icon));
                return [];
            case 'nav-menu':
                return [$this->navigation($el, $s)];
            // Elementor 4 atomic widgets (v4 props).
            case 'e-heading':
                $v = self::unwrap($s);
                return [$this->heading((string) ($v['title'] ?? ''), (string) ($v['tag'] ?? 'h2'), [], $v['link']['destination'] ?? null)];
            case 'e-paragraph':
                $v = self::unwrap($s);
                $p = BasicHtml::inline((string) ($v['paragraph'] ?? ''));
                return $p === '' ? [] : [['name' => 'core/paragraph', 'attrs' => ['content' => $p]]];
            case 'e-image':
                $v = self::unwrap($s);
                $src = $v['image']['src'] ?? [];
                $img = $this->image(['url' => $src['url'] ?? '', 'id' => $src['id'] ?? null], []);
                return $img === null ? $this->unmapped($el, 'image widget without an image', 0) : [$img];
            case 'e-button':
                $v = self::unwrap($s);
                $btn = ['name' => 'core/button', 'attrs' => ['text' => BasicHtml::inline((string) ($v['text'] ?? 'Click here'))]];
                $url = $v['link']['destination'] ?? null;
                if (is_string($url) && $url !== '') {
                    $btn['attrs']['url'] = $url;
                }
                return [$this->buttons([$btn], '')];
            case 'e-divider':
                return [['name' => 'core/separator']];
        }
        return $this->unmapped($el, 'widget "' . $type . '" has no core block mapping');
    }

    /**
     * $s with the widget's default globals (DEFAULT_GLOBALS) for every control left empty, when Elementor applies them.
     *
     * @param array<string,mixed> $s
     * @return array<string,mixed>
     */
    private function withDefaultGlobals(string $type, array $s): array
    {
        $defaults = self::DEFAULT_GLOBALS[$type] ?? null;
        if ($defaults === null) {
            return $s;
        }
        $on = $this->defaultsEnabled();
        $globals = is_array($s['__globals__'] ?? null) ? $s['__globals__'] : [];
        if ($on['colors']) {
            foreach ($defaults['colors'] ?? [] as $key => $id) {
                if (($s[$key] ?? '') === '' && !array_key_exists($key, $globals)) {
                    $globals[$key] = 'globals/colors?id=' . $id;
                }
            }
        }
        if ($on['typography']) {
            foreach ($defaults['typography'] ?? [] as $prefix => $id) {
                $k = $prefix . '_typography';
                if (($s[$k] ?? '') !== 'custom' && !array_key_exists($k, $globals)) {
                    $globals[$k] = 'globals/typography?id=' . $id;
                }
            }
        }
        if ($globals !== []) {
            $s['__globals__'] = $globals;
        }
        return $s;
    }

    /** @return array{colors:bool,typography:bool} */
    private function defaultsEnabled(): array
    {
        if ($this->defaults !== null) {
            return ($this->defaults)() + ['colors' => false, 'typography' => false];
        }
        if (!function_exists('get_option')) {
            return ['colors' => false, 'typography' => false];
        }
        // core/kits/manager.php is_custom_colors_enabled() / is_custom_typography_enabled().
        return [
            'colors' => !get_option('elementor_disable_color_schemes'),
            'typography' => !get_option('elementor_disable_typography_schemes'),
        ];
    }

    /** Whether the site has per-block custom CSS (wp-includes/block-supports/custom-css.php, 7.0) for $block. */
    private function customCssFor(string $block): bool
    {
        return ($this->customCss ?? function_exists('wp_render_custom_css_support_styles')) && HtmlToBlocks::supports($block, 'customCSS');
    }

    /**
     * The width of a boxed top-level section/container: its own, else the kit's Content Width (`container_width`),
     * else Elementor's 1140px.
     */
    private function boxedWidth(mixed $own): string
    {
        $w = self::css($own);
        if ($w !== null) {
            return $w;
        }
        return self::css($this->kit()['container_width'] ?? null) ?? self::DEFAULT_CONTAINER_WIDTH;
    }

    /**
     * icon-list → core/list: text colour and font on the list (the items inherit them), the icons as the list
     * marker (`list-style-type`, per-block custom CSS) when they are a known shape, else reported.
     *
     * @return list<array<string,mixed>>
     */
    private function iconList(array $el, array $s): array
    {
        $items = [];
        $icons = [];
        foreach ((array) ($s['icon_list'] ?? []) as $row) {
            $text = BasicHtml::inline((string) ($row['text'] ?? ''));
            $url = (string) ($row['link']['url'] ?? '');
            if ($url !== '') {
                $text = '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">' . $text . '</a>';
            }
            $items[] = ['name' => 'core/list-item', 'attrs' => ['content' => $text]];
            $icon = (string) ($row['selected_icon']['value'] ?? $row['icon'] ?? '');
            if ($icon !== '') {
                $icons[] = $icon;
            }
        }
        if ($items === []) {
            return [];
        }
        $attrs = $this->colorAttr([], $s, 'text_color', 'textColor', ['color', 'text']);
        $attrs = $this->typography($attrs, $s, 'icon_typography');

        $markers = array_values(array_unique(array_map(static function (string $icon): ?string {
            return preg_match('~fa-([a-z-]+)~', $icon, $m) === 1 ? (self::LIST_MARKERS[$m[1]] ?? null) : null;
        }, $icons), SORT_REGULAR));
        if ($icons !== []) {
            if (count($markers) === 1 && $markers[0] !== null && $this->customCssFor('core/list')) {
                $css = 'list-style-type: "' . $markers[0] . '  ";';
                $iconColor = $this->colorValue($s, 'icon_color');
                if ($iconColor !== null && preg_match('~^[#a-zA-Z0-9(),.%\s-]+$~', $iconColor) === 1) {
                    $css .= ' & li::marker{color: ' . $iconColor . ';}';
                }
                $attrs['style']['css'] = $css;
                $this->warnings[] = Result::blockWarning(ErrorCodes::GB_CUSTOM_CSS, ['where' => 'core/list (' . self::selector($el) . ' icons)']);
            } else {
                $this->unmapped[] = BasicHtml::unmappedRow(
                    self::selector($el),
                    'icon-list icons (' . implode(', ', array_slice(array_unique($icons), 0, 3)) . ') are list bullets: '
                    . (count($markers) === 1 && $markers[0] !== null ? 'no per-block custom CSS for a marker' : 'no core icon block'),
                    0
                );
            }
        }
        $node = ['name' => 'core/list'];
        $attrs = self::clean($attrs);
        if ($attrs !== []) {
            $node['attrs'] = $attrs;
        }
        $node['inner'] = $items;
        return [$node];
    }

    /** The colour of setting $key (its global resolved through the kit), or null. */
    private function colorValue(array $s, string $key): ?string
    {
        $global = self::globalRef($s['__globals__'][$key] ?? null);
        if ($global !== null && $global[0] === 'colors') {
            $v = $this->kitColor($global[1]);
            if ($v !== null) {
                return $v;
            }
        }
        $raw = $s[$key] ?? null;
        return is_string($raw) && $raw !== '' ? $raw : null;
    }

    /**
     * Settings of a group control under another prefix ("title_typography_font_family" → "typography_font_family"),
     * with its global, so heading()/typography() read an icon-box's title font.
     */
    private static function rename(array $s, string $from, string $to): array
    {
        $out = [];
        foreach ($s as $k => $v) {
            if (is_string($k) && str_starts_with($k, $from . '_')) {
                $out[$to . substr($k, strlen($from))] = $v;
            }
        }
        if (isset($s['__globals__'][$from . '_typography'])) {
            $out['__globals__'][$to . '_typography'] = $s['__globals__'][$from . '_typography'];
        }
        return $out;
    }

    /** @return array<string,mixed> */
    private function heading(string $title, string $tag, array $s, mixed $link): array
    {
        $content = BasicHtml::inline($title);
        if (is_string($link) && $link !== '') {
            $content = '<a href="' . htmlspecialchars($link, ENT_QUOTES, 'UTF-8') . '">' . $content . '</a>';
        }
        $isHeading = preg_match('~^h([1-6])$~', $tag, $m) === 1;
        $attrs = $isHeading ? ['level' => (int) $m[1], 'content' => $content] : ['content' => $content];
        $align = (string) ($s['align'] ?? '');
        if (in_array($align, ['left', 'center', 'right', 'justify'], true)) {
            $attrs = TextAlign::apply($isHeading ? 'core/heading' : 'core/paragraph', $attrs, $align);
        }
        $attrs = $this->colorAttr($attrs, $s, 'title_color', 'textColor', ['color', 'text']);
        $attrs = $this->typography($attrs, $s, 'typography');
        return ['name' => $isHeading ? 'core/heading' : 'core/paragraph', 'attrs' => self::clean($attrs)];
    }

    /**
     * Blocks of an HTML widget value (text-editor, accordion content, html), through the HTML step.
     *
     * @return list<array<string,mixed>>
     */
    private function htmlBlocks(string $html, array $s, array $el): array
    {
        if (trim($html) === '') {
            return [];
        }
        // The text editor's TinyMCE content is autop'd on output (Widget_Text_Editor::render → parse_text_editor).
        $source = str_contains($html, '<p') || str_contains($html, '<div') ? $html : Classic::autop($html);
        $r = ($this->html ?? new BasicHtml())->html($source, $this->allowHtml);
        foreach ($r['unmapped'] as $row) {
            $row['selector'] = self::selector($el) . ' ' . $row['selector'];
            $this->unmapped[] = $row;
        }
        $this->lost += $r['lost'];
        $blocks = $r['blocks'];
        // Widget colour / typography / alignment apply to the paragraphs it produced.
        if ($s !== []) {
            foreach ($blocks as &$b) {
                // The widget's colour and font are on its wrapper, so every text block of it inherits them (lists too).
                if (in_array($b['name'], ['core/paragraph', 'core/list', 'core/quote'], true)) {
                    $attrs = (array) ($b['attrs'] ?? []);
                    $align = (string) ($s['align'] ?? '');
                    if ($b['name'] === 'core/paragraph' && in_array($align, ['left', 'center', 'right', 'justify'], true)) {
                        $attrs = TextAlign::apply('core/paragraph', $attrs, $align);
                    }
                    $attrs = $this->colorAttr($attrs, $s, 'text_color', 'textColor', ['color', 'text']);
                    $attrs = $this->typography($attrs, $s, 'typography');
                    $attrs = self::clean($attrs);
                    if ($attrs !== []) {
                        $b['attrs'] = $attrs;
                    }
                }
            }
            unset($b);
        }
        return $blocks;
    }

    /** @return array<string,mixed>|null */
    private function image(mixed $image, array $s): ?array
    {
        if (!is_array($image)) {
            return null;
        }
        $url = (string) ($image['url'] ?? '');
        $id = is_numeric($image['id'] ?? null) ? (int) $image['id'] : 0;
        if ($url === '' && $id > 0 && function_exists('wp_get_attachment_url')) {
            $url = (string) wp_get_attachment_url($id);
        }
        if ($url === '' || str_contains($url, '/elementor/assets/images/placeholder.png')) {
            return null;
        }
        $attrs = ['url' => $url];
        if ($id > 0) {
            $attrs['id'] = $id;
        }
        $alt = (string) ($image['alt'] ?? '');
        if ($alt === '' && $id > 0 && function_exists('get_post_meta')) {
            $alt = (string) get_post_meta($id, '_wp_attachment_image_alt', true);
        }
        if ($alt !== '') {
            $attrs['alt'] = $alt;
        }
        if (isset($s['image_size']) && is_string($s['image_size']) && $s['image_size'] !== '' && $s['image_size'] !== 'custom') {
            $attrs['sizeSlug'] = $s['image_size'];
        }
        $align = (string) ($s['align'] ?? '');
        if (in_array($align, ['left', 'center', 'right'], true)) {
            $attrs['align'] = $align;
        }
        $width = self::css($s['width'] ?? null);
        if ($width !== null && !str_ends_with($width, '%')) {
            $attrs['width'] = $width;
        }
        $caption = match ((string) ($s['caption_source'] ?? 'none')) {
            'custom' => (string) ($s['caption'] ?? ''),
            'attachment' => $id > 0 && function_exists('wp_get_attachment_caption') ? (string) wp_get_attachment_caption($id) : '',
            default => '',
        };
        if ($caption !== '') {
            $attrs['caption'] = BasicHtml::inline($caption);
        }
        $linkTo = (string) ($s['link_to'] ?? 'none');
        if ($linkTo === 'custom' && ($s['link']['url'] ?? '') !== '') {
            $attrs['href'] = (string) $s['link']['url'];
            $attrs['linkDestination'] = 'custom';
            if (!empty($s['link']['is_external'])) {
                $attrs['linkTarget'] = '_blank';
            }
        } elseif ($linkTo === 'file') {
            $attrs['href'] = $url;
            $attrs['linkDestination'] = 'media';
        }
        return ['name' => 'core/image', 'attrs' => $attrs];
    }

    /** @return array<string,mixed> */
    private function button(array $s): array
    {
        $attrs = ['text' => BasicHtml::inline((string) ($s['text'] ?? ''))];
        $url = (string) ($s['link']['url'] ?? '');
        if ($url !== '') {
            $attrs['url'] = $url;
            if (!empty($s['link']['is_external'])) {
                $attrs['linkTarget'] = '_blank';
            }
            if (!empty($s['link']['nofollow'])) {
                $attrs['rel'] = 'nofollow';
            }
        }
        $attrs = $this->colorAttr($attrs, $s, 'background_color', 'backgroundColor', ['color', 'background']);
        $attrs = $this->colorAttr($attrs, $s, 'button_text_color', 'textColor', ['color', 'text']);
        $attrs = $this->typography($attrs, $s, 'typography');
        $radius = self::box($s['border_radius'] ?? null);
        if ($radius !== null) {
            $attrs['style']['border']['radius'] = count(array_unique($radius)) === 1 ? reset($radius) : [
                'topLeft' => $radius['top'] ?? '0', 'topRight' => $radius['right'] ?? '0',
                'bottomRight' => $radius['bottom'] ?? '0', 'bottomLeft' => $radius['left'] ?? '0',
            ];
        }
        $pad = self::box($s['text_padding'] ?? null);
        if ($pad !== null) {
            $attrs['style']['spacing']['padding'] = $pad;
        }
        return ['name' => 'core/button', 'attrs' => self::clean($attrs)];
    }

    /** @param list<array<string,mixed>> $buttons */
    private function buttons(array $buttons, string $align): array
    {
        $node = ['name' => 'core/buttons'];
        $justify = ['left' => 'left', 'center' => 'center', 'right' => 'right', 'justify' => 'space-between'][$align] ?? null;
        if ($justify !== null) {
            $node['attrs'] = ['layout' => ['type' => 'flex', 'justifyContent' => $justify]];
        }
        $node['inner'] = $buttons;
        return $node;
    }

    /** @return list<array<string,mixed>> */
    private function video(array $el, array $s): array
    {
        $type = (string) $s['video_type'];
        if (in_array($type, ['youtube', 'vimeo', 'dailymotion'], true)) {
            $url = (string) ($s[$type . '_url'] ?? '');
            if ($url !== '') {
                return [['name' => 'core/embed', 'attrs' => BasicHtml::embedAttrs($url)]];
            }
        }
        if ($type === 'hosted') {
            $url = !empty($s['insert_url']) ? (string) ($s['external_url']['url'] ?? '') : (string) ($s['hosted_url']['url'] ?? '');
            if ($url !== '') {
                $attrs = ['src' => $url];
                foreach (['autoplay', 'loop', 'muted', 'controls'] as $k) {
                    if (isset($s[$k]) && $s[$k] === 'yes') {
                        $attrs[$k] = true;
                    }
                }
                return [['name' => 'core/video', 'attrs' => $attrs]];
            }
        }
        return $this->unmapped($el, 'video source "' . $type . '" has no core block mapping');
    }

    /** image-box → media-text (image left/right) or group (image on top); icon-box → group. */
    private function box2(string $type, array $s): array
    {
        $tag = (string) ($s['title_size'] ?? 'h3');
        $hs = array_replace_recursive(
            ['title_color' => $s['title_color'] ?? null, '__globals__' => ['title_color' => $s['__globals__']['title_color'] ?? null]],
            self::rename($s, 'title_typography', 'typography')
        );
        $heading = $this->heading((string) ($s['title_text'] ?? ''), $tag, $hs, $s['link']['url'] ?? null);
        $inner = [$heading];
        $desc = BasicHtml::inline((string) ($s['description_text'] ?? ''));
        if ($desc !== '') {
            $p = ['content' => $desc];
            $p = $this->colorAttr($p, $s, 'description_color', 'textColor', ['color', 'text']);
            $p = $this->typography($p, $s, 'description_typography');
            $inner[] = ['name' => 'core/paragraph', 'attrs' => self::clean($p)];
        }
        $align = (string) ($s['text_align'] ?? '');
        $img = $type === 'image-box' ? $this->image($s['image'] ?? null, []) : null;
        $position = (string) ($s['position'] ?? 'top');
        if ($img !== null && in_array($position, ['left', 'right'], true)) {
            $attrs = ['mediaUrl' => $img['attrs']['url'], 'mediaType' => 'image'];
            if (isset($img['attrs']['id'])) {
                $attrs['mediaId'] = $img['attrs']['id'];
            }
            if (isset($img['attrs']['alt'])) {
                $attrs['mediaAlt'] = $img['attrs']['alt'];
            }
            if ($position === 'right') {
                $attrs['mediaPosition'] = 'right';
            }
            return ['name' => 'core/media-text', 'attrs' => $attrs, 'inner' => $inner];
        }
        if ($img !== null) {
            array_unshift($inner, $img);
        }
        $attrs = ['layout' => ['type' => 'flex', 'orientation' => 'vertical']];
        if (in_array($align, ['left', 'center', 'right'], true)) {
            $attrs['layout']['justifyContent'] = $align;
        }
        return ['name' => 'core/group', 'attrs' => $attrs, 'inner' => $inner];
    }

    /** testimonial → core/quote (content paragraph, "Name, Job" citation). */
    private function testimonial(array $s): array
    {
        $content = BasicHtml::inline((string) ($s['testimonial_content'] ?? ''));
        $cite = implode(', ', array_filter([
            BasicHtml::inline((string) ($s['testimonial_name'] ?? '')),
            BasicHtml::inline((string) ($s['testimonial_job'] ?? '')),
        ], static fn ($v) => $v !== ''));
        $node = ['name' => 'core/quote'];
        if ($cite !== '') {
            $node['attrs'] = ['citation' => $cite];
        }
        $node['inner'] = [['name' => 'core/paragraph', 'attrs' => ['content' => $content]]];
        $img = $this->image($s['testimonial_image'] ?? null, []);
        if ($img !== null) {
            $img['attrs']['width'] = '64px';
            $node['inner'][] = $img;
        }
        return $node;
    }

    /**
     * Report an element; with allow_html, core/html of it as Elementor renders it (when it can).
     *
     * @return list<array<string,mixed>>
     */
    /**
     * nav-menu (Pro) → core/navigation holding the links of the WordPress menu it names (`menu`, a slug; Elementor
     * falls back to the first menu), as gb_create kind navigation seed classic_menu converts one. No such menu: an
     * empty core/navigation (WordPress's fallback), reported.
     *
     * @return array<string,mixed>
     */
    private function navigation(array $el, array $s): array
    {
        $ref = (string) ($s['menu'] ?? '');
        $links = $this->menu !== null ? ($this->menu)($ref) : self::menuLinks($ref);
        $node = ['name' => 'core/navigation'];
        if (($s['layout'] ?? '') === 'vertical') {
            $node['attrs'] = ['layout' => ['type' => 'flex', 'orientation' => 'vertical']];
        }
        if ($links === null) {
            $this->lost += max(1, strlen($ref));
            $this->unmapped[] = BasicHtml::unmappedRow(self::selector($el), 'nav-menu: no WordPress menu "' . $ref . '" (the navigation shows the site\'s fallback menu)', max(1, strlen($ref)));
            return $node;
        }
        if ($links !== []) {
            $node['inner'] = $links;
        }
        return $node;
    }

    /**
     * The navigation-link nodes of WordPress menu $ref (slug, name or id; '' = the first menu): the menu through
     * WP_Classic_To_Block_Menu_Converter (wp-includes/class-wp-classic-to-block-menu-converter.php, 6.3+), parsed.
     * Null when there is no such menu (or no WordPress).
     *
     * @return list<array<string,mixed>>|null
     */
    public static function menuLinks(string $ref): ?array
    {
        if (!function_exists('wp_get_nav_menu_object') || !class_exists('\WP_Classic_To_Block_Menu_Converter') || !function_exists('parse_blocks')) {
            return null;
        }
        $menu = $ref !== '' ? wp_get_nav_menu_object($ref) : false;
        if (!$menu && $ref === '') {
            $menus = wp_get_nav_menus(['orderby' => 'name']);
            $menu = is_array($menus) && $menus !== [] ? $menus[0] : false;
        }
        if (!$menu) {
            return null;
        }
        $markup = \WP_Classic_To_Block_Menu_Converter::convert($menu);
        if (!is_string($markup)) {
            return null;
        }
        return self::nodesOf(parse_blocks($markup));
    }

    /**
     * parse_blocks() output → node_input nodes (name, attrs, inner): navigation links are dynamic, no HTML.
     *
     * @param list<array<string,mixed>> $parsed
     * @return list<array<string,mixed>>
     */
    public static function nodesOf(array $parsed): array
    {
        $out = [];
        foreach ($parsed as $b) {
            if (!is_array($b) || !is_string($b['blockName'] ?? null) || $b['blockName'] === '') {
                continue;
            }
            $node = ['name' => $b['blockName']];
            if (is_array($b['attrs'] ?? null) && $b['attrs'] !== []) {
                $attrs = $b['attrs'];
                // The menu converter copies object_id as a string; the link's `id` attribute is a number.
                if (isset($attrs['id']) && is_string($attrs['id']) && ctype_digit($attrs['id'])) {
                    $attrs['id'] = (int) $attrs['id'];
                }
                $node['attrs'] = $attrs;
            }
            $inner = self::nodesOf((array) ($b['innerBlocks'] ?? []));
            if ($inner !== []) {
                $node['inner'] = $inner;
            }
            $out[] = $node;
        }
        return $out;
    }

    /**
     * A column whose widgets all failed to convert is left out (EVAL2: a form or map left an empty column):
     * gb_convert_empty_column names it and what it held.
     *
     * @param list<array<string,mixed>> $kids the column's source elements
     */
    private function emptyColumn(array $col, array $kids): void
    {
        $types = [];
        $walk = static function (array $els) use (&$walk, &$types): void {
            foreach ($els as $e) {
                if (!is_array($e)) {
                    continue;
                }
                if (($e['elType'] ?? '') === 'widget') {
                    $types[] = (string) ($e['widgetType'] ?? 'widget');
                }
                $walk((array) ($e['elements'] ?? []));
            }
        };
        $walk($kids);
        $this->warnings[] = Result::blockWarning(ErrorCodes::GB_CONVERT_EMPTY_COLUMN, [
            'selector' => self::selector($col),
            'widgets' => implode(', ', array_values(array_unique($types))) ?: 'nothing',
        ]);
    }

    /**
     * Columns after empty ones were left out: the rest share the row (their widths go).
     *
     * @param list<array<string,mixed>> $columns
     * @return list<array<string,mixed>>
     */
    private static function shareRow(array $columns): array
    {
        foreach ($columns as $i => $c) {
            unset($columns[$i]['attrs']['width']);
            if (($columns[$i]['attrs'] ?? null) === []) {
                unset($columns[$i]['attrs']);
            }
        }
        return $columns;
    }

    private function unmapped(array $el, string $reason, ?int $bytes = null): array
    {
        $bytes ??= max(1, BasicHtml::textBytes(self::textOfSettings((array) ($el['settings'] ?? []))));
        $this->lost += $bytes;
        if ($this->allowHtml && $bytes > 0) {
            $html = $this->render !== null ? ($this->render)($el) : self::renderElement($el);
            if (is_string($html) && trim($html) !== '') {
                return [['name' => 'core/html', 'attrs' => ['content' => trim($html)]]];
            }
        }
        $this->unmapped[] = BasicHtml::unmappedRow(self::selector($el), $reason, $bytes);
        return [];
    }

    /** All string settings of an element (its text for the byte count). */
    private static function textOfSettings(array $settings): string
    {
        $out = '';
        array_walk_recursive($settings, static function ($v, $k) use (&$out): void {
            if (is_string($v) && !is_numeric($v) && !str_starts_with((string) $k, '_') && !preg_match('~^(#|globals/|rgba?\(|[a-z_-]+$)~', $v)) {
                $out .= ' ' . $v;
            }
        });
        return $out;
    }

    /** `.elementor-element-<id>` (the class Elementor prints on every element) plus its widget type. */
    private static function selector(array $el): string
    {
        $id = (string) ($el['id'] ?? '');
        $type = (string) ($el['widgetType'] ?? $el['elType'] ?? 'element');
        return ($id !== '' ? '.elementor-element-' . $id : '.elementor-element') . '[data-widget_type^="' . $type . '"]';
    }

    /** The element as Elementor renders it (Element_Base::print_element), or null without Elementor. */
    private static function renderElement(array $el): ?string
    {
        if (!self::elementorLoaded()) {
            return null;
        }
        try {
            // includes/managers/elements.php create_element_instance(); includes/base/element-base.php print_element().
            $instance = \Elementor\Plugin::$instance->elements_manager->create_element_instance($el);
            if (!is_object($instance)) {
                return null;
            }
            ob_start();
            $instance->print_element();
            return (string) ob_get_clean();
        } catch (\Throwable $e) {
            if (ob_get_level() > 0) {
                ob_end_clean();
            }
            return null;
        }
    }

    // ------------------------------------------------------------------
    // Colours and typography
    // ------------------------------------------------------------------

    /**
     * Set a colour from setting $key (or its global) as the preset attribute $presetAttr when it matches a kit
     * palette colour, else as `style.<path>` (gb_raw_value for an Elementor global that matched nothing).
     *
     * @param list<string> $stylePath
     */
    private function colorAttr(array $attrs, array $s, string $key, string $presetAttr, array $stylePath): array
    {
        $value = null;
        $global = self::globalRef($s['__globals__'][$key] ?? null);
        if ($global !== null && $global[0] === 'colors') {
            $value = $this->kitColor($global[1]);
        }
        if ($value === null) {
            $raw = $s[$key] ?? null;
            $value = is_string($raw) && $raw !== '' ? $raw : null;
        }
        if ($value === null) {
            return $attrs;
        }
        $slug = $this->preset('color', $value);
        if ($slug === null && $global !== null && $this->hasSlug('palette', $global[1])
            && StyleCheck::normalize('color', (string) $this->tokenValue('palette', $global[1])) === StyleCheck::normalize('color', $value)) {
            $slug = $global[1];
        }
        if ($slug !== null) {
            $attrs[$presetAttr] = $slug;
            return $attrs;
        }
        self::setPath($attrs, array_merge(['style'], $stylePath), $value);
        if ($global !== null) {
            $this->rawGlobal('colors', $global[1], 'color', $value);
        }
        return $attrs;
    }

    /** Font family, size and weight from a group control prefix ($p_font_family, …) or its global. */
    private function typography(array $attrs, array $s, string $p): array
    {
        $font = null;
        $size = null;
        $weight = null;
        $global = self::globalRef($s['__globals__'][$p . '_typography'] ?? null);
        if ($global !== null && $global[0] === 'typography') {
            $g = $this->kitTypography($global[1]);
            if ($g !== null) {
                $font = $g['typography_font_family'] ?? null;
                $size = self::css($g['typography_font_size'] ?? null);
                $weight = $g['typography_font_weight'] ?? null;
            }
        }
        if (($s[$p . '_typography'] ?? '') === 'custom' || isset($s[$p . '_font_family']) || isset($s[$p . '_font_size'])) {
            $font = $s[$p . '_font_family'] ?? $font;
            $size = self::css($s[$p . '_font_size'] ?? null) ?? $size;
            $weight = $s[$p . '_font_weight'] ?? $weight;
        }
        if (is_string($font) && $font !== '') {
            $slug = $this->preset('font-family', $font) ?? $this->fontByName($font);
            if ($slug !== null) {
                $attrs['fontFamily'] = $slug;
            } else {
                // Elementor prints the family with the generic fallback (elementor_default_generic_fonts, "Sans-serif").
                $font = str_contains($font, ',') ? $font : (preg_match('~\s~', trim($font)) === 1 ? '"' . trim($font) . '"' : trim($font)) . ', sans-serif';
                $attrs['style']['typography']['fontFamily'] = $font;
                if ($global !== null) {
                    $this->rawGlobal('typography', $global[1], 'font-family', $font);
                }
            }
        }
        if (is_string($size) && $size !== '') {
            $slug = $this->preset('font-size', $size);
            if ($slug !== null) {
                $attrs['fontSize'] = $slug;
            } else {
                $attrs['style']['typography']['fontSize'] = $size;
            }
        }
        if ((is_string($weight) || is_int($weight)) && (string) $weight !== '' && (string) $weight !== 'default') {
            $attrs['style']['typography']['fontWeight'] = (string) $weight;
        }
        return $attrs;
    }

    /**
     * gb_raw_value for an Elementor global that no kit preset matches: the value went to `style`; `preset` is
     * the global's id, the slug a gb_kit token of that value would take.
     */
    private function rawGlobal(string $group, string $id, string $type, string $value): void
    {
        // One warning per global and value (the first element that uses it names the path): a page uses the
        // Primary colour on every heading.
        $seen = $group . '/' . $id . "\0" . $value;
        if (isset($this->rawSeen[$seen])) {
            return;
        }
        $this->rawSeen[$seen] = true;
        $this->warnings[] = Result::blockWarning(ErrorCodes::GB_RAW_VALUE, [
            'key' => 'Elementor global ' . $group . '/' . $id,
            'path' => self::selector($this->current),
            'value' => $value,
            'preset' => $id,
            'type' => $type,
            'source' => 'elementor_global',
            'reason' => 'no_kit_match',
        ]);
    }

    private function preset(string $type, string $value): ?string
    {
        $tokens = $this->tokens();
        return $tokens === [] ? null : StyleCheck::matchingPreset($tokens, $type, $value);
    }

    /** A font family preset whose stack starts with $family ("Inter" matches "Inter, sans-serif"). */
    private function fontByName(string $family): ?string
    {
        $want = strtolower(trim($family, " \"'"));
        foreach ((array) ($this->tokens()['font_families'] ?? []) as $row) {
            $first = strtolower(trim((string) (explode(',', (string) ($row['value'] ?? ''))[0] ?? ''), " \"'"));
            if ($first !== '' && $first === $want) {
                return (string) $row['slug'];
            }
        }
        return null;
    }

    private function hasSlug(string $table, string $slug): bool
    {
        return $this->tokenValue($table, $slug) !== null;
    }

    private function tokenValue(string $table, string $slug): ?string
    {
        foreach ((array) ($this->tokens()[$table] ?? []) as $row) {
            if (($row['slug'] ?? null) === $slug && is_string($row['value'] ?? null)) {
                return $row['value'];
            }
        }
        return null;
    }

    /** GlobalStyles::tokensOf() of the merged theme.json data (as StyleCheck reads it). */
    private function tokens(): array
    {
        if ($this->tokensCache !== null) {
            return $this->tokensCache;
        }
        if ($this->tokens !== null) {
            return $this->tokensCache = ($this->tokens)();
        }
        if (!class_exists('\WP_Theme_JSON_Resolver')) {
            return $this->tokensCache = [];
        }
        // class-wp-theme-json-resolver.php get_merged_data( 'custom' ).
        $data = \WP_Theme_JSON_Resolver::get_merged_data('custom')->get_raw_data();
        return $this->tokensCache = GlobalStyles::tokensOf(is_array($data) ? $data : []);
    }

    /** The Elementor kit's settings: `_elementor_page_settings` of the `elementor_active_kit` post. */
    private function kit(): array
    {
        if ($this->kitCache !== null) {
            return $this->kitCache;
        }
        if ($this->kit !== null) {
            return $this->kitCache = ($this->kit)();
        }
        if (!function_exists('get_option')) {
            return $this->kitCache = [];
        }
        $kitId = (int) get_option('elementor_active_kit', 0);
        // Kit settings are page settings of the kit post (core/kits/manager.php, Elementor 3.0-4.3.5).
        $settings = $kitId > 0 ? ElementorResolver::decodeSettings(get_post_meta($kitId, '_elementor_page_settings', true)) : [];
        return $this->kitCache = $settings;
    }

    private function kitColor(string $id): ?string
    {
        foreach (['system_colors', 'custom_colors'] as $k) {
            foreach ((array) ($this->kit()[$k] ?? []) as $row) {
                if (($row['_id'] ?? null) === $id && is_string($row['color'] ?? null) && $row['color'] !== '') {
                    return $row['color'];
                }
            }
        }
        return null;
    }

    private function kitTypography(string $id): ?array
    {
        foreach (['system_typography', 'custom_typography'] as $k) {
            foreach ((array) ($this->kit()[$k] ?? []) as $row) {
                if (($row['_id'] ?? null) === $id) {
                    return (array) $row;
                }
            }
        }
        return null;
    }

    /** @param list<string> $path */
    private static function setPath(array &$attrs, array $path, mixed $value): void
    {
        Gbx::setPath($attrs, $path, $value);
    }

    /** Drop empty arrays left by unset() and null values. */
    private static function clean(array $attrs): array
    {
        foreach ($attrs as $k => $v) {
            if (is_array($v)) {
                $v = self::clean($v);
                if ($v === []) {
                    unset($attrs[$k]);
                    continue;
                }
                $attrs[$k] = $v;
            } elseif ($v === null) {
                unset($attrs[$k]);
            }
        }
        return $attrs;
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
