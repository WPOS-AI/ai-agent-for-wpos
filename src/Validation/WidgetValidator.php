<?php
/**
 * Widget Validator (PHP Server-Side)
 *
 * Server-side validation for widget data. This provides a second layer
 * of validation in addition to the backend MCP validator.
 *
 * @package WPOS\Validation
 */

namespace WPOS\Validation;

defined('ABSPATH') || exit;

use WPOS\Template\CssValidator;

class WidgetValidator
{
    /**
     * CSS validator instance
     */
    private CssValidator $cssValidator;

    /**
     * Constructor
     */
    public function __construct() {
        $this->cssValidator = new CssValidator();
    }

    /**
     * Validate complete widget data
     *
     * @param array $data Widget data
     * @return array Validation result with 'valid', 'errors', 'warnings'
     */
    public function validateWidget(array $data): array
    {
        $errors = [];
        $warnings = [];

        // Validate name
        $nameResult = $this->validateName($data['name'] ?? '');
        $errors = array_merge($errors, $nameResult['errors']);
        $warnings = array_merge($warnings, $nameResult['warnings']);

        // Validate title
        if (empty($data['title'])) {
            $errors[] = [
                'type' => 'invalid_title',
                'message' => 'Widget title is required',
                'suggestion' => 'Provide a descriptive title for the widget'
            ];
        }

        // Validate templates
        $templateResult = $this->validateTemplates(
            $data['html_template'] ?? '',
            $data['css_template'] ?? '',
            $data['js_template'] ?? ''
        );
        $errors = array_merge($errors, $templateResult['errors']);
        $warnings = array_merge($warnings, $templateResult['warnings']);

        // Validate controls
        if (isset($data['controls']) && is_array($data['controls'])) {
            $controlsResult = $this->validateControls($data['controls']);
            $errors = array_merge($errors, $controlsResult['errors']);
            $warnings = array_merge($warnings, $controlsResult['warnings']);
        }

        return [
            'valid' => empty($errors),
            'errors' => $errors,
            'warnings' => $warnings
        ];
    }

    /**
     * $result (from validateWidget()) with its CSS-scoping errors moved to the
     * warnings.
     *
     * For widgets that were not written against the scoping rule: an import
     * of an earlier export, or a stored draft being published. Neither path
     * checked the CSS at all before the validator was handed the widget's
     * real templates (M-validate), and the widgets the plugin seeded on every
     * existing site, and so every export of them, use unscoped `.ewb-*`
     * selectors. Scoping keeps one widget's CSS off its neighbours; it is not
     * a safety boundary, so such a widget is taken as it is, with a warning.
     * Every other error still refuses it.
     */
    public static function scopingAsWarnings(array $result): array
    {
        $errors = [];
        $warnings = $result['warnings'] ?? [];
        foreach ($result['errors'] ?? [] as $error) {
            if (($error['type'] ?? '') === 'css_scoping') {
                $warnings[] = $error;
            } else {
                $errors[] = $error;
            }
        }

        return ['valid' => $errors === [], 'errors' => $errors, 'warnings' => $warnings] + $result;
    }

