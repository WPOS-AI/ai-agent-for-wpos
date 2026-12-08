<?php
/**
 * Control Renderer - Standardizes control CSS rendering
 *
 * Provides consistent rendering of control values into CSS.
 * Handles different control types (color, dimensions, typography, etc.)
 * and generates properly scoped CSS rules.
 *
 * @package WPOS\Template
 */

namespace WPOS\Template;

defined('ABSPATH') || exit;

class ControlRenderer {

    /**
     * Render control value into CSS
     *
     * @param array $control Control definition
     * @param mixed $value Control value
     * @param string $widgetId Widget ID for scoping
     * @return string Generated CSS
     * @throws \Exception If control type is unknown
     */
    public function render(array $control, $value, string $widgetId): string {
        $type = $control['type'] ?? '';

        if (empty($type)) {
            throw new \Exception('Control type is required');
        }

        // Skip if no value
        if ($value === null || $value === '') {
            return '';
        }

        // Skip if no selectors defined
        if (empty($control['selectors'])) {
            return '';
        }

        // Route to appropriate renderer based on type
        $method = 'render' . ucfirst($type);

        if (!method_exists($this, $method)) {
            // Fallback to generic renderer for unknown types
            return $this->renderGeneric($control, $value, $widgetId);
        }

        return $this->$method($control, $value, $widgetId);
    }

    /**
     * Render color control
     *
     * @param array $control Control definition
     * @param mixed $value Color value (string: hex, rgb, rgba)
     * @param string $widgetId Widget ID
     * @return string Generated CSS
     */
    private function renderColor(array $control, $value, string $widgetId): string {
        $css = '';

        foreach ($control['selectors'] as $selector => $property) {
            // Replace {{WRAPPER}} with widget ID
            $selector = $this->scopeSelector($selector, $widgetId);

            // Generate CSS rule
            $css .= sprintf(
                "%s { %s: %s; }\n",
                $selector,
                $property,
                esc_attr($value)
            );
        }

        return $css;
    }

    /**
     * Render dimensions control (margin, padding, border-width)
     *
     * @param array $control Control definition
     * @param mixed $value Dimensions value {top, right, bottom, left, unit}
     * @param string $widgetId Widget ID
     * @return string Generated CSS
     */
    private function renderDimensions(array $control, $value, string $widgetId): string {
        if (!is_array($value)) {
            return '';
        }

        $css = '';
        $top = $value['top'] ?? '0';
        $right = $value['right'] ?? '0';
        $bottom = $value['bottom'] ?? '0';
        $left = $value['left'] ?? '0';
        $unit = $value['unit'] ?? 'px';

        foreach ($control['selectors'] as $selector => $property) {
            // Replace {{WRAPPER}} with widget ID
            $selector = $this->scopeSelector($selector, $widgetId);

            // Generate CSS rule with all four sides
            $css .= sprintf(
                "%s { %s-top: %s%s; %s-right: %s%s; %s-bottom: %s%s; %s-left: %s%s; }\n",
                $selector,
                $property, $top, $unit,
                $property, $right, $unit,
                $property, $bottom, $unit,
                $property, $left, $unit
            );
        }

        return $css;
    }

    /**
     * Render typography control
     *
     * @param array $control Control definition
     * @param mixed $value Typography value {font_family, font_size, font_weight, line_height, etc.}
     * @param string $widgetId Widget ID
     * @return string Generated CSS
     */
    private function renderTypography(array $control, $value, string $widgetId): string {
        if (!is_array($value)) {
            return '';
        }

        $css = '';

        foreach ($control['selectors'] as $selector => $property) {
            // Replace {{WRAPPER}} with widget ID
            $selector = $this->scopeSelector($selector, $widgetId);

            $rules = [];

            // Font family
            if (!empty($value['font_family'])) {
                $rules[] = sprintf('font-family: %s', esc_attr($value['font_family']));
            }

            // Font size
            if (!empty($value['font_size'])) {
                $size = $value['font_size'];
                $unit = $value['font_size_unit'] ?? 'px';
                $rules[] = sprintf('font-size: %s%s', $size, $unit);
            }

            // Font weight
            if (!empty($value['font_weight'])) {
                $rules[] = sprintf('font-weight: %s', esc_attr($value['font_weight']));
            }

            // Line height
            if (!empty($value['line_height'])) {
                $height = $value['line_height'];
                $unit = $value['line_height_unit'] ?? '';
                $rules[] = sprintf('line-height: %s%s', $height, $unit);
            }

            // Letter spacing
            if (!empty($value['letter_spacing'])) {
                $spacing = $value['letter_spacing'];
                $unit = $value['letter_spacing_unit'] ?? 'px';
                $rules[] = sprintf('letter-spacing: %s%s', $spacing, $unit);
            }

            // Text transform
            if (!empty($value['text_transform'])) {
                $rules[] = sprintf('text-transform: %s', esc_attr($value['text_transform']));
            }

            // Text decoration
            if (!empty($value['text_decoration'])) {
                $rules[] = sprintf('text-decoration: %s', esc_attr($value['text_decoration']));
            }

            // Text style (italic)
            if (!empty($value['font_style']) && $value['font_style'] === 'italic') {
                $rules[] = 'font-style: italic';
            }

            if (!empty($rules)) {
                $css .= sprintf(
                    "%s { %s }\n",
                    $selector,
                    implode('; ', $rules) . ';'
                );
            }
        }

        return $css;
    }

