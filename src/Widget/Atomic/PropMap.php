<?php
/**
 * WPOS control type -> Elementor V4 prop type + atomic control.
 *
 * Each entry emits two fragments of PHP source, because the generated widget
 * class has to state its schema statically (Elementor reads
 * `define_props_schema()` off the class, never off an instance).
 *
 * A control type that is not mapped here is not a failure: the compiler drops
 * it and reports it, and the widget still compiles with the controls that do
 * map. A widget whose *every* control is unmapped is left classic.
 *
 * @package WPOS\Widget\Atomic
 */

namespace WPOS\Widget\Atomic;

defined('ABSPATH') || exit;

final class PropMap {

    /**
     * Control types this version can compile.
     *
     * `media`, `gallery`, `icon`, `dimensions`, `choose` and `code` are not here
     * yet: each needs a prop type whose shape the WPOS template does not speak
     * (Image_Prop_Type is an object, our templates expect a bare URL string).
     * `repeater` needs an Array_Prop_Type of Object_Prop_Type and a matching
     * Repeatable_Control — the one genuinely large piece of remaining work.
     */
    private const SUPPORTED = [ 'text', 'textarea', 'wysiwyg', 'url', 'image', 'select', 'switcher', 'number', 'slider', 'color', 'repeater' ];

    /** Field types allowed inside a repeater item. */
    private const REPEATER_FIELDS = [ 'text', 'textarea', 'wysiwyg', 'url', 'image', 'color', 'number', 'select', 'switcher' ];

    /** Repeater field types whose item prop is a plain string, the only kind the repeatable control's `text` child can write. */
    private const TEXT_CHILD_FIELDS = [ 'text', 'textarea', 'url', 'image', 'color', 'select' ];

    /**
     * The prop type of a markup-bearing field, by its full name: the
     * generated file's imports are fixed (see AtomicCompiler::classSource()),
     * and this one is the plugin's own, not Elementor's.
     */
    private const MARKUP_PROP = '\\WPOS\\Widget\\Atomic\\MarkupPropType';

    public static function supports( string $controlType ): bool {
        return in_array( $controlType, self::SUPPORTED, true );
    }

    /** Whether a repeater field's own type can become a prop. Used by both the
     * array-of-objects path here and CompoundCompiler's child-element path. */
    public static function supportsRepeaterField( string $fieldType ): bool {
        return in_array( $fieldType, self::REPEATER_FIELDS, true );
    }

