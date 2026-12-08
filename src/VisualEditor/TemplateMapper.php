<?php
/**
 * Template Mapper
 *
 * Maps rendered DOM elements to Twig template source positions
 * for bidirectional visual editing.
 *
 * @package WPOS
 */

namespace WPOS\VisualEditor;

defined('ABSPATH') || exit;

/**
 * Generates mapping data between rendered HTML and Twig source
 */
class TemplateMapper {

    /**
     * Node ID counter
     */
    private int $nodeCounter = 0;

    /**
     * Mapping data
     */
    private array $mapping = [];

    /**
     * Current template being processed
     */
    private string $currentTemplate = '';

    /**
     * Twig delimiters
     */
    private const TWIG_OUTPUT_OPEN = '{{';
    private const TWIG_OUTPUT_CLOSE = '}}';
    private const TWIG_TAG_OPEN = '{%';
    private const TWIG_TAG_CLOSE = '%}';
    private const TWIG_COMMENT_OPEN = '{#';
    private const TWIG_COMMENT_CLOSE = '#}';

    /**
     * Generate mapping data for a template
     *
     * @param string $htmlTemplate The Twig/HTML template
     * @return array Mapping data
     */
    public function generateMapping(string $htmlTemplate): array {
        $this->nodeCounter = 0;
        $this->mapping = [];
        $this->currentTemplate = $htmlTemplate;

        $this->parseTemplate($htmlTemplate);

        return $this->mapping;
    }

    /**
     * Parse the template and generate mappings
     *
     * @param string $template Template content
     */
    private function parseTemplate(string $template): void {
        $position = 0;
        $length = strlen($template);
        $line = 1;
        $column = 0;

        while ($position < $length) {
            $char = $template[$position];

            // Track line/column position
            if ($char === "\n") {
                $line++;
                $column = 0;
                $position++;
                continue;
            }

            // Check for Twig constructs
            if ($this->matchesAt($template, $position, self::TWIG_TAG_OPEN)) {
                $endPos = strpos($template, self::TWIG_TAG_CLOSE, $position);
                if ($endPos !== false) {
                    $twigContent = substr($template, $position + 2, $endPos - $position - 2);
                    $this->parseTwigTag($twigContent, $line, $column, $position);
                    $position = $endPos + 2;
                    $column += ($endPos - $position + 2);
                    continue;
                }
            }

            // Check for HTML elements
            if ($char === '<' && isset($template[$position + 1]) && $template[$position + 1] !== '/') {
                $tagEnd = $this->findTagEnd($template, $position);
                if ($tagEnd !== false) {
                    $tagContent = substr($template, $position, $tagEnd - $position + 1);
                    $this->parseHtmlTag($tagContent, $line, $column, $position);
                }
            }

            $column++;
            $position++;
        }
    }

    /**
     * Parse an HTML tag and create mapping
     *
     * @param string $tagContent Full tag content including < >
     * @param int $line Current line number
     * @param int $column Current column number
     * @param int $offset Character offset in template
     */
    private function parseHtmlTag(string $tagContent, int $line, int $column, int $offset): void {
        // Extract tag name
        preg_match('/^<(\w+)/', $tagContent, $matches);
        if (empty($matches[1])) {
            return;
        }

        $tagName = strtolower($matches[1]);

        // Skip non-visual tags
        if (in_array($tagName, ['script', 'style', 'meta', 'link', 'head', 'title'])) {
            return;
        }

        $nodeId = $this->generateNodeId();

        // Extract attributes
        $attributes = $this->extractAttributes($tagContent);

        // Check for Twig variables in content
        $variables = $this->extractTwigVariables($tagContent);

        // Check if this is inside a loop context
        $loopContext = $this->detectLoopContext($offset);

        // Check if this is inside a conditional context
        $conditionalContext = $this->detectConditionalContext($offset);

        $this->mapping[$nodeId] = [
            'type' => 'element',
            'tag' => $tagName,
            'source' => [
                'start' => ['line' => $line, 'column' => $column, 'offset' => $offset],
                'end' => ['line' => $line, 'column' => $column + strlen($tagContent), 'offset' => $offset + strlen($tagContent)],
            ],
            'attributes' => $attributes,
            'variables' => $variables,
            'loop' => $loopContext,
            'conditional' => $conditionalContext,
            'editable' => $this->isEditable($tagName),
            'classes' => $this->extractClasses($attributes),
        ];
    }

