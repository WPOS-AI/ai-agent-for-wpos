<?php
/**
 * A resolved Gutenberg document: which kind, which post (if any), which
 * source, and the acting user's draft state, as DocumentResolver found them
 * (01 §1, §5). Immutable; a write re-resolves under the mutex and gets a new
 * one.
 *
 * The pure reference helpers (parse(), isReference(), format()) are built:
 * every door and component uses them to read a `doc` string
 * ("<kind>:<id>", common.json doc_ref).
 *
 * @package WPOS\GutenbergEngine\Document
 */

namespace WPOS\GutenbergEngine\Document;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\EngineError;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class DocumentRef
{
    public const KIND_POST = 'post';
    public const KIND_TEMPLATE = 'template';
    public const KIND_TEMPLATE_PART = 'template_part';
    public const KIND_PATTERN = 'pattern';
    public const KIND_NAVIGATION = 'navigation';

    /** The five kinds (01 §1.1). */
    public const KINDS = [self::KIND_POST, self::KIND_TEMPLATE, self::KIND_TEMPLATE_PART, self::KIND_PATTERN, self::KIND_NAVIGATION];

    /** The post type behind every kind but post (01 §1.1). */
    public const KIND_POST_TYPES = [
        self::KIND_TEMPLATE => 'wp_template',
        self::KIND_TEMPLATE_PART => 'wp_template_part',
        self::KIND_PATTERN => 'wp_block',
        self::KIND_NAVIGATION => 'wp_navigation',
    ];

    public const SOURCE_DRAFT = 'draft';
    public const SOURCE_LIVE = 'live';
    public const SOURCE_UNPUBLISHED = 'unpublished';

    public const STORAGE_AUTOSAVE = 'autosave';
    public const STORAGE_OVERRIDE = 'override';

    /** common.json doc_ref pattern. */
    public const PATTERN = '~^((post|pattern|navigation):[1-9][0-9]*|(template|template_part):[^/\s]+//[^/\s]+)$~';

    /**
     * @param string $doc the reference, "<kind>:<id>"
     * @param string $kind one of KINDS
     * @param string $id post id as a string, or "theme//slug"
     * @param int|null $postId the main post; null for a template or part that exists only as a theme file
     * @param string $source draft | live | unpublished (01 §5.1)
     * @param int|null $targetId the post the source points at: the acting user's autosave or the override draft for draft, else postId
     * @param string|null $draftStorage autosave | override when there is a draft (01 §5.3)
     * @param array<string,mixed> $pendingSettings 01 §5.5
     * @param string|null $origin templates and parts: theme | custom | plugin
     * @param int|null $draftId the acting user's autosave or the override draft, also when it is stale (writers adopt or reset it); null when there is none
     * @param string|null $slug post_name of the main post, or a template's slug
     */
    public function __construct(
        public readonly string $doc,
        public readonly string $kind,
        public readonly string $id,
        public readonly ?int $postId,
        public readonly string $postType,
        public readonly string $status,
        public readonly string $title,
        public readonly string $source,
        public readonly ?int $targetId,
        public readonly bool $hasDraft = false,
        public readonly bool $staleDraft = false,
        public readonly ?string $draftStorage = null,
        public readonly bool $draftIsOurs = false,
        public readonly array $pendingSettings = [],
        public readonly ?string $theme = null,
        public readonly ?string $area = null,
        public readonly ?string $origin = null,
        public readonly ?bool $hasThemeFile = null,
        public readonly bool $isElementor = false,
        public readonly ?int $lockedBy = null,
        public readonly ?string $editUrl = null,
        public readonly ?string $viewUrl = null,
        public readonly ?int $draftId = null,
        public readonly ?string $slug = null,
    ) {
    }

    /** True when $doc is a well-formed reference (common.json doc_ref). */
    public static function isReference(string $doc): bool
    {
        return strlen($doc) <= 200 && preg_match(self::PATTERN, $doc) === 1;
    }

    /**
     * Split a reference into kind and id.
     *
     * @return array{kind:string,id:string}
     * @throws EngineError gb_invalid_input for a malformed reference
     */
    public static function parse(string $doc): array
    {
        if (!self::isReference($doc)) {
            throw EngineError::invalidInput("doc \"{$doc}\" is not a document reference (post:12, template:theme//slug, ...)", ['doc' => $doc]);
        }
        $at = strpos($doc, ':');
        return ['kind' => substr($doc, 0, $at), 'id' => substr($doc, $at + 1)];
    }

    /** The reference of a kind and id. */
    public static function format(string $kind, string $id): string
    {
        return $kind . ':' . $id;
    }

    /** The WordPress post type of a kind other than post (01 §1.1); null for post. */
    public static function postTypeOfKind(string $kind): ?string
    {
        return self::KIND_POST_TYPES[$kind] ?? null;
    }

    /** The kind whose documents a post type holds when it is not post (wp_block → pattern, ...), else null. */
    public static function kindOfPostType(string $postType): ?string
    {
        $kind = array_search($postType, self::KIND_POST_TYPES, true);

        return is_string($kind) ? $kind : null;
    }

    /** True when the source is the theme file of a template or part (no post holds it). */
    public function readsThemeFile(): bool
    {
        return $this->isTemplateKind() && $this->targetId === null;
    }

    /** Templates and template parts (identified by theme//slug). */
    public function isTemplateKind(): bool
    {
        return $this->kind === self::KIND_TEMPLATE || $this->kind === self::KIND_TEMPLATE_PART;
    }

    /**
     * The integer key of the shared mutex, post locks and undo (04 §11.1):
     * the main post, else Mutex::NO_POST for a theme-file template.
     */
    public function lockKey(): int
    {
        return $this->postId ?? 0;
    }

    /**
     * The fields of common.json `document` this object knows; readers add
     * base_hash and counts.
     *
     * @return array<string,mixed>
     */
    public function toArray(): array
    {
        $out = [
            'doc' => $this->doc,
            'kind' => $this->kind,
            'title' => $this->title,
            'post_id' => $this->postId,
            'post_type' => $this->postType,
            'status' => $this->status,
            'source' => $this->source,
            'has_draft' => $this->hasDraft,
            'stale_draft' => $this->staleDraft,
            'draft_storage' => $this->draftStorage,
            'locked_by' => $this->lockedBy,
        ];
        if ($this->isTemplateKind()) {
            $out += ['theme' => $this->theme, 'area' => $this->area, 'origin' => $this->origin, 'has_theme_file' => $this->hasThemeFile];
        }
        if ($this->pendingSettings !== []) {
            $out['pending_settings'] = $this->pendingSettings;
        }
        $out['edit_url'] = $this->editUrl;
        $out['view_url'] = $this->viewUrl;
        // Nullable in common.json document: post_id, locked_by, draft_storage, origin, view_url.
        $nullable = ['post_id', 'locked_by', 'draft_storage', 'origin', 'view_url'];
        return array_filter($out, static fn ($v, string $k): bool => $v !== null || in_array($k, $nullable, true), ARRAY_FILTER_USE_BOTH);
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