    /**
     * @param array $control One WPOS control (type, name, label, default, options).
     * @return array{prop: string, control: string}|null PHP source fragments, or null when unsupported.
     */
    public static function compile( array $control ): ?array {
        $type    = (string) ( $control['type'] ?? '' );
        $name    = (string) ( $control['name'] ?? '' );
        $label   = (string) ( $control['label'] ?? $name );
        $default = $control['default'] ?? null;

        // Repeaters, sliders and URLs need extra classes in the generated
        // file, so the compiler calls compileRepeater() / compileSlider() /
        // compileUrl() for them.
        if ( $name === '' || in_array( $type, [ 'repeater', 'slider', 'url' ], true ) || ! self::supports( $type ) ) {
            return null;
        }

        // A control name reaches here from the REST create path unvalidated
        // for character format — WidgetValidator checks type presence and
        // duplicates, never this. Every other name below (`bind_to( '...' )`)
        // is written as a PHP string literal into a file this plugin then
        // `require`s, so a name containing a quote is not a rendering bug,
        // it is a break out of that literal into arbitrary generated PHP.
        // literal() escapes correctly; this rejects outright rather than
        // silently compiling a control the site owner cannot see or fix.
        if ( ! self::isSafeName( $name ) ) {
            return null;
        }

        $labelArg = self::literal( $label );
        $nameArg  = self::literal( $name );

        switch ( $type ) {
            case 'textarea':
                return [
                    'prop'    => self::stringProp( self::textDefault( $default ), $label ),
                    'control' => "Textarea_Control::bind_to( {$nameArg} )->set_label( {$labelArg} )",
                ];

            case 'wysiwyg':
                // A string prop whose sanitizer is wp_kses_post (see
                // MarkupPropType for why not Elementor's Escaped_Html, which
                // stripped <ul>, <strong> and every class). Elementor runs
                // the sanitizer on every save but not on a default, so the
                // default is sanitized here.
                return [
                    'prop'    => self::MARKUP_PROP . '::make()' . self::stringDefault( self::safeMarkupDefault( $default ) ) . '->description( ' . self::literal( $label ) . ' )',
                    'control' => "Textarea_Control::bind_to( {$nameArg} )->set_label( {$labelArg} )",
                ];

            case 'select':
                $options = is_array( $control['options'] ?? null ) ? $control['options'] : [];
                $keys    = array_map( 'strval', array_keys( $options ) );
                $enum    = $keys === [] ? '' : '->enum( [ ' . implode( ', ', array_map( [ self::class, 'literal' ], $keys ) ) . ' ] )';
                $items   = [];
                foreach ( $options as $value => $optionLabel ) {
                    $items[] = "[ 'value' => " . self::literal( (string) $value ) . ", 'label' => " . self::literal( (string) $optionLabel ) . ' ]';
                }
                $optionsArg = '[ ' . implode( ', ', $items ) . ' ]';
                return [
                    'prop'    => 'String_Prop_Type::make()' . $enum . self::stringDefault( $default ) . '->description( ' . self::literal( $label ) . ' )',
                    'control' => "Select_Control::bind_to( {$nameArg} )->set_label( {$labelArg} )->set_options( {$optionsArg} )",
                ];

            case 'switcher':
                // WPOS switchers store "yes"/"" — a real boolean is the V4 shape,
                // and the compiled template tests truthiness either way.
                $boolDefault = self::isOn( $default ) ? '->default( true )' : '->default( false )';
                return [
                    'prop'    => "Boolean_Prop_Type::make(){$boolDefault}->description( " . self::literal( $label ) . ' )',
                    'control' => "Switch_Control::bind_to( {$nameArg} )->set_label( {$labelArg} )",
                ];

            case 'number':
                $numDefault = is_numeric( $default ) ? '->default( ' . ( 0 + $default ) . ' )' : '';
                return [
                    'prop'    => "Number_Prop_Type::make(){$numDefault}->description( " . self::literal( $label ) . ' )',
                    'control' => "Number_Control::bind_to( {$nameArg} )->set_label( {$labelArg} )",
                ];

            case 'image':
            case 'color':
            case 'text':
            default:
                // WPOS templates consume all three as bare strings: a URL in an
                // href, an image URL in a src, a colour in a style attribute.
                return [
                    'prop'    => self::stringProp( $type === 'text' ? self::textDefault( $default ) : $default, $label ),
                    'control' => "Text_Control::bind_to( {$nameArg} )->set_label( {$labelArg} )",
                ];
        }
    }

