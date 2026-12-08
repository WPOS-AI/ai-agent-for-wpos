<?php
/**
 * Categories, tags, product categories — and menus, which are the reason this
 * file exists.
 *
 * A WordPress menu is not a menu. It is a TERM in the `nav_menu` taxonomy, its
 * entries are posts of type `nav_menu_item`, what each entry points at is in
 * that post's meta as a numeric id, and which menu appears in the header is a
 * theme mod naming the term. Five separate things in four tables, and a
 * transfer that carried only posts brought exactly one of them: a pile of
 * orphan menu-item posts, invisible on the front end, while the destination
 * rendered whatever menu it already had — or, on a fresh install, a header with
 * nothing in it. "The header and footer links did not come across" is that,
 * every time.
 *
 * So terms cross first, before the posts, and their ids are mapped like
 * everything else. Menus then work because all four pieces arrive: the term,
 * the items, the item meta re-pointed through the post map, and the location
 * assignment re-pointed through the term map (see Options::remapThemeMods).
 *
 * @package WPOS
 */

namespace WPOS\Chat\Transfer;

if (!defined('ABSPATH')) {
    exit;
}

class Terms {

    /** Past this a taxonomy is a data set rather than a site's structure, and
     *  the payload it produces is too large to relay in one body. */
    const MAX_TERMS = 5000;

    /**
     * Every term on the site, with its meta and its place in its hierarchy.
     *
     * Ordered by term id so parents tend to arrive before children — not relied
     * on (the import re-points parents in a second pass), but it keeps the
     * common case a single pass.
     *
     * @return array{items:array<int,array>, total:int}
     */
    public static function export(): array {
        $taxonomies = Inventory::taxonomies();
        if (!$taxonomies) {
            return ['items' => [], 'total' => 0];
        }

        $total = (int) wp_count_terms([
            'taxonomy'   => $taxonomies,
            'hide_empty' => false,
        ]);

        $terms = get_terms([
            'taxonomy'   => $taxonomies,
            'hide_empty' => false,
            'number'     => self::MAX_TERMS,
            'orderby'    => 'id',
            'order'      => 'ASC',
        ]);
        if (is_wp_error($terms)) {
            return ['items' => [], 'total' => 0];
        }

        $items = [];
        foreach ((array) $terms as $term) {
            $meta = [];
            foreach ((array) get_term_meta($term->term_id) as $key => $values) {
                // This install's own record of where the term came from.
                if ($key === SourceRef::META_KEY) {
                    continue;
                }
                $meta[$key] = array_map('maybe_unserialize', (array) $values);
            }

            $items[] = [
                'source_id'   => (int) $term->term_id,
                'taxonomy'    => (string) $term->taxonomy,
                'name'        => (string) $term->name,
                'slug'        => (string) $term->slug,
                'description' => (string) $term->description,
                'parent'      => (int) $term->parent,
                'meta'        => $meta,
            ];
        }

        return [
            'items'      => $items,
            'total'      => is_numeric($total) ? (int) $total : count($items),
            'taxonomies' => self::describeTaxonomies($taxonomies),
        ];
    }

    /**
     * Enough of each taxonomy's registration to stand it up on a destination
     * whose plugin has not had its `init` yet — see ensureRegistered().
     *
     * @return array<string,array{object_types:array<int,string>, hierarchical:bool}>
     */
    private static function describeTaxonomies(array $taxonomies): array {
        $out = [];
        foreach ($taxonomies as $tax) {
            $object = get_taxonomy($tax);
            if (!$object) {
                continue;
            }
            $out[(string) $tax] = [
                'object_types' => array_values(array_map('strval', (array) $object->object_type)),
                'hierarchical' => (bool) $object->hierarchical,
            ];
        }
        return $out;
    }