    /**
     * Render slider control
     *
     * @param array $control Control definition
     * @param mixed $value Slider value {size, unit}
     * @param string $widgetId Widget ID
     * @return string Generated CSS
     */
    private function renderSlider(array $control, $value, string $widgetId): string {
        if (!is_array($value)) {
            return '';
        }

        $size = $value['size'] ?? '0';
        $unit = $value['unit'] ?? 'px';
        $css = '';

        foreach ($control['selectors'] as $selector => $property) {
            // Replace {{WRAPPER}} with widget ID
            $selector = $this->scopeSelector($selector, $widgetId);

            // Generate CSS rule
            $css .= sprintf(
                "%s { %s: %s%s; }\n",
                $selector,
                $property,
                $size,
                $unit
            );
        }

        return $css;
    }

    /**
     * Render gaps control (row/column gaps)
     *
     * @param array $control Control definition
     * @param mixed $value Gaps value {row, column, unit}
     * @param string $widgetId Widget ID
     * @return string Generated CSS
     */
    private function renderGaps(array $control, $value, string $widgetId): string {
        if (!is_array($value)) {
            return '';
        }

        $row = $value['row'] ?? '0';
        $column = $value['column'] ?? '0';
        $unit = $value['unit'] ?? 'px';
        $css = '';

        foreach ($control['selectors'] as $selector => $property) {
            // Replace {{WRAPPER}} with widget ID
            $selector = $this->scopeSelector($selector, $widgetId);

            // Generate CSS rule (gap property takes row and column)
            $css .= sprintf(
                "%s { %s: %s%s %s%s; }\n",
                $selector,
                $property,
                $row,
                $unit,
                $column,
                $unit
            );
        }

        return $css;
    }

    /**
     * Render border control
     *
     * @param array $control Control definition
     * @param mixed $value Border value {width, style, color}
     * @param string $widgetId Widget ID
     * @return string Generated CSS
     */
    private function renderBorder(array $control, $value, string $widgetId): string {
        if (!is_array($value)) {
            return '';
        }

        $css = '';

        foreach ($control['selectors'] as $selector => $property) {
            // Replace {{WRAPPER}} with widget ID
            $selector = $this->scopeSelector($selector, $widgetId);

            $rules = [];

            // Border width
            if (isset($value['width']) && is_array($value['width'])) {
                $top = $value['width']['top'] ?? '0';
                $right = $value['width']['right'] ?? '0';
                $bottom = $value['width']['bottom'] ?? '0';
                $left = $value['width']['left'] ?? '0';
                $unit = $value['width']['unit'] ?? 'px';

                $rules[] = sprintf(
                    'border-width: %s%s %s%s %s%s %s%s',
                    $top, $unit, $right, $unit, $bottom, $unit, $left, $unit
                );
            }

            // Border style
            if (!empty($value['style'])) {
                $rules[] = sprintf('border-style: %s', esc_attr($value['style']));
            }

            // Border color
            if (!empty($value['color'])) {
                $rules[] = sprintf('border-color: %s', esc_attr($value['color']));
            }

            if (!empty($rules)) {
                $css .= sprintf(
                    "%s { %s }\n",
                    $selector,
                    implode('; ', $rules) . ';'
                );
            }
        }

        return $css;
    }

    /**
     * Render URL control
     *
     * @param array $control Control definition
     * @param mixed $value URL value {url, is_external, nofollow} or string
     * @param string $widgetId Widget ID
     * @return string Generated CSS (typically background-image)
     */
    private function renderUrl(array $control, $value, string $widgetId): string {
        // Extract URL string from array if needed
        if (is_array($value)) {
            $value = $value['url'] ?? '';
        }

        if (empty($value)) {
            return '';
        }

        $css = '';

        foreach ($control['selectors'] as $selector => $property) {
            // Replace {{WRAPPER}} with widget ID
            $selector = $this->scopeSelector($selector, $widgetId);

            // If property is background-image, wrap URL
            if ($property === 'background-image') {
                $value = sprintf('url(%s)', esc_url($value));
            }

            // Generate CSS rule
            $css .= sprintf(
                "%s { %s: %s; }\n",
                $selector,
                $property,
                $value
            );
        }

        return $css;
    }

    /**
     * Render generic control (text, number, select, etc.)
     *
     * @param array $control Control definition
     * @param mixed $value Control value
     * @param string $widgetId Widget ID
     * @return string Generated CSS
     */
    private function renderGeneric(array $control, $value, string $widgetId): string {
        $css = '';

        // Convert arrays to appropriate string format
        if (is_array($value)) {
            // Try to extract sensible value
            if (isset($value['size']) && isset($value['unit'])) {
                $value = $value['size'] . $value['unit'];
            } elseif (isset($value['url'])) {
                $value = $value['url'];
            } else {
                // Can't handle this array format
                return '';
            }
        }

        foreach ($control['selectors'] as $selector => $property) {
            // Replace {{WRAPPER}} with widget ID
            $selector = $this->scopeSelector($selector, $widgetId);

            // Generate CSS rule
            $css .= sprintf(
                "%s { %s: %s; }\n",
                $selector,
                $property,
                esc_attr($value)
            );
        }

        return $css;
    }

    /**
     * Scope a selector with widget ID
     *
     * Replaces {{WRAPPER}} placeholder with actual widget ID
     *
     * @param string $selector CSS selector
     * @param string $widgetId Widget ID
     * @return string Scoped selector
     */
    private function scopeSelector(string $selector, string $widgetId): string {
        return str_replace('{{WRAPPER}}', '#' . $widgetId, $selector);
    }
}