    /**
     * A text or textarea default as the text it showed: entities decoded.
     *
     * The classic renderer prints a value unescaped, so an author who
     * seeded `AT&amp;T` saw "AT&T" and one who seeded `&lt;b&gt;` saw
     * "<b>". The compiled template escapes every value, so the same
     * defaults rendered "AT&amp;T" and "&lt;b&gt;" — the entity shown
     * literally. Stored decoded ("AT&T", "<b>"), the escape produces
     * exactly what the classic page showed. A default with a real tag in
     * it never reaches here: AtomicCompiler::promoteMarkupFields() has made
     * it a markup field, which is printed as markup.
     */
    private static function textDefault( $default ) {
        return is_string( $default ) ? html_entity_decode( $default, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : $default;
    }

    /**
     * A name safe to use as a PHP identifier fragment (a class-name piece) and
     * as an array key without needing anything fancier than literal()'s own
     * quote-escaping for the latter. Matches the character set WPOS widget
     * names are already required to use (see WidgetDefinition::validateName
     * upstream of this) — a control or repeater-field name has never had that
     * same check, which is the gap this closes.
     */
    public static function isSafeName( string $name ): bool {
        return (bool) preg_match( '/^[a-zA-Z_][a-zA-Z0-9_]*$/', $name );
    }

    /**
     * A WPOS repeater becomes an Array prop of an Object prop — the shape
     * Elementor already uses for a select's options — plus the two prop-type
     * classes that describe it, which the generated file declares alongside the
     * widget.
     *
     * The editor's repeatable control can only nest a child control type the
     * editor knows, and the only object-shaped one is `key-value`. A repeater of
     * one field therefore gets a panel control; a repeater of several is
     * agent-editable and renders correctly, but has no V4 panel UI yet. That is
     * reported, not hidden.
     *
     * @param array  $control   The repeater control.
     * @param string $classBase Prefix for the generated prop-type class names.
     * @param string $keyBase   Prefix for the `$$type` keys stored in the document.
     * @return array{prop: string, control: ?string, classes: string, warning: ?string}|null
     */
    public static function compileRepeater( array $control, string $classBase, string $keyBase ): ?array {
        $name   = (string) ( $control['name'] ?? '' );
        $label  = (string) ( $control['label'] ?? $name );
        // The repeater name becomes part of two generated class names and the
        // field names become array keys in generated PHP — the same
        // break-out-of-the-literal risk compile() guards against, so the same
        // check applies to both.
        $fields = array_values( array_filter(
            (array) ( $control['fields'] ?? [] ),
            fn( $field ) => is_array( $field )
                && in_array( $field['type'] ?? '', self::REPEATER_FIELDS, true )
                && self::isSafeName( (string) ( $field['name'] ?? '' ) )
        ) );

        if ( ! self::isSafeName( $name ) || $fields === [] ) {
            return null;
        }

        // The class names have to be unique within the generated file — two
        // declarations of one class is a fatal — so they are joined in a way
        // that cannot collide: a name is an identifier, and a class base
        // (the widget's versioned class) has no `__`, so "foo" and
        // "foo_item" give Base__foo__Item and Base__foo_item__List, never
        // the same string, where an underscore-joined scheme gave both
        // Base_Foo_Item_...
        //
        // The `$$type` keys are a different matter, and keep the format they
        // have always had. They are what a saved document records for the
        // value, so changing them strands every page saved before; and they
        // do not need to be unique. Elementor compares a stored `$$type` only
        // with the prop type at that same position in the schema
        // (Props_Resolver::transform()), and none of these keys has a
        // transformer registered — they all resolve through the registry's
        // plain fallback — so two props sharing a key never meet.
        $itemClass = $classBase . '__' . $name . '__Item';
        $listClass = $classBase . '__' . $name . '__List';
        $itemKey   = $keyBase . '-' . str_replace( '_', '-', $name ) . '-item';
        $listKey   = $keyBase . '-' . str_replace( '_', '-', $name );

        $shape     = [];
        $urlSource = '';
        foreach ( $fields as $field ) {
            $fieldProp = self::itemFieldProp( (string) $field['type'] );
            if ( $field['type'] === 'url' ) {
                $urlClass   = self::urlClass( $classBase . '__' . $name, (string) $field['name'] );
                $urlSource .= self::urlClassSource( $urlClass );
                $fieldProp  = $urlClass . '::make()';
            }
            $shape[] = sprintf(
                '            %s => %s,',
                self::literal( (string) $field['name'] ),
                $fieldProp
            );
        }
        $shapeSource = implode( "\n", $shape );
        $itemKeyArg  = self::literal( $itemKey );
        $listKeyArg  = self::literal( $listKey );

        $classes = strtr( <<<'PHP'
class {ITEM_CLASS} extends Object_Prop_Type {

    public static function get_key(): string {
        return {ITEM_KEY};
    }

    protected function define_shape(): array {
        return [
{SHAPE}
        ];
    }
}

class {LIST_CLASS} extends Array_Prop_Type {

    public static function get_key(): string {
        return {LIST_KEY};
    }

    protected function define_item_type(): Prop_Type {
        return {ITEM_CLASS}::make();
    }
}

PHP
        , [
            '{ITEM_CLASS}' => $itemClass,
            '{ITEM_KEY}'   => $itemKeyArg,
            '{SHAPE}'      => $shapeSource,
            '{LIST_CLASS}' => $listClass,
            '{LIST_KEY}'   => $listKeyArg,
        ] );
        $classes = $urlSource . $classes;

        $defaults = self::repeaterDefault( $control['default'] ?? [], $fields, $itemClass );

        // The editor's repeatable control drives a single field with a `text`
        // child control, which writes a string. That only fits a field whose
        // prop is a plain string; a number, a boolean or a markup field would
        // receive a value of the wrong shape, so those get no panel control,
        // and neither does a repeater of several fields (no child control
        // exists to edit an object).
        $panel   = null;
        $warning = null;
        if ( count( $fields ) === 1 && in_array( $fields[0]['type'], self::TEXT_CHILD_FIELDS, true ) ) {
            // set_is_sortable() arrived in Elementor 4.1; before that the
            // repeater is sortable or not by Elementor's own default.
            $sortable = ! class_exists( '\\Elementor\\Modules\\AtomicWidgets\\Controls\\Types\\Repeatable_Control' )
                || method_exists( '\\Elementor\\Modules\\AtomicWidgets\\Controls\\Types\\Repeatable_Control', 'set_is_sortable' );
            $panel = sprintf(
                "Repeatable_Control::bind_to( %s )->set_label( %s )->set_repeaterLabel( %s )->set_child_control_type( 'text' )->set_child_control_props( (object) [] )" . ( $sortable ? '->set_is_sortable( true )' : '' ),
                self::literal( $name ),
                self::literal( $label ),
                self::literal( $label )
            );
        } elseif ( count( $fields ) === 1 ) {
            $warning = sprintf(
                'The repeater "%s" has one "%s" field. Its items render and the agent can edit them, but Elementor\'s V4 repeatable control only edits text, so the site owner cannot edit them in the panel.',
                $name,
                $fields[0]['type']
            );
        } else {
            $warning = sprintf(
                'The repeater "%s" has %d fields. Its items render and the agent can edit them, but Elementor\'s V4 panel has no control for a multi-field repeater yet, so the site owner cannot edit them there.',
                $name,
                count( $fields )
            );
        }

        return [
            'prop'    => $listClass . '::make()' . $defaults . '->description( ' . self::literal( $label ) . ' )',
            'control' => $panel,
            'classes' => $classes,
            'warning' => $warning,
        ];
    }

    /**
     * Repeater defaults have to be written in transformable shape, the same way
     * Elementor writes a select's default options.
     *
     * Every row the author seeded is kept, in order, even one with none of
     * the declared fields set — the compound child path keeps it too (see
     * AtomicCompiler::defaultChildrenSource()), and the two must agree on
     * how many items a widget starts with.
     */
    private static function repeaterDefault( $default, array $fields, string $itemClass ): string {
        if ( ! is_array( $default ) || $default === [] ) {
            return '';
        }

        $items = [];
        foreach ( $default as $row ) {
            if ( ! is_array( $row ) ) {
                continue;
            }

            $pairs = [];
            foreach ( self::generatedRow( $fields, $row ) as $fieldName => $value ) {
                $pairs[] = self::literal( $fieldName ) . ' => ' . $value;
            }

            $items[] = $itemClass . '::generate( [ ' . implode( ', ', $pairs ) . ' ] )';
        }

        return $items === [] ? '' : '->default( [ ' . implode( ', ', $items ) . ' ] )';
    }

    /**
     * One seeded row as generated values, by field name. A field the row
     * does not set, or sets to something that is not a value of the field's
     * type, is left out rather than coerced into a different value.
     *
     * @return array<string,string>
     */
    public static function generatedRow( array $fields, array $row ): array {
        $values = [];
        foreach ( $fields as $field ) {
            $fieldName = (string) ( $field['name'] ?? '' );
            if ( $fieldName === '' || ! array_key_exists( $fieldName, $row ) ) {
                continue;
            }

            $value = self::generatedValue( (string) ( $field['type'] ?? 'text' ), $row[ $fieldName ] );
            if ( $value !== null ) {
                $values[ $fieldName ] = $value;
            }
        }

        return $values;
    }

    /**
     * A URL control, as a string prop that strips unsafe schemes when saved.
     *
     * In a WPOS template `|esc_url` is what keeps a `javascript:` link out of
     * an href. The compiled template cannot do that job the same way in both
     * engines — PHP's esc_url encodes `&`, which Elementor's autoescape then
     * encodes again, and the canvas's own URL escaper drops relative links
     * and keeps quotes — so it is done where WordPress does it for its own
     * URL fields: on save, with esc_url_raw.
     *
     * The generated class keeps String_Prop_Type's `string` key, so the V4
     * text control edits it (it only writes `string` values) and a saved
     * value's shape is unchanged; only its sanitizer differs. Elementor calls
     * sanitize_value() on every save (Plain_Prop_Type::sanitize()), but not
     * on a default, so the default is sanitized here.
     *
     * @return array{prop: string, control: string, classes: string, warning: null}|null
     */
    public static function compileUrl( array $control, string $classBase, string $keyBase ): ?array {
        $name  = (string) ( $control['name'] ?? '' );
        $label = (string) ( $control['label'] ?? $name );
        if ( ! self::isSafeName( $name ) ) {
            return null;
        }

        $class = self::urlClass( $classBase, $name );
        $text  = self::scalarText( $control['default'] ?? null );
        $text  = $text === null ? null : self::safeUrl( $text );

        // A select the template esc_urls (see AtomicCompiler::promoteUrlFields())
        // keeps its options as the enum, and its dropdown.
        $enum    = '';
        $panel   = 'Text_Control::bind_to( ' . self::literal( $name ) . ' )->set_label( ' . self::literal( $label ) . ' )';
        $options = is_array( $control['options'] ?? null ) ? $control['options'] : [];
        if ( $options !== [] ) {
            $keys  = array_map( 'strval', array_keys( $options ) );
            $enum  = '->enum( [ ' . implode( ', ', array_map( [ self::class, 'literal' ], $keys ) ) . ' ] )';
            $items = [];
            foreach ( $options as $value => $optionLabel ) {
                $items[] = "[ 'value' => " . self::literal( (string) $value ) . ", 'label' => " . self::literal( (string) $optionLabel ) . ' ]';
            }
            $panel = 'Select_Control::bind_to( ' . self::literal( $name ) . ' )->set_label( ' . self::literal( $label ) . ' )->set_options( [ ' . implode( ', ', $items ) . ' ] )';
        }

        return [
            'prop'    => $class . '::make()' . $enum . ( $text === null || $text === '' ? '' : '->default( ' . self::literal( $text ) . ' )' ) . '->description( ' . self::literal( $label ) . ' )',
            'control' => $panel,
            'classes' => self::urlClassSource( $class ),
            'warning' => null,
        ];
    }

    /** The generated URL prop-type class for one control or repeater field. */
    private static function urlClass( string $classBase, string $name ): string {
        return $classBase . '__' . $name . '__Url';
    }

    private static function urlClassSource( string $class ): string {
        return 'class ' . $class . <<<'PHP'
 extends String_Prop_Type {

    /**
     * Not offered Elementor's dynamic tags (see PropMap::noDynamicTags()).
     */
    public static function make() {
        return parent::make()->meta( \WPOS\Widget\Atomic\PropMap::noDynamicTags() );
    }

    protected function sanitize_value( $value ) {
        return esc_url_raw( (string) $value );
    }
}

PHP;
    }

    /**
     * The `meta()` tuple that keeps Elementor from binding a prop to a
     * dynamic tag: Dynamic_Prop_Type::ignore(), which is `['dynamic', false]`.
     *
     * A generated URL prop is a String_Prop_Type underneath, and Elementor
     * offers every String_Prop_Type the TEXT dynamic-tag category — the
     * Request Parameter tag among them. The prop's esc_url_raw runs when the
     * value is saved, and a dynamic binding is saved as a tag reference and
     * only resolved at render, so the tag's output reached the href with no
     * URL sanitizing at all: `?x=javascript:alert(1)` printed into a link
     * (reflected XSS). The prop is therefore marked as not dynamic. Both URL and markup
     * props opt out: each relies on save-time sanitization before raw output.
     *
     * Called from the generated class at run time, so an Elementor that
     * predates Dynamic_Prop_Type::ignore() (or the class) still gets the
     * same tuple — meta( 'dynamic', false ) is what ignore() returns.
     *
     * @return array{0: string, 1: false}
     */
    public static function noDynamicTags(): array {
        $dynamic = '\\Elementor\\Modules\\AtomicWidgets\\DynamicTags\\Dynamic_Prop_Type';

        if ( class_exists( $dynamic ) && method_exists( $dynamic, 'ignore' ) ) {
            return $dynamic::ignore();
        }

        return [ 'dynamic', false ];
    }

    /**
     * A URL made safe for an href: esc_url_raw where WordPress is loaded,
     * and in any case with a script-capable scheme removed — browsers ignore
     * tabs, newlines and case in a scheme, so those are ignored here too.
     */
    public static function safeUrl( string $url ): string {
        if ( function_exists( 'esc_url_raw' ) ) {
            $url = esc_url_raw( $url );
        }

        $scheme = strtolower( preg_replace( '/[\x00-\x20]+/', '', $url ) ?? '' );
        foreach ( [ 'javascript:', 'vbscript:', 'data:' ] as $unsafe ) {
            if ( strpos( $scheme, $unsafe ) === 0 ) {
                return '';
            }
        }

        return $url;
    }

    /**
     * Markup made safe the way its prop makes it safe on save (see
     * MarkupPropType): wp_kses_post where WordPress is loaded. Outside it
     * (the unit tests) the value is kept, and the test bootstrap stubs
     * wp_kses_post.
     */
    public static function safeMarkup( string $markup ): string {
        return function_exists( 'wp_kses_post' ) ? (string) wp_kses_post( $markup ) : $markup;
    }

    /** A markup field's default, sanitized; a non-string default is left to stringDefault(). */
    private static function safeMarkupDefault( $default ) {
        return is_string( $default ) ? self::safeMarkup( $default ) : $default;
    }

    /**
     * A WPOS slider stores Elementor's `{size, unit}` object — the seeded
     * defaults do (`['size' => 30]`), and templates read `.size` and `.unit`.
     * A bare Number prop lost both: `settings.opacity.size` rendered empty
     * and the default was dropped as non-numeric. So it becomes an Object
     * prop of that same shape, declared by a generated class the way a
     * repeater item is.
     *
     * Elementor's own Size control writes its own `size` prop type, not
     * this shape, so there is no panel control; that is reported.
     *
     * @return array{prop: string, control: null, classes: string, warning: string}|null
     */
    public static function compileSlider( array $control, string $classBase, string $keyBase ): ?array {
        $name  = (string) ( $control['name'] ?? '' );
        $label = (string) ( $control['label'] ?? $name );
        if ( ! self::isSafeName( $name ) ) {
            return null;
        }

        $class   = $classBase . '__' . $name . '__Size';
        $keyArg  = self::literal( $keyBase . '-' . str_replace( '_', '-', $name ) . '-size' );
        $classes = strtr( <<<'PHP'
class {CLASS} extends Object_Prop_Type {

    public static function get_key(): string {
        return {KEY};
    }

    protected function define_shape(): array {
        return [
            'size' => Number_Prop_Type::make(),
            'unit' => String_Prop_Type::make(),
        ];
    }
}

PHP
        , [ '{CLASS}' => $class, '{KEY}' => $keyArg ] );

        $default = $control['default'] ?? null;
        if ( is_numeric( $default ) ) {
            $default = [ 'size' => $default ];
        }

        $pairs = [];
        if ( is_array( $default ) && is_numeric( $default['size'] ?? null ) ) {
            $pairs[] = "'size' => Number_Prop_Type::generate( " . ( 0 + $default['size'] ) . ' )';
        }
        if ( is_array( $default ) && is_string( $default['unit'] ?? null ) && $default['unit'] !== '' ) {
            $pairs[] = "'unit' => String_Prop_Type::generate( " . self::literal( $default['unit'] ) . ' )';
        }
        // default() wraps its argument in generate() itself, so it takes the
        // object's inner value: each member already in transformable shape.
        $defaultSource = $pairs === [] ? '' : '->default( [ ' . implode( ', ', $pairs ) . ' ] )';

        return [
            'prop'    => $class . '::make()' . $defaultSource . '->description( ' . self::literal( $label ) . ' )',
            'control' => null,
            'classes' => $classes,
            'warning' => sprintf( 'The slider "%s" keeps its {size, unit} value and the agent can set it, but Elementor\'s V4 panel has no control for that shape yet, so the site owner cannot edit it there.', $name ),
        ];
    }

    /**
     * A repeater field's own prop type, by its WPOS control type. Public: a
     * compound child element's props schema is the same field list, and
     * CompoundCompiler builds it with this rather than a second mapping.
     */
    public static function itemFieldProp( string $type ): string {
        switch ( $type ) {
            case 'number':
                return 'Number_Prop_Type::make()';
            case 'switcher':
                return 'Boolean_Prop_Type::make()';
            case 'wysiwyg':
                // Same as a top-level wysiwyg control in compile(). This is
                // what promoteMarkupFields() relies on when it promotes a
                // markup-bearing repeater field: the prop keeps the markup
                // (sanitized on save), and the template prints it as markup.
                return self::MARKUP_PROP . '::make()';
            default:
                return 'String_Prop_Type::make()';
        }
    }

    /**
     * A seeded value as generated PHP, typed by the field it belongs to, or
     * null when the value is not a value of that type. Public for the same
     * reason as itemFieldProp(): the compound child path seeds a child
     * element's settings with it.
     *
     * Null rather than a coercion because every coercion here was a silent
     * change of meaning: "many" in a number field becoming 0, an image stored
     * as `{url: ...}` becoming the string "Array".
     */
    public static function generatedValue( string $type, $value ): ?string {
        switch ( $type ) {
            case 'number':
                return is_numeric( $value ) ? 'Number_Prop_Type::generate( ' . ( 0 + $value ) . ' )' : null;

            case 'switcher':
                return 'Boolean_Prop_Type::generate( ' . ( self::isOn( $value ) ? 'true' : 'false' ) . ' )';

            case 'wysiwyg':
                // Same `string` shape as the markup prop (MarkupPropType keeps
                // String_Prop_Type's key); the sanitizer a save would apply,
                // applied to the seeded value.
                $text = self::scalarText( $value );
                return $text === null ? null : 'String_Prop_Type::generate( ' . self::literal( self::safeMarkup( $text ) ) . ' )';

            case 'url':
                // Same `string` shape as every URL prop here; the scheme
                // check a save would apply, applied to the seeded value.
                $text = self::scalarText( $value );
                return $text === null ? null : 'String_Prop_Type::generate( ' . self::literal( self::safeUrl( $text ) ) . ' )';

            case 'text':
            case 'textarea':
                // As the classic page showed it (see textDefault()).
                $text = self::scalarText( $value );
                return $text === null ? null : 'String_Prop_Type::generate( ' . self::literal( self::textDefault( $text ) ) . ' )';

            default:
                $text = self::scalarText( $value );
                return $text === null ? null : 'String_Prop_Type::generate( ' . self::literal( $text ) . ' )';
        }
    }

    /**
     * A switcher's "on", in every spelling a WPOS default has used for it.
     */
    private static function isOn( $value ): bool {
        if ( is_bool( $value ) ) {
            return $value;
        }

        if ( is_int( $value ) || is_float( $value ) ) {
            return $value == 1;
        }

        return is_string( $value ) && in_array( strtolower( trim( $value ) ), [ 'yes', '1', 'true', 'on' ], true );
    }

    /**
     * A value usable where a string is expected: a scalar as its text, or a
     * media or link value stored as an array by its `url`. Anything else has
     * no string form.
     */
    private static function scalarText( $value ): ?string {
        if ( is_string( $value ) ) {
            return $value;
        }

        if ( is_int( $value ) || is_float( $value ) ) {
            return (string) $value;
        }

        if ( is_array( $value ) && is_string( $value['url'] ?? null ) ) {
            return $value['url'];
        }

        return null;
    }

    /**
     * Control types the compiler had to drop, for the report.
     *
     * @param array $controls Flattened WPOS controls.
     * @return array<string,string[]> control type => control names
     */
    public static function unsupported( array $controls ): array {
        $dropped = [];
        foreach ( $controls as $control ) {
            $type = (string) ( $control['type'] ?? '' );
            $name = (string) ( $control['name'] ?? '?' );

            if ( $type !== '' && ! self::supports( $type ) ) {
                $dropped[ $type ][] = $name;
                continue;
            }

            // A repeater's own fields, reported as "<repeater>.<field>": a
            // field of a type the item prop cannot hold is dropped from the
            // item exactly as an unsupported top-level control is dropped
            // from the widget, and has to be reported the same way.
            if ( $type === 'repeater' ) {
                foreach ( (array) ( $control['fields'] ?? [] ) as $field ) {
                    $fieldType = is_array( $field ) ? (string) ( $field['type'] ?? '' ) : '';
                    if ( $fieldType !== '' && ! self::supportsRepeaterField( $fieldType ) ) {
                        $dropped[ $fieldType ][] = $name . '.' . (string) ( $field['name'] ?? '?' );
                    }
                }
            }
        }
        return $dropped;
    }

    private static function stringProp( $default, string $label ): string {
        return 'String_Prop_Type::make()' . self::stringDefault( $default ) . '->description( ' . self::literal( $label ) . ' )';
    }

    /**
     * A string prop's default. A number is a legitimate default for a string
     * prop — a select whose options are keyed 0/1/2 stores its default as
     * the int 2 once it has been through JSON, and the enum is emitted as
     * strings — so it is kept as its text rather than dropped. An empty
     * string is the same as no default for a string prop: both render empty.
     */
    private static function stringDefault( $default ): string {
        $text = is_string( $default ) || is_int( $default ) || is_float( $default ) ? (string) $default : '';
        if ( $text === '' ) {
            return '';
        }
        return '->default( ' . self::literal( $text ) . ' )';
    }

    /**
     * Single-quoted PHP string literal. Generated source is written to disk and
     * required, so nothing here may be able to close the quote.
     */
    public static function literal( string $value ): string {
        return "'" . str_replace( [ '\\', "'" ], [ '\\\\', "\\'" ], $value ) . "'";
    }
}