    /**
     * Make every taxonomy (and post type) the payload uses exist in THIS
     * request, before anything is cleared or imported.
     *
     * The plugins that own them were installed and activated a moment ago,
     * inside this same request — their code is loaded, but their `init` has
     * been and gone, so nothing they register exists until the next page load.
     * Every term in a plugin's taxonomy (WooCommerce's product categories, an
     * events plugin's venues) was therefore skipped on the FIRST run and
     * reported as "the plugin is not active here" about a plugin that was — and
     * a second run, with the plugin now booted, imported them. Two runs to get
     * one site.
     *
     * So each missing one is registered for the length of this request, with
     * the object types and hierarchy the SOURCE registered it with, and
     * nothing public: no rewrite, no query var, no UI. The terms and their
     * relationships are rows, and rows are all this needs to write; from the
     * next request on, the plugin registers the real thing over the same name.
     *
     * A source too old to describe its taxonomies is covered by reading the
     * object types off the posts that use them.
     *
     * @return array<int,string> what was registered here.
     */
    public static function ensureRegistered(array $payload): array {
        $registered = [];

        $described = (array) ($payload['terms']['taxonomies'] ?? []);
        $needed    = [];
        foreach ((array) ($payload['terms']['items'] ?? []) as $item) {
            $tax = (string) ($item['taxonomy'] ?? '');
            if ($tax !== '') {
                $needed[$tax] = true;
            }
        }

        /* Object types seen on the posts, for a source that did not describe
           its taxonomies — and to fill in a type a description left out. */
        $seen = [];
        foreach ((array) ($payload['posts'] ?? []) as $post) {
            $type = (string) ($post['type'] ?? '');
            foreach (array_keys((array) ($post['terms'] ?? [])) as $tax) {
                $needed[(string) $tax] = true;
                if ($type !== '') {
                    $seen[(string) $tax][$type] = true;
                }
            }
        }

        /* Post types first, because a taxonomy is registered FOR them. Only a
           type named by the source and missing here; minimal and private for
           the same reason as the taxonomies. */
        $types = array_merge(
            array_map('strval', (array) ($payload['post_types'] ?? [])),
            array_map(static function ($p) { return (string) ($p['type'] ?? ''); }, (array) ($payload['posts'] ?? []))
        );
        foreach (array_unique(array_filter($types)) as $type) {
            if (!post_type_exists($type) && self::nameIsRegistrable($type, 20)) {
                register_post_type($type, [
                    'public'       => false,
                    'show_ui'      => false,
                    'rewrite'      => false,
                    'query_var'    => false,
                    'hierarchical' => false,
                    'supports'     => ['title', 'editor', 'custom-fields'],
                ]);
                $registered[] = 'post_type:' . $type;
            }
        }

        foreach (array_keys($needed) as $tax) {
            $tax = (string) $tax;
            if (taxonomy_exists($tax) || !self::nameIsRegistrable($tax, 32)) {
                continue;
            }
            $objectTypes = array_values(array_unique(array_merge(
                (array) ($described[$tax]['object_types'] ?? []),
                array_keys($seen[$tax] ?? [])
            )));
            register_taxonomy($tax, $objectTypes, [
                'hierarchical' => !empty($described[$tax]['hierarchical']),
                'public'       => false,
                'show_ui'      => false,
                'rewrite'      => false,
                'query_var'    => false,
            ]);
            $registered[] = 'taxonomy:' . $tax;
        }

        return $registered;
    }

    /** A name WordPress will register: its key format, within its length. */
    private static function nameIsRegistrable(string $name, int $maxLength): bool {
        return $name !== '' && strlen($name) <= $maxLength && sanitize_key($name) === $name;
    }

    /**
     * Which terms a post is in, as source term ids per taxonomy.
     *
     * Carried on the post rather than as a separate relationship table: the
     * post is the thing being re-keyed, so keeping its terms beside it means
     * the import never has to hold a second map of source post ids.
     */
    public static function exportForPost(int $postId, string $postType): array {
        $out = [];
        foreach (get_object_taxonomies($postType, 'names') as $tax) {
            if (!in_array($tax, Inventory::taxonomies(), true)) {
                continue;
            }
            $ids = wp_get_object_terms($postId, $tax, ['fields' => 'ids']);
            if (is_wp_error($ids) || !$ids) {
                continue;
            }
            $out[$tax] = array_map('intval', (array) $ids);
        }
        return $out;
    }

