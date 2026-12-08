<?php
/**
 * Responsive Control Handler
 *
 * Manages responsive control variants for desktop, tablet, and mobile devices
 *
 * @package WPOS
 */

namespace WPOS\Control;

defined('ABSPATH') || exit;

use WPOS\Template\OutputEscaper;

/**
 * Handles responsive control logic and media query generation
 */
class ResponsiveControlHandler {

    /**
     * Responsive breakpoints (matches Elementor defaults)
     */
    const BREAKPOINTS = [
        'mobile' => 767,   // Max width for mobile
        'tablet' => 1024,  // Max width for tablet
        // Desktop is default (no max-width)
    ];

    /**
     * Device order for CSS generation (mobile-first approach)
     */
    const DEVICE_ORDER = ['mobile', 'tablet', 'desktop'];

    /**
     * Get responsive control value for a specific device
     *
     * @param array $settings Widget settings
     * @param string $control_name Base control name
     * @param string $device Device (desktop, tablet, mobile)
     * @return mixed|null Control value for device, or null if not set
     */
    public static function getResponsiveValue(array $settings, string $control_name, string $device = 'desktop') {
        // Desktop uses base control name
        if ($device === 'desktop') {
            return $settings[$control_name] ?? null;
        }

        // Check for device-specific variant
        $device_key = $control_name . '_' . $device;
        if (isset($settings[$device_key])) {
            return $settings[$device_key];
        }

        // Fall back to larger device (responsive inheritance)
        if ($device === 'mobile') {
            // Mobile falls back to tablet, then desktop
            $tablet_value = self::getResponsiveValue($settings, $control_name, 'tablet');
            if ($tablet_value !== null) {
                return $tablet_value;
            }
        }

        // All devices fall back to desktop
        return $settings[$control_name] ?? null;
    }

    /**
     * Generate responsive CSS from control values
     *
     * @param array $settings Widget settings
     * @param string $control_name Base control name
     * @param string $selector CSS selector
     * @param string $property CSS property
     * @param string $unit Optional CSS unit (will append if value is numeric)
     * @return string Generated CSS with media queries
     */
    public static function generateResponsiveCSS(
        array $settings,
        string $control_name,
        string $selector,
        string $property,
        string $unit = ''
    ): string {
        $css = '';
        $values = [];

        // Collect values for each device
        foreach (self::DEVICE_ORDER as $device) {
            $value = self::getResponsiveValue($settings, $control_name, $device);
            if ($value !== null && $value !== '') {
                $values[$device] = $value;
            }
        }

        if (empty($values)) {
            return '';
        }

        // Generate CSS for each device
        foreach (self::DEVICE_ORDER as $device) {
            if (!isset($values[$device])) {
                continue;
            }

            $value = $values[$device];

            // Skip if value is an array (complex controls handled separately)
            if (is_array($value)) {
                continue;
            }

            // The value is a setting anyone who can edit the page controls, printed into an inline <style>:
            // numbers stay numbers, colours are checked as colours, the rest cannot leave the declaration (C3).
            $formatted_value = self::cssValue($value, $property, $unit);
            if ($formatted_value === '') {
                continue;
            }
            $rule = "$selector { $property: $formatted_value; }\n";

            if ($device === 'desktop') {
                // Desktop CSS (no media query)
                $css .= $rule;
            } elseif ($device === 'tablet') {
                // Tablet media query
                $css .= "@media (max-width: " . self::BREAKPOINTS['tablet'] . "px) {\n";
                $css .= "  " . $rule;
                $css .= "}\n";
            } elseif ($device === 'mobile') {
                // Mobile media query
                $css .= "@media (max-width: " . self::BREAKPOINTS['mobile'] . "px) {\n";
                $css .= "  " . $rule;
                $css .= "}\n";
            }
        }

        return $css;
    }

