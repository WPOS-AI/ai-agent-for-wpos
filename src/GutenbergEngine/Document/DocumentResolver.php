<?php
/**
 * Resolves a `doc` reference to a DocumentRef: the five kinds (01 §1.1), availability and capabilities
 * (01 §1.2), the source and the acting user's draft (01 §5.1-§5.4), and the Elementor refusal (04
 * §11.4).
 *
 * - post / pattern / navigation: get_post(); a revision or autosave id names its parent; auto-draft is
 *   gb_not_found, trash resolves (unpublished). publish/private documents read the acting user's autosave
 *   while it is newer than the main post (a live draft), else the main post; every other status reads the
 *   main post (decision F).
 * - template / template_part: get_block_template() for the active theme only (decision K: another theme's
 *   id is gb_not_found reason inactive_theme). A published stored template drafts in autosaves like a post;
 *   a theme-file template drafts in an override draft (a draft wp_template[_part] post, 01 §5.3), which is
 *   never stale; a custom draft template is unpublished.
 * - Writes refuse an Elementor document (_elementor_edit_mode = builder on the main post or the acting
 *   user's live autosave) with gb_not_editable reason elementor_document before any lock is taken, unless
 *   the caller is gb_convert from elementor. A page converted in place whose conversion is pending for the
 *   acting user (FromElementor::pendingConversion, 03 §9.2) is a block document until gb_publish or
 *   gb_discard settles it.
 * - gb_convert from elementor may read an Elementor template (ELEMENTOR_SOURCE_TYPES, e.g. an Elementor Pro
 *   header or footer) as its source although the type has no block editor; only for a read.
 *
 * The draft marker (_wpos_gb_draft) is read with get_metadata( 'post', <autosave id> ): the *_post_meta
 * writers redirect revision ids to the parent (wp-includes/post.php update_post_meta / add_post_meta), so the
 * engine never uses them on autosaves (01 §5.1, the Elementor engine's gotcha). A marker that cannot be
 * decoded is gb_corrupt_data when the draft is the source, because its pending settings are part of what
 * the draft holds (01 §5.5).
 *
 * Owner: GB-DOC. Spec: 01 §1, §5; 04 §11.
 *
 * @package WPOS\GutenbergEngine\Document
 */