    /**
     * Create the payload's terms here, and return source id → local id.
     *
     * Matched by slug within a taxonomy, so a destination that already has
     * "Uncategorized" (every WordPress does) gets its own row updated rather
     * than a second one called `uncategorized-2` — which is what a naive insert
     * produces and what leaves half the posts filed under a category that
     * appears twice in the sidebar.
     *
     * A taxonomy the destination does not have registered is skipped and named.
     * ensureRegistered() runs first and stands up every taxonomy the payload
     * uses, so reaching that branch means a name WordPress itself would refuse
     * to register — not a plugin that merely has not booted yet.
     *
     * A term this install already imported from the SAME source on an earlier
     * run is found by its stamp first (see SourceRef), so a resumed run
     * updates the row it wrote last time rather than guessing by slug.
     *
     * @return array<int,int>
     */
    public static function import(array $payload, array &$result, string $sourceUrl = ''): array {
        $items = $payload['terms']['items'] ?? [];
        if (!is_array($items) || !$items) {
            return [];
        }

        $map     = [];
        $skipped = [];
        $stamped = $sourceUrl !== '' ? self::stampedTerms($sourceUrl) : [];

        foreach ($items as $item) {
            $tax  = (string) ($item['taxonomy'] ?? '');
            $name = (string) ($item['name'] ?? '');
            $slug = (string) ($item['slug'] ?? '');
            if ($tax === '' || $name === '') {
                continue;
            }
            if (!taxonomy_exists($tax)) {
                $skipped[$tax] = ($skipped[$tax] ?? 0) + 1;
                continue;
            }

            $sourceId = (int) ($item['source_id'] ?? 0);
            $existing = null;
            if ($sourceId && isset($stamped[$sourceId])) {
                $candidate = get_term((int) $stamped[$sourceId], $tax);
                if ($candidate instanceof \WP_Term) {
                    $existing = $candidate;
                }
            }
            if (!$existing) {
                $existing = $slug !== '' ? get_term_by('slug', $slug, $tax) : get_term_by('name', $name, $tax);
            }

            if ($existing instanceof \WP_Term) {
                $localId = (int) $existing->term_id;
                wp_update_term($localId, $tax, [
                    'name'        => $name,
                    'description' => (string) ($item['description'] ?? ''),
                ]);
            } else {
                $created = wp_insert_term($name, $tax, [
                    'slug'        => $slug,
                    'description' => (string) ($item['description'] ?? ''),
                ]);
                if (is_wp_error($created)) {
                    /* A slug collision across taxonomies is normal (WordPress
                       shares the `terms` table), and wp_insert_term hands back
                       the existing term id in the error DATA rather than
                       failing outright. Two shapes, both of which WordPress
                       really returns: a bare int for `term_exists`, and an
                       array for the duplicate-slug case. Reading only one of
                       them dropped a category that was sitting right there. */
                    $data = $created->get_error_data();
                    $existingId = is_array($data)
                        ? (int) ($data['term_id'] ?? 0)
                        : (int) $data;
                    if (!$existingId) {
                        $result['errors'][] = sprintf(
                            /* translators: 1: term name, 2: the reason. */
                            __('Term “%1$s” was not created: %2$s.', 'ai-agent-for-wpos'),
                            $name,
                            $created->get_error_message()
                        );
                        continue;
                    }
                    $localId = $existingId;
                } else {
                    $localId = (int) $created['term_id'];
                }
            }

            $map[$sourceId] = $localId;

            foreach (($item['meta'] ?? []) as $key => $values) {
                if ((string) $key === SourceRef::META_KEY) {
                    continue;
                }
                delete_term_meta($localId, (string) $key);
                foreach ((array) $values as $value) {
                    add_term_meta($localId, (string) $key, wp_slash($value));
                }
            }

            if ($sourceId && $sourceUrl !== '') {
                update_term_meta($localId, SourceRef::META_KEY, SourceRef::ref($sourceUrl, $sourceId));
            }
        }

        // Hierarchy second, now that every id is known — a child term can
        // appear before its parent and a source parent id means nothing here.
        foreach ($items as $item) {
            $parent = (int) ($item['parent'] ?? 0);
            $local  = $map[(int) ($item['source_id'] ?? 0)] ?? 0;
            if ($local && $parent && isset($map[$parent])) {
                wp_update_term($local, (string) $item['taxonomy'], ['parent' => $map[$parent]]);
            }
        }

        foreach ($skipped as $tax => $count) {
            $result['errors'][] = sprintf(
                /* translators: 1: number of terms, 2: taxonomy name. */
                __('%1$d terms were skipped: this site has no “%2$s” taxonomy, which means the plugin that provides it is not active here.', 'ai-agent-for-wpos'),
                (int) $count,
                (string) $tax
            );
        }

        return $map;
    }

