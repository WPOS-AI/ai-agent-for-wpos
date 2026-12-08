<?php
/**
 * CSS Updater
 *
 * Parses and updates CSS templates while preserving structure.
 * Handles the #{{ uc_id }} scoping pattern used by EWB widgets.
 *
 * @package WPOS
 */

namespace WPOS\VisualEditor;

defined('ABSPATH') || exit;

/**
 * CSS Template Updater class
 */
class CSSUpdater {

    /**
     * Parsed CSS rules
     *
     * @var array
     */
    private array $rules = [];

    /**
     * Original CSS content
     *
     * @var string
     */
    private string $originalCss = '';

    /**
     * Parse a CSS template into structured rules
     *
     * @param string $css CSS template content
     * @return array Parsed rules
     */
    public function parse(string $css): array {
        $this->originalCss = $css;
        $this->rules = [];

        // Normalize line endings
        $css = str_replace(["\r\n", "\r"], "\n", $css);

        // Track positions for source mapping
        $position = 0;
        $lineNumber = 1;

        // Extract rules using regex
        // This handles nested rules (media queries) and comments
        $pattern = '/
            (?:
                (\/\*[\s\S]*?\*\/)                    # Comments
                |
                (@media[^{]+)\{((?:[^{}]|(?:\{[^{}]*\}))*)\}  # Media queries
                |
                (@[a-z-]+[^{;]+;)                     # At-rules without block
                |
                ([^{}@]+)\{([^{}]*)\}                  # Regular rules
            )
        /xi';

        preg_match_all($pattern, $css, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        foreach ($matches as $match) {
            $fullMatch = $match[0][0];
            $offset = $match[0][1];

            if (!empty($match[1][0])) {
                // Comment
                $this->rules[] = [
                    'type' => 'comment',
                    'content' => $match[1][0],
                    'offset' => $offset,
                ];
            } elseif (!empty($match[2][0])) {
                // Media query
                $mediaQuery = trim($match[2][0]);
                $innerCss = $match[3][0];

                // Parse inner rules
                $innerRules = $this->parseRuleBlock($innerCss);

                $this->rules[] = [
                    'type' => 'media',
                    'query' => $mediaQuery,
                    'rules' => $innerRules,
                    'offset' => $offset,
                ];
            } elseif (!empty($match[4][0])) {
                // At-rule without block (e.g., @import, @charset)
                $this->rules[] = [
                    'type' => 'at-rule',
                    'content' => trim($match[4][0]),
                    'offset' => $offset,
                ];
            } elseif (!empty($match[5][0])) {
                // Regular rule
                $selector = trim($match[5][0]);
                $declarations = $this->parseDeclarations($match[6][0]);

                $this->rules[] = [
                    'type' => 'rule',
                    'selector' => $selector,
                    'declarations' => $declarations,
                    'offset' => $offset,
                ];
            }
        }

        return $this->rules;
    }

    /**
     * Parse a block of CSS rules
     *
     * @param string $css CSS block content
     * @return array Parsed rules
     */
    private function parseRuleBlock(string $css): array {
        $rules = [];
        $pattern = '/([^{}]+)\{([^{}]*)\}/';

        preg_match_all($pattern, $css, $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            $selector = trim($match[1]);
            $declarations = $this->parseDeclarations($match[2]);

            $rules[] = [
                'type' => 'rule',
                'selector' => $selector,
                'declarations' => $declarations,
            ];
        }

        return $rules;
    }

    /**
     * Parse CSS declarations into key-value pairs
     *
     * @param string $declarationBlock Declaration block content
     * @return array Parsed declarations
     */
    private function parseDeclarations(string $declarationBlock): array {
        $declarations = [];

        // Split by semicolon, handling values that might contain semicolons
        $parts = preg_split('/;(?![^(]*\))/', $declarationBlock);

        foreach ($parts as $part) {
            $part = trim($part);
            if (empty($part)) {
                continue;
            }

            // Split by first colon
            $colonPos = strpos($part, ':');
            if ($colonPos === false) {
                continue;
            }

            $property = trim(substr($part, 0, $colonPos));
            $value = trim(substr($part, $colonPos + 1));

            // Remove !important and track it separately
            $important = false;
            if (stripos($value, '!important') !== false) {
                $important = true;
                $value = trim(str_ireplace('!important', '', $value));
            }

            $declarations[$property] = [
                'value' => $value,
                'important' => $important,
            ];
        }

        return $declarations;
    }

    /**
     * Find a rule by selector
     *
     * @param string $selector CSS selector to find
     * @param string|null $mediaQuery Optional media query context
     * @return array|null Found rule or null
     */
    public function findRule(string $selector, ?string $mediaQuery = null): ?array {
        // Normalize selector
        $selector = $this->normalizeSelector($selector);

        foreach ($this->rules as $index => $rule) {
            if ($mediaQuery !== null) {
                // Look inside media query
                if ($rule['type'] === 'media' && $this->matchesMediaQuery($rule['query'], $mediaQuery)) {
                    foreach ($rule['rules'] as $innerRule) {
                        if ($this->normalizeSelector($innerRule['selector']) === $selector) {
                            return [
                                'rule' => $innerRule,
                                'index' => $index,
                                'mediaQuery' => $rule['query'],
                            ];
                        }
                    }
                }
            } else {
                // Look for top-level rule
                if ($rule['type'] === 'rule' && $this->normalizeSelector($rule['selector']) === $selector) {
                    return [
                        'rule' => $rule,
                        'index' => $index,
                        'mediaQuery' => null,
                    ];
                }
            }
        }

        return null;
    }

    /**
     * Update a CSS property value
     *
     * @param string $selector CSS selector
     * @param string $property CSS property
     * @param string $value New value
     * @param string|null $mediaQuery Optional media query context
     * @return bool Success
     */
    public function updateProperty(string $selector, string $property, string $value, ?string $mediaQuery = null): bool {
        $found = $this->findRule($selector, $mediaQuery);

        if ($found !== null) {
            // Update existing rule
            if ($mediaQuery !== null) {
                foreach ($this->rules[$found['index']]['rules'] as &$innerRule) {
                    if ($this->normalizeSelector($innerRule['selector']) === $this->normalizeSelector($selector)) {
                        $innerRule['declarations'][$property] = [
                            'value' => $value,
                            'important' => false,
                        ];
                        return true;
                    }
                }
            } else {
                $this->rules[$found['index']]['declarations'][$property] = [
                    'value' => $value,
                    'important' => false,
                ];
                return true;
            }
        }

        // Rule doesn't exist, create it
        return $this->addRule($selector, [$property => $value], $mediaQuery);
    }

    /**
     * Add a new CSS rule
     *
     * @param string $selector CSS selector
     * @param array $properties Properties and values
     * @param string|null $mediaQuery Optional media query context
     * @return bool Success
     */
    public function addRule(string $selector, array $properties, ?string $mediaQuery = null): bool {
        $declarations = [];
        foreach ($properties as $prop => $val) {
            $declarations[$prop] = [
                'value' => $val,
                'important' => false,
            ];
        }

        $newRule = [
            'type' => 'rule',
            'selector' => $selector,
            'declarations' => $declarations,
        ];

        if ($mediaQuery !== null) {
            // Find or create media query block
            $mediaIndex = null;
            foreach ($this->rules as $index => $rule) {
                if ($rule['type'] === 'media' && $this->matchesMediaQuery($rule['query'], $mediaQuery)) {
                    $mediaIndex = $index;
                    break;
                }
            }

            if ($mediaIndex !== null) {
                $this->rules[$mediaIndex]['rules'][] = $newRule;
            } else {
                $this->rules[] = [
                    'type' => 'media',
                    'query' => $mediaQuery,
                    'rules' => [$newRule],
                ];
            }
        } else {
            $this->rules[] = $newRule;
        }

        return true;
    }

    /**
     * Remove a CSS property from a rule
     *
     * @param string $selector CSS selector
     * @param string $property CSS property to remove
     * @param string|null $mediaQuery Optional media query context
     * @return bool Success
     */
    public function removeProperty(string $selector, string $property, ?string $mediaQuery = null): bool {
        $found = $this->findRule($selector, $mediaQuery);

        if ($found === null) {
            return false;
        }

        if ($mediaQuery !== null) {
            foreach ($this->rules[$found['index']]['rules'] as &$innerRule) {
                if ($this->normalizeSelector($innerRule['selector']) === $this->normalizeSelector($selector)) {
                    unset($innerRule['declarations'][$property]);
                    return true;
                }
            }
        } else {
            unset($this->rules[$found['index']]['declarations'][$property]);
            return true;
        }

        return false;
    }

    /**
     * Generate CSS string from parsed rules
     *
     * @param bool $minify Whether to minify output
     * @return string Generated CSS
     */
    public function generate(bool $minify = false): string {
        $output = '';
        $indent = $minify ? '' : '    ';
        $newline = $minify ? '' : "\n";
        $space = $minify ? '' : ' ';

        foreach ($this->rules as $rule) {
            switch ($rule['type']) {
                case 'comment':
                    if (!$minify) {
                        $output .= $rule['content'] . $newline;
                    }
                    break;

                case 'at-rule':
                    $output .= $rule['content'] . $newline;
                    break;

                case 'media':
                    $output .= $rule['query'] . $space . '{' . $newline;
                    foreach ($rule['rules'] as $innerRule) {
                        $output .= $indent . $innerRule['selector'] . $space . '{' . $newline;
                        $output .= $this->generateDeclarations($innerRule['declarations'], $indent . $indent, $minify);
                        $output .= $indent . '}' . $newline;
                    }
                    $output .= '}' . $newline;
                    break;

                case 'rule':
                    $output .= $rule['selector'] . $space . '{' . $newline;
                    $output .= $this->generateDeclarations($rule['declarations'], $indent, $minify);
                    $output .= '}' . $newline;
                    break;
            }

            if (!$minify) {
                $output .= $newline;
            }
        }

        return trim($output);
    }

    /**
     * Generate CSS declarations string
     *
     * @param array $declarations Declarations array
     * @param string $indent Indentation string
     * @param bool $minify Whether to minify
     * @return string Generated declarations
     */
    private function generateDeclarations(array $declarations, string $indent, bool $minify): string {
        $output = '';
        $newline = $minify ? '' : "\n";
        $space = $minify ? '' : ' ';

        foreach ($declarations as $property => $data) {
            $value = $data['value'];
            if ($data['important']) {
                $value .= ' !important';
            }
            $output .= $indent . $property . ':' . $space . $value . ';' . $newline;
        }

        return $output;
    }

    /**
     * Normalize a CSS selector for comparison
     *
     * @param string $selector CSS selector
     * @return string Normalized selector
     */
    private function normalizeSelector(string $selector): string {
        // Remove extra whitespace
        $selector = preg_replace('/\s+/', ' ', trim($selector));

        // Normalize the widget ID placeholder
        $selector = str_replace(['{{ uc_id }}', '{{uc_id}}'], '{{ uc_id }}', $selector);

        return $selector;
    }

    /**
     * Check if a media query matches
     *
     * @param string $query1 First query
     * @param string $query2 Second query
     * @return bool Whether they match
     */
    private function matchesMediaQuery(string $query1, string $query2): bool {
        // Normalize for comparison
        $normalize = function ($q) {
            return preg_replace('/\s+/', ' ', strtolower(trim($q)));
        };

        return $normalize($query1) === $normalize($query2);
    }

    /**
     * Apply multiple changes to a CSS template
     *
     * @param string $css Original CSS template
     * @param array $changes Array of changes
     * @return string Updated CSS
     */
    public function applyChanges(string $css, array $changes): string {
        $this->parse($css);

        foreach ($changes as $change) {
            $selector = $change['selector'] ?? '';
            $property = $change['property'] ?? '';
            $value = $change['value'] ?? '';
            $mediaQuery = $change['mediaQuery'] ?? null;
            $action = $change['action'] ?? 'update';

            if (empty($selector) || empty($property)) {
                continue;
            }

            switch ($action) {
                case 'update':
                case 'add':
                    $this->updateProperty($selector, $property, $value, $mediaQuery);
                    break;

                case 'remove':
                    $this->removeProperty($selector, $property, $mediaQuery);
                    break;
            }
        }

        return $this->generate();
    }

    /**
     * Get all selectors from the parsed CSS
     *
     * @return array List of selectors
     */
    public function getSelectors(): array {
        $selectors = [];

        foreach ($this->rules as $rule) {
            if ($rule['type'] === 'rule') {
                $selectors[] = [
                    'selector' => $rule['selector'],
                    'mediaQuery' => null,
                ];
            } elseif ($rule['type'] === 'media') {
                foreach ($rule['rules'] as $innerRule) {
                    $selectors[] = [
                        'selector' => $innerRule['selector'],
                        'mediaQuery' => $rule['query'],
                    ];
                }
            }
        }

        return $selectors;
    }

    /**
     * Get declarations for a specific selector
     *
     * @param string $selector CSS selector
     * @param string|null $mediaQuery Optional media query
     * @return array Declarations or empty array
     */
    public function getDeclarations(string $selector, ?string $mediaQuery = null): array {
        $found = $this->findRule($selector, $mediaQuery);

        if ($found === null) {
            return [];
        }

        return $found['rule']['declarations'];
    }

    /**
     * Generate a scoped selector for a widget element
     *
     * @param string $elementSelector Element-specific selector (e.g., ".title", "h2.heading")
     * @return string Full scoped selector
     */
    public static function scopeSelector(string $elementSelector): string {
        $elementSelector = trim($elementSelector);

        // If already scoped, return as-is
        if (strpos($elementSelector, '{{ uc_id }}') !== false || strpos($elementSelector, '{{uc_id}}') !== false) {
            return $elementSelector;
        }

        return '#{{ uc_id }} ' . $elementSelector;
    }
}