namespace WPOS\GutenbergEngine\Document;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Document\DocumentResolver as ElementorResolver;
use WPOS\Gutenberg\BlockPostResolver;
use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\EngineError;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class DocumentResolver
{
    public const INTENT_READ = 'read';
    public const INTENT_WRITE = 'write';

    /** Post meta on every draft the engine writes: {run_id, at, pending, unmaterialized, l2} (01 §5.2). */
    public const DRAFT_META = '_wpos_gb_draft';

    /** Elementor's "built with Elementor" meta (Elementor core/base/document.php BUILT_WITH_ELEMENTOR_META_KEY). */
    public const ELEMENTOR_META = '_elementor_edit_mode';

    /** Statuses edited through the acting user's autosave (01 §5.1; decision F: future/pending/draft are unpublished). */
    public const DRAFT_STATUSES = ['publish', 'private'];

    /** Elementor's template type (Elementor core/documents-manager, Pro theme parts): a read-only gb_convert source. */
    public const ELEMENTOR_SOURCE_TYPES = ['elementor_library'];

    /** Post types that are never documents (01 §1.1), besides the four kind types. */
    public const EXCLUDED_TYPES = ['attachment', 'revision', 'wp_global_styles', 'wp_font_family', 'wp_font_face'];

    /** Theme support each template kind needs on a classic theme (01 §1.2). */
    public const KIND_SUPPORT = [
        DocumentRef::KIND_TEMPLATE => 'block-templates',
        DocumentRef::KIND_TEMPLATE_PART => 'block-template-parts',
    ];

    /**
     * Resolve a reference for a read (source auto|live) or a write. Refusals: gb_invalid_input,
     * gb_not_found, gb_forbidden, gb_not_editable (reason elementor_document unless $allowElementor),
     * gb_block_theme_required, gb_corrupt_data.
     *
     * A write resolves exactly like a source-auto read, so a base_hash taken from a read matches at write
     * time (01 §5.1). A stale draft resolves to source live with staleDraft true; the writer refuses it
     * with gb_draft_stale unless the caller adopts or resets (01 §5.4).
     */
    public function resolve(string $doc, string $intent, string $source = 'auto', bool $allowElementor = false): DocumentRef
    {
        if ($intent !== self::INTENT_READ && $intent !== self::INTENT_WRITE) {
            throw EngineError::invalidInput("unknown intent \"{$intent}\"");
        }
        if ($source !== 'auto' && $source !== DocumentRef::SOURCE_LIVE) {
            throw EngineError::invalidInput("source must be auto or live, not \"{$source}\"", ['source' => $source]);
        }
        ['kind' => $kind, 'id' => $id] = DocumentRef::parse($doc);
        if ($intent === self::INTENT_WRITE) {
            $source = 'auto';
        }

        $ref = isset(self::KIND_SUPPORT[$kind])
            ? $this->resolveTemplate($doc, $kind, $id, $source)
            : $this->resolvePost($doc, $kind, (int) $id, $source, $intent === self::INTENT_READ && $allowElementor, $allowElementor);

        if ($intent === self::INTENT_WRITE && $ref->isElementor && !$allowElementor) {
            // 04 §11.4: permanent, not retryable, and refused before any lock or mutex.
            throw new EngineError(ErrorCodes::GB_NOT_EDITABLE, ['doc' => $doc, 'reason' => 'elementor_document']);
        }

        return $ref;
    }

    // ------------------------------------------------------------------
    // Pure helpers (unit-tested without WordPress)
    // ------------------------------------------------------------------

    /**
     * Why a post type cannot hold `post:` documents (01 §1.1), or null when it can. The four kind types
     * are answered by the caller (gb_invalid_input naming the right kind) before this.
     *
     * @param bool $showInRest the type object's show_in_rest
     * @param bool $supportsEditor post_type_supports( $type, 'editor' )
     * @param bool $blockEditor use_block_editor_for_post_type( $type ) (wp-includes/post.php)
     * @param bool $pluginAllows BlockPostResolver::typeAllowed(), the plugin's rule for block-rewritable types
     */
    public static function typeRefusal(string $type, bool $showInRest, bool $supportsEditor, bool $blockEditor, bool $pluginAllows = true): ?string
    {
        if (in_array($type, self::EXCLUDED_TYPES, true)) {
            return 'excluded_type';
        }
        if (!$showInRest) {
            return 'not_in_rest';
        }
        if (!$supportsEditor) {
            return 'no_editor_support';
        }
        if (!$blockEditor) {
            return 'classic_editor';
        }
        if (!$pluginAllows) {
            return 'type_not_allowed';
        }

        return null;
    }

    /**
     * Whether a type refusal is lifted because the post is an Elementor template read as a gb_convert source:
     * an ELEMENTOR_SOURCE_TYPES post built with Elementor, read (never written) by gb_convert from elementor.
     */
    public static function elementorSource(string $type, bool $builtWithElementor, bool $elementorRead): bool
    {
        return $elementorRead && $builtWithElementor && in_array($type, self::ELEMENTOR_SOURCE_TYPES, true);
    }

    /**
     * Whether an Elementor page is resolved as an Elementor document: not while an in-place conversion of it
     * is pending for the acting user (03 §9.2), which makes the converted draft editable with gb_apply (the
     * caller passes $pendingConversion false for gb_convert from elementor, which converts the Elementor page).
     */
    public static function treatAsElementor(bool $builtWithElementor, bool $pendingConversion): bool
    {
        return $builtWithElementor && !$pendingConversion;
    }

    /**
     * The source of 01 §5.1 for a document in the autosave draft model: draft when the status is
     * publish/private and the acting user has a live draft (unless live was asked for), live for other
     * publish/private documents, unpublished for every other status.
     */
    public static function sourceKind(string $status, string $source, bool $hasLiveDraft): string
    {
        if (!in_array($status, self::DRAFT_STATUSES, true)) {
            return DocumentRef::SOURCE_UNPUBLISHED;
        }
        if ($source !== DocumentRef::SOURCE_LIVE && $hasLiveDraft) {
            return DocumentRef::SOURCE_DRAFT;
        }

        return DocumentRef::SOURCE_LIVE;
    }

    /**
     * A live draft: the autosave's post_modified_gmt is strictly newer than the main post's (01 §5.4), the
     * comparison core's editor and the Elementor engine use (ElementorEngine DocumentResolver::isLiveDraft).
     */
    public static function isLiveDraft(string $autosaveModifiedGmt, string $mainModifiedGmt): bool
    {
        return ElementorResolver::isLiveDraft($autosaveModifiedGmt, $mainModifiedGmt);
    }

    /**
     * The stored draft marker decoded (01 §5.2): [marker, null] or [null, reason]. Empty meta is no
     * marker ([] and no reason). The engine stores an array; a JSON object string is accepted too.
     *
     * @param mixed $raw get_metadata( 'post', $id, DRAFT_META, true )
     * @return array{0:array<string,mixed>|null,1:string|null}
     */
    public static function decodeMarker($raw): array
    {
        if ($raw === '' || $raw === null || $raw === false) {
            return [null, null];
        }
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                return [null, 'the draft marker is neither an array nor a JSON object'];
            }
            $raw = $decoded;
        }
        if (!is_array($raw) || ($raw !== [] && array_is_list($raw))) {
            return [null, 'the draft marker is not a key/value map'];
        }
        if (isset($raw['pending']) && (!is_array($raw['pending']) || ($raw['pending'] !== [] && array_is_list($raw['pending'])))) {
            return [null, 'the pending settings of the draft marker are not a key/value map'];
        }
        if (isset($raw['unmaterialized']) && !is_array($raw['unmaterialized'])) {
            return [null, 'the unmaterialized paths of the draft marker are not a list'];
        }

        return [$raw, null];
    }

    /**
     * Which stored state a template is in (01 §5.1, §5.3), from get_block_template()'s wp_id, status and
     * has_theme_file: published (a stored post, autosave drafts), override (a draft post over a theme
     * file), unpublished (a stored post with no theme file in another status), file (theme or plugin
     * only; no post).
     */
    public static function templateState(int $wpId, string $status, bool $hasThemeFile): string
    {
        if ($wpId <= 0 || $status === 'auto-draft') {
            return 'file';
        }
        if ($status === 'publish') {
            return 'published';
        }
        if ($status === 'draft' && $hasThemeFile) {
            return 'override';
        }

        return 'unpublished';
    }

    // ------------------------------------------------------------------
    // WordPress side
    // ------------------------------------------------------------------

    /**
     * The acting user's autosave of $postId and whether it is a live draft (01 §5.2, §5.4).
     *
     * @return array{id:?int,live:bool,stale:bool,ours:bool,marker:?array<string,mixed>,corrupt:?string,elementor:bool}
     */
    public function draftState(int $postId, int $userId, string $mainModifiedGmt): array
    {
        $none = ['id' => null, 'live' => false, 'stale' => false, 'ours' => false, 'marker' => null, 'corrupt' => null, 'elementor' => false];
        if ($postId <= 0 || $userId <= 0) {
            // wp_get_post_autosave( $id, 0 ) answers any user's autosave; reads never include other
            // users' autosaves (01 §8).
            return $none;
        }
        // The autosave named "<id>-autosave-v1" of that author (wp-includes/revision.php wp_get_post_autosave).
        $autosave = wp_get_post_autosave($postId, $userId);
        if (!$autosave instanceof \WP_Post) {
            return $none;
        }
        $live = self::isLiveDraft((string) $autosave->post_modified_gmt, $mainModifiedGmt);
        $state = $this->markerState((int) $autosave->ID);

        return [
            'id' => (int) $autosave->ID,
            'live' => $live,
            'stale' => !$live,
            'ours' => $state['marker'] !== null,
            'marker' => $state['marker'],
            'corrupt' => $state['corrupt'],
            // Read by the autosave's own id (get_metadata does not redirect revisions to the parent).
            'elementor' => get_metadata('post', (int) $autosave->ID, self::ELEMENTOR_META, true) === 'builder',
        ];
    }

    /**
     * The post types that hold `post:` documents for this site (01 §1.1), for gb_documents.
     *
     * @return list<string>
     */
    public function postTypes(): array
    {
        $out = [];
        // Registered types with show_in_rest (wp-includes/post.php get_post_types).
        foreach (get_post_types(['show_in_rest' => true], 'objects') as $type => $object) {
            if (DocumentRef::kindOfPostType((string) $type) !== null) {
                continue;
            }
            if ($this->typeRefusalFor((string) $type, $object) === null) {
                $out[] = (string) $type;
            }
        }

        return $out;
    }

    private function typeRefusalFor(string $type, ?object $object): ?string
    {
        if ($object === null) {
            return 'unknown_type';
        }
        // post_type_supports() and use_block_editor_for_post_type() are in wp-includes/post.php (6.9+).
        $supportsEditor = post_type_supports($type, 'editor');
        $blockEditor = function_exists('use_block_editor_for_post_type') ? (bool) use_block_editor_for_post_type($type) : true;

        return self::typeRefusal(
            $type,
            !empty($object->show_in_rest),
            $supportsEditor,
            $blockEditor,
            BlockPostResolver::typeAllowed($object, $type, $supportsEditor && $blockEditor)
        );
    }

    /** post:, pattern: and navigation: documents (01 §1.1). */
    private function resolvePost(string $doc, string $kind, int $id, string $source, bool $elementorRead = false, bool $allowElementor = false): DocumentRef
    {
        // An autosave or revision names its parent (wp-includes/revision.php wp_is_post_revision).
        $parent = wp_is_post_revision($id);
        $mainId = is_int($parent) && $parent > 0 ? $parent : $id;
        $post = get_post($mainId);
        if (!$post instanceof \WP_Post || $post->post_type === 'revision' || $post->post_status === 'auto-draft') {
            throw self::notFound($doc);
        }
        if ($mainId !== $id) {
            // Results name the parent (01 §1.1).
            $doc = DocumentRef::format($kind, (string) $mainId);
        }
        $type = (string) $post->post_type;
        $typeKind = DocumentRef::kindOfPostType($type);

        if ($kind === DocumentRef::KIND_POST) {
            if ($typeKind !== null) {
                // One reference per document (01 §1.1).
                throw EngineError::invalidInput("{$doc} is a {$type}; address it as a {$typeKind} document", ['doc' => $doc, 'kind' => $typeKind]);
            }
            $reason = $this->typeRefusalFor($type, get_post_type_object($type));
            if ($reason !== null && self::elementorSource($type, get_metadata('post', $mainId, self::ELEMENTOR_META, true) === 'builder', $elementorRead)) {
                $reason = null;
            }
            if ($reason !== null) {
                throw new EngineError(ErrorCodes::GB_NOT_EDITABLE, ['doc' => $doc, 'reason' => $reason, 'post_type' => $type]);
            }
        } elseif ($typeKind !== $kind) {
            if ($typeKind !== null || $this->typeRefusalFor($type, get_post_type_object($type)) === null) {
                throw EngineError::invalidInput("{$doc} is a {$type}; address it as a " . ($typeKind ?? DocumentRef::KIND_POST) . ' document', ['doc' => $doc, 'kind' => $typeKind ?? DocumentRef::KIND_POST]);
            }
            throw self::notFound($doc);
        }

        // Patterns and posts: edit_post on the document; navigation maps every capability to
        // edit_theme_options (wp-includes/post.php create_initial_post_types) (01 §1.2).
        $allowed = $kind === DocumentRef::KIND_NAVIGATION ? current_user_can('edit_theme_options') : current_user_can('edit_post', $mainId);
        if (!$allowed) {
            throw new EngineError(ErrorCodes::GB_FORBIDDEN, ['doc' => $doc, 'capability' => $kind === DocumentRef::KIND_NAVIGATION ? 'edit_theme_options' : 'edit_post']);
        }

        $status = (string) $post->post_status;
        $inDraftModel = in_array($status, self::DRAFT_STATUSES, true);
        $state = $inDraftModel
            ? $this->draftState($mainId, get_current_user_id(), (string) $post->post_modified_gmt)
            : $this->draftState(0, 0, '');
        $hasDraft = $inDraftModel && $state['live'];
        $sourceKind = self::sourceKind($status, $source, $hasDraft);
        $readsDraft = $sourceKind === DocumentRef::SOURCE_DRAFT;
        if ($readsDraft && $state['corrupt'] !== null) {
            throw new EngineError(ErrorCodes::GB_CORRUPT_DATA, ['doc' => $doc, 'what' => 'draft marker', 'reason' => $state['corrupt'], 'post_id' => $state['id']]);
        }

        $builder = $kind === DocumentRef::KIND_POST
            && (get_metadata('post', $mainId, self::ELEMENTOR_META, true) === 'builder' || ($hasDraft && $state['elementor']));
        // gb_convert from elementor still sees the Elementor page (a second conversion of a pending one).
        $isElementor = self::treatAsElementor($builder, $builder && !$allowElementor && \WPOS\GutenbergEngine\Convert\FromElementor::pendingConversion($doc));

        $title = (string) $post->post_title;
        if ($readsDraft && $state['id'] !== null) {
            $autosave = get_post($state['id']);
            $title = $autosave instanceof \WP_Post ? (string) $autosave->post_title : $title;
        }

        return new DocumentRef(
            $doc,
            $kind,
            (string) $mainId,
            $mainId,
            $type,
            $status,
            $title,
            $sourceKind,
            $readsDraft ? $state['id'] : $mainId,
            $hasDraft,
            $inDraftModel && $state['stale'],
            $hasDraft ? DocumentRef::STORAGE_AUTOSAVE : null,
            $state['ours'],
            $readsDraft ? (array) ($state['marker']['pending'] ?? []) : [],
            isElementor: $isElementor,
            lockedBy: $this->lockHolder($mainId),
            editUrl: $this->postEditUrl($kind, $mainId),
            viewUrl: $this->viewUrl($kind, $post),
            draftId: $state['id'],
            slug: (string) $post->post_name,
        );
    }

    /** template: and template_part: documents (01 §1.1, §5.3). */
    private function resolveTemplate(string $doc, string $kind, string $id, string $source): DocumentRef
    {
        $support = self::KIND_SUPPORT[$kind];
        // wp-includes/theme.php wp_is_block_theme(); current_theme_supports() (01 §1.2).
        if (!wp_is_block_theme() && !current_theme_supports($support)) {
            throw new EngineError(ErrorCodes::GB_BLOCK_THEME_REQUIRED, ['kind' => $kind, 'support' => $support, 'doc' => $doc]);
        }
        $type = (string) DocumentRef::postTypeOfKind($kind);
        [$theme, $slug] = explode('//', $id, 2);
        // Decision K: only the active theme's templates are documents (wp-includes/theme.php get_stylesheet()).
        if ($theme !== get_stylesheet()) {
            throw self::notFound($doc, ['reason' => 'inactive_theme']);
        }
        // wp_template / wp_template_part map every capability to edit_theme_options (wp-includes/post.php
        // create_initial_post_types) (01 §1.2).
        if (!current_user_can('edit_theme_options')) {
            throw new EngineError(ErrorCodes::GB_FORBIDDEN, ['doc' => $doc, 'capability' => 'edit_theme_options']);
        }
        // The stored post (auto-draft, draft, publish or trash) for the theme, else the theme file or a
        // plugin registration (wp-includes/block-template-utils.php get_block_template).
        $template = get_block_template($id, $type);
        if (!$template instanceof \WP_Block_Template) {
            throw self::notFound($doc);
        }

        $wpId = (int) ($template->wp_id ?? 0);
        $hasFile = (bool) ($template->has_theme_file ?? false);
        $state = self::templateState($wpId, (string) $template->status, $hasFile);
        $origin = in_array($template->source, ['theme', 'custom', 'plugin'], true) ? (string) $template->source : null;
        $area = $kind === DocumentRef::KIND_TEMPLATE_PART ? (string) ($template->area ?? '') : null;
        $editUrl = admin_url('site-editor.php?postType=' . $type . '&postId=' . rawurlencode($id) . '&canvas=edit');
        $common = [
            'theme' => (string) $template->theme,
            'area' => $area !== '' ? $area : null,
            'hasThemeFile' => $hasFile,
            'editUrl' => $editUrl,
            'viewUrl' => null,
            'slug' => (string) $template->slug,
        ];
        $title = (string) $template->title;

        if ($state === 'file') {
            if ($wpId > 0) {
                // An auto-draft post: the file is what core reads.
                $file = get_block_file_template($id, $type);
                if (!$file instanceof \WP_Block_Template) {
                    throw self::notFound($doc);
                }
                $title = (string) $file->title;
                $origin = (string) $file->source;
            }
            return new DocumentRef($doc, $kind, $id, null, $type, 'publish', $title, DocumentRef::SOURCE_LIVE, null, ...$common, origin: $origin);
        }

        if ($state === 'override') {
            // 01 §5.3: drafted in the override post, shared by all users and never stale; live is the file.
            $marker = $this->markerState($wpId);
            $readsDraft = $source !== DocumentRef::SOURCE_LIVE;
            if ($readsDraft && $marker['corrupt'] !== null) {
                throw new EngineError(ErrorCodes::GB_CORRUPT_DATA, ['doc' => $doc, 'what' => 'draft marker', 'reason' => $marker['corrupt'], 'post_id' => $wpId]);
            }
            if (!$readsDraft) {
                $file = get_block_file_template($id, $type);
                $title = $file instanceof \WP_Block_Template ? (string) $file->title : $title;
            }
            return new DocumentRef(
                $doc,
                $kind,
                $id,
                $wpId,
                $type,
                'publish',
                $title,
                $readsDraft ? DocumentRef::SOURCE_DRAFT : DocumentRef::SOURCE_LIVE,
                $readsDraft ? $wpId : null,
                true,
                false,
                DocumentRef::STORAGE_OVERRIDE,
                $marker['marker'] !== null,
                $readsDraft ? (array) ($marker['marker']['pending'] ?? []) : [],
                ...$common,
                origin: 'theme',
                lockedBy: $this->lockHolder($wpId),
                draftId: $wpId,
            );
        }

        $post = get_post($wpId);
        if (!$post instanceof \WP_Post) {
            throw self::notFound($doc);
        }
        $status = (string) $post->post_status;
        $inDraftModel = $state === 'published';
        $draft = $inDraftModel
            ? $this->draftState($wpId, get_current_user_id(), (string) $post->post_modified_gmt)
            : $this->draftState(0, 0, '');
        $hasDraft = $inDraftModel && $draft['live'];
        $sourceKind = $inDraftModel ? self::sourceKind($status, $source, $hasDraft) : DocumentRef::SOURCE_UNPUBLISHED;
        $readsDraft = $sourceKind === DocumentRef::SOURCE_DRAFT;
        if ($readsDraft && $draft['corrupt'] !== null) {
            throw new EngineError(ErrorCodes::GB_CORRUPT_DATA, ['doc' => $doc, 'what' => 'draft marker', 'reason' => $draft['corrupt'], 'post_id' => $draft['id']]);
        }

        return new DocumentRef(
            $doc,
            $kind,
            $id,
            $wpId,
            $type,
            $status,
            $title,
            $sourceKind,
            $readsDraft ? $draft['id'] : $wpId,
            $hasDraft,
            $inDraftModel && $draft['stale'],
            $hasDraft ? DocumentRef::STORAGE_AUTOSAVE : null,
            $draft['ours'],
            $readsDraft ? (array) ($draft['marker']['pending'] ?? []) : [],
            ...$common,
            origin: $origin,
            lockedBy: $this->lockHolder($wpId),
            draftId: $draft['id'],
        );
    }

    /**
     * The decoded draft marker of a draft post (autosave or override).
     *
     * @return array{marker:?array<string,mixed>,corrupt:?string}
     */
    private function markerState(int $draftId): array
    {
        // get_metadata( 'post', … ), never get_post_meta(), on revision ids (01 §5.1).
        [$marker, $corrupt] = self::decodeMarker(get_metadata('post', $draftId, self::DRAFT_META, true));

        return ['marker' => $marker, 'corrupt' => $corrupt];
    }

    private function postEditUrl(string $kind, int $postId): string
    {
        if ($kind === DocumentRef::KIND_NAVIGATION) {
            return admin_url('site-editor.php?postType=wp_navigation&postId=' . $postId . '&canvas=edit');
        }
        // The block editor screen (wp-admin/post.php), as get_edit_post_link() builds it, without its
        // capability check (the resolver already did it).
        return admin_url('post.php?post=' . $postId . '&action=edit');
    }

    /** Front-end URL of a viewable `post:` document (01 §1.3); null for other kinds. */
    private function viewUrl(string $kind, \WP_Post $post): ?string
    {
        if ($kind !== DocumentRef::KIND_POST || $post->post_status === 'trash' || !is_post_type_viewable($post->post_type)) {
            return null;
        }
        // wp-includes/link-template.php get_permalink().
        $url = get_permalink($post);

        return is_string($url) && $url !== '' ? $url : null;
    }

    /**
     * The user holding the WordPress post lock (`_edit_lock` = "time:user", wp-admin/includes/post.php
     * wp_check_post_lock, window filter wp_check_post_lock_window). The acting user's own lock is reported
     * too; whether it refuses is Concurrency\Locks' decision (04 §9).
     */
    private function lockHolder(int $postId): ?int
    {
        $meta = get_post_meta($postId, '_edit_lock', true);
        if (!is_string($meta) || $meta === '') {
            return null;
        }
        $user = ElementorResolver::parseLock($meta, time(), (int) apply_filters('wp_check_post_lock_window', 150));

        return $user !== null && get_userdata($user) !== false ? $user : null;
    }

    /** @param array<string,mixed> $extra */
    private static function notFound(string $doc, array $extra = []): EngineError
    {
        return new EngineError(ErrorCodes::GB_NOT_FOUND, ['what' => 'Document', 'id' => $doc, 'doc' => $doc] + $extra);
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
