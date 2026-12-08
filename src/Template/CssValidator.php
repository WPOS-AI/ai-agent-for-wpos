<?php
/**
 * CSS Validator - Enforces strict CSS scoping
 *
 * Validates that all CSS selectors are properly scoped to the widget ID
 * to prevent style conflicts between widgets on the same page.
 *
 * @package WPOS\Template
 */

namespace WPOS\Template;

defined('ABSPATH') || exit;

class CssValidator {

    /**
     * Validate CSS scoping
     *
     * Ensures all selectors start with #{{ uc_id }} to prevent widget CSS conflicts.
     * Skips validation for @-rules (media queries, keyframes, etc.)
     *
     * @param string $css CSS template content
     * @param string|null $widgetId Optional widget ID for error context
     * @return array Array with 'valid' boolean and 'errors' array
     */
    public function validateScoping(string $css, ?string $widgetId = null): array {
        $errors = [];

        // Strip comments first to avoid false positives
        $css = $this->stripCssComments($css);

        // Extract all selectors from CSS
        $selectors = $this->extractSelectors($css);

        foreach ($selectors as $selectorData) {
            $selector = trim($selectorData['selector']);
            $lineNumber = $selectorData['line'];

            // Skip empty selectors
            if (empty($selector)) {
                continue;
            }

            // Skip @-rules (media queries, keyframes, font-face, etc.)
            if ($this->isAtRule($selector)) {
                continue;
            }

            // Check if selector is properly scoped
            if (!$this->isSelectorScoped($selector)) {
                $errors[] = [
                    'type' => 'css_scoping',
                    'selector' => $selector,
                    'line' => $lineNumber,
                    'message' => sprintf(
                        'Selector must start with #{{ uc_id }}: %s',
                        $selector
                    ),
                    'suggestion' => $this->generateScopedSelector($selector),
                    'widget_id' => $widgetId
                ];
            }
        }

        return [
            'valid' => empty($errors),
            'errors' => $errors
        ];
    }

    /**
     * Check if a selector is properly scoped with #{{ uc_id }}
     *
     * @param string $selector CSS selector
     * @return bool True if scoped, false otherwise
     */
    private function isSelectorScoped(string $selector): bool {
        // Selector must start with #{{ uc_id }} or #{{uc_id}} (with or without spaces)
        // Allow variations: #{{ uc_id }}, #{{uc_id}}, #{{ uc_id}}, #{uc_id }}
        return (
            strpos($selector, '#{{ uc_id }}') === 0 ||
            strpos($selector, '#{{uc_id}}') === 0 ||
            strpos($selector, '#{{ uc_id}}') === 0 ||
            strpos($selector, '#{{uc_id }}') === 0
        );
    }

    /**
     * Check if a selector is an @-rule
     *
     * @param string $selector Selector to check
     * @return bool True if @-rule
     */
    private function isAtRule(string $selector): bool {
        return strpos(trim($selector), '@') === 0;
    }

    /**
     * Generate a properly scoped selector suggestion
     *
     * @param string $selector Original selector
     * @return string Scoped selector
     */
    private function generateScopedSelector(string $selector): string {
        $selector = trim($selector);

        // If selector already has some scoping attempt, replace it
        if (preg_match('/^#\w+/', $selector)) {
            // Replace the first ID with proper scoping
            return preg_replace('/^#\w+/', '#{{ uc_id }}', $selector);
        }

        // Otherwise, prepend the scope
        return '#{{ uc_id }} ' . $selector;
    }

    /**
     * Extract all selectors from CSS
     *
     * @param string $css CSS content
     * @return array Array of selector data with 'selector' and 'line' keys
     */
    private function extractSelectors(string $css): array {
        $selectors = [];

        // Remove CSS comments first to avoid false positives
        $css = preg_replace('/\/\*.*?\*\//s', '', $css);

        // Protect Twig syntax BEFORE parsing
        // Replace {{ with placeholder to prevent splitting on }}
        $twigOpenMarker = '___TWIG_OPEN___';
        $twigCloseMarker = '___TWIG_CLOSE___';
        $protectedCss = str_replace('{{', $twigOpenMarker, $css);
        $protectedCss = str_replace('}}', $twigCloseMarker, $protectedCss);

        // Split by closing brace to get individual rules
        $rules = preg_split('/\}/', $protectedCss);

        foreach ($rules as $ruleIndex => $rule) {
            $rule = trim($rule);
            if (empty($rule)) {
                continue;
            }

            // Find the opening brace to separate selector from properties
            $bracePos = strpos($rule, '{');
            if ($bracePos === false) {
                continue;
            }

            // Extract the selector part (everything before the opening brace)
            $selectorPart = trim(substr($rule, 0, $bracePos));

            // Restore Twig syntax in selector
            $selectorPart = str_replace($twigOpenMarker, '{{', $selectorPart);
            $selectorPart = str_replace($twigCloseMarker, '}}', $selectorPart);

            // Skip @-rules (media queries, keyframes, etc.)
            if (strpos($selectorPart, '@') === 0) {
                continue;
            }

            // Calculate approximate line number
            $lineNumber = $ruleIndex + 1;

            // Split comma-separated selectors
            $individualSelectors = array_map('trim', explode(',', $selectorPart));

            foreach ($individualSelectors as $selector) {
                if (empty($selector)) {
                    continue;
                }

                // Skip keyframe selectors (%, from, to)
                if (preg_match('/^(\d+%|from|to)$/', $selector)) {
                    continue;
                }

                // Skip :root selectors (for CSS variables)
                if (strpos($selector, ':root') === 0) {
                    continue;
                }

                $selectors[] = [
                    'selector' => $selector,
                    'line' => $lineNumber
                ];
            }
        }

        return $selectors;
    }

    /**
     * Strip CSS comments to avoid false positives
     *
     * @param string $css CSS content
     * @return string CSS without comments
     */
    private function stripCssComments(string $css): string {
        // Remove /* ... */ style comments
        return preg_replace('/\/\*.*?\*\//s', '', $css);
    }

    /**
     * Strip CDATA tags from template content
     *
     * Handles CDATA tags that might be present in templates,
     * including nested and malformed variants. It does not decode HTML
     * entities: that is not part of stripping CDATA, and decoding turns an
     * entity-encoded `&lt;script&gt;` into a live tag (X2).
     *
     * @param string $content Template content
     * @return string Content without CDATA tags
     */
    public function stripCDATA(string $content): string {
        // Remove CDATA tags
        $content = preg_replace('/<!\[CDATA\[/', '', $content);
        $content = preg_replace('/\]\]>/', '', $content);

        // Handle nested CDATA (in case of multiple levels)
        while (strpos($content, '<![CDATA[') !== false) {
            $content = preg_replace('/<!\[CDATA\[/', '', $content);
            $content = preg_replace('/\]\]>/', '', $content);
        }

        return trim($content);
    }
}
