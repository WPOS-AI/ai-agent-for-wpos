<?php
/**
 * el_documents: list Elementor documents with their versions and draft
 * state (03 §1; contracts/tools/el_documents.json). Read shapes never
 * include other users' autosaves (06 §6).
 *
 * A document is a post in Elementor builder mode (`_elementor_edit_mode` =
 * builder, core/base/document.php BUILT_WITH_ELEMENTOR_META_KEY, Elementor
 * 4.3.5) of a post type Elementor supports, or a library template. The
 * Elementor kit is not a document here (Document::UNEDITABLE_WITH_ELEMENTOR_TYPES).
 *
 * `type` (the spec names the values, not their meaning; reported):
 * - page: post type `page`;
 * - post: any other Elementor-supported post type except the library;
 * - template: `elementor_library` whose template type is not a theme part;
 * - part: `elementor_library` whose template type is a Pro theme document
 *   (header, footer, single, archive, popup, loop-item, …);
 * - any: all of them.
 *
 * Each row is resolved exactly as el_get resolves it (source auto, so the
 * acting user's own draft only), so `versions`, `base_hash` and the draft
 * flags are the ones el_get would report. Posts the acting user cannot
 * edit are left out and not counted. `version` is filtered on the resolved
 * tree, so with it (or when the user cannot edit every listed post) the
 * candidate ids are filtered before paging; otherwise WP_Query pages and
 * `total` is its found_posts: an upper bound, since a post row() drops
 * (a filtered edit_post meta cap answering no, no Elementor document)
 * is still counted and leaves its page short. `total` is exact on the
 * filtered paths.
 *
 * @package WPOS\ElementorEngine\Document
 */

namespace WPOS\ElementorEngine\Document;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\EngineError;

final class Listing
{
    /** core/base/document.php BUILT_WITH_ELEMENTOR_META_KEY (Elementor 4.3.5). */
    public const EDIT_MODE_META = '_elementor_edit_mode';

    /** core/base/document.php TYPE_META_KEY (Elementor 4.3.5). */
    public const TYPE_META = '_elementor_template_type';

    /** includes/template-library/sources/local.php Source_Local::CPT (Elementor 4.3.5). */
    public const LIBRARY = 'elementor_library';

    /** core/base/document.php UNEDITABLE_WITH_ELEMENTOR_TYPES (Elementor 4.3.5). */
    public const EXCLUDED_TYPES = ['kit'];

    /**
     * Theme document types of Elementor Pro 4.3.2 (modules/theme-builder/documents/*,
     * popup/document.php, loop-builder/documents/loop.php, woocommerce/documents/*),
     * used when Pro is not loaded to classify parts still stored on the site.
     */
    public const KNOWN_PART_TYPES = [
        'header', 'footer', 'single', 'single-post', 'single-page', 'archive', 'search-results',
        'error-404', 'product', 'product-archive', 'popup', 'loop-item',
    ];

    /**
     * Saved sections are library templates to the person, although Pro makes
     * 'section' a Theme_Section_Document (modules/theme-builder/documents/section.php, Pro 4.3.2).
     */
    public const NOT_PARTS = ['section'];

    /** Pro's base class of theme documents (modules/theme-builder/documents/theme-document.php, Pro 4.3.2). */
    private const THEME_DOCUMENT = '\\ElementorPro\\Modules\\ThemeBuilder\\Documents\\Theme_Document';

    public function __construct(
        private readonly DocumentResolver $documents = new DocumentResolver(),
        private readonly NodeVersions $versions = new NodeVersions(),
    ) {
    }

