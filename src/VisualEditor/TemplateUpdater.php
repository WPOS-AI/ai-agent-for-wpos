<?php
/**
 * Template Updater
 *
 * Applies visual editor changes to Twig templates.
 *
 * @package WPOS
 */

namespace WPOS\VisualEditor;

defined('ABSPATH') || exit;

/**
 * Handles applying changes to HTML and CSS templates
 */
class TemplateUpdater {

    /**
     * Apply HTML/content changes to a template
     *
     * @param string $template Original template
     * @param array $changes Changes to apply
     * @return string Modified template
     */
    public function applyHtmlChanges(string $template, array $changes): string {
        foreach ($changes as $change) {
            $template = $this->applyHtmlChange($template, $change);
        }

        return $template;
    }

    /**
     * Apply a single HTML change
     *
     * @param string $template Template content
     * @param array $change Change data
     * @return string Modified template
     */
    private function applyHtmlChange(string $template, array $change): string {
        $type = $change['type'] ?? '';

        switch ($type) {
            case 'text':
                return $this->applyTextChange($template, $change);

            case 'attribute':
                return $this->applyAttributeChange($template, $change);

            case 'structure':
                return $this->applyStructuralChange($template, $change);

            case 'wrap':
                return $this->applyWrapChange($template, $change);

            case 'unwrap':
                return $this->applyUnwrapChange($template, $change);

            default:
                return $template;
        }
    }

    /**
     * Apply a text content change
     *
     * @param string $template Template content
     * @param array $change Change data with 'selector', 'oldValue', 'newValue'
     * @return string Modified template
     */
    private function applyTextChange(string $template, array $change): string {
        $nodeId = $change['nodeId'] ?? '';
        $oldValue = $change['oldValue'] ?? '';
        $newValue = $change['newValue'] ?? '';

        if (empty($oldValue) || $oldValue === $newValue) {
            return $template;
        }

        // For text changes, we need to find and replace carefully
        // preserving any Twig variables
        $pattern = preg_quote($oldValue, '/');

        // Replace but keep Twig variables intact
        return preg_replace('/' . $pattern . '/', $newValue, $template, 1);
    }

    /**
     * Apply an attribute change
     *
     * @param string $template Template content
     * @param array $change Change data
     * @return string Modified template
     */
    private function applyAttributeChange(string $template, array $change): string {
        $selector = $change['selector'] ?? '';
        $attribute = $change['attribute'] ?? '';
        $value = $change['value'] ?? '';

        if (empty($selector) || empty($attribute)) {
            return $template;
        }

        // Build pattern to find the element
        $pattern = $this->buildSelectorPattern($selector);

        // Find and update the attribute
        return preg_replace_callback($pattern, function ($matches) use ($attribute, $value) {
            $tag = $matches[0];

            // Check if attribute exists
            if (preg_match('/\s' . preg_quote($attribute, '/') . '\s*=\s*["\']/', $tag)) {
                // Update existing attribute
                return preg_replace(
                    '/(\s' . preg_quote($attribute, '/') . '\s*=\s*["\'])([^"\']*)(["\'])/',
                    '$1' . $value . '$3',
                    $tag
                );
            } else {
                // Add new attribute before >
                return preg_replace('/>$/', ' ' . $attribute . '="' . $value . '">', $tag);
            }
        }, $template, 1);
    }

    /**
     * Apply a structural change (move, delete, duplicate)
     *
     * @param string $template Template content
     * @param array $change Change data
     * @return string Modified template
     */
    private function applyStructuralChange(string $template, array $change): string {
        $action = $change['action'] ?? '';
        $selector = $change['selector'] ?? '';

        switch ($action) {
            case 'delete':
                return $this->deleteElement($template, $selector);

            case 'duplicate':
                return $this->duplicateElement($template, $selector);

            case 'move':
                return $this->moveElement($template, $selector, $change['targetSelector'] ?? '', $change['position'] ?? 'after');

            default:
                return $template;
        }
    }

    /**
     * Wrap content with a new element
     *
     * @param string $template Template content
     * @param array $change Change data
     * @return string Modified template
     */
    private function applyWrapChange(string $template, array $change): string {
        $selector = $change['selector'] ?? '';
        $wrapperTag = $change['wrapperTag'] ?? 'div';
        $wrapperClass = $change['wrapperClass'] ?? '';

        if (empty($selector)) {
            return $template;
        }

        $pattern = $this->buildElementPattern($selector);

        return preg_replace_callback($pattern, function ($matches) use ($wrapperTag, $wrapperClass) {
            $classAttr = $wrapperClass ? ' class="' . esc_attr($wrapperClass) . '"' : '';
            return '<' . $wrapperTag . $classAttr . '>' . $matches[0] . '</' . $wrapperTag . '>';
        }, $template, 1);
    }

