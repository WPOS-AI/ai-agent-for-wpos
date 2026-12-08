<?php
/**
 * The prop type of a markup-bearing WPOS control: a string, sanitized with
 * wp_kses_post when it is saved.
 *
 * Why not Elementor's own Escaped_Html_Prop_Type, which the compiler used
 * first: its sanitizer is wp_kses with Utils::get_allowed_html_wrapper_tags()
 * — the tags Elementor lets an element be wrapped in (div, p, h1–h6, span,
 * a, nav, …) with no attributes except a link's href/target. Under it a
 * `<ul><li>` default rendered as `OneTwo`, `<strong>`/`<em>`/`<br>` were
 * gone, and `Build <span class="accent">faster</span>` lost its class, so
 * the widget's own CSS no longer matched (seen on the shipped mcp_hero).
 * Elementor's Html_V2/V3 prop types are object-shaped (content + children)
 * and belong to its own rich-text element, not to a Twig template that
 * prints one string.
 *
 * wp_kses_post is what WordPress applies to post content: every block and
 * inline tag an author would write, with class, id, style (through
 * safecss), title and the rest of the global attributes; no script, no
 * event handlers, no javascript: URLs. The classic WPOS renderer prints
 * the same value with no filtering at all, so this is strictly safer than
 * what it replaces, and it is applied at the one point every write passes
 * through — Elementor calls sanitize() on each save, editor and abilities
 * alike (Props_Parser::sanitize()) — and to a seeded default at compile
 * time (PropMap::safeMarkup()). The compiled template then prints the
 * value as it was saved, with no second, engine-dependent tag filter that
 * the front end and the canvas would apply differently.
 *
 * String_Prop_Type's `string` key is kept, so the V4 textarea control
 * still edits it and a saved value keeps its shape; only the sanitizer
 * differs — the same arrangement PropMap::compileUrl() uses for URLs.
 *
 * Dynamic bindings are disabled, as for URL props: their rendered output
 * bypasses sanitize_value(). Keeping the restriction in this shared class
 * also protects already-generated artifacts without waiting for recompilation.
 * Elementor's resolver refuses a saved dynamic value when the schema no longer
 * includes its dynamic variant; the editor uses the same schema contract.
 *
 * Referenced from generated code by its full name; loaded only where
 * Elementor's String_Prop_Type exists (every Elementor with atomic widgets).
 *
 * @package WPOS\Widget\Atomic
 */

namespace WPOS\Widget\Atomic;

defined('ABSPATH') || exit;

use Elementor\Modules\AtomicWidgets\PropTypes\Primitives\String_Prop_Type;

class MarkupPropType extends String_Prop_Type {

    public static function make() {
        $markup = parent::make()->meta( PropMap::noDynamicTags() );
        return class_exists( '\\Elementor\\Modules\\AtomicWidgets\\PropTypes\\Union_Prop_Type' )
            ? MarkupUnionPropType::create_from( $markup ) : $markup;
    }

    /**
     * Old artifacts allowed dynamic bindings. Accept their envelope only to
     * migrate it during save: never execute the provider or persist a binding.
     * The public/editor schema remains a non-dynamic string; pre-save renders
     * still reject a mismatched $$type in Elementor's resolver.
     */
    public function validate( $value ): bool {
        return self::isLegacyBinding( $value ) || parent::validate( $value );
    }

    public function sanitize( $value ) {
        if ( self::isLegacyBinding( $value ) ) {
            $default = $this->get_default();
            return [ '$$type' => 'string', 'value' => wp_kses_post( (string) ( $default['value'] ?? '' ) ) ];
        }
        return parent::sanitize( $value );
    }

    private static function isLegacyBinding( $value ): bool {
        return is_array( $value ) && ( $value['$$type'] ?? null ) === 'dynamic' && is_array( $value['value'] ?? null );
    }

    protected function sanitize_value( $value ) {
        return wp_kses_post( (string) $value );
    }
}
