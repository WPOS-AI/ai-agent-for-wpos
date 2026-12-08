<?php
/**
 * gb_preview: a single-use anonymous v3 preview link bound to a path and an overlay (drafts,
 * overrides, staged kit) (04 §6).
 *
 * Minting (mint()):
 *  - exactly one of `doc` (a viewable `post:` document; its link is the query-string URL WordPress routes for
 *    any status, /?page_id=N, /?p=N[&post_type=T]) and `path` (a site path that must route to a front-end page,
 *    else gb_not_found);
 *  - `include` is the overlay: "mine" (default: every engine-marked live draft and override draft of the acting
 *    user, plus the staged kit when the user may edit it), "none" (only `doc`'s draft), or a list of references
 *    and "kit". Each reference is resolved like a read (DocumentResolver, so its capability check applies);
 *  - refusals as el_preview (04 §6): a private post needs allow_private, a password-protected post is not
 *    previewable in v1 (gb_invalid_input), no MCP API key is gb_forbidden {reason: no_mcp_api_key}, an
 *    Elementor document is gb_not_editable {reason: elementor_document} (preview it with el_preview);
 *  - the link is Security\PreviewToken::mintPath(): a v3 token (single use, noindex, no-store, no admin bar,
 *    elevating no user, `ttl` 30-600 s) whose overlay transient holds:
 *      posts:      main post id => the acting user's autosave id (posts, patterns, navigation, stored templates);
 *      templates:  wp_template / wp_template_part => slug => override draft (or unpublished template) post id;
 *      allow_post: the unpublished `doc` the main query may return (PreviewToken opens it, nothing else);
 *      theme:      the stylesheet the overlay was built for;
 *      kit:        the staged kit's layer hash, or null.
 *
 * Rendering (applyOverlay(), called by PreviewToken::authorizePath() at plugin load of the authorised request):
 *  - the_posts (wp-includes/class-wp-query.php:3651, 7.1.5): posts of the overlay get their autosave's title,
 *    content and excerpt (the_preview semantics, as PreviewToken::swapInRevision does for v2), in every query of
 *    the request, so query loops show them too;
 *  - templates and parts: core reads stored templates with a WP_Query of post_status publish on
 *    wp_template / wp_template_part, post_name__in and the wp_theme term — get_block_templates()
 *    (block-template-utils.php:1145-1181), which resolve_block_template() uses for the page's template
 *    (block-template.php:171), and render_block_core_template_part() for every part (blocks/template-part.php:29-45).
 *    The same the_posts filter adds the override draft for a queried slug when the query found no stored post,
 *    so core builds the template from it (_build_block_template_result_from_post) exactly as from a published
 *    override, without a pre_render_block replacement of core/template-part (verified in GB-PREVIEW tests);
 *  - kit: the staged layer replaces the user layer through wp_theme_json_data_user (class-wp-theme-json-
 *    resolver.php:593), added before the first resolve and followed by WP_Theme_JSON_Resolver::clean_cached_data()
 *    (:735) and wp_clean_theme_json_cache(); applied only while the staged layer still has the minted hash.
 *  - Synced patterns rendered by core/block and navigation menus rendered by core/navigation read get_post( ref )
 *    directly, so their drafts are swapped in by Document\Kinds\EmbeddedDrafts (GB-NAV / GB-PATTERNS-WRITE),
 *    closing WORKPLAN gap P3-O2 63. Staged section styles are registered for the request
 *    (Kit\SectionStyles::register, GB-KIT).
 *
 * Owner: GB-PREVIEW. Spec: 04 §6.
 *
 * @package WPOS\GutenbergEngine
 */

