<?php
/**
 * Validation of new or changed native V4 nodes written by the V3 driver
 * (02 §3.4) with Elementor's own parsers:
 * Props_Parser::make( $class::get_props_schema() )->parse( $settings ) and
 * Style_Parser::make( Style_Schema::get() )->parse( $style ) per styles entry.
 * Port of ULTRA includes/core/class-validator.php (validate_atomic_node,
 * props_schema_for, parse_errors_text). Failure is el_v4_invalid.
 *
 * Scope: exactly the node given. Its children are not validated here (the
 * writer calls validate() for each new or changed V4 node and skips
 * byte-identical ones, 02 §3.4), so the instance is built without children.
 * A node whose type is registered but is not atomic (a V3 node) has nothing
 * to check and passes. The ULTRA "truthfulness gates" (style props absent
 * from Style_Schema, R-rules) are not ported: 02 §3.4 asks for the parsers'
 * verdict and nothing else.
 *
 * Elementor facts (Elementor 4.3.5):
 * - modules/atomic-widgets/elements/base/has-atomic-base.php:170-181
 *   parse_atomic_settings() throws "Settings validation failed. <errors>" when
 *   Props_Parser::parse() is invalid; :101-125 parse_atomic_styles() logs and
 *   DROPS an invalid style (no throw). 02 §3.4 refuses both, so a style that
 *   Elementor would silently drop is reported rather than lost.
 * - modules/atomic-widgets/parsers/props-parser.php:87-95, style-parser.php:254-262
 *   (parse() = validate + sanitize, errors merged).
 * - core/utils/api/parse-errors.php:39-47 to_string(): "key: error, key: error".
 * - modules/atomic-widgets/module.php:204-206,219-222 atomic element types are
 *   registered only when experiment e_atomic_elements is active, so with the
 *   Atomic Editor off a V4 node cannot be instantiated: el_v4_unavailable.
 * - modules/mcp/utils/mcp-v4-gate.php:34-36 is_atomic_editor_active()
 *   (Elementor 4.3+), same experiment.
 *
 * @package WPOS\ElementorEngine\Driver\V3
 */

