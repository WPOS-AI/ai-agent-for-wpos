<?php
/**
 * gb_settings: document fields per kind; pending settings for published documents (03 §10, 01 §5.5).
 *
 * - Which field applies to which kind is the 03 §10 table; a field that does not apply is
 *   gb_invalid_input `{field, kind}`. Values are checked here: `template` must be a page template or
 *   block template the theme offers for the post type (get_page_templates(), get_block_templates()),
 *   `featured_image` an attachment (or null), `meta` keys registered with show_in_rest for the post
 *   type (protected `_` keys without REST registration and unregistered keys are gb_invalid_input),
 *   `area` one of get_allowed_block_template_part_areas(), `slug` free for the type.
 * - The write is one Writer::write whose mutation keeps the tree and returns the settings patch. The
 *   writer stores title, excerpt and description in the draft for a document edited in its draft and
 *   stages the rest in `_wpos_gb_draft.pending` (decision E), and applies everything to the main post
 *   (or the override) otherwise.
 * - One op row, op `settings`, listing the fields in `fields`.
 *
 * Owner: GB-SETTINGS. Spec: 03 §10.
 *
 * @package WPOS\GutenbergEngine\Ops
 */

namespace WPOS\GutenbergEngine\Ops;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Document\DocumentRef;
use WPOS\GutenbergEngine\EngineError;
use WPOS\GutenbergEngine\Result;
use WPOS\GutenbergEngine\Tree\Tree;
use WPOS\GutenbergEngine\Writer;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Settings
{
    /** The fields each kind takes (03 §10). */
    public const FIELDS = [
        DocumentRef::KIND_POST => ['title', 'excerpt', 'slug', 'template', 'featured_image', 'meta'],
        DocumentRef::KIND_TEMPLATE => ['title', 'description'],
        DocumentRef::KIND_TEMPLATE_PART => ['title', 'description', 'area'],
        DocumentRef::KIND_PATTERN => ['title', 'excerpt', 'slug', 'sync'],
        DocumentRef::KIND_NAVIGATION => ['title', 'slug'],
    ];

    /** Every settings field of the input (contract gb_settings). */
    public const ALL = ['title', 'slug', 'excerpt', 'template', 'featured_image', 'meta', 'description', 'area', 'sync'];

    /**
     * @param \Closure|null $write fn(DocumentRef, callable $mutate, WriteOptions): array, in place of Writer::write
     * @param \Closure|null $check fn(DocumentRef, string $field, mixed $value): ?string, the value check (tests)
     */
    public function __construct(
        private readonly ?\Closure $write = null,
        private readonly ?\Closure $check = null,
    ) {
    }

    /**
     * The gb_settings result (write_result). $in is the validated input (fields and flags).
     */
    public function patch(DocumentRef $doc, array $in, WriteOptions $opts): array
    {
        $patch = self::fieldsFor($doc->kind, $in);
        foreach ($patch as $field => $value) {
            $problem = $this->check !== null ? ($this->check)($doc, $field, $value) : $this->problem($doc, $field, $value);
            if ($problem !== null) {
                throw EngineError::invalidInput("{$field} {$problem}", ['field' => $field, 'doc' => $doc->doc]);
            }
        }
        $row = Result::blockOp(0, 'settings', 'saved') + ['fields' => array_keys($patch)];
        $mutate = static fn (Tree $current): array => ['tree' => $current, 'settings' => $patch, 'ops' => [$row]];

        $result = $this->write !== null
            ? ($this->write)($doc, $mutate, $opts)
            : (new Writer())->write($doc, $mutate, $opts, []);
        foreach ((array) ($result['ops'] ?? []) as $k => $r) {
            if (($result['outcome'] ?? null) === 'noop') {
                $result['ops'][$k]['outcome'] = 'noop';
            }
        }
        return $result;
    }

    // ------------------------------------------------------------------
    // Pure static helpers
    // ------------------------------------------------------------------

    /**
     * The settings patch of an input for a kind (03 §10): gb_invalid_input for a field the kind does not
     * take.
     *
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    public static function fieldsFor(string $kind, array $in): array
    {
        $allowed = self::FIELDS[$kind] ?? [];
        $patch = [];
        foreach (self::ALL as $field) {
            if (!array_key_exists($field, $in)) {
                continue;
            }
            if (!in_array($field, $allowed, true)) {
                throw EngineError::invalidInput("{$field} does not apply to a {$kind} document (it takes " . implode(', ', $allowed) . ')', ['field' => $field, 'kind' => $kind]);
            }
            $patch[$field] = $in[$field];
        }
        if ($patch === []) {
            throw EngineError::invalidInput('pass at least one of ' . implode(', ', $allowed), ['kind' => $kind]);
        }
        return $patch;
    }

    // ------------------------------------------------------------------
    // Value checks (WordPress)
    // ------------------------------------------------------------------

    /** Why $value cannot be $field of $doc, or null. */
    private function problem(DocumentRef $doc, string $field, mixed $value): ?string
    {
        $postId = (int) $doc->postId;
        $type = $doc->postType;
        switch ($field) {
            case 'template':
                return self::templateOffered((string) $value, $type, $postId > 0 ? get_post($postId) : null)
                    ? null
                    : "\"{$value}\" is not a page template or block template the theme offers for {$type}";
            case 'featured_image':
                if ($value === null) {
                    return null;
                }
                // wp-includes/post.php: an attachment post.
                $att = get_post((int) $value);
                if (!$att instanceof \WP_Post || $att->post_type !== 'attachment') {
                    return "{$value} is not an attachment";
                }
                return post_type_supports($type, 'thumbnail') ? null : "is not supported by {$type} (no thumbnail support)";
            case 'meta':
                foreach ((array) $value as $key => $unused) {
                    $why = self::metaProblem((string) $key, $type);
                    if ($why !== null) {
                        return $why;
                    }
                }
                return null;
            case 'area':
                // wp-includes/block-template-utils.php get_allowed_block_template_part_areas().
                $areas = function_exists('get_allowed_block_template_part_areas')
                    ? array_column(get_allowed_block_template_part_areas(), 'area')
                    : ['header', 'footer', 'uncategorized'];
                return in_array((string) $value, $areas, true) ? null : '"' . $value . '" is not a template part area (' . implode(', ', $areas) . ')';
            case 'slug':
                if ($postId <= 0) {
                    return null;
                }
                // wp_unique_post_slug() (wp-includes/post.php) would rename a taken slug; refuse it instead.
                $post = get_post($postId);
                if ($post instanceof \WP_Post) {
                    $unique = wp_unique_post_slug((string) $value, $postId, $post->post_status === 'auto-draft' ? 'draft' : $post->post_status, $type, (int) $post->post_parent);
                    return $unique === $value ? null : "\"{$value}\" is taken (WordPress would use \"{$unique}\")";
                }
                return null;
        }
        return null;
    }

    /**
     * Whether $template is a page template (get_page_templates) or block template slug
     * (get_block_templates) the theme offers for $type; "default" and "" clear it.
     */
    public static function templateOffered(string $template, string $type, ?\WP_Post $post = null): bool
    {
        if ($template === '' || $template === 'default') {
            return true;
        }
        // wp-includes/class-wp-theme.php WP_Theme::get_page_templates() via get_page_templates().
        if (!function_exists('get_page_templates') && defined('ABSPATH') && is_file(ABSPATH . 'wp-admin/includes/theme.php')) {
            require_once ABSPATH . 'wp-admin/includes/theme.php';
        }
        if (function_exists('get_page_templates')) {
            if (in_array($template, array_values((array) get_page_templates($post, $type)), true)) {
                return true;
            }
        }
        // wp-includes/block-template-utils.php get_block_templates(), custom templates for the type.
        if (function_exists('get_block_templates') && function_exists('wp_is_block_theme') && wp_is_block_theme()) {
            foreach (get_block_templates(['post_type' => $type], 'wp_template') as $t) {
                if ($t->slug === $template) {
                    return true;
                }
            }
        }
        // A draft custom template the engine made, published with the post (GB-TEMPLATES, Document\Kinds\Template).
        return \WPOS\GutenbergEngine\Document\Kinds\Template::draftCustomOffered($template, $type);
    }

    /** Why meta $key cannot be written for $type, or null (03 §10: show_in_rest keys only). */
    public static function metaProblem(string $key, string $type): ?string
    {
        // wp-includes/meta.php get_registered_meta_keys() (object type post, subtype the post type, then all posts).
        $keys = array_merge(
            function_exists('get_registered_meta_keys') ? get_registered_meta_keys('post', '') : [],
            function_exists('get_registered_meta_keys') ? get_registered_meta_keys('post', $type) : []
        );
        $args = $keys[$key] ?? null;
        if ($args === null) {
            return str_starts_with($key, '_')
                ? "key \"{$key}\" is protected and not registered for the REST API"
                : "key \"{$key}\" is not registered with show_in_rest for {$type}";
        }
        if (empty($args['show_in_rest'])) {
            return "key \"{$key}\" is not registered with show_in_rest for {$type}";
        }
        return null;
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
