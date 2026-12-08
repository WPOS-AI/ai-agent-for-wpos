<?php
namespace WPOS\Widget\Atomic;

defined('ABSPATH') || exit;

use Elementor\Modules\AtomicWidgets\PropTypes\Union_Prop_Type;

/**
 * Save compatibility without a renderable dynamic variant. Elementor extends
 * a string with its component/overridable variant by cloning an existing union.
 * Starting with this union preserves our migration through that extension;
 * a plain String subclass's validate() never sees unmatched union variants.
 */
final class MarkupUnionPropType extends Union_Prop_Type {
    public function default( $value, ?string $type = null ): self {
        // Generated markup schemas use String_Prop_Type's default(string) API.
        $markup = $this->get_prop_type( 'string' );
        if ( is_string( $value ) && $type === null && $markup instanceof MarkupPropType ) {
            $markup->default( $value );
            $value = $markup->get_default();
        }
        return parent::default( $value, $type );
    }

    public function validate( $value ): bool {
        $markup = $this->legacyMarkup( $value );
        return $markup ? $markup->validate( $value ) : parent::validate( $value );
    }

    public function sanitize( $value ) {
        $markup = $this->legacyMarkup( $value );
        return $markup ? $markup->sanitize( $value ) : parent::sanitize( $value );
    }

    private function legacyMarkup( $value ): ?MarkupPropType {
        $markup = $this->get_prop_type( 'string' );
        return $markup instanceof MarkupPropType && is_array( $value )
            && ( $value['$$type'] ?? null ) === 'dynamic' && is_array( $value['value'] ?? null )
            ? $markup : null;
    }
}
