<?php
/**
 * gb_documents: documents of every kind for the acting user (03 §1.2).
 *
 * - post rows: every block-editable type (DocumentResolver::postTypes(), 01 §1.1) unless post_type
 *   narrows them (post_type implies post rows only); patterns (wp_block) and navigation (wp_navigation)
 *   the same way, from WP_Query.
 * - templates and parts: get_block_templates() for the active theme (theme files and stored posts),
 *   plus every draft template post of that theme (the engine's override drafts and custom drafts, which
 *   get_block_templates() leaves out because it queries only publish); one row per theme//slug. Left out
 *   on a theme without block templates (kind any); asked for explicitly, that is gb_block_theme_required.
 * - status: WordPress statuses, a comma-separated list, or any; the default is every status but trash and
 *   auto-draft (WP_Query's "any"). Revisions and autosaves are never documents.
 * - Rows the acting user cannot edit are left out; has_draft keeps rows with (true) or without (false) a
 *   live draft of the acting user or an override draft.
 *
 * Filtering happens in PHP over the candidate ids, so total is always exact (03 §1.2). Each row on the
 * page is resolved by DocumentResolver exactly as gb_get would (source auto); a row whose draft marker is
 * corrupt is listed with its live source rather than hidden.
 *
 * Order: kind (post, template, template_part, pattern, navigation), then the last change first for posts,
 * the slug for templates and parts.
 *
 * Owner: GB-READ. Spec: 03 §1.2.
 *
 * @package WPOS\GutenbergEngine\Document
 */

namespace WPOS\GutenbergEngine\Document;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\EngineError;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Listing
{
    private DocumentResolver $resolver;
    private Sources $sources;

    public function __construct(?DocumentResolver $resolver = null, ?Sources $sources = null)
    {
        $this->resolver = $resolver ?? new DocumentResolver();
        $this->sources = $sources ?? new Sources();
    }