    /**
     * Parse a Twig tag
     *
     * @param string $content Content inside {% %}
     * @param int $line Current line
     * @param int $column Current column
     * @param int $offset Character offset
     */
    private function parseTwigTag(string $content, int $line, int $column, int $offset): void {
        $trimmed = trim($content);

        // Detect loop start
        if (preg_match('/^for\s+(\w+)\s+in\s+(.+)$/i', $trimmed, $matches)) {
            $nodeId = $this->generateNodeId();
            $this->mapping[$nodeId] = [
                'type' => 'twig_for',
                'itemVariable' => $matches[1],
                'iterable' => trim($matches[2]),
                'source' => [
                    'start' => ['line' => $line, 'column' => $column, 'offset' => $offset],
                ],
            ];
        }

        // Detect conditional start
        if (preg_match('/^if\s+(.+)$/i', $trimmed, $matches)) {
            $nodeId = $this->generateNodeId();
            $this->mapping[$nodeId] = [
                'type' => 'twig_if',
                'condition' => trim($matches[1]),
                'source' => [
                    'start' => ['line' => $line, 'column' => $column, 'offset' => $offset],
                ],
            ];
        }

        // Detect set statement
        if (preg_match('/^set\s+(\w+)\s*=\s*(.+)$/i', $trimmed, $matches)) {
            $nodeId = $this->generateNodeId();
            $this->mapping[$nodeId] = [
                'type' => 'twig_set',
                'variable' => $matches[1],
                'value' => trim($matches[2]),
                'source' => [
                    'start' => ['line' => $line, 'column' => $column, 'offset' => $offset],
                ],
            ];
        }
    }

    /**
     * Extract HTML attributes from tag content
     *
     * @param string $tagContent Tag HTML
     * @return array Attributes
     */
    private function extractAttributes(string $tagContent): array {
        $attributes = [];

        // Match attribute="value" or attribute='value'
        preg_match_all('/(\w+(?:-\w+)*)\s*=\s*["\']([^"\']*)["\']/', $tagContent, $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            $attributes[$match[1]] = $match[2];
        }

        return $attributes;
    }

    /**
     * Extract CSS classes from attributes
     *
     * @param array $attributes Tag attributes
     * @return array Class list
     */
    private function extractClasses(array $attributes): array {
        if (empty($attributes['class'])) {
            return [];
        }

        return array_filter(explode(' ', $attributes['class']));
    }

    /**
     * Extract Twig variables from content
     *
     * @param string $content Content to scan
     * @return array List of variable names
     */
    private function extractTwigVariables(string $content): array {
        $variables = [];

        // Match {{ variable }} or {{ variable.property }} or {{ variable|filter }}
        preg_match_all('/\{\{\s*([a-zA-Z_][a-zA-Z0-9_\.]*)\s*(?:\|[^}]+)?\s*\}\}/', $content, $matches);

        if (!empty($matches[1])) {
            $variables = array_unique($matches[1]);
        }

        return array_values($variables);
    }

    /**
     * Detect if position is inside a for loop
     *
     * @param int $offset Current position
     * @return array|null Loop context or null
     */
    private function detectLoopContext(int $offset): ?array {
        // Look backwards for {% for ... %}
        $before = substr($this->currentTemplate, 0, $offset);

        // Count open vs close for tags
        preg_match_all('/\{%\s*for\s+(\w+)\s+in\s+([^%]+)\s*%\}/', $before, $openMatches, PREG_SET_ORDER);
        preg_match_all('/\{%\s*endfor\s*%\}/', $before, $closeMatches);

        $openCount = count($openMatches);
        $closeCount = count($closeMatches);

        if ($openCount > $closeCount && !empty($openMatches)) {
            $lastLoop = $openMatches[$openCount - 1];
            return [
                'variable' => trim($lastLoop[2]),
                'itemVariable' => $lastLoop[1],
            ];
        }

        return null;
    }

    /**
     * Detect if position is inside a conditional
     *
     * @param int $offset Current position
     * @return array|null Conditional context or null
     */
    private function detectConditionalContext(int $offset): ?array {
        $before = substr($this->currentTemplate, 0, $offset);

        // Count open vs close if tags
        preg_match_all('/\{%\s*if\s+([^%]+)\s*%\}/', $before, $openMatches, PREG_SET_ORDER);
        preg_match_all('/\{%\s*endif\s*%\}/', $before, $closeMatches);

        $openCount = count($openMatches);
        $closeCount = count($closeMatches);

        if ($openCount > $closeCount && !empty($openMatches)) {
            $lastIf = $openMatches[$openCount - 1];
            return [
                'condition' => trim($lastIf[1]),
            ];
        }

        return null;
    }