namespace WPOS\ElementorEngine\Driver\V3;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Contract\ErrorCodes;
use WPOS\ElementorEngine\EngineError;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class AtomicValidator
{
    /** Experiment name of the Atomic Editor (modules/atomic-widgets/module.php:177, Elementor 4.3.5). */
    public const ATOMIC_EXPERIMENT = 'e_atomic_elements';

    /** @var (\Closure():bool)|null overrides the Atomic Editor check (tests) */
    private ?\Closure $atomicEditorActive;

    /**
     * @param (\Closure():bool)|null $atomicEditorActive replaces Elementor's
     *        Atomic Editor check; null = ask Elementor (only tests pass one)
     */
    public function __construct(?\Closure $atomicEditorActive = null)
    {
        $this->atomicEditorActive = $atomicEditorActive;
    }

    /**
     * @param array<string,mixed> $node a V4 node
     * @throws EngineError el_v4_invalid, el_v4_unavailable
     *
     * @see spec/elementor-engine/02-drivers.md §3.4
     */
    public function validate(array $node): void
    {
        $problems = $this->problems($node);
        if ($problems !== []) {
            throw self::invalid($node, $problems);
        }
    }

    /**
     * Parser messages for $node, empty when valid (validate() without throwing).
     * Still throws el_v4_unavailable: that is not a problem of the node.
     *
     * @param array<string,mixed> $node
     * @return list<string>
     * @throws EngineError el_v4_unavailable
     */
    public function problems(array $node): array
    {
        $this->assertAvailable();

        $elType = isset($node['elType']) && is_string($node['elType']) ? $node['elType'] : '';
        $widgetType = isset($node['widgetType']) && is_string($node['widgetType']) ? $node['widgetType'] : null;
        if ($elType === '') {
            return ['elType: missing_or_invalid'];
        }

        // Validate this node only: Element_Base::get_data_for_save() recurses into
        // children (includes/base/element-base.php:675-693, Elementor 4.3.5).
        $data = $node;
        $data['elements'] = [];

        try {
            // includes/managers/elements.php:79-99 (Elementor 4.3.5): null for an
            // unregistered type or a constructor that throws.
            $instance = \Elementor\Plugin::$instance->elements_manager->create_element_instance($data);
        } catch (\Throwable $e) {
            return ['instance: ' . self::clean($e->getMessage())];
        }
        if ($instance === null) {
            return ['type: ' . self::typeLabel($elType, $widgetType) . ' is not a registered element type'];
        }
        if (!self::isAtomic($instance)) {
            return []; // A V3 node: 02 §3.4 does not apply.
        }

        $problems = [];

        // Settings phase: has-atomic-base.php:170-181 (Elementor 4.3.5).
        if (isset($node['settings']) && !is_array($node['settings'])) {
            $problems[] = self::settingsMessage('invalid_type');
        } else {
            $settings = isset($node['settings']) ? $node['settings'] : [];
            try {
                // has-atomic-base.php:403-415 get_props_schema() (public static);
                // parsers/props-parser.php:87-95 (Elementor 4.3.5).
                $schema = $instance::get_props_schema();
                $result = \Elementor\Modules\AtomicWidgets\Parsers\Props_Parser::make($schema)->parse($settings);
                if (!$result->is_valid()) {
                    $problems[] = self::settingsMessage(self::errorsText($result));
                }
            } catch (\Throwable $e) {
                $problems[] = self::settingsMessage(self::clean($e->getMessage()));
            }
        }

        // Styles phase: has-atomic-base.php:101-125 (Elementor 4.3.5).
        $styles = $node['styles'] ?? [];
        if (!is_array($styles)) {
            $problems[] = 'styles: invalid_type';
            $styles = [];
        }
        if ($styles !== []) {
            try {
                // styles/style-schema.php:36 Style_Schema::get(),
                // parsers/style-parser.php:254-262 (Elementor 4.3.5).
                $parser = \Elementor\Modules\AtomicWidgets\Parsers\Style_Parser::make(
                    \Elementor\Modules\AtomicWidgets\Styles\Style_Schema::get()
                );
                foreach ($styles as $styleId => $style) {
                    if (!is_array($style)) {
                        $problems[] = self::styleMessage((string) $styleId, 'invalid_type');
                        continue;
                    }
                    try {
                        $result = $parser->parse($style);
                        if (!$result->is_valid()) {
                            $problems[] = self::styleMessage((string) $styleId, self::errorsText($result));
                        }
                    } catch (\Throwable $e) {
                        $problems[] = self::styleMessage((string) $styleId, self::clean($e->getMessage()));
                    }
                }
            } catch (\Throwable $e) {
                $problems[] = 'styles: ' . self::clean($e->getMessage());
            }
        }

        // Authoritative fallback, as ULTRA: when the replay found nothing, Elementor's
        // own save step must not throw either (has-atomic-base.php:247-275, 4.3.5).
        if ($problems === []) {
            try {
                $instance->get_data_for_save();
            } catch (\Throwable $e) {
                $problems[] = 'save: ' . self::clean($e->getMessage());
            }
        }

        return $problems;
    }

    /**
     * el_v4_invalid for $node with $problems (07: {id}, {details}).
     *
     * @param array<string,mixed> $node
     * @param list<string> $problems
     */
    public static function invalid(array $node, array $problems): EngineError
    {
        $id = isset($node['id']) && is_scalar($node['id']) && (string) $node['id'] !== '' ? (string) $node['id'] : '(no id)';
        return EngineError::make(ErrorCodes::EL_V4_INVALID, [
            'id' => $id,
            'details' => implode('; ', $problems),
            'type' => self::typeLabel(
                isset($node['elType']) && is_string($node['elType']) ? $node['elType'] : '',
                isset($node['widgetType']) && is_string($node['widgetType']) ? $node['widgetType'] : null
            ),
            'problems' => array_values($problems),
        ]);
    }

    /** The problem line of a failed settings parse. */
    public static function settingsMessage(string $errors): string
    {
        return 'settings: ' . ($errors !== '' ? $errors : 'invalid');
    }

    /** The problem line of a failed parse of styles entry $styleId. */
    public static function styleMessage(string $styleId, string $errors): string
    {
        return 'styles.' . $styleId . ': ' . ($errors !== '' ? $errors : 'invalid');
    }

    /** "widget:e-heading" for widgets, the elType otherwise. */
    public static function typeLabel(string $elType, ?string $widgetType): string
    {
        if ($elType === 'widget') {
            return 'widget:' . ($widgetType ?? '');
        }
        return $elType;
    }

    /**
     * The reason of el_v4_unavailable, or null when V4 nodes can be validated.
     */
    public static function unavailableReason(bool $elementorLoaded, bool $atomicEditorActive, bool $parsersPresent): ?string
    {
        if (!$elementorLoaded) {
            return 'Elementor is not active';
        }
        if (!$atomicEditorActive) {
            return 'the Atomic Editor is off (Elementor → Settings → Atomic Editor)';
        }
        if (!$parsersPresent) {
            return 'this Elementor has no atomic parsers (Props_Parser, Style_Parser, Style_Schema)';
        }
        return null;
    }

    /** @throws EngineError el_v4_unavailable */
    private function assertAvailable(): void
    {
        $loaded = function_exists('did_action') && did_action('elementor/loaded') > 0
            && class_exists('\Elementor\Plugin') && isset(\Elementor\Plugin::$instance);
        $atomic = $loaded && $this->atomicEditorOn();
        // Feature detection of the parsers (paths cited in the file header, Elementor 4.3.5).
        $parsers = $loaded
            && class_exists('\Elementor\Modules\AtomicWidgets\Parsers\Props_Parser')
            && class_exists('\Elementor\Modules\AtomicWidgets\Parsers\Style_Parser')
            && class_exists('\Elementor\Modules\AtomicWidgets\Styles\Style_Schema');
        $reason = self::unavailableReason($loaded, $atomic, $parsers);
        if ($reason !== null) {
            throw EngineError::make(ErrorCodes::EL_V4_UNAVAILABLE, ['reason' => $reason]);
        }
    }

    private function atomicEditorOn(): bool
    {
        if ($this->atomicEditorActive !== null) {
            return (bool) ($this->atomicEditorActive)();
        }
        try {
            // modules/mcp/utils/mcp-v4-gate.php:34-36 (Elementor 4.3+).
            if (class_exists('\Elementor\Modules\Mcp\Utils\Mcp_V4_Gate')) {
                return \Elementor\Modules\Mcp\Utils\Mcp_V4_Gate::is_atomic_editor_active();
            }
            // modules/atomic-widgets/module.php:596-598 (Elementor 4.3.5): same experiment.
            $experiments = \Elementor\Plugin::$instance->experiments ?? null;
            return $experiments !== null && (bool) $experiments->is_feature_active(self::ATOMIC_EXPERIMENT);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** @param object $instance */
    private static function isAtomic($instance): bool
    {
        // modules/atomic-widgets/utils/utils.php:15-18 (Elementor 4.3.5).
        if (class_exists('\Elementor\Modules\AtomicWidgets\Utils\Utils')) {
            return \Elementor\Modules\AtomicWidgets\Utils\Utils::is_atomic($instance);
        }
        return method_exists($instance, 'get_props_schema');
    }

    /**
     * Parse_Result::errors()->to_string() (core/utils/api/parse-errors.php:39-47, Elementor 4.3.5).
     *
     * @param object $result
     */
    private static function errorsText($result): string
    {
        try {
            $errors = $result->errors();
            return is_object($errors) && method_exists($errors, 'to_string') ? (string) $errors->to_string() : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** Elementor escapes its exception text (esc_html in has-atomic-base.php:177, Elementor 4.3.5). */
    private static function clean(string $message): string
    {
        return html_entity_decode($message, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