    /**
     * The gb_documents result.
     *
     * @param array<string,mixed> $in contract-valid input
     * @return array{documents:list<array<string,mixed>>,total:int,page:int}
     */
    public function list(array $in): array
    {
        $kind = (string) ($in['kind'] ?? 'any');
        $postType = isset($in['post_type']) ? (string) $in['post_type'] : null;
        $page = max(1, (int) ($in['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($in['per_page'] ?? 20)));
        $search = isset($in['search']) ? trim((string) $in['search']) : '';
        $hasDraft = array_key_exists('has_draft', $in) ? (bool) $in['has_draft'] : null;
        $statuses = self::statuses(isset($in['status']) ? (string) $in['status'] : null, array_keys(get_post_stati()));

        if ($postType !== null) {
            if ($kind !== 'any' && $kind !== DocumentRef::KIND_POST) {
                throw EngineError::invalidInput("post_type narrows post documents; it cannot be combined with kind \"{$kind}\"", ['post_type' => $postType, 'kind' => $kind]);
            }
            if (!in_array($postType, $this->resolver->postTypes(), true)) {
                throw EngineError::invalidInput("post type \"{$postType}\" does not hold block documents", ['post_type' => $postType]);
            }
            $kind = DocumentRef::KIND_POST;
        }

        $kinds = $kind === 'any' ? DocumentRef::KINDS : [$kind];
        $drafts = $hasDraft !== null ? $this->liveDraftParents() : [];
        $rows = [];
        foreach ($kinds as $k) {
            if (isset(DocumentResolver::KIND_SUPPORT[$k])) {
                foreach ($this->templateRows($k, $kind !== 'any', $statuses, $search, $hasDraft) as $ref) {
                    $rows[] = $ref;
                }
                continue;
            }
            $types = $k === DocumentRef::KIND_POST
                ? ($postType !== null ? [$postType] : $this->resolver->postTypes())
                : [(string) DocumentRef::postTypeOfKind($k)];
            foreach ($this->postIds($k, $types, $statuses, $search) as $id) {
                if ($hasDraft !== null && isset($drafts[$id]) !== $hasDraft) {
                    continue;
                }
                $rows[] = DocumentRef::format($k, (string) $id);
            }
        }

        $total = count($rows);
        $documents = [];
        foreach (array_slice($rows, ($page - 1) * $perPage, $perPage) as $row) {
            $ref = $row instanceof DocumentRef ? $row : $this->resolveRow($row);
            if ($ref !== null) {
                $documents[] = $ref->toArray() + ['base_hash' => $this->sources->baseHash($ref)];
            }
        }

        return ['documents' => $documents, 'total' => $total, 'page' => $page];
    }

    /**
     * The status filter: null for the default (every status but trash and auto-draft), else the named
     * statuses. "any" means every registered status but auto-draft, trash included.
     *
     * @param list<string> $registered get_post_stati() names
     * @return list<string>
     * @throws EngineError gb_invalid_input for an unknown status
     */
    public static function statuses(?string $status, array $registered): array
    {
        $status = $status !== null ? trim($status) : '';
        if ($status === '') {
            return array_values(array_diff($registered, ['trash', 'auto-draft', 'inherit']));
        }
        if ($status === 'any') {
            return array_values(array_diff($registered, ['auto-draft', 'inherit']));
        }
        $out = [];
        foreach (explode(',', $status) as $one) {
            $one = trim($one);
            if ($one === '') {
                continue;
            }
            if (!in_array($one, $registered, true) || in_array($one, ['auto-draft', 'inherit'], true)) {
                throw EngineError::invalidInput("unknown status \"{$one}\"", ['status' => $one]);
            }
            $out[] = $one;
        }
        if ($out === []) {
            throw EngineError::invalidInput('status names no status', ['status' => $status]);
        }

        return array_values(array_unique($out));
    }

    /** True when a template row passes the search (title, slug, case-insensitive). */
    public static function matchesSearch(string $search, string ...$fields): bool
    {
        if ($search === '') {
            return true;
        }
        foreach ($fields as $f) {
            if (mb_stripos($f, $search) !== false) {
                return true;
            }
        }

        return false;
    }

    // ------------------------------------------------------------------

    private function resolveRow(string $doc): ?DocumentRef
    {
        try {
            return $this->resolver->resolve($doc, DocumentResolver::INTENT_READ, 'auto');
        } catch (EngineError $e) {
            if ($e->errorCode() === ErrorCodes::GB_CORRUPT_DATA) {
                // A listing does not write what it read: show the live source.
                return $this->resolver->resolve($doc, DocumentResolver::INTENT_READ, DocumentRef::SOURCE_LIVE);
            }
            if (in_array($e->errorCode(), [ErrorCodes::GB_NOT_FOUND, ErrorCodes::GB_FORBIDDEN, ErrorCodes::GB_NOT_EDITABLE], true)) {
                return null;
            }
            throw $e;
        }
    }

    /**
     * Ids of the post-backed documents of one kind the acting user can edit, newest change first.
     *
     * @param list<string> $types
     * @param list<string> $statuses
     * @return list<int>
     */
    private function postIds(string $kind, array $types, array $statuses, string $search): array
    {
        if ($types === [] || $statuses === []) {
            return [];
        }
        if ($kind === DocumentRef::KIND_NAVIGATION && !current_user_can('edit_theme_options')) {
            return [];
        }
        $args = [
            'post_type' => $types,
            'post_status' => $statuses,
            'posts_per_page' => -1,
            'fields' => 'ids',
            'orderby' => ['modified' => 'DESC', 'ID' => 'DESC'],
            'no_found_rows' => true,
            'ignore_sticky_posts' => true,
            'suppress_filters' => false,
        ];
        if ($search !== '') {
            $args['s'] = $search;
        }
        // wp-includes/class-wp-query.php.
        $ids = array_map('intval', (new \WP_Query($args))->posts);
        if ($ids === [] || $kind === DocumentRef::KIND_NAVIGATION) {
            return $ids;
        }
        // edit_post per row, unless the user may edit every post of each type in every state.
        $everything = true;
        foreach ($types as $type) {
            $caps = get_post_type_object($type)->cap ?? null;
            foreach (['edit_others_posts', 'edit_published_posts', 'edit_private_posts'] as $cap) {
                if ($caps === null || !current_user_can($caps->{$cap} ?? $cap)) {
                    $everything = false;
                }
            }
        }
        if ($everything) {
            return $ids;
        }
        _prime_post_caches($ids, false, false);

        return array_values(array_filter($ids, static fn (int $id): bool => current_user_can('edit_post', $id)));
    }

    /**
     * Template or part rows, resolved (there are few, and status and draft state need the resolution).
     *
     * @param list<string> $statuses
     * @return list<DocumentRef>
     */
    private function templateRows(string $kind, bool $explicit, array $statuses, string $search, ?bool $hasDraft): array
    {
        $support = DocumentResolver::KIND_SUPPORT[$kind];
        if (!wp_is_block_theme() && !current_theme_supports($support)) {
            if ($explicit) {
                throw new EngineError(ErrorCodes::GB_BLOCK_THEME_REQUIRED, ['kind' => $kind, 'support' => $support]);
            }
            return [];
        }
        if (!current_user_can('edit_theme_options')) {
            return [];
        }
        $type = (string) DocumentRef::postTypeOfKind($kind);
        $theme = get_stylesheet();
        $ids = [];
        // Theme files and published stored templates of the active theme (wp-includes/block-template-utils.php).
        foreach (get_block_templates([], $type) as $template) {
            if ($template instanceof \WP_Block_Template && $template->theme === $theme) {
                $ids[$template->id] = true;
            }
        }
        // Draft posts of the theme: override drafts and custom drafts (01 §5.3).
        $drafts = new \WP_Query([
            'post_type' => $type,
            'post_status' => ['draft', 'trash', 'private', 'pending', 'future'],
            'posts_per_page' => -1,
            'no_found_rows' => true,
            'tax_query' => [['taxonomy' => 'wp_theme', 'field' => 'name', 'terms' => $theme]],
        ]);
        foreach ($drafts->posts as $post) {
            $ids[$theme . '//' . $post->post_name] = true;
        }
        ksort($ids);

        $out = [];
        foreach (array_keys($ids) as $id) {
            $ref = $this->resolveRow(DocumentRef::format($kind, (string) $id));
            if ($ref === null || !in_array($ref->status, $statuses, true)) {
                continue;
            }
            if ($hasDraft !== null && $ref->hasDraft !== $hasDraft) {
                continue;
            }
            if (!self::matchesSearch($search, $ref->title, (string) $ref->slug)) {
                continue;
            }
            $out[] = $ref;
        }

        return $out;
    }

    /**
     * Main post ids with a live draft of the acting user: an autosave newer than its published or private
     * parent (01 §5.4), in one query instead of one wp_get_post_autosave() per row.
     *
     * @return array<int,true>
     */
    private function liveDraftParents(): array
    {
        $user = get_current_user_id();
        if ($user <= 0) {
            return [];
        }
        global $wpdb;
        // Autosaves are revisions named "<parent>-autosave-v1" (wp-includes/revision.php _wp_put_post_revision).
        $rows = $wpdb->get_col($wpdb->prepare(
            "SELECT r.post_parent FROM {$wpdb->posts} r INNER JOIN {$wpdb->posts} p ON p.ID = r.post_parent
             WHERE r.post_type = 'revision' AND r.post_status = 'inherit' AND r.post_author = %d
               AND r.post_name = CONCAT(r.post_parent, '-autosave-v1')
               AND p.post_status IN ('publish', 'private') AND r.post_modified_gmt > p.post_modified_gmt",
            $user
        ));
        $out = [];
        foreach ((array) $rows as $id) {
            $out[(int) $id] = true;
        }

        return $out;
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
