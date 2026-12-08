<?php
/**
 * The datasource_* block attributes: what a block may ask its data source for.
 *
 * A widget with a data source and `allow_dynamic` lets the block override a
 * handful of query fields per instance. Those values come from the block's
 * comment JSON in post_content (anyone who can save a post writes that JSON) or
 * from the /gutenberg/render request body, so they are untrusted input to a
 * WP_Query. Two jobs live here so the frontend renderer
 * (GutenbergRegistry::renderBlock) and the editor preview
 * (GutenbergEndpoints::renderWidget) apply exactly the same rules:
 *
 *  - schema(): the attributes the block DECLARES, so WordPress's own attribute
 *    validation drops wrongly-typed or out-of-range values before a render
 *    callback ever sees them. Undeclared attributes are not filtered at all.
 *  - fromAttributes(): the validated overrides to merge into the data-source
 *    config. Never trust the schema alone (the render endpoint takes a raw
 *    JSON object that never passed through block attribute validation).
 *
 * @package WPOS\Gutenberg
 */

namespace WPOS\Gutenberg;

defined('ABSPATH') || exit;

final class DatasourceAttributes
{
    /** The query fields a block may override, in the order they are merged. */
    public const FIELDS = ['posts_per_page', 'post_type', 'category', 'tag', 'orderby', 'order'];

    /** Upper bound for datasource_posts_per_page; a block cannot ask for the whole table. */
    public const MAX_POSTS_PER_PAGE = 50;

    /** Longest accepted category / tag list. */
    private const MAX_TERM_LENGTH = 200;

    /** orderby values a block may pick. No meta_value*, no relevance, no post__in. */
    private const ORDERBY = ['date', 'title', 'modified', 'menu_order', 'rand', 'ID', 'name', 'comment_count', 'author'];

    /**
     * Block attribute schema for the datasource_* attributes.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function schema(): array
    {
        return [
            'datasource_posts_per_page' => [
                'type' => 'integer',
                'minimum' => 1,
                'maximum' => self::MAX_POSTS_PER_PAGE,
            ],
            'datasource_post_type' => ['type' => 'string', 'maxLength' => 64],
            'datasource_category' => ['type' => 'string', 'maxLength' => self::MAX_TERM_LENGTH],
            'datasource_tag' => ['type' => 'string', 'maxLength' => self::MAX_TERM_LENGTH],
            'datasource_orderby' => ['type' => 'string', 'enum' => self::ORDERBY],
            'datasource_order' => ['type' => 'string', 'enum' => ['ASC', 'DESC']],
        ];
    }

    /**
     * Post types a block may query: the public ones, minus attachments.
     * Unregistered, private and internal types (shop_order, revision, ...) are
     * never queryable from a block attribute.
     *
     * @return string[]
     */
    public static function allowedPostTypes(): array
    {
        $types = array_values(array_diff(
            (array) get_post_types(['public' => true], 'names'),
            ['attachment']
        ));

        /**
         * Filter the post types a Gutenberg block's datasource_post_type may select.
         *
         * @param string[] $types
         */
        $filtered = apply_filters('wpos/gutenberg/dynamic_post_types', $types);

        return is_array($filtered) ? array_values(array_filter($filtered, 'is_string')) : $types;
    }

    /**
     * Validated data-source overrides for a block's attributes.
     *
     * Only fields present AND valid are returned; anything else is dropped so the
     * widget's own configured value stays in force.
     *
     * @param array<string, mixed> $attributes Block attributes (or the render request's attributes).
     * @return array<string, int|string>
     */
    public static function fromAttributes(array $attributes): array
    {
        $out = [];

        foreach (self::FIELDS as $field) {
            $raw = $attributes['datasource_' . $field] ?? null;
            if (!is_scalar($raw) || is_bool($raw) || $raw === '' || $raw === 0) {
                continue;
            }

            $value = self::validate($field, $raw);
            if ($value !== null) {
                $out[$field] = $value;
            }
        }

        return $out;
    }

    /**
     * @param string $field One of FIELDS
     * @param int|float|string $raw
     * @return int|string|null Null when the value is not acceptable.
     */
    private static function validate(string $field, $raw)
    {
        switch ($field) {
            case 'posts_per_page':
                if (!is_numeric($raw)) {
                    return null;
                }
                $n = (int) $raw;

                // 0 and -1 mean "no limit" to WP_Query; a block never gets that.
                return $n < 1 ? null : min($n, self::MAX_POSTS_PER_PAGE);

            case 'post_type':
                $type = sanitize_key((string) $raw);

                return in_array($type, self::allowedPostTypes(), true) ? $type : null;

            case 'category':
            case 'tag':
                // Slugs or numeric ids, comma separated. Nothing else reaches WP_Query.
                $list = trim((string) preg_replace('/[^A-Za-z0-9_,\- ]/', '', (string) $raw));

                return $list === '' ? null : substr($list, 0, self::MAX_TERM_LENGTH);

            case 'orderby':
                return in_array((string) $raw, self::ORDERBY, true) ? (string) $raw : null;

            case 'order':
                $order = strtoupper((string) $raw);

                return in_array($order, ['ASC', 'DESC'], true) ? $order : null;
        }

        return null;
    }
}