    /**
     * Unwrap content (remove parent element)
     *
     * @param string $template Template content
     * @param array $change Change data
     * @return string Modified template
     */
    private function applyUnwrapChange(string $template, array $change): string {
        $selector = $change['selector'] ?? '';

        if (empty($selector)) {
            return $template;
        }

        $pattern = $this->buildElementPattern($selector);

        return preg_replace_callback($pattern, function ($matches) {
            // Extract content between opening and closing tags
            if (preg_match('/<[^>]+>(.*)<\/[^>]+>$/s', $matches[0], $inner)) {
                return $inner[1];
            }
            return $matches[0];
        }, $template, 1);
    }

    /**
     * Apply CSS changes to a template using the CSSUpdater
     *
     * @param string $template CSS template
     * @param array $changes Changes to apply
     * @return string Modified CSS
     */
    public function applyCssChanges(string $template, array $changes): string {
        $cssUpdater = new CSSUpdater();
        return $cssUpdater->applyChanges($template, $changes);
    }

    /**
     * Build a regex pattern for a CSS/HTML selector
     *
     * @param string $selector Selector string
     * @return string Regex pattern
     */
    private function buildSelectorPattern(string $selector): string {
        // Handle class selector
        if (strpos($selector, '.') !== false) {
            $class = ltrim($selector, '.');
            return '/<(\w+)([^>]*class=["\'][^"\']*' . preg_quote($class) . '[^"\']*["\'][^>]*)>/i';
        }

        // Handle ID selector
        if (strpos($selector, '#') !== false) {
            $id = ltrim($selector, '#');
            return '/<(\w+)([^>]*id=["\']' . preg_quote($id) . '["\'][^>]*)>/i';
        }

        // Handle tag selector
        return '/<(' . preg_quote($selector) . ')([^>]*)>/i';
    }

    /**
     * Build a regex pattern to match a full element (with content)
     *
     * @param string $selector Selector string
     * @return string Regex pattern
     */
    private function buildElementPattern(string $selector): string {
        // Handle class selector
        if (strpos($selector, '.') !== false) {
            $class = ltrim($selector, '.');
            return '/<(\w+)([^>]*class=["\'][^"\']*' . preg_quote($class) . '[^"\']*["\'][^>]*)>.*?<\/\1>/is';
        }

        // Handle ID selector
        if (strpos($selector, '#') !== false) {
            $id = ltrim($selector, '#');
            return '/<(\w+)([^>]*id=["\']' . preg_quote($id) . '["\'][^>]*)>.*?<\/\1>/is';
        }

        // Handle tag selector
        return '/<(' . preg_quote($selector) . ')([^>]*)>.*?<\/\1>/is';
    }

    /**
     * Normalize a CSS selector for matching
     *
     * @param string $selector Raw selector
     * @return string Normalized selector
     */
    private function normalizeSelector(string $selector): string {
        // Handle {{WRAPPER}} or #{{ uc_id }} prefix
        $selector = str_replace('{{WRAPPER}}', '#{{ uc_id }}', $selector);

        // Normalize whitespace
        $selector = preg_replace('/\s+/', ' ', trim($selector));

        return $selector;
    }

    /**
     * Delete an element from template
     *
     * @param string $template Template content
     * @param string $selector Element selector
     * @return string Modified template
     */
    private function deleteElement(string $template, string $selector): string {
        $pattern = $this->buildElementPattern($selector);
        return preg_replace($pattern, '', $template, 1);
    }

    /**
     * Duplicate an element in template
     *
     * @param string $template Template content
     * @param string $selector Element selector
     * @return string Modified template
     */
    private function duplicateElement(string $template, string $selector): string {
        $pattern = $this->buildElementPattern($selector);

        return preg_replace_callback($pattern, function ($matches) {
            return $matches[0] . "\n" . $matches[0];
        }, $template, 1);
    }

    /**
     * Move an element in template
     *
     * @param string $template Template content
     * @param string $sourceSelector Source element selector
     * @param string $targetSelector Target element selector
     * @param string $position Position relative to target ('before', 'after', 'inside')
     * @return string Modified template
     */
    private function moveElement(string $template, string $sourceSelector, string $targetSelector, string $position): string {
        // First, extract the source element
        $sourcePattern = $this->buildElementPattern($sourceSelector);
        $sourceElement = '';

        $template = preg_replace_callback($sourcePattern, function ($matches) use (&$sourceElement) {
            $sourceElement = $matches[0];
            return ''; // Remove from original position
        }, $template, 1);

        if (empty($sourceElement)) {
            return $template;
        }

        // Then, insert at target position
        $targetPattern = $this->buildElementPattern($targetSelector);

        return preg_replace_callback($targetPattern, function ($matches) use ($sourceElement, $position) {
            switch ($position) {
                case 'before':
                    return $sourceElement . "\n" . $matches[0];

                case 'inside':
                    // Insert before closing tag
                    return preg_replace('/<\/(\w+)>$/', $sourceElement . '</$1>', $matches[0]);

                case 'after':
                default:
                    return $matches[0] . "\n" . $sourceElement;
            }
        }, $template, 1);
    }
}