namespace WPOS\GutenbergEngine;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\Document\DocumentRef;
use WPOS\GutenbergEngine\Document\DocumentResolver;
use WPOS\GutenbergEngine\Kit\GlobalStyles;
use WPOS\GutenbergEngine\Kit\SectionStyles;
use WPOS\Security\PreviewToken;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Preview
{
    /** Contract bounds of `ttl` (gb_preview.json; PreviewToken::MIN_TTL / MAX_TTL). */
    public const MIN_TTL = 30;
    public const MAX_TTL = 600;

    /** The overlay applied to this request, or null. */
    private static ?array $applied = null;

    /** The staged user layer applied to this request. */
    private static ?array $stagedLayer = null;

    /**
     * @param \Closure|null $mint fn(string $path, array $overlay, int $ttl): array|\WP_Error (tests); default PreviewToken::mintPath
     * @param \Closure|null $candidates fn(): list<string> — the acting user's engine-marked draft references (tests)
     * @param \Closure|null $routes fn(string $path): bool — whether a path routes to a front-end page (tests)
     * @param \Closure|null $staged fn(): ?array — the staged kit layer (tests)
     * @param \Closure|null $resolve fn(string $doc): DocumentRef — read resolution of an included reference (tests)
     * @param \Closure|null $canEditKit fn(): bool — may the acting user see the staged kit (tests); default edit_theme_options
     */
    public function __construct(
        private readonly ?\Closure $mint = null,
        private readonly ?\Closure $candidates = null,
        private readonly ?\Closure $routes = null,
        private readonly ?\Closure $staged = null,
        private readonly ?\Closure $resolve = null,
        private readonly ?\Closure $canEditKit = null,
    ) {
    }

    /**
     * The gb_preview result. Exactly one of $doc, $path (OpParser); $include is "mine", "none" or a list
     * of references and "kit".
     *
     * @param string|list<string> $include
     * @return array<string,mixed> {url, path, expires_at, expires_in, single_use, overlay, warnings}
     */
    public function mint(?DocumentRef $doc, ?string $path, string|array $include, int $ttl, bool $allowPrivate): array
    {
        if (($doc === null) === ($path === null || $path === '')) {
            throw EngineError::invalidInput('give exactly one of doc and path');
        }
        if ($doc !== null) {
            self::guard($doc, $allowPrivate, self::passwordOf($doc));
            $target = self::targetOf($doc);
        } else {
            $target = (string) $path;
            if (!$this->routes($target)) {
                throw new EngineError(ErrorCodes::GB_NOT_FOUND, ['what' => 'Path', 'id' => $target, 'path' => $target]);
            }
        }

        $overlay = self::emptyOverlay();
        $labels = [];
        if ($doc !== null) {
            [$overlay, $added] = self::addDocument($overlay, $doc, true);
            $overlay = self::withConversion($overlay, $doc);
            if ($added) {
                $labels[] = $doc->doc;
            }
        }
        if ($include === 'mine' || is_array($include)) {
            $refs = $include === 'mine' ? $this->candidates() : array_values(array_filter($include, static fn ($r) => $r !== 'kit'));
            foreach ($refs as $ref) {
                if (!is_string($ref) || ($doc !== null && $ref === $doc->doc) || in_array($ref, $labels, true)) {
                    continue;
                }
                try {
                    $other = $this->resolve($ref);
                } catch (EngineError $e) {
                    if ($include === 'mine') {
                        continue;                  // a draft the user can no longer read is simply not shown
                    }
                    throw $e;
                }
                [$overlay, $added] = self::addDocument($overlay, $other, false);
                $overlay = self::withConversion($overlay, $other);
                if ($added) {
                    $labels[] = $other->doc;
                }
            }
            $wantsKit = $include === 'mine' || in_array('kit', $include, true);
            if ($wantsKit) {
                $canKit = $this->canEditKit !== null ? (bool) ($this->canEditKit)() : (!function_exists('current_user_can') || current_user_can('edit_theme_options'));
                if (!$canKit && $include !== 'mine') {
                    throw new EngineError(ErrorCodes::GB_FORBIDDEN, ['doc' => 'kit', 'capability' => 'edit_theme_options']);
                }
                $layer = $canKit ? $this->stagedLayer() : null;
                if ($layer !== null) {
                    $overlay['kit'] = self::layerHash($layer);
                    $labels[] = 'kit';
                }
            }
        }

        $life = max(self::MIN_TTL, min($ttl, self::MAX_TTL));
        $minted = $this->mint !== null ? ($this->mint)($target, $overlay, $life) : PreviewToken::mintPath($target, $overlay, 'gb', $life);
        if (is_object($minted) && method_exists($minted, 'get_error_code')) {
            throw self::errorFrom((string) $minted->get_error_code(), $doc?->doc ?? $target);
        }
        if (!is_array($minted) || !is_string($minted['url'] ?? null) || !is_string($minted['expires_at'] ?? null)) {
            throw new EngineError(ErrorCodes::GB_INTERNAL, ['reason' => 'preview_mint_failed']);
        }

        $out = [
            'url' => $minted['url'],
            'path' => $target,
            'expires_at' => $minted['expires_at'],
            'expires_in' => (int) ($minted['expires_in'] ?? $life),
            'single_use' => true,
            'overlay' => $labels,
        ];
        if ($doc !== null) {
            $out['doc'] = $doc->doc;
            $out['source'] = $doc->source;
        }
        $out['warnings'] = [];
        return $out;
    }

    // -----------------------------------------------------------------
    // Pure helpers
    // -----------------------------------------------------------------

    /** The overlay before anything is added. */
    public static function emptyOverlay(): array
    {
        return [
            'posts' => [],
            'templates' => ['wp_template' => [], 'wp_template_part' => []],
            'allow_post' => 0,
            'theme' => function_exists('get_stylesheet') ? (string) get_stylesheet() : '',
            'kit' => null,
        ];
    }

    /**
     * $overlay with what $doc's source adds: its autosave, its override draft, or (for the previewed
     * unpublished post itself) the main query's permission. [overlay, added].
     *
     * @return array{0:array<string,mixed>,1:bool}
     */
    public static function addDocument(array $overlay, DocumentRef $doc, bool $subject): array
    {
        if ($doc->source === DocumentRef::SOURCE_DRAFT && $doc->targetId !== null && $doc->postId !== null) {
            if ($doc->draftStorage === DocumentRef::STORAGE_OVERRIDE && $doc->isTemplateKind()) {
                $overlay['templates'][$doc->postType][(string) $doc->slug] = $doc->targetId;
                return [$overlay, true];
            }
            if ($doc->targetId !== $doc->postId) {
                $overlay['posts'][$doc->postId] = $doc->targetId;
                return [$overlay, true];
            }
        }
        if ($doc->source === DocumentRef::SOURCE_UNPUBLISHED && $doc->postId !== null) {
            if ($doc->isTemplateKind()) {
                $overlay['templates'][$doc->postType][(string) $doc->slug] = $doc->postId;
                return [$overlay, true];
            }
            if ($subject && $doc->kind === DocumentRef::KIND_POST) {
                $overlay['allow_post'] = $doc->postId;
                return [$overlay, true];
            }
        }
        return [$overlay, false];
    }

    /**
     * $overlay with $doc's pending in-place conversion from Elementor (03 §9.2, EVAL2): the page is still built with
     * Elementor (and may carry an Elementor page template) until gb_publish, so the preview hides
     * `_elementor_edit_mode` of the post and gives it the template the conversion switched to (its pending
     * setting); `converted`: post id => template (null: the post's own).
     */
    public static function withConversion(array $overlay, DocumentRef $doc, ?bool $pending = null): array
    {
        if ($doc->kind !== DocumentRef::KIND_POST || $doc->postId === null) {
            return $overlay;
        }
        $pending ??= Convert\FromElementor::pendingConversion($doc->doc);
        if (!$pending) {
            return $overlay;
        }
        $t = $doc->source === DocumentRef::SOURCE_DRAFT ? ($doc->pendingSettings['template'] ?? null) : null;
        $overlay['converted'][(int) $doc->postId] = is_string($t) ? $t : null;
        return $overlay;
    }

    /**
     * get_post_metadata (wp-includes/meta.php get_metadata_raw()) while an overlay with pending conversions is
     * applied: the converted posts are not built with Elementor, and use the switched template.
     *
     * @param mixed $value
     * @param mixed $objectId
     * @param mixed $key
     * @param mixed $single
     * @return mixed
     */
    public static function overlayMeta($value, $objectId, $key, $single = false)
    {
        $converted = (array) (self::$applied['converted'] ?? []);
        $id = (int) $objectId;
        if ($value !== null || !array_key_exists($id, $converted)) {
            return $value;
        }
        if ($key === Convert\FromElementor::EDIT_MODE_META) {
            return $single ? '' : [];
        }
        if ($key === '_wp_page_template' && is_string($converted[$id])) {
            $t = $converted[$id] === 'default' ? '' : $converted[$id];
            return $single ? $t : ($t === '' ? [] : [$t]);
        }
        return $value;
    }

    /**
     * Refusals before anything is minted (04 §6).
     *
     * @throws EngineError gb_invalid_input, gb_not_editable
     */
    public static function guard(DocumentRef $doc, bool $allowPrivate, string $password): void
    {
        if ($doc->kind !== DocumentRef::KIND_POST) {
            throw EngineError::make(
                ErrorCodes::GB_INVALID_INPUT,
                ['doc' => $doc->doc, 'reason' => 'not_viewable', 'use' => 'path'],
                "Invalid input: {$doc->doc} has no front-end page of its own; preview a path with it in include (path: \"/\", include: [\"{$doc->doc}\"])."
            );
        }
        if ($doc->isElementor) {
            throw new EngineError(ErrorCodes::GB_NOT_EDITABLE, ['doc' => $doc->doc, 'reason' => 'elementor_document', 'use' => 'el_preview']);
        }
        if (function_exists('is_post_type_viewable') && !is_post_type_viewable($doc->postType)) {
            throw EngineError::make(
                ErrorCodes::GB_INVALID_INPUT,
                ['doc' => $doc->doc, 'reason' => 'not_viewable', 'post_type' => $doc->postType],
                "Invalid input: posts of type {$doc->postType} have no front-end page to preview."
            );
        }
        if ($password !== '') {
            throw EngineError::invalidInput('password-protected posts cannot be previewed in v1', ['doc' => $doc->doc, 'password_protected' => true]);
        }
        if ($doc->status === 'private' && !$allowPrivate) {
            throw EngineError::invalidInput(
                "{$doc->doc} is private and the link shows it to anyone holding it; pass allow_private: true",
                ['doc' => $doc->doc, 'status' => 'private', 'needs' => 'allow_private']
            );
        }
        if (in_array($doc->status, ['trash', 'auto-draft'], true)) {
            throw EngineError::invalidInput("a post with status {$doc->status} cannot be previewed", ['doc' => $doc->doc, 'status' => $doc->status]);
        }
    }

    /** The query-string path WordPress routes for a post of any status (a draft may have no slug). */
    public static function targetOf(DocumentRef $doc): string
    {
        $id = (int) $doc->postId;
        return match ($doc->postType) {
            'page' => '/?page_id=' . $id,
            'post' => '/?p=' . $id,
            default => '/?p=' . $id . '&post_type=' . rawurlencode($doc->postType),
        };
    }

    /** Hash of a staged layer (the overlay records it; the render applies the layer only while it matches). */
    public static function layerHash(array $layer): string
    {
        return substr(hash('sha256', (string) json_encode($layer)), 0, 16);
    }

    /** gb_* for a PreviewToken::mintPath WP_Error code. */
    public static function errorFrom(string $code, string $what): EngineError
    {
        if ($code === 'preview_unavailable') {
            return EngineError::make(
                ErrorCodes::GB_FORBIDDEN,
                ['doc' => $what, 'reason' => 'no_mcp_api_key'],
                'Preview links cannot be made on this site: it has no MCP API key to sign them with. Retrying will not help, '
                . 'and nothing was changed. A site administrator creates the key by opening WPOS in wp-admin (or saving its settings).'
            );
        }
        if ($code === 'preview_bad_path') {
            return EngineError::invalidInput('a preview path starts with "/"', ['path' => $what]);
        }
        return new EngineError(ErrorCodes::GB_INTERNAL, ['reason' => 'preview_mint_failed', 'preview_error' => $code]);
    }

    // -----------------------------------------------------------------
    // The overlay of an authorised preview request
    // -----------------------------------------------------------------

    /**
     * Apply a v3 token's overlay to this request (PreviewToken::authorizePath, plugin load).
     *
     * @param array<string,mixed> $data the overlay mint() built
     */
    public static function applyOverlay(array $data): void
    {
        self::$applied = $data;
        add_filter('the_posts', [self::class, 'overlayPosts'], 10, 2);
        if (!empty($data['converted'])) {
            // Converted Elementor pages render their blocks (withConversion()).
            add_filter('get_post_metadata', [self::class, 'overlayMeta'], 1, 4);
        }
        // Synced patterns and navigation menus rendered inside other documents (core/block, core/navigation).
        Document\Kinds\EmbeddedDrafts::apply((array) ($data['posts'] ?? []));

        $hash = $data['kit'] ?? null;
        if (is_string($hash) && $hash !== '') {
            $layer = self::stagedOption();
            if ($layer !== null && self::layerHash($layer) === $hash) {
                self::$stagedLayer = $layer;
                add_filter('wp_theme_json_data_user', [self::class, 'stagedUserLayer'], PHP_INT_MAX);
                if (class_exists('\WP_Theme_JSON_Resolver')) {
                    // static::$user is cached per request (class-wp-theme-json-resolver.php:544).
                    \WP_Theme_JSON_Resolver::clean_cached_data();
                }
                if (function_exists('wp_clean_theme_json_cache')) {
                    // The non-persistent theme_json cache group (wp-includes/global-styles-and-settings.php).
                    wp_clean_theme_json_cache();
                }
                // 02 §6.6: the staged section styles are registered for this request, so the staged layer keeps
                // their variation styles (SectionStyles::register reads appliedOverlay(); hooks init when early).
                (new SectionStyles())->register();
            }
        }
    }

    /** Remove this request's overlay (tests, and a request that applied one). */
    public static function removeOverlay(): void
    {
        remove_filter('the_posts', [self::class, 'overlayPosts'], 10);
        remove_filter('get_post_metadata', [self::class, 'overlayMeta'], 1);
        Document\Kinds\EmbeddedDrafts::remove();
        if (self::$stagedLayer !== null) {
            remove_filter('wp_theme_json_data_user', [self::class, 'stagedUserLayer'], PHP_INT_MAX);
            if (class_exists('\WP_Theme_JSON_Resolver')) {
                \WP_Theme_JSON_Resolver::clean_cached_data();
            }
        }
        self::$applied = null;
        self::$stagedLayer = null;
    }

    /** The overlay applied to this request, or null. */
    public static function appliedOverlay(): ?array
    {
        return self::$applied;
    }

    /**
     * the_posts: drafts in place of live content, override drafts in place of theme files.
     *
     * @param mixed $posts
     * @param mixed $query
     * @return mixed
     */
    public static function overlayPosts($posts, $query)
    {
        $data = self::$applied;
        if ($data === null || !is_array($posts) || !$query instanceof \WP_Query) {
            return $posts;
        }
        $type = $query->get('post_type');
        $templates = is_string($type) ? ($data['templates'][$type] ?? []) : [];
        if ($templates !== [] && (string) ($data['theme'] ?? '') === get_stylesheet()) {
            $names = array_map('strval', (array) $query->get('post_name__in'));
            $have = [];
            foreach ($posts as $p) {
                if ($p instanceof \WP_Post) {
                    $have[$p->post_name] = true;
                }
            }
            foreach ($names as $slug) {
                if (isset($templates[$slug]) && !isset($have[$slug])) {
                    $draft = get_post((int) $templates[$slug]);
                    if ($draft instanceof \WP_Post && $draft->post_type === $type) {
                        $posts[] = $draft;
                    }
                }
            }
        }
        $map = (array) ($data['posts'] ?? []);
        if ($map !== []) {
            foreach ($posts as $i => $p) {
                if (!$p instanceof \WP_Post || !isset($map[$p->ID])) {
                    continue;
                }
                $autosave = get_post((int) $map[$p->ID]);
                if (!$autosave instanceof \WP_Post || (int) $autosave->post_parent !== (int) $p->ID) {
                    continue;
                }
                $copy = clone $p;
                $copy->post_title = $autosave->post_title;
                $copy->post_content = $autosave->post_content;
                $copy->post_excerpt = $autosave->post_excerpt;
                $posts[$i] = $copy;
            }
        }
        return $posts;
    }

    /**
     * wp_theme_json_data_user: the staged layer instead of the live one.
     *
     * @param mixed $data WP_Theme_JSON_Data
     * @return mixed
     */
    public static function stagedUserLayer($data)
    {
        if (self::$stagedLayer === null || !class_exists('\WP_Theme_JSON_Data')) {
            return $data;
        }
        return new \WP_Theme_JSON_Data(self::$stagedLayer, 'custom');
    }

    // -----------------------------------------------------------------

    private function resolve(string $ref): DocumentRef
    {
        if ($this->resolve !== null) {
            return ($this->resolve)($ref);
        }
        return (new DocumentResolver())->resolve($ref, DocumentResolver::INTENT_READ);
    }

    /** @return list<string> */
    private function candidates(): array
    {
        return $this->candidates !== null ? (array) ($this->candidates)() : self::mine();
    }

    private function routes(string $path): bool
    {
        return $this->routes !== null ? (bool) ($this->routes)($path) : self::pathRoutes($path);
    }

    private function stagedLayer(): ?array
    {
        return $this->staged !== null ? ($this->staged)() : self::stagedOption();
    }

    /**
     * References of the acting user's engine-marked drafts: autosaves carrying _wpos_gb_draft (read by the
     * autosave's own id) and override drafts of the active theme carrying it.
     *
     * @return list<string>
     */
    private static function mine(): array
    {
        $user = get_current_user_id();
        if ($user <= 0) {
            return [];
        }
        $refs = [];
        // Autosaves are revisions named <parent>-autosave-v1 (wp-includes/revision.php wp_get_post_autosave).
        $autosaves = get_posts([
            'post_type' => 'revision', 'post_status' => 'inherit', 'author' => $user, 'posts_per_page' => 100,
            'meta_key' => DocumentResolver::DRAFT_META, 'orderby' => 'modified', 'order' => 'DESC', 'suppress_filters' => true,
        ]);
        foreach ($autosaves as $a) {
            $parentId = wp_is_post_autosave($a);
            $parent = $parentId ? get_post($parentId) : null;
            if (!$parent instanceof \WP_Post) {
                continue;
            }
            $ref = self::referenceOf($parent);
            if ($ref !== null) {
                $refs[] = $ref;
            }
        }
        $overrides = get_posts([
            'post_type' => ['wp_template', 'wp_template_part'], 'post_status' => 'draft', 'author' => $user, 'posts_per_page' => 100,
            'meta_key' => DocumentResolver::DRAFT_META, 'suppress_filters' => true,
            'tax_query' => [['taxonomy' => 'wp_theme', 'field' => 'name', 'terms' => get_stylesheet()]],
        ]);
        foreach ($overrides as $o) {
            $ref = self::referenceOf($o);
            if ($ref !== null) {
                $refs[] = $ref;
            }
        }
        return array_values(array_unique($refs));
    }

    private static function referenceOf(\WP_Post $post): ?string
    {
        $kind = DocumentRef::kindOfPostType((string) $post->post_type) ?? DocumentRef::KIND_POST;
        if ($kind === DocumentRef::KIND_TEMPLATE || $kind === DocumentRef::KIND_TEMPLATE_PART) {
            $terms = get_the_terms($post, 'wp_theme');
            $theme = is_array($terms) && isset($terms[0]->name) ? (string) $terms[0]->name : '';
            if ($theme === '' || $post->post_name === '') {
                return null;
            }
            return DocumentRef::format($kind, $theme . '//' . $post->post_name);
        }
        return DocumentRef::format($kind, (string) $post->ID);
    }

    /**
     * Does $path route to a front-end page? "/" always; with pretty permalinks the path is parsed as WP::
     * parse_request() does (wp-includes/class-wp.php) and queried; with plain permalinks only "/" (and its
     * query strings) route.
     */
    private static function pathRoutes(string $path): bool
    {
        $parts = wp_parse_url($path);
        if (!is_array($parts)) {
            return false;
        }
        $only = '/' . trim((string) ($parts['path'] ?? '/'), '/');
        if ($only === '/') {
            return true;
        }
        if (!get_option('permalink_structure')) {
            return false;
        }
        $url = home_url($path);
        if (url_to_postid($url) > 0) {
            return true;
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Recommended -- saved verbatim only to be restored byte-for-byte below; never used as input.
        $saved = [$_SERVER['REQUEST_URI'] ?? null, $_SERVER['PATH_INFO'] ?? null, $_GET];
        $_SERVER['REQUEST_URI'] = (string) wp_parse_url($url, PHP_URL_PATH) . (isset($parts['query']) ? '?' . $parts['query'] : '');
        unset($_SERVER['PATH_INFO']);
        $_GET = [];
        if (isset($parts['query'])) {
            parse_str($parts['query'], $_GET); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- simulates the routed request for WP::parse_request(); restored in finally.
        }
        try {
            $wp = new \WP();
            $wp->parse_request();
            $vars = $wp->query_vars;
        } finally {
            [$uri, $info, $get] = $saved;
            if ($uri === null) {
                unset($_SERVER['REQUEST_URI']);
            } else {
                $_SERVER['REQUEST_URI'] = $uri;
            }
            if ($info !== null) {
                $_SERVER['PATH_INFO'] = $info;
            }
            $_GET = $get;
        }
        if (!empty($vars['error'])) {
            return false;
        }
        $query = new \WP_Query($vars);
        return !$query->is_404() && !($query->is_singular() && !$query->have_posts());
    }

    private static function passwordOf(DocumentRef $doc): string
    {
        if ($doc->postId === null || !function_exists('get_post')) {
            return '';
        }
        $post = get_post($doc->postId);
        return $post instanceof \WP_Post ? (string) $post->post_password : '';
    }

    /** The staged kit layer (Kit\Staging is GB-KIT's; read per 01 §6 like GlobalStyles does), or null. */
    private static function stagedOption(): ?array
    {
        if (!function_exists('get_option')) {
            return null;
        }
        $raw = get_option(GlobalStyles::STAGED_OPTION, null);
        $value = is_string($raw) ? json_decode($raw, true) : $raw;
        if (!is_array($value) || !is_array($value['layer'] ?? null)) {
            return null;
        }
        if (isset($value['stylesheet']) && $value['stylesheet'] !== get_stylesheet()) {
            return null;
        }
        return $value['layer'];
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
