<?php
/**
 * Render Attribute Manager
 *
 * Manages HTML attributes for template rendering with automatic sanitization
 *
 * @package WPOS
 */

namespace WPOS\Template;

defined('ABSPATH') || exit;

/**
 * Manages HTML element attributes for clean, sanitized template output
 */
class RenderAttributeManager {

    /**
     * Stored attributes for each element
     *
     * @var array
     */
    private $attributes = [];

    /**
     * Add an attribute to an element
     *
     * @param string $element Element key (e.g., 'wrapper', 'content', 'title')
     * @param string $key Attribute name (e.g., 'class', 'id', 'data-value')
     * @param mixed $value Attribute value (string or array for class)
     * @param bool $overwrite If true, replaces existing value; if false, appends
     * @return void
     */
    public function addAttribute(string $element, string $key, $value, bool $overwrite = false): void {
        if (!isset($this->attributes[$element])) {
            $this->attributes[$element] = [];
        }

        if (!isset($this->attributes[$element][$key])) {
            $this->attributes[$element][$key] = [];
        }

        // Handle array values (for class attribute)
        if (is_array($value)) {
            if ($overwrite) {
                $this->attributes[$element][$key] = $value;
            } else {
                $this->attributes[$element][$key] = array_merge(
                    $this->attributes[$element][$key],
                    $value
                );
            }
        } else {
            // Handle scalar values
            if ($overwrite) {
                $this->attributes[$element][$key] = [$value];
            } else {
                $this->attributes[$element][$key][] = $value;
            }
        }
    }

    /**
     * Set attribute (alias for addAttribute with overwrite=true)
     *
     * @param string $element Element key
     * @param string $key Attribute name
     * @param mixed $value Attribute value
     * @return void
     */
    public function setAttribute(string $element, string $key, $value): void {
        $this->addAttribute($element, $key, $value, true);
    }

    /**
     * Remove an attribute from an element
     *
     * @param string $element Element key
     * @param string $key Attribute name
     * @return void
     */
    public function removeAttribute(string $element, string $key): void {
        if (isset($this->attributes[$element][$key])) {
            unset($this->attributes[$element][$key]);
        }
    }

    /**
     * Get attribute value(s) for an element
     *
     * @param string $element Element key
     * @param string $key Attribute name
     * @return array Attribute values
     */
    public function getAttribute(string $element, string $key): array {
        return $this->attributes[$element][$key] ?? [];
    }

    /**
     * Check if element has attribute
     *
     * @param string $element Element key
     * @param string $key Attribute name
     * @return bool
     */
    public function hasAttribute(string $element, string $key): bool {
        return isset($this->attributes[$element][$key]);
    }

    /**
     * Render all attributes for an element as HTML string
     *
     * @param string $element Element key
     * @return string Sanitized HTML attributes string
     */
    public function renderAttributes(string $element): string {
        if (!isset($this->attributes[$element])) {
            return '';
        }

        $output = [];

        foreach ($this->attributes[$element] as $key => $values) {
            if (empty($values)) {
                continue;
            }

            // Sanitize attribute name
            $key = sanitize_key($key);

            // Handle different attribute types
            if ($key === 'class') {
                // Classes: merge, filter, and implode
                $classes = array_filter(array_unique($values));
                if (!empty($classes)) {
                    $output[] = 'class="' . esc_attr(implode(' ', $classes)) . '"';
                }
            } elseif ($key === 'style') {
                // Styles: merge and implode with semicolons
                $styles = array_filter($values);
                if (!empty($styles)) {
                    $style_string = implode('; ', $styles);
                    // Ensure ends with semicolon
                    if (!str_ends_with($style_string, ';')) {
                        $style_string .= ';';
                    }
                    $output[] = 'style="' . esc_attr($style_string) . '"';
                }
            } elseif (str_starts_with($key, 'data-') || str_starts_with($key, 'aria-')) {
                // Data/ARIA attributes: use last value
                $value = end($values);
                $output[] = $key . '="' . esc_attr($value) . '"';
            } else {
                // Regular attributes: use last value
                $value = end($values);
                if ($value !== null && $value !== '') {
                    $output[] = $key . '="' . esc_attr($value) . '"';
                }
            }
        }

        return implode(' ', $output);
    }

    /**
     * Get all stored attributes (for debugging)
     *
     * @return array
     */
    public function getAllAttributes(): array {
        return $this->attributes;
    }

    /**
     * Reset all attributes
     *
     * @return void
     */
    public function reset(): void {
        $this->attributes = [];
    }

    /**
     * Initialize common widget attributes
     *
     * @param string $widgetId Unique widget ID
     * @param array $settings Widget settings
     * @return void
     */
    public function initializeWidgetAttributes(string $widgetId, array $settings): void {
        // Wrapper element
        $this->addAttribute('wrapper', 'id', $widgetId);
        $this->addAttribute('wrapper', 'class', 'wpc-widget');
        $this->addAttribute('wrapper', 'class', 'wpc-widget-' . ($settings['_widget_name'] ?? 'unknown'));
        // Legacy compat classes for existing widget CSS targeting .ewb-widget
        $this->addAttribute('wrapper', 'class', 'ewb-widget');
        $this->addAttribute('wrapper', 'class', 'ewb-widget-' . ($settings['_widget_name'] ?? 'unknown'));

        // Add custom CSS classes from settings
        if (!empty($settings['css_classes'])) {
            $custom_classes = array_map('trim', explode(' ', $settings['css_classes']));
            foreach ($custom_classes as $class) {
                if (!empty($class)) {
                    $this->addAttribute('wrapper', 'class', sanitize_html_class($class));
                }
            }
        }

        // Add custom CSS ID from settings
        if (!empty($settings['css_id'])) {
            $this->setAttribute('wrapper', 'id', sanitize_html_class($settings['css_id']));
        }

        // Add animation classes if enabled
        if (!empty($settings['_animation'])) {
            $this->addAttribute('wrapper', 'class', 'elementor-animation-' . $settings['_animation']);
        }

        // Content wrapper (new + legacy)
        $this->addAttribute('content', 'class', 'wpc-content');
        $this->addAttribute('content', 'class', 'ewb-content');

        // Add hidden class if widget is hidden
        if (!empty($settings['_element_hide']) && $settings['_element_hide'] === 'yes') {
            $this->addAttribute('wrapper', 'class', 'wpc-hidden');
            $this->addAttribute('wrapper', 'class', 'ewb-hidden');
        }
    }
}