    /**
     * @param array<string,mixed> $input validated el_documents input (search, type, version, status, page, per_page)
     * @return array<string,mixed> el_documents output_schema
     *
     * @see spec/elementor-engine/03-operations.md §1
     */
    public function list(array $input): array
    {
        $type = (string) ($input['type'] ?? 'any');
        $page = max(1, (int) ($input['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($input['per_page'] ?? 20)));
        $version = isset($input['version']) ? (int) $input['version'] : null;

        $postTypes = self::postTypesFor($type, self::supportedPostTypes());
        if ($postTypes === []) {
            return ['documents' => [], 'total' => 0];
        }
        $args = self::queryArgs($input, $postTypes, self::partTypes());

        $filterRows = $version !== null || !self::canEditAll($postTypes);
        if (!$filterRows) {
            // `total` over-counts when row() drops a post (see the class comment).
            $query = new \WP_Query($args + ['posts_per_page' => $perPage, 'paged' => $page, 'fields' => 'ids']);
            $documents = [];
            foreach ($query->posts as $id) {
                $row = $this->row((int) $id);
                if ($row !== null) {
                    $documents[] = $row;
                }
            }
            return ['documents' => $documents, 'total' => (int) $query->found_posts];
        }

        $query = new \WP_Query($args + ['posts_per_page' => -1, 'no_found_rows' => true, 'fields' => 'ids']);
        $ids = array_map('intval', $query->posts);
        if ($version === null) {
            // Only the edit check: cheap, then page, then read the page's documents.
            $ids = array_values(array_filter($ids, static fn (int $id): bool => current_user_can('edit_post', $id)));
            $documents = [];
            foreach (self::page($ids, $page, $perPage) as $id) {
                $row = $this->row($id);
                if ($row !== null) {
                    $documents[] = $row;
                }
            }
            return ['documents' => $documents, 'total' => count($ids)];
        }

        $rows = [];
        foreach ($ids as $id) {
            if (!current_user_can('edit_post', $id)) {
                continue;
            }
            $row = $this->row($id);
            if ($row !== null && in_array($version, $row['versions'], true)) {
                $rows[] = $row;
            }
        }
        return ['documents' => self::page($rows, $page, $perPage), 'total' => count($rows)];
    }

    // -----------------------------------------------------------------
    // Pure helpers
    // -----------------------------------------------------------------

    /**
     * Post types to query for a `type`.
     *
     * @param list<string> $supported post types with Elementor support
     * @return list<string>
     */
    public static function postTypesFor(string $type, array $supported): array
    {
        $supported = array_values(array_unique(array_filter($supported, static fn ($t): bool => is_string($t) && $t !== '')));
        switch ($type) {
            case 'page':
                return in_array('page', $supported, true) ? ['page'] : [];
            case 'post':
                return array_values(array_diff($supported, ['page', self::LIBRARY]));
            case 'template':
            case 'part':
                return [self::LIBRARY];
            default:
                return array_values(array_unique(array_merge($supported, [self::LIBRARY])));
        }
    }

    /**
     * WP_Query arguments for the input, without paging.
     *
     * @param array<string,mixed> $input
     * @param list<string> $postTypes
     * @param list<string> $partTypes
     * @return array<string,mixed>
     */
    public static function queryArgs(array $input, array $postTypes, array $partTypes): array
    {
        $type = (string) ($input['type'] ?? 'any');
        $meta = [
            'relation' => 'AND',
            ['key' => self::EDIT_MODE_META, 'value' => 'builder'],
        ];
        if ($type === 'part') {
            $meta[] = ['key' => self::TYPE_META, 'value' => array_values($partTypes), 'compare' => 'IN'];
        } elseif ($type === 'template') {
            $meta[] = ['key' => self::TYPE_META, 'value' => array_values(array_merge($partTypes, self::EXCLUDED_TYPES)), 'compare' => 'NOT IN'];
        } else {
            $meta[] = [
                'relation' => 'OR',
                ['key' => self::TYPE_META, 'compare' => 'NOT EXISTS'],
                ['key' => self::TYPE_META, 'value' => self::EXCLUDED_TYPES, 'compare' => 'NOT IN'],
            ];
        }

        $args = [
            'post_type' => array_values($postTypes),
            'post_status' => self::statuses((string) ($input['status'] ?? 'any')),
            'meta_query' => $meta, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the builder flag is meta.
            'orderby' => ['modified' => 'DESC', 'ID' => 'DESC'],
            'ignore_sticky_posts' => true,
            'suppress_filters' => false,
        ];
        $search = trim((string) ($input['search'] ?? ''));
        if ($search !== '') {
            $args['s'] = $search;
        }
        return $args;
    }

    /**
     * `status` → post_status: "any" (WordPress's any: every status except
     * trash and auto-draft), else one or more comma-separated statuses.
     *
     * @return string|list<string>
     */
    public static function statuses(string $status)
    {
        $list = array_values(array_filter(array_map('trim', explode(',', $status)), static fn (string $s): bool => $s !== ''));
        if ($list === [] || in_array('any', $list, true)) {
            return 'any';
        }
        // Autosaves and revisions are never documents (01 §1).
        $list = array_values(array_diff($list, ['inherit', 'auto-draft']));
        return $list === [] ? ['__none__'] : $list;
    }

    /**
     * One page of a list.
     *
     * @template T
     * @param list<T> $items
     * @return list<T>
     */
    public static function page(array $items, int $page, int $perPage): array
    {
        return array_slice(array_values($items), (max(1, $page) - 1) * $perPage, $perPage);
    }

    /**
     * Theme-part template types: Pro's registered Theme_Document subclasses
     * plus the known list.
     *
     * @param array<string,string> $typeClasses document type => class (documents manager)
     * @return list<string>
     */
    public static function partTypesOf(array $typeClasses, ?string $themeDocument): array
    {
        $out = self::KNOWN_PART_TYPES;
        if ($themeDocument !== null) {
            foreach ($typeClasses as $type => $class) {
                if (is_string($class) && class_exists($class) && is_a($class, ltrim($themeDocument, '\\'), true)) {
                    $out[] = (string) $type;
                }
            }
        }
        return array_values(array_diff(array_unique($out), self::NOT_PARTS));
    }

    // -----------------------------------------------------------------

    /**
     * One document row (common.json document), or null when it cannot be
     * read as a document by the acting user.
     *
     * @return array<string,mixed>|null
     */
    private function row(int $id): ?array
    {
        try {
            $doc = $this->documents->resolve($id, DocumentResolver::INTENT_READ, 'auto');
        } catch (EngineError $e) {
            if (in_array($e->errorCode(), ['el_forbidden', 'el_not_found', 'el_not_elementor'], true)) {
                return null;
            }
            throw $e;
        }
        if (!$doc->isElementor) {
            return null;
        }
        // A corrupt document is still listed, with element_count 0 (01 §1): read as empty, never written.
        $tree = $this->documents->elements($doc, true);
        return ReadShapes::documentFields(
            $doc,
            $this->documents->baseHash($doc),
            $this->versions->versions($tree),
            ReadShapes::countNodes($tree)
        );
    }

    /**
     * Post types Elementor edits: those with `elementor` support (includes/plugin.php
     * add_cpt_support, Elementor 4.3.5) plus the library.
     *
     * @return list<string>
     */
    private static function supportedPostTypes(): array
    {
        $types = function_exists('get_post_types_by_support') ? array_values(get_post_types_by_support('elementor')) : [];
        if ($types === []) {
            // includes/plugin.php ELEMENTOR_DEFAULT_POST_TYPES (Elementor 4.3.5).
            $types = ['page', 'post'];
        }
        return array_values(array_unique(array_merge($types, [self::LIBRARY])));
    }

    /** @return list<string> */
    private static function partTypes(): array
    {
        $classes = [];
        if (class_exists('\\Elementor\\Plugin') && isset(\Elementor\Plugin::$instance->documents)) {
            // core/documents-manager.php get_document_types(): type => class (Elementor 4.3.5).
            $classes = (array) \Elementor\Plugin::$instance->documents->get_document_types();
        }
        return self::partTypesOf($classes, class_exists(self::THEME_DOCUMENT) ? self::THEME_DOCUMENT : null);
    }

    /**
     * Whether the acting user can edit every post WP_Query may return for
     * these types (others', published and private ones), so no row needs
     * its own edit check before paging.
     *
     * @param list<string> $postTypes
     */
    private static function canEditAll(array $postTypes): bool
    {
        foreach ($postTypes as $pt) {
            $object = get_post_type_object($pt);
            if ($object === null) {
                continue;
            }
            foreach (['edit_posts', 'edit_others_posts', 'edit_published_posts', 'edit_private_posts'] as $cap) {
                $name = $object->cap->{$cap} ?? null;
                if (is_string($name) && !current_user_can($name)) {
                    return false;
                }
            }
        }
        return true;
    }
}