    /**
     * Check if tag content is editable
     *
     * @param string $tagName HTML tag name
     * @return bool
     */
    private function isEditable(string $tagName): bool {
        // Text-containing elements
        $textElements = ['p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'span', 'a', 'li', 'td', 'th', 'label', 'button'];

        // Container elements (editable for structure)
        $containerElements = ['div', 'section', 'article', 'header', 'footer', 'nav', 'aside', 'main', 'ul', 'ol'];

        // Media elements (editable for src)
        $mediaElements = ['img', 'video', 'audio', 'iframe'];

        return in_array($tagName, array_merge($textElements, $containerElements, $mediaElements));
    }

    /**
     * Find the end position of an HTML tag
     *
     * @param string $template Template content
     * @param int $startPos Start position of <
     * @return int|false End position or false
     */
    private function findTagEnd(string $template, int $startPos) {
        $length = strlen($template);
        $inQuote = false;
        $quoteChar = '';

        for ($i = $startPos; $i < $length; $i++) {
            $char = $template[$i];

            if (!$inQuote && ($char === '"' || $char === "'")) {
                $inQuote = true;
                $quoteChar = $char;
            } elseif ($inQuote && $char === $quoteChar) {
                $inQuote = false;
            } elseif (!$inQuote && $char === '>') {
                return $i;
            }
        }

        return false;
    }

    /**
     * Check if string matches at position
     *
     * @param string $haystack String to search in
     * @param int $position Position to check
     * @param string $needle String to match
     * @return bool
     */
    private function matchesAt(string $haystack, int $position, string $needle): bool {
        return substr($haystack, $position, strlen($needle)) === $needle;
    }

    /**
     * Generate a unique node ID
     *
     * @return string
     */
    private function generateNodeId(): string {
        return 'ewb_n' . (++$this->nodeCounter);
    }

    /**
     * Inject mapping data attributes into rendered HTML
     *
     * @param string $renderedHtml The rendered HTML output
     * @param array $mapping The mapping data
     * @param string $widgetId The widget unique ID
     * @return string HTML with injected data attributes
     */
    public function injectMappingAttributes(string $renderedHtml, array $mapping, string $widgetId): string {
        // Create a lookup by class names and tag structure
        foreach ($mapping as $nodeId => $nodeData) {
            if ($nodeData['type'] !== 'element') {
                continue;
            }

            $tag = $nodeData['tag'];
            $classes = $nodeData['classes'] ?? [];

            // Build a selector pattern
            $pattern = $this->buildMatchPattern($tag, $classes, $nodeData['attributes'] ?? []);

            if ($pattern) {
                $renderedHtml = $this->injectAttributeToElement($renderedHtml, $pattern, $nodeId, $nodeData);
            }
        }

        return $renderedHtml;
    }

    /**
     * Build a regex pattern to match an element
     *
     * @param string $tag Tag name
     * @param array $classes Class list
     * @param array $attributes All attributes
     * @return string|null Regex pattern or null
     */
    private function buildMatchPattern(string $tag, array $classes, array $attributes): ?string {
        // If we have classes, match by tag + class
        if (!empty($classes)) {
            $classPattern = implode('\\s+', array_map(fn($c) => preg_quote($c, '/'), $classes));
            return '/<' . preg_quote($tag, '/') . '([^>]*class=["\'][^"\']*' . $classPattern . '[^"\']*["\'][^>]*)>/i';
        }

        // If we have ID, match by tag + id
        if (!empty($attributes['id'])) {
            return '/<' . preg_quote($tag, '/') . '([^>]*id=["\']' . preg_quote($attributes['id'], '/') . '["\'][^>]*)>/i';
        }

        // Fall back to just tag name (less reliable)
        return '/<' . preg_quote($tag, '/') . '(\s[^>]*)>/i';
    }

    /**
     * Inject data attributes into a matched element
     *
     * @param string $html HTML content
     * @param string $pattern Regex pattern
     * @param string $nodeId Node ID
     * @param array $nodeData Node metadata
     * @return string Modified HTML
     */
    private function injectAttributeToElement(string $html, string $pattern, string $nodeId, array $nodeData): string {
        $dataAttrs = ' data-ewb-node-id="' . esc_attr($nodeId) . '"';
        $dataAttrs .= ' data-ewb-editable="' . ($nodeData['editable'] ? 'true' : 'false') . '"';

        if (!empty($nodeData['variables'])) {
            $dataAttrs .= ' data-ewb-vars="' . esc_attr(implode(',', $nodeData['variables'])) . '"';
        }

        if (!empty($nodeData['loop'])) {
            $dataAttrs .= ' data-ewb-loop="' . esc_attr($nodeData['loop']['variable']) . '"';
            $dataAttrs .= ' data-ewb-loop-item="' . esc_attr($nodeData['loop']['itemVariable']) . '"';
        }

        if (!empty($nodeData['conditional'])) {
            $dataAttrs .= ' data-ewb-condition="' . esc_attr($nodeData['conditional']['condition']) . '"';
        }

        // Only inject once per element (avoid duplicates)
        if (strpos($html, 'data-ewb-node-id="' . $nodeId . '"') !== false) {
            return $html;
        }

        return preg_replace($pattern, '<' . $nodeData['tag'] . '$1' . $dataAttrs . '>', $html, 1);
    }

    /**
     * Get the mapping data as JSON for client-side use
     *
     * @param array $mapping The mapping data
     * @return string JSON encoded mapping
     */
    public function getMappingJson(array $mapping): string {
        return wp_json_encode($mapping);
    }
}
