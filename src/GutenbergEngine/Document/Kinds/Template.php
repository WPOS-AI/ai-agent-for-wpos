<?php
/**
 * Templates and template parts (`wp_template`, `wp_template_part`): helpers behind the resolver, the writer
 * and gb_settings (01 §1, §5.3; 03 §7, §10; decision K).
 *
 * - Assigning a template to a post: core offers a post the page templates of the theme and, on a block
 *   theme, the *custom* block templates (`is_custom`, not a hierarchy slug such as `single` or `page`) that
 *   apply to its type (WP_Theme::get_post_templates(), wp-includes/class-wp-theme.php:1372-1386, 7.1.5),
 *   which reads get_block_templates(), and that query takes only published posts
 *   (block-template-utils.php:1145-1181). A custom template the engine created is a `draft` until
 *   gb_publish, so draftCustomOffered() also accepts a draft custom template of the active theme: gb_settings
 *   (or gb_create) can assign it and one gb_publish of both makes the pair live (Publish::ORDER publishes
 *   templates before posts). Until then the front end falls back to the hierarchy (the slug resolves to no
 *   published template, wp-includes/block-template.php resolve_block_template), and a preview with the
 *   template in its overlay shows it.
 * - The other template rules live where they run: availability (gb_block_theme_required) and decision K
 *   (inactive theme = gb_not_found) in DocumentResolver, override drafts in Writer, reset in Discard.
 *
 * Owner: GB-TEMPLATES. Spec: 01 §1, 01 §5.3, 03 §10.
 *
 * @package WPOS\GutenbergEngine\Document\Kinds
 */

namespace WPOS\GutenbergEngine\Document\Kinds;

defined('ABSPATH') || exit;

final class Template
{
    /**
     * Is $slug a draft custom block template of the active theme that applies to $type?
     */
    public static function draftCustomOffered(string $slug, string $type): bool
    {
        if ($slug === '' || !function_exists('get_block_template') || !function_exists('wp_is_block_theme') || !wp_is_block_theme()) {
            return false;
        }
        // get_block_template() includes drafts (wp-includes/block-template-utils.php get_block_template()).
        $t = get_block_template(get_stylesheet() . '//' . $slug, 'wp_template');
        if ($t === null || ($t->status ?? '') !== 'draft') {
            return false;
        }
        return self::appliesTo((bool) ($t->is_custom ?? false), isset($t->post_types) && is_array($t->post_types) ? $t->post_types : null, $type);
    }

    /**
     * WP_Theme::get_post_templates()'s rule for one block template (class-wp-theme.php:1374-1384): custom,
     * and its postTypes (when set) include $type.
     *
     * @param list<string>|null $postTypes
     */
    public static function appliesTo(bool $isCustom, ?array $postTypes, string $type): bool
    {
        if (!$isCustom) {
            return false;
        }
        return $postTypes === null || in_array($type, $postTypes, true);
    }
}