    /**
     * A single responsive value, escaped for the property it is printed into.
     *
     * @param mixed  $value    Setting value for one device
     * @param string $property CSS property name
     * @param string $unit     Unit the control pattern appends to a number
     * @return string '' when nothing safe is left of the value
     */
    private static function cssValue($value, string $property, string $unit): string {
        if (is_numeric($value)) {
            return (string) $value . ($unit !== '' ? OutputEscaper::cssUnit($unit) : '');
        }
        if (stripos($property, 'color') !== false) {
            return OutputEscaper::cssColor($value);
        }

        return OutputEscaper::cssDeclarationValue($value);
    }

    /**
     * Generate responsive CSS for dimensions control (top, right, bottom, left)
     *
     * @param array $settings Widget settings
     * @param string $control_name Base control name
     * @param string $selector CSS selector
     * @param string $property CSS property (margin, padding, etc.)
     * @return string Generated CSS with media queries
     */
    public static function generateResponsiveDimensionsCSS(
        array $settings,
        string $control_name,
        string $selector,
        string $property
    ): string {
        $css = '';

        foreach (self::DEVICE_ORDER as $device) {
            $value = self::getResponsiveValue($settings, $control_name, $device);

            if (empty($value) || !is_array($value)) {
                continue;
            }

            $unit = OutputEscaper::cssUnit($value['unit'] ?? 'px');
            $parts = [];

            foreach (['top', 'right', 'bottom', 'left'] as $side) {
                $parts[] = isset($value[$side]) && $value[$side] !== ''
                    ? OutputEscaper::cssNumber($value[$side], '0') . $unit
                    : '0';
            }

            $css_value = implode(' ', $parts);
            $rule = "$selector { $property: $css_value; }\n";

            if ($device === 'desktop') {
                $css .= $rule;
            } elseif ($device === 'tablet') {
                $css .= "@media (max-width: " . self::BREAKPOINTS['tablet'] . "px) {\n";
                $css .= "  " . $rule;
                $css .= "}\n";
            } elseif ($device === 'mobile') {
                $css .= "@media (max-width: " . self::BREAKPOINTS['mobile'] . "px) {\n";
                $css .= "  " . $rule;
                $css .= "}\n";
            }
        }

        return $css;
    }

    /**
     * Check if a control has responsive values
     *
     * @param array $settings Widget settings
     * @param string $control_name Base control name
     * @return bool True if any device-specific values exist
     */
    public static function hasResponsiveValues(array $settings, string $control_name): bool {
        // Check if desktop value exists
        if (isset($settings[$control_name])) {
            return true;
        }

        // Check for device variants
        foreach (['tablet', 'mobile'] as $device) {
            if (isset($settings[$control_name . '_' . $device])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get all device values for a responsive control
     *
     * @param array $settings Widget settings
     * @param string $control_name Base control name
     * @return array Associative array with device keys (desktop, tablet, mobile)
     */
    public static function getAllDeviceValues(array $settings, string $control_name): array {
        $values = [];

        foreach (['desktop', 'tablet', 'mobile'] as $device) {
            $value = self::getResponsiveValue($settings, $control_name, $device);
            if ($value !== null) {
                $values[$device] = $value;
            }
        }

        return $values;
    }

    /**
     * Get Elementor breakpoints from settings
     *
     * @return array Breakpoints configuration
     */
    public static function getElementorBreakpoints(): array {
        // Try to get Elementor's custom breakpoints if available
        if (class_exists('\Elementor\Core\Breakpoints\Manager')) {
            try {
                $breakpoints_manager = \Elementor\Plugin::$instance->breakpoints;
                $active_breakpoints = $breakpoints_manager->get_active_breakpoints();

                $custom = [];
                foreach ($active_breakpoints as $breakpoint) {
                    $custom[$breakpoint->get_name()] = $breakpoint->get_value();
                }

                if (!empty($custom)) {
                    return $custom;
                }
            } catch (\Exception $e) {
                // Fall back to defaults
            }
        }

        return self::BREAKPOINTS;
    }
}