    /**
     * Validate widget name
     *
     * @param string $name Widget name
     * @return array Validation result
     */
    private function validateName(string $name): array
    {
        $errors = [];
        $warnings = [];

        if (empty($name)) {
            $errors[] = [
                'type' => 'invalid_name',
                'message' => 'Widget name is required',
                'suggestion' => 'Provide a unique identifier in snake_case'
            ];
            return ['errors' => $errors, 'warnings' => $warnings];
        }

        // Check format: ^[a-z][a-z0-9_]{2,49}$
        if (!preg_match('/^[a-z][a-z0-9_]{2,49}$/', $name)) {
            $errors[] = [
                'type' => 'invalid_name_format',
                'message' => "Widget name '{$name}' does not match required format",
                'suggestion' => 'Name must: start with lowercase letter, contain only lowercase letters/numbers/underscore, be 3-50 characters'
            ];
        }

        // Check for reserved names
        $reservedNames = [
            'admin', 'widget', 'elementor', 'wordpress', 'wp',
            'post', 'page', 'template', 'plugin', 'theme',
            'settings', 'config', 'system', 'core'
        ];

        if (in_array(strtolower($name), $reservedNames)) {
            $errors[] = [
                'type' => 'reserved_name',
                'message' => "Widget name '{$name}' is reserved and cannot be used",
                'suggestion' => 'Choose a different name. Reserved: ' . implode(', ', $reservedNames)
            ];
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * Validate templates
     *
     * @param string $html HTML/Twig template
     * @param string $css CSS template
     * @param string $js JavaScript template
     * @return array Validation result
     */
    private function validateTemplates(string $html, string $css, string $js): array
    {
        $errors = [];
        $warnings = [];

        // Validate Twig template
        if (!empty($html)) {
            $twigResult = $this->validateTwig($html);
            $errors = array_merge($errors, $twigResult['errors']);
            $warnings = array_merge($warnings, $twigResult['warnings']);
        }

        // Validate CSS scoping
        if (!empty($css)) {
            $cssResult = $this->validateCssScoping($css);
            $errors = array_merge($errors, $cssResult['errors']);
            $warnings = array_merge($warnings, $cssResult['warnings']);
        }

        // Validate JavaScript
        if (!empty($js)) {
            $jsResult = $this->validateJavaScript($js);
            $errors = array_merge($errors, $jsResult['errors']);
            $warnings = array_merge($warnings, $jsResult['warnings']);
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * Validate Twig syntax (basic checks)
     *
     * @param string $template Twig template
     * @return array Validation result
     */
    private function validateTwig(string $template): array
    {
        $errors = [];
        $warnings = [];

        // Check for unbalanced braces
        $openBraces = substr_count($template, '{{');
        $closeBraces = substr_count($template, '}}');
        if ($openBraces !== $closeBraces) {
            $errors[] = [
                'type' => 'twig_syntax',
                'message' => "Unbalanced output tags: {$openBraces} {{ but {$closeBraces} }}",
                'suggestion' => 'Check for missing or extra }} in template'
            ];
        }

        $openTags = substr_count($template, '{%');
        $closeTags = substr_count($template, '%}');
        if ($openTags !== $closeTags) {
            $errors[] = [
                'type' => 'twig_syntax',
                'message' => "Unbalanced control tags: {$openTags} {% but {$closeTags} %}",
                'suggestion' => 'Check for missing or extra %} in template'
            ];
        }

        // Check for dangerous variable usage
        if (strpos($template, '{{ post.') !== false) {
            $warnings[] = [
                'type' => 'twig_variable',
                'message' => "Variable 'post' does not exist in widget templates",
                'suggestion' => "Use 'items[0]' for single templates or 'items' loop for archives"
            ];
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * Validate CSS scoping
     *
     * @param string $css CSS template
     * @return array Validation result
     */
    private function validateCssScoping(string $css): array
    {
        $errors = [];
        $warnings = [];

        // Use CssValidator for strict scoping validation
        $scopingResult = $this->cssValidator->validateScoping($css);

        if (!$scopingResult['valid']) {
            // Convert scoping errors to validation errors
            foreach ($scopingResult['errors'] as $error) {
                $errors[] = [
                    'type' => $error['type'],
                    'message' => $error['message'],
                    'suggestion' => $error['suggestion'],
                    'line' => $error['line'] ?? null,
                    'selector' => $error['selector'] ?? null
                ];
            }
        }

        // Check for unbalanced braces
        $openBraces = substr_count($css, '{');
        $closeBraces = substr_count($css, '}');
        if ($openBraces !== $closeBraces) {
            $errors[] = [
                'type' => 'css_syntax',
                'message' => "Unbalanced braces: {$openBraces} { but {$closeBraces} }",
                'suggestion' => 'Check for missing or extra braces in CSS'
            ];
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * Validate JavaScript (basic checks)
     *
     * @param string $js JavaScript template
     * @return array Validation result
     */
    private function validateJavaScript(string $js): array
    {
        $errors = [];
        $warnings = [];

        // Check for dangerous patterns
        if (preg_match('/\beval\s*\(/', $js)) {
            $errors[] = [
                'type' => 'js_security',
                'message' => 'eval() is not allowed',
                'suggestion' => 'Remove eval() or use a safer alternative'
            ];
        }

        if (preg_match('/new\s+Function\s*\(/', $js)) {
            $errors[] = [
                'type' => 'js_security',
                'message' => 'Function constructor is not allowed',
                'suggestion' => 'Remove Function constructor or use a safer alternative'
            ];
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * Validate controls array
     *
     * @param array $controls Controls array
     * @return array Validation result
     */
    /**
     * A control's name, and those of any section children or repeater fields,
     * checked where they enter the system — as warnings, never errors.
     *
     * The atomic compiler writes these names into generated PHP that the site
     * then loads, and it refuses any name that is not a plain identifier
     * itself (definitions also arrive from imports and the database, past
     * this validator); that refusal is the protection. This check only tells
     * the author, when they save, that such a control will be left out of
     * the widget's V4 element.
     *
     * Not an error because this validator also gates activating and syncing
     * existing widgets: a live widget with a control named "Button Text"
     * works as a classic widget today, and must keep activating.
     */
    private function validateControlName(array $control): array
    {
        $errors = [];
        $warnings = [];

        // The warning is about the V4 element, which a site that has not
        // switched the atomic path on does not have: there it would name a
        // thing the author cannot see, and change what saving a widget says
        // compared with the release before. Off, this validator answers
        // exactly as it did then.
        if (!self::atomicPathEnabled()) {
            return ['errors' => $errors, 'warnings' => $warnings];
        }

        foreach ($this->controlNames($control) as $name) {
            // The compiler's own rule, so the two cannot drift apart.
            if (!\WPOS\Widget\Atomic\PropMap::isSafeName($name)) {
                $warnings[] = [
                    'type' => 'control_name_not_identifier',
                    'message' => sprintf('Control name %s is not a plain identifier (letters, digits, underscores), so it will be left out of the widget\'s Elementor V4 element', json_encode($name)),
                    'suggestion' => 'Use letters, digits and underscores, e.g. "card_title"',
                ];
            }
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * Whether the site has switched the atomic (V4) path on. Guarded so
     * this validator — which also gates activating and syncing widgets —
     * can never fatal because the atomic classes are absent or changed.
     */
    private static function atomicPathEnabled(): bool
    {
        $registry = '\WPOS\Widget\Atomic\AtomicRegistry';
        if (!class_exists($registry) || !method_exists($registry, 'enabled')
            || !class_exists('\WPOS\Widget\Atomic\PropMap') || !method_exists('\WPOS\Widget\Atomic\PropMap', 'isSafeName')) {
            return false;
        }

        try {
            return (bool) $registry::enabled();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * The names in one control that become props: the control's own, every
     * repeater field's, and — through sections, at any depth — those of the
     * controls a section holds. A section's own name is not among them: the
     * compiler uses it only as a panel section id, escaped, and never drops
     * it.
     *
     * @return string[]
     */
    private function controlNames(array $control): array
    {
        $names = [];

        if (($control['type'] ?? '') === 'section') {
            foreach ((array) ($control['controls'] ?? []) as $child) {
                if (is_array($child)) {
                    $names = array_merge($names, $this->controlNames($child));
                }
            }
            return $names;
        }

        if (isset($control['name']) && $control['name'] !== '') {
            $names[] = (string) $control['name'];
        }
        foreach ((array) ($control['fields'] ?? []) as $field) {
            if (is_array($field) && isset($field['name']) && $field['name'] !== '') {
                $names[] = (string) $field['name'];
            }
        }

        return $names;
    }

    private function validateControls(array $controls): array
    {
        $errors = [];
        $warnings = [];
        $controlNames = [];

        foreach ($controls as $index => $control) {
            if (!is_array($control)) {
                $errors[] = [
                    'type' => 'invalid_control',
                    'message' => "Control at index {$index} is not an array",
                    'suggestion' => 'Each control must be an array with type, name, label properties'
                ];
                continue;
            }

            // Check for type
            if (empty($control['type'])) {
                $errors[] = [
                    'type' => 'missing_control_type',
                    'message' => "Control at index {$index} is missing 'type' property",
                    'suggestion' => 'Add type property (e.g., text, color, section)'
                ];
                continue;
            }

            $nameCheck = $this->validateControlName($control);
            $errors = array_merge($errors, $nameCheck['errors']);
            $warnings = array_merge($warnings, $nameCheck['warnings']);

            // Check for duplicate names
            if (!empty($control['name'])) {
                if (in_array($control['name'], $controlNames)) {
                    $errors[] = [
                        'type' => 'duplicate_control',
                        'message' => "Duplicate control name '{$control['name']}'",
                        'suggestion' => 'Each control must have a unique name'
                    ];
                }
                $controlNames[] = $control['name'];
            }

            // Check for nested repeaters (CRITICAL - causes fatal PHP errors)
            if ($control['type'] === 'repeater' && !empty($control['fields']) && is_array($control['fields'])) {
                foreach ($control['fields'] as $field) {
                    if (isset($field['type']) && $field['type'] === 'repeater') {
                        $errors[] = [
                            'type' => 'nested_repeater',
                            'message' => "FATAL: Nested repeater detected - '{$control['name']}' contains repeater field '{$field['name']}'",
                            'suggestion' => 'Nested repeaters cause fatal PHP errors in Elementor. Use textarea with delimiter format instead (e.g., "Text|URL" per line)',
                            'severity' => 'critical'
                        ];
                    }
                }
            }

            // Shape problems that would otherwise reach a builder (nested
            // sections, unknown tabs, scalar defaults on array-valued controls).
            $shape = $this->validateControlShape($control);
            $errors = array_merge($errors, $shape['errors']);
            $warnings = array_merge($warnings, $shape['warnings']);

            // Check for nested repeaters in section controls
            if ($control['type'] === 'section' && !empty($control['controls']) && is_array($control['controls'])) {
                foreach ($control['controls'] as $sectionControl) {
                    if (isset($sectionControl['type']) && $sectionControl['type'] === 'repeater'
                        && !empty($sectionControl['fields']) && is_array($sectionControl['fields'])) {
                        foreach ($sectionControl['fields'] as $field) {
                            if (isset($field['type']) && $field['type'] === 'repeater') {
                                $errors[] = [
                                    'type' => 'nested_repeater',
                                    'message' => "FATAL: Nested repeater in section '{$control['name']}' - '{$sectionControl['name']}' contains repeater field '{$field['name']}'",
                                    'suggestion' => 'Nested repeaters cause fatal PHP errors in Elementor. Use textarea with delimiter format instead',
                                    'severity' => 'critical'
                                ];
                            }
                        }
                    }
                }
            }
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * Control types whose value is an array; a bare scalar default on one is
     * coerced by the Elementor mapper, but it is still a mistake worth naming.
     */
    private const ARRAY_VALUED_TYPES = ['slider', 'dimensions', 'gaps', 'icon', 'icons'];

    /**
     * Structural checks on one control (recursing through sections):
     *
     *  - a section inside a section is an ERROR. Elementor ends the whole
     *    request (wp_die) on a nested start_controls_section(), which no
     *    try/catch can stop; the other builders flatten it, so the widget
     *    would also behave differently per builder;
     *  - a control list entry that is not an array is an ERROR;
     *  - a section `tab` that is not content/style/advanced is a warning (it
     *    falls back to content);
     *  - a scalar `default` on a slider/dimensions/gaps/icon control is a
     *    warning (coerced to the shape the control expects).
     *
     * @param array $control  One control
     * @param bool  $inSection Whether $control sits inside a section already
     * @return array{errors: array, warnings: array}
     */
    private function validateControlShape(array $control, bool $inSection = false): array
    {
        $errors = [];
        $warnings = [];
        $type = is_string($control['type'] ?? null) ? strtolower($control['type']) : '';
        $label = is_scalar($control['name'] ?? null) && $control['name'] !== '' ? (string) $control['name'] : '(unnamed)';

        if ($type === 'section') {
            if ($inSection) {
                $errors[] = [
                    'type' => 'nested_section',
                    'message' => "Section '{$label}' is nested inside another section",
                    'suggestion' => 'Sections cannot be nested (Elementor aborts the request on one). Put the controls directly in a single section, or make it a sibling section',
                    'severity' => 'critical'
                ];
            }

            if (isset($control['tab']) && !\WPOS\Control\TabNormalizer::isKnown($control['tab'])) {
                $warnings[] = [
                    'type' => 'unknown_tab',
                    'message' => "Section '{$label}' has an unknown tab value; it will be shown in the Content tab",
                    'suggestion' => "Use 'content', 'style' or 'advanced'"
                ];
            }

            if (isset($control['controls']) && !is_array($control['controls'])) {
                $errors[] = [
                    'type' => 'invalid_control',
                    'message' => "Section '{$label}' has a 'controls' value that is not an array",
                    'suggestion' => 'A section\'s controls must be an array of control objects'
                ];
                return ['errors' => $errors, 'warnings' => $warnings];
            }

            foreach ((array) ($control['controls'] ?? []) as $index => $child) {
                if (!is_array($child)) {
                    $errors[] = [
                        'type' => 'invalid_control',
                        'message' => "Control at index {$index} in section '{$label}' is not an array",
                        'suggestion' => 'Each control must be an array with type, name, label properties'
                    ];
                    continue;
                }
                $childResult = $this->validateControlShape($child, true);
                $errors = array_merge($errors, $childResult['errors']);
                $warnings = array_merge($warnings, $childResult['warnings']);
            }

            return ['errors' => $errors, 'warnings' => $warnings];
        }

        if (in_array($type, self::ARRAY_VALUED_TYPES, true) && isset($control['default']) && !is_array($control['default'])) {
            $warnings[] = [
                'type' => 'scalar_default_on_array_control',
                'message' => "Control '{$label}' is a {$type} but its default is a single value, not an array",
                'suggestion' => $type === 'slider'
                    ? 'Use {"size": 10, "unit": "px"} as the default'
                    : 'Use an array default matching the control (see the control type reference)'
            ];
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }
}