    /**
     * Terms an earlier run imported from this source: source id → local id.
     * One query for the lot, rather than a meta lookup per arriving term.
     *
     * @return array<int,int>
     */
    public static function stampedTerms(string $sourceUrl): array {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT term_id, meta_value FROM {$wpdb->termmeta} WHERE meta_key = %s AND meta_value LIKE %s",
            SourceRef::META_KEY,
            '%@' . SourceRef::siteHash($sourceUrl)
        ), ARRAY_A);

        $out = [];
        foreach ((array) $rows as $row) {
            $sourceId = SourceRef::sourceIdFor((string) $row['meta_value'], $sourceUrl);
            if ($sourceId) {
                $out[$sourceId] = (int) $row['term_id'];
            }
        }
        return $out;
    }

    /**
     * File one imported post under the terms it had on the source.
     *
     * Run per post, after the post exists. `wp_set_object_terms` with append =
     * false is deliberate: a post matched to an existing local one must end up
     * in the SOURCE's categories, not in the union of both sites' ideas of it.
     *
     * @param array<int,int> $termMap source term id → local term id
     */
    public static function assign(int $postId, array $terms, array $termMap): void {
        foreach ((array) $terms as $tax => $sourceIds) {
            $tax = (string) $tax;
            if (!taxonomy_exists($tax)) {
                continue;
            }
            $local = [];
            foreach ((array) $sourceIds as $sourceId) {
                $mapped = $termMap[(int) $sourceId] ?? 0;
                if ($mapped) {
                    $local[] = (int) $mapped;
                }
            }
            if ($local) {
                wp_set_object_terms($postId, $local, $tax, false);
            }
        }
    }

    /**
     * Remove the destination's own terms before the source's land.
     *
     * Same replace-not-merge rule as the posts, and the same narrow scope: the
     * default category is left (WordPress refuses to delete it and would leave
     * every uncategorised post pointing at nothing) and so is any taxonomy the
     * payload does not carry, because clearing a taxonomy the import has
     * nothing to refill is deleting rows for the sake of it.
     */
    public static function clear(array $payload, array $keep = []): int {
        $items = $payload['terms']['items'] ?? [];
        if (!is_array($items) || !$items) {
            return 0;
        }

        $incoming = array_values(array_unique(array_filter(array_map(
            static function ($item) { return (string) ($item['taxonomy'] ?? ''); },
            $items
        ))));
        $incoming = array_values(array_filter($incoming, 'taxonomy_exists'));
        if (!$incoming) {
            return 0;
        }

        $default = (int) get_option('default_category');
        $removed = 0;
        // Terms an interrupted earlier attempt at this migration already wrote.
        $keep    = array_flip(array_map('intval', $keep));

        $terms = get_terms(['taxonomy' => $incoming, 'hide_empty' => false, 'fields' => 'all']);
        foreach ((is_wp_error($terms) ? [] : (array) $terms) as $term) {
            if ((int) $term->term_id === $default || isset($keep[(int) $term->term_id])) {
                continue;
            }
            if (wp_delete_term((int) $term->term_id, (string) $term->taxonomy)) {
                $removed++;
            }
        }

        return $removed;
    }
}
