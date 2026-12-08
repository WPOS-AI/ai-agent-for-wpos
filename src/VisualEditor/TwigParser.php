<?php
/**
 * Twig Parser
 *
 * Advanced Twig template parsing for visual representation.
 * Builds an AST (Abstract Syntax Tree) of Twig constructs.
 *
 * @package WPOS
 */

namespace WPOS\VisualEditor;

defined('ABSPATH') || exit;

/**
 * Parses Twig templates into structured AST for visual editing
 */
class TwigParser {

    /**
     * Token types
     */
    private const TOKEN_TEXT = 'text';
    private const TOKEN_VAR_START = 'var_start';
    private const TOKEN_VAR_END = 'var_end';
    private const TOKEN_BLOCK_START = 'block_start';
    private const TOKEN_BLOCK_END = 'block_end';
    private const TOKEN_COMMENT_START = 'comment_start';
    private const TOKEN_COMMENT_END = 'comment_end';

    /**
     * AST node types
     */
    public const NODE_ROOT = 'root';
    public const NODE_TEXT = 'text';
    public const NODE_VARIABLE = 'variable';
    public const NODE_FOR = 'for';
    public const NODE_IF = 'if';
    public const NODE_ELSEIF = 'elseif';
    public const NODE_ELSE = 'else';
    public const NODE_SET = 'set';
    public const NODE_BLOCK = 'block';
    public const NODE_INCLUDE = 'include';
    public const NODE_EXTENDS = 'extends';
    public const NODE_MACRO = 'macro';
    public const NODE_CALL = 'call';
    public const NODE_APPLY = 'apply';
    public const NODE_AUTOESCAPE = 'autoescape';
    public const NODE_SPACELESS = 'spaceless';
    public const NODE_VERBATIM = 'verbatim';
    public const NODE_COMMENT = 'comment';
    public const NODE_RAW = 'raw';

    /**
     * Current position in template
     */
    private int $position = 0;

    /**
     * Current line number
     */
    private int $line = 1;

    /**
     * Current column number
     */
    private int $column = 0;

    /**
     * Template content
     */
    private string $template = '';

    /**
     * Template length
     */
    private int $length = 0;

    /**
     * Parsed tokens
     */
    private array $tokens = [];

    /**
     * Parse errors
     */
    private array $errors = [];

    /**
     * Parse a Twig template into an AST
     *
     * @param string $template The Twig template
     * @return array AST structure
     */
    public function parse(string $template): array {
        $this->reset();
        $this->template = $template;
        $this->length = strlen($template);

        // Step 1: Tokenize
        $this->tokenize();

        // Step 2: Build AST
        $ast = $this->buildAst();

        return [
            'type' => self::NODE_ROOT,
            'children' => $ast,
            'source' => $template,
            'errors' => $this->errors,
        ];
    }

    /**
     * Reset parser state
     */
    private function reset(): void {
        $this->position = 0;
        $this->line = 1;
        $this->column = 0;
        $this->template = '';
        $this->length = 0;
        $this->tokens = [];
        $this->errors = [];
    }

    /**
     * Tokenize the template
     */
    private function tokenize(): void {
        $textBuffer = '';
        $textStart = ['line' => 1, 'column' => 0, 'offset' => 0];

        while ($this->position < $this->length) {
            // Check for Twig delimiters
            if ($this->matchesAt('{{')) {
                // Flush text buffer
                if ($textBuffer !== '') {
                    $this->tokens[] = $this->createToken(self::TOKEN_TEXT, $textBuffer, $textStart);
                    $textBuffer = '';
                }

                $this->tokens[] = $this->createToken(self::TOKEN_VAR_START, '{{', $this->getPosition());
                $this->advance(2);

                // Parse until }}
                $content = $this->readUntil('}}');
                if ($content !== null) {
                    $this->tokens[] = $this->createToken('var_content', $content['value'], $content['start']);
                    $this->tokens[] = $this->createToken(self::TOKEN_VAR_END, '}}', $this->getPosition());
                    $this->advance(2);
                }

                $textStart = $this->getPosition();

            } elseif ($this->matchesAt('{%')) {
                // Flush text buffer
                if ($textBuffer !== '') {
                    $this->tokens[] = $this->createToken(self::TOKEN_TEXT, $textBuffer, $textStart);
                    $textBuffer = '';
                }

                $this->tokens[] = $this->createToken(self::TOKEN_BLOCK_START, '{%', $this->getPosition());
                $this->advance(2);

                // Parse until %}
                $content = $this->readUntil('%}');
                if ($content !== null) {
                    $this->tokens[] = $this->createToken('block_content', $content['value'], $content['start']);
                    $this->tokens[] = $this->createToken(self::TOKEN_BLOCK_END, '%}', $this->getPosition());
                    $this->advance(2);
                }

                $textStart = $this->getPosition();

            } elseif ($this->matchesAt('{#')) {
                // Flush text buffer
                if ($textBuffer !== '') {
                    $this->tokens[] = $this->createToken(self::TOKEN_TEXT, $textBuffer, $textStart);
                    $textBuffer = '';
                }

                $this->tokens[] = $this->createToken(self::TOKEN_COMMENT_START, '{#', $this->getPosition());
                $this->advance(2);

                // Parse until #}
                $content = $this->readUntil('#}');
                if ($content !== null) {
                    $this->tokens[] = $this->createToken('comment_content', $content['value'], $content['start']);
                    $this->tokens[] = $this->createToken(self::TOKEN_COMMENT_END, '#}', $this->getPosition());
                    $this->advance(2);
                }

                $textStart = $this->getPosition();

            } else {
                // Regular text
                $char = $this->template[$this->position];
                $textBuffer .= $char;
                $this->advance(1);
            }
        }

        // Flush remaining text
        if ($textBuffer !== '') {
            $this->tokens[] = $this->createToken(self::TOKEN_TEXT, $textBuffer, $textStart);
        }
    }

    /**
     * Build AST from tokens
     *
     * @return array AST nodes
     */
    private function buildAst(): array {
        $nodes = [];
        $tokenIndex = 0;
        $tokenCount = count($this->tokens);

        while ($tokenIndex < $tokenCount) {
            $token = $this->tokens[$tokenIndex];

            switch ($token['type']) {
                case self::TOKEN_TEXT:
                    $nodes[] = [
                        'type' => self::NODE_TEXT,
                        'value' => $token['value'],
                        'position' => $token['position'],
                    ];
                    $tokenIndex++;
                    break;

                case self::TOKEN_VAR_START:
                    $node = $this->parseVariable($tokenIndex);
                    if ($node) {
                        $nodes[] = $node['node'];
                        $tokenIndex = $node['nextIndex'];
                    } else {
                        $tokenIndex++;
                    }
                    break;

                case self::TOKEN_BLOCK_START:
                    $node = $this->parseBlock($tokenIndex, $tokenCount);
                    if ($node) {
                        $nodes[] = $node['node'];
                        $tokenIndex = $node['nextIndex'];
                    } else {
                        $tokenIndex++;
                    }
                    break;

                case self::TOKEN_COMMENT_START:
                    $node = $this->parseComment($tokenIndex);
                    if ($node) {
                        $nodes[] = $node['node'];
                        $tokenIndex = $node['nextIndex'];
                    } else {
                        $tokenIndex++;
                    }
                    break;

                default:
                    $tokenIndex++;
                    break;
            }
        }

        return $nodes;
    }

    /**
     * Parse a variable expression {{ ... }}
     *
     * @param int $startIndex Token index
     * @return array|null Parsed node and next index
     */
    private function parseVariable(int $startIndex): ?array {
        $contentToken = $this->tokens[$startIndex + 1] ?? null;
        if (!$contentToken || $contentToken['type'] !== 'var_content') {
            return null;
        }

        $expression = trim($contentToken['value']);
        $parsed = $this->parseExpression($expression);

        return [
            'node' => [
                'type' => self::NODE_VARIABLE,
                'expression' => $expression,
                'parsed' => $parsed,
                'position' => $this->tokens[$startIndex]['position'],
                'raw' => '{{' . $contentToken['value'] . '}}',
            ],
            'nextIndex' => $startIndex + 3, // Skip var_start, content, var_end
        ];
    }

    /**
     * Parse an expression (variable, filter, function call, etc.)
     *
     * @param string $expression The expression string
     * @return array Parsed expression
     */
    private function parseExpression(string $expression): array {
        $result = [
            'type' => 'simple',
            'name' => $expression,
            'filters' => [],
            'arguments' => [],
        ];

        // Check for filters (|)
        if (strpos($expression, '|') !== false) {
            $parts = explode('|', $expression);
            $result['name'] = trim(array_shift($parts));
            $result['type'] = 'filtered';

            foreach ($parts as $filter) {
                $filter = trim($filter);

                // Check for filter with arguments
                if (preg_match('/^(\w+)\s*\((.+)\)$/', $filter, $matches)) {
                    $result['filters'][] = [
                        'name' => $matches[1],
                        'arguments' => $this->parseArguments($matches[2]),
                    ];
                } else {
                    $result['filters'][] = [
                        'name' => $filter,
                        'arguments' => [],
                    ];
                }
            }
        }

        // Check for property access (.)
        if (strpos($result['name'], '.') !== false) {
            $parts = explode('.', $result['name']);
            $result['base'] = $parts[0];
            $result['properties'] = array_slice($parts, 1);
            $result['type'] = 'property_access';
        }

        // Check for array access ([])
        if (preg_match('/^(\w+)\[(.+)\]$/', $result['name'], $matches)) {
            $result['base'] = $matches[1];
            $result['key'] = $matches[2];
            $result['type'] = 'array_access';
        }

        // Check for function call
        if (preg_match('/^(\w+)\s*\((.*)?\)$/', $result['name'], $matches)) {
            $result['name'] = $matches[1];
            $result['arguments'] = isset($matches[2]) ? $this->parseArguments($matches[2]) : [];
            $result['type'] = 'function_call';
        }

        return $result;
    }

    /**
     * Parse function/filter arguments
     *
     * @param string $argString Arguments string
     * @return array Parsed arguments
     */
    private function parseArguments(string $argString): array {
        $args = [];
        $current = '';
        $depth = 0;
        $inString = false;
        $stringChar = '';

        for ($i = 0; $i < strlen($argString); $i++) {
            $char = $argString[$i];

            if (!$inString && ($char === '"' || $char === "'")) {
                $inString = true;
                $stringChar = $char;
                $current .= $char;
            } elseif ($inString && $char === $stringChar) {
                $inString = false;
                $current .= $char;
            } elseif (!$inString && ($char === '(' || $char === '[' || $char === '{')) {
                $depth++;
                $current .= $char;
            } elseif (!$inString && ($char === ')' || $char === ']' || $char === '}')) {
                $depth--;
                $current .= $char;
            } elseif (!$inString && $depth === 0 && $char === ',') {
                $args[] = trim($current);
                $current = '';
            } else {
                $current .= $char;
            }
        }

        if (trim($current) !== '') {
            $args[] = trim($current);
        }

        return $args;
    }

    /**
     * Parse a block tag {% ... %}
     *
     * @param int $startIndex Token index
     * @param int $tokenCount Total tokens
     * @return array|null Parsed node and next index
     */
    private function parseBlock(int $startIndex, int $tokenCount): ?array {
        $contentToken = $this->tokens[$startIndex + 1] ?? null;
        if (!$contentToken || $contentToken['type'] !== 'block_content') {
            return null;
        }

        $content = trim($contentToken['value']);
        $nextIndex = $startIndex + 3; // Skip block_start, content, block_end

        // Parse different block types
        if (preg_match('/^for\s+(\w+)(?:\s*,\s*(\w+))?\s+in\s+(.+)$/i', $content, $matches)) {
            return $this->parseForBlock($startIndex, $matches, $tokenCount);
        }

        if (preg_match('/^if\s+(.+)$/i', $content, $matches)) {
            return $this->parseIfBlock($startIndex, $matches, $tokenCount);
        }

        if (preg_match('/^elseif\s+(.+)$/i', $content, $matches)) {
            return [
                'node' => [
                    'type' => self::NODE_ELSEIF,
                    'condition' => trim($matches[1]),
                    'position' => $this->tokens[$startIndex]['position'],
                ],
                'nextIndex' => $nextIndex,
            ];
        }

        if ($content === 'else') {
            return [
                'node' => [
                    'type' => self::NODE_ELSE,
                    'position' => $this->tokens[$startIndex]['position'],
                ],
                'nextIndex' => $nextIndex,
            ];
        }

        if (preg_match('/^set\s+(\w+)\s*=\s*(.+)$/i', $content, $matches)) {
            return [
                'node' => [
                    'type' => self::NODE_SET,
                    'name' => $matches[1],
                    'value' => trim($matches[2]),
                    'parsed' => $this->parseExpression(trim($matches[2])),
                    'position' => $this->tokens[$startIndex]['position'],
                ],
                'nextIndex' => $nextIndex,
            ];
        }

        if (preg_match('/^block\s+(\w+)$/i', $content, $matches)) {
            return $this->parseBlockBlock($startIndex, $matches[1], $tokenCount);
        }

        if (preg_match('/^include\s+(.+)$/i', $content, $matches)) {
            return [
                'node' => [
                    'type' => self::NODE_INCLUDE,
                    'template' => $this->parseIncludeArgs(trim($matches[1])),
                    'position' => $this->tokens[$startIndex]['position'],
                ],
                'nextIndex' => $nextIndex,
            ];
        }

        if (preg_match('/^extends\s+(.+)$/i', $content, $matches)) {
            return [
                'node' => [
                    'type' => self::NODE_EXTENDS,
                    'template' => trim($matches[1], '"\''),
                    'position' => $this->tokens[$startIndex]['position'],
                ],
                'nextIndex' => $nextIndex,
            ];
        }

        if (preg_match('/^macro\s+(\w+)\s*\((.*)?\)$/i', $content, $matches)) {
            return $this->parseMacroBlock($startIndex, $matches, $tokenCount);
        }

        if (preg_match('/^apply\s+(.+)$/i', $content, $matches)) {
            return $this->parseApplyBlock($startIndex, $matches[1], $tokenCount);
        }

        if ($content === 'spaceless') {
            return $this->parseSpacelessBlock($startIndex, $tokenCount);
        }

        if ($content === 'verbatim') {
            return $this->parseVerbatimBlock($startIndex, $tokenCount);
        }

        if ($content === 'autoescape' || preg_match('/^autoescape\s+/', $content)) {
            return $this->parseAutoescapeBlock($startIndex, $tokenCount);
        }

        // Generic/unknown block tag
        return [
            'node' => [
                'type' => self::NODE_RAW,
                'content' => $content,
                'position' => $this->tokens[$startIndex]['position'],
                'raw' => '{%' . $contentToken['value'] . '%}',
            ],
            'nextIndex' => $nextIndex,
        ];
    }

    /**
     * Parse a for block
     *
     * @param int $startIndex Token index
     * @param array $matches Regex matches
     * @param int $tokenCount Total tokens
     * @return array Parsed node
     */
    private function parseForBlock(int $startIndex, array $matches, int $tokenCount): array {
        $itemVar = $matches[1];
        $keyVar = $matches[2] ?? null;
        $iterable = trim($matches[3]);

        $nextIndex = $startIndex + 3;
        $children = [];
        $elseChildren = [];
        $inElse = false;
        $depth = 1;

        while ($nextIndex < $tokenCount && $depth > 0) {
            $token = $this->tokens[$nextIndex];

            if ($token['type'] === self::TOKEN_BLOCK_START) {
                $contentToken = $this->tokens[$nextIndex + 1] ?? null;
                if ($contentToken && $contentToken['type'] === 'block_content') {
                    $content = trim($contentToken['value']);

                    if (preg_match('/^for\s+/i', $content)) {
                        $depth++;
                    } elseif ($content === 'endfor') {
                        $depth--;
                        if ($depth === 0) {
                            $nextIndex += 3;
                            break;
                        }
                    } elseif ($content === 'else' && $depth === 1) {
                        $inElse = true;
                        $nextIndex += 3;
                        continue;
                    }
                }
            }

            // Collect children
            $child = $this->parseSingleToken($nextIndex, $tokenCount);
            if ($child) {
                if ($inElse) {
                    $elseChildren[] = $child['node'];
                } else {
                    $children[] = $child['node'];
                }
                $nextIndex = $child['nextIndex'];
            } else {
                $nextIndex++;
            }
        }

        return [
            'node' => [
                'type' => self::NODE_FOR,
                'itemVariable' => $itemVar,
                'keyVariable' => $keyVar,
                'iterable' => $iterable,
                'iterableParsed' => $this->parseExpression($iterable),
                'children' => $children,
                'elseChildren' => $elseChildren,
                'position' => $this->tokens[$startIndex]['position'],
            ],
            'nextIndex' => $nextIndex,
        ];
    }

    /**
     * Parse an if block
     *
     * @param int $startIndex Token index
     * @param array $matches Regex matches
     * @param int $tokenCount Total tokens
     * @return array Parsed node
     */
    private function parseIfBlock(int $startIndex, array $matches, int $tokenCount): array {
        $condition = trim($matches[1]);

        $nextIndex = $startIndex + 3;
        $branches = [
            [
                'type' => 'if',
                'condition' => $condition,
                'conditionParsed' => $this->parseCondition($condition),
                'children' => [],
            ]
        ];
        $currentBranchIndex = 0;
        $depth = 1;

        while ($nextIndex < $tokenCount && $depth > 0) {
            $token = $this->tokens[$nextIndex];

            if ($token['type'] === self::TOKEN_BLOCK_START) {
                $contentToken = $this->tokens[$nextIndex + 1] ?? null;
                if ($contentToken && $contentToken['type'] === 'block_content') {
                    $content = trim($contentToken['value']);

                    if (preg_match('/^if\s+/i', $content)) {
                        $depth++;
                    } elseif ($content === 'endif') {
                        $depth--;
                        if ($depth === 0) {
                            $nextIndex += 3;
                            break;
                        }
                    } elseif (preg_match('/^elseif\s+(.+)$/i', $content, $elseifMatches) && $depth === 1) {
                        $branches[] = [
                            'type' => 'elseif',
                            'condition' => trim($elseifMatches[1]),
                            'conditionParsed' => $this->parseCondition(trim($elseifMatches[1])),
                            'children' => [],
                        ];
                        $currentBranchIndex++;
                        $nextIndex += 3;
                        continue;
                    } elseif ($content === 'else' && $depth === 1) {
                        $branches[] = [
                            'type' => 'else',
                            'condition' => null,
                            'children' => [],
                        ];
                        $currentBranchIndex++;
                        $nextIndex += 3;
                        continue;
                    }
                }
            }

            // Collect children for current branch
            if ($depth > 0) {
                $child = $this->parseSingleToken($nextIndex, $tokenCount);
                if ($child) {
                    $branches[$currentBranchIndex]['children'][] = $child['node'];
                    $nextIndex = $child['nextIndex'];
                } else {
                    $nextIndex++;
                }
            }
        }

        return [
            'node' => [
                'type' => self::NODE_IF,
                'branches' => $branches,
                'position' => $this->tokens[$startIndex]['position'],
            ],
            'nextIndex' => $nextIndex,
        ];
    }

    /**
     * Parse a condition expression
     *
     * @param string $condition Condition string
     * @return array Parsed condition
     */
    private function parseCondition(string $condition): array {
        $result = [
            'raw' => $condition,
            'type' => 'expression',
            'operator' => null,
            'left' => null,
            'right' => null,
        ];

        // Check for comparison operators
        $operators = ['===', '!==', '==', '!=', '>=', '<=', '>', '<', ' and ', ' or ', ' not ', ' in ', ' is '];

        foreach ($operators as $op) {
            $pos = stripos($condition, $op);
            if ($pos !== false) {
                $result['operator'] = trim($op);
                $result['left'] = trim(substr($condition, 0, $pos));
                $result['right'] = trim(substr($condition, $pos + strlen($op)));
                $result['type'] = 'comparison';
                break;
            }
        }

        // If no operator found, it's a simple truthy check
        if ($result['operator'] === null) {
            $result['type'] = 'truthy';
            $result['expression'] = $this->parseExpression($condition);
        }

        return $result;
    }

    /**
     * Parse a block block ({% block name %})
     */
    private function parseBlockBlock(int $startIndex, string $name, int $tokenCount): array {
        $nextIndex = $startIndex + 3;
        $children = [];
        $depth = 1;

        while ($nextIndex < $tokenCount && $depth > 0) {
            $token = $this->tokens[$nextIndex];

            if ($token['type'] === self::TOKEN_BLOCK_START) {
                $contentToken = $this->tokens[$nextIndex + 1] ?? null;
                if ($contentToken && $contentToken['type'] === 'block_content') {
                    $content = trim($contentToken['value']);

                    if (preg_match('/^block\s+/i', $content)) {
                        $depth++;
                    } elseif ($content === 'endblock') {
                        $depth--;
                        if ($depth === 0) {
                            $nextIndex += 3;
                            break;
                        }
                    }
                }
            }

            $child = $this->parseSingleToken($nextIndex, $tokenCount);
            if ($child) {
                $children[] = $child['node'];
                $nextIndex = $child['nextIndex'];
            } else {
                $nextIndex++;
            }
        }

        return [
            'node' => [
                'type' => self::NODE_BLOCK,
                'name' => $name,
                'children' => $children,
                'position' => $this->tokens[$startIndex]['position'],
            ],
            'nextIndex' => $nextIndex,
        ];
    }

    /**
     * Parse a macro block
     */
    private function parseMacroBlock(int $startIndex, array $matches, int $tokenCount): array {
        $name = $matches[1];
        $args = isset($matches[2]) ? $this->parseArguments($matches[2]) : [];

        $nextIndex = $startIndex + 3;
        $children = [];
        $depth = 1;

        while ($nextIndex < $tokenCount && $depth > 0) {
            $token = $this->tokens[$nextIndex];

            if ($token['type'] === self::TOKEN_BLOCK_START) {
                $contentToken = $this->tokens[$nextIndex + 1] ?? null;
                if ($contentToken && $contentToken['type'] === 'block_content') {
                    $content = trim($contentToken['value']);

                    if (preg_match('/^macro\s+/i', $content)) {
                        $depth++;
                    } elseif ($content === 'endmacro') {
                        $depth--;
                        if ($depth === 0) {
                            $nextIndex += 3;
                            break;
                        }
                    }
                }
            }

            $child = $this->parseSingleToken($nextIndex, $tokenCount);
            if ($child) {
                $children[] = $child['node'];
                $nextIndex = $child['nextIndex'];
            } else {
                $nextIndex++;
            }
        }

        return [
            'node' => [
                'type' => self::NODE_MACRO,
                'name' => $name,
                'arguments' => $args,
                'children' => $children,
                'position' => $this->tokens[$startIndex]['position'],
            ],
            'nextIndex' => $nextIndex,
        ];
    }

    /**
     * Parse an apply block
     */
    private function parseApplyBlock(int $startIndex, string $filter, int $tokenCount): array {
        $nextIndex = $startIndex + 3;
        $children = [];
        $depth = 1;

        while ($nextIndex < $tokenCount && $depth > 0) {
            $token = $this->tokens[$nextIndex];

            if ($token['type'] === self::TOKEN_BLOCK_START) {
                $contentToken = $this->tokens[$nextIndex + 1] ?? null;
                if ($contentToken && $contentToken['type'] === 'block_content') {
                    $content = trim($contentToken['value']);

                    if (preg_match('/^apply\s+/i', $content)) {
                        $depth++;
                    } elseif ($content === 'endapply') {
                        $depth--;
                        if ($depth === 0) {
                            $nextIndex += 3;
                            break;
                        }
                    }
                }
            }

            $child = $this->parseSingleToken($nextIndex, $tokenCount);
            if ($child) {
                $children[] = $child['node'];
                $nextIndex = $child['nextIndex'];
            } else {
                $nextIndex++;
            }
        }

        return [
            'node' => [
                'type' => self::NODE_APPLY,
                'filter' => $filter,
                'children' => $children,
                'position' => $this->tokens[$startIndex]['position'],
            ],
            'nextIndex' => $nextIndex,
        ];
    }

    /**
     * Parse spaceless block
     */
    private function parseSpacelessBlock(int $startIndex, int $tokenCount): array {
        return $this->parseSimpleBlock($startIndex, $tokenCount, 'spaceless', 'endspaceless', self::NODE_SPACELESS);
    }

    /**
     * Parse verbatim block
     */
    private function parseVerbatimBlock(int $startIndex, int $tokenCount): array {
        return $this->parseSimpleBlock($startIndex, $tokenCount, 'verbatim', 'endverbatim', self::NODE_VERBATIM);
    }

    /**
     * Parse autoescape block
     */
    private function parseAutoescapeBlock(int $startIndex, int $tokenCount): array {
        return $this->parseSimpleBlock($startIndex, $tokenCount, 'autoescape', 'endautoescape', self::NODE_AUTOESCAPE);
    }

    /**
     * Parse a simple block with start/end tags
     */
    private function parseSimpleBlock(int $startIndex, int $tokenCount, string $startTag, string $endTag, string $nodeType): array {
        $nextIndex = $startIndex + 3;
        $children = [];
        $depth = 1;

        while ($nextIndex < $tokenCount && $depth > 0) {
            $token = $this->tokens[$nextIndex];

            if ($token['type'] === self::TOKEN_BLOCK_START) {
                $contentToken = $this->tokens[$nextIndex + 1] ?? null;
                if ($contentToken && $contentToken['type'] === 'block_content') {
                    $content = trim($contentToken['value']);

                    if ($content === $startTag || preg_match('/^' . preg_quote($startTag) . '\s+/i', $content)) {
                        $depth++;
                    } elseif ($content === $endTag) {
                        $depth--;
                        if ($depth === 0) {
                            $nextIndex += 3;
                            break;
                        }
                    }
                }
            }

            $child = $this->parseSingleToken($nextIndex, $tokenCount);
            if ($child) {
                $children[] = $child['node'];
                $nextIndex = $child['nextIndex'];
            } else {
                $nextIndex++;
            }
        }

        return [
            'node' => [
                'type' => $nodeType,
                'children' => $children,
                'position' => $this->tokens[$startIndex]['position'],
            ],
            'nextIndex' => $nextIndex,
        ];
    }

    /**
     * Parse include arguments
     */
    private function parseIncludeArgs(string $args): array {
        $result = [
            'template' => '',
            'variables' => [],
            'only' => false,
            'ignoreMissing' => false,
        ];

        // Extract template name
        if (preg_match('/^["\']([^"\']+)["\']/', $args, $matches)) {
            $result['template'] = $matches[1];
            $args = trim(substr($args, strlen($matches[0])));
        }

        // Check for "with" clause
        if (preg_match('/with\s+(\{[^}]+\})/i', $args, $matches)) {
            $result['variables'] = $matches[1];
        }

        // Check for "only" flag
        if (stripos($args, ' only') !== false) {
            $result['only'] = true;
        }

        // Check for "ignore missing"
        if (stripos($args, 'ignore missing') !== false) {
            $result['ignoreMissing'] = true;
        }

        return $result;
    }

    /**
     * Parse a single token (for recursion)
     */
    private function parseSingleToken(int $tokenIndex, int $tokenCount): ?array {
        if ($tokenIndex >= $tokenCount) {
            return null;
        }

        $token = $this->tokens[$tokenIndex];

        switch ($token['type']) {
            case self::TOKEN_TEXT:
                return [
                    'node' => [
                        'type' => self::NODE_TEXT,
                        'value' => $token['value'],
                        'position' => $token['position'],
                    ],
                    'nextIndex' => $tokenIndex + 1,
                ];

            case self::TOKEN_VAR_START:
                return $this->parseVariable($tokenIndex);

            case self::TOKEN_BLOCK_START:
                return $this->parseBlock($tokenIndex, $tokenCount);

            case self::TOKEN_COMMENT_START:
                return $this->parseComment($tokenIndex);

            default:
                return null;
        }
    }

    /**
     * Parse a comment {# ... #}
     */
    private function parseComment(int $startIndex): ?array {
        $contentToken = $this->tokens[$startIndex + 1] ?? null;
        if (!$contentToken || $contentToken['type'] !== 'comment_content') {
            return null;
        }

        return [
            'node' => [
                'type' => self::NODE_COMMENT,
                'value' => trim($contentToken['value']),
                'position' => $this->tokens[$startIndex]['position'],
            ],
            'nextIndex' => $startIndex + 3,
        ];
    }

    /**
     * Create a token
     */
    private function createToken(string $type, string $value, array $position): array {
        return [
            'type' => $type,
            'value' => $value,
            'position' => $position,
        ];
    }

    /**
     * Get current position
     */
    private function getPosition(): array {
        return [
            'line' => $this->line,
            'column' => $this->column,
            'offset' => $this->position,
        ];
    }

    /**
     * Advance position by n characters
     */
    private function advance(int $n): void {
        for ($i = 0; $i < $n && $this->position < $this->length; $i++) {
            if ($this->template[$this->position] === "\n") {
                $this->line++;
                $this->column = 0;
            } else {
                $this->column++;
            }
            $this->position++;
        }
    }

    /**
     * Check if string matches at current position
     */
    private function matchesAt(string $needle): bool {
        return substr($this->template, $this->position, strlen($needle)) === $needle;
    }

    /**
     * Read until delimiter
     */
    private function readUntil(string $delimiter): ?array {
        $start = $this->getPosition();
        $value = '';
        $delimLen = strlen($delimiter);

        while ($this->position < $this->length) {
            if (substr($this->template, $this->position, $delimLen) === $delimiter) {
                return [
                    'value' => $value,
                    'start' => $start,
                ];
            }
            $value .= $this->template[$this->position];
            $this->advance(1);
        }

        $this->errors[] = [
            'message' => "Unclosed delimiter, expected '$delimiter'",
            'position' => $start,
        ];

        return null;
    }

    /**
     * Extract all variables used in a template
     *
     * @param string $template The template
     * @return array List of variable names
     */
    public function extractVariables(string $template): array {
        $variables = [];
        $ast = $this->parse($template);
        $this->collectVariables($ast['children'], $variables);
        return array_unique($variables);
    }

    /**
     * Recursively collect variables from AST
     */
    private function collectVariables(array $nodes, array &$variables): void {
        foreach ($nodes as $node) {
            if ($node['type'] === self::NODE_VARIABLE) {
                $parsed = $node['parsed'];
                $varName = $parsed['base'] ?? $parsed['name'] ?? null;
                if ($varName && !$this->isBuiltInVar($varName)) {
                    $variables[] = $varName;
                }
            }

            // Recurse into children
            if (isset($node['children'])) {
                $this->collectVariables($node['children'], $variables);
            }
            if (isset($node['branches'])) {
                foreach ($node['branches'] as $branch) {
                    if (isset($branch['children'])) {
                        $this->collectVariables($branch['children'], $variables);
                    }
                }
            }
            if (isset($node['elseChildren'])) {
                $this->collectVariables($node['elseChildren'], $variables);
            }
        }
    }

    /**
     * Check if variable is built-in (loop, etc.)
     */
    private function isBuiltInVar(string $name): bool {
        return in_array($name, ['loop', 'true', 'false', 'null', 'none']);
    }

    /**
     * Find all loops in a template
     *
     * @param string $template The template
     * @return array List of loop definitions
     */
    public function extractLoops(string $template): array {
        $loops = [];
        $ast = $this->parse($template);
        $this->collectLoops($ast['children'], $loops);
        return $loops;
    }

    /**
     * Recursively collect loops from AST
     */
    private function collectLoops(array $nodes, array &$loops): void {
        foreach ($nodes as $node) {
            if ($node['type'] === self::NODE_FOR) {
                $loops[] = [
                    'itemVariable' => $node['itemVariable'],
                    'keyVariable' => $node['keyVariable'],
                    'iterable' => $node['iterable'],
                    'position' => $node['position'],
                ];
            }

            // Recurse
            if (isset($node['children'])) {
                $this->collectLoops($node['children'], $loops);
            }
            if (isset($node['branches'])) {
                foreach ($node['branches'] as $branch) {
                    if (isset($branch['children'])) {
                        $this->collectLoops($branch['children'], $loops);
                    }
                }
            }
        }
    }

    /**
     * Find all conditionals in a template
     *
     * @param string $template The template
     * @return array List of conditional definitions
     */
    public function extractConditionals(string $template): array {
        $conditionals = [];
        $ast = $this->parse($template);
        $this->collectConditionals($ast['children'], $conditionals);
        return $conditionals;
    }

    /**
     * Recursively collect conditionals from AST
     */
    private function collectConditionals(array $nodes, array &$conditionals): void {
        foreach ($nodes as $node) {
            if ($node['type'] === self::NODE_IF) {
                $conditions = [];
                foreach ($node['branches'] as $branch) {
                    if ($branch['condition'] !== null) {
                        $conditions[] = $branch['condition'];
                    }
                }
                $conditionals[] = [
                    'conditions' => $conditions,
                    'branchCount' => count($node['branches']),
                    'hasElse' => end($node['branches'])['type'] === 'else',
                    'position' => $node['position'],
                ];
            }

            // Recurse
            if (isset($node['children'])) {
                $this->collectConditionals($node['children'], $conditionals);
            }
            if (isset($node['branches'])) {
                foreach ($node['branches'] as $branch) {
                    if (isset($branch['children'])) {
                        $this->collectConditionals($branch['children'], $conditionals);
                    }
                }
            }
        }
    }

    /**
     * Get a simplified structure for visual editor display
     *
     * @param string $template The template
     * @return array Simplified structure
     */
    public function getVisualStructure(string $template): array {
        $ast = $this->parse($template);
        return $this->simplifyForVisual($ast['children']);
    }

    /**
     * Simplify AST for visual display
     */
    private function simplifyForVisual(array $nodes): array {
        $result = [];

        foreach ($nodes as $node) {
            switch ($node['type']) {
                case self::NODE_TEXT:
                    // Check if text contains HTML
                    if (preg_match('/<[a-z][^>]*>/i', $node['value'])) {
                        $result[] = [
                            'type' => 'html',
                            'content' => $node['value'],
                        ];
                    } elseif (trim($node['value']) !== '') {
                        $result[] = [
                            'type' => 'text',
                            'content' => $node['value'],
                        ];
                    }
                    break;

                case self::NODE_VARIABLE:
                    $result[] = [
                        'type' => 'variable',
                        'expression' => $node['expression'],
                        'name' => $node['parsed']['base'] ?? $node['parsed']['name'],
                        'filters' => $node['parsed']['filters'],
                    ];
                    break;

                case self::NODE_FOR:
                    $result[] = [
                        'type' => 'loop',
                        'itemVar' => $node['itemVariable'],
                        'keyVar' => $node['keyVariable'],
                        'source' => $node['iterable'],
                        'children' => $this->simplifyForVisual($node['children']),
                        'elseChildren' => $this->simplifyForVisual($node['elseChildren'] ?? []),
                    ];
                    break;

                case self::NODE_IF:
                    $branches = [];
                    foreach ($node['branches'] as $branch) {
                        $branches[] = [
                            'type' => $branch['type'],
                            'condition' => $branch['condition'],
                            'children' => $this->simplifyForVisual($branch['children']),
                        ];
                    }
                    $result[] = [
                        'type' => 'conditional',
                        'branches' => $branches,
                    ];
                    break;

                case self::NODE_SET:
                    $result[] = [
                        'type' => 'set',
                        'name' => $node['name'],
                        'value' => $node['value'],
                    ];
                    break;

                case self::NODE_INCLUDE:
                    $result[] = [
                        'type' => 'include',
                        'template' => $node['template'],
                    ];
                    break;

                default:
                    // For other types, include basic info
                    if (isset($node['children'])) {
                        $result[] = [
                            'type' => $node['type'],
                            'children' => $this->simplifyForVisual($node['children']),
                        ];
                    }
                    break;
            }
        }

        return $result;
    }

    /**
     * Regenerate template from AST (for modifications)
     *
     * @param array $ast The AST to regenerate
     * @return string Generated template
     */
    public function regenerate(array $ast): string {
        if ($ast['type'] === self::NODE_ROOT) {
            return $this->regenerateNodes($ast['children']);
        }
        return $this->regenerateNode($ast);
    }

    /**
     * Regenerate multiple nodes
     */
    private function regenerateNodes(array $nodes): string {
        $output = '';
        foreach ($nodes as $node) {
            $output .= $this->regenerateNode($node);
        }
        return $output;
    }

    /**
     * Regenerate a single node
     */
    private function regenerateNode(array $node): string {
        switch ($node['type']) {
            case self::NODE_TEXT:
                return $node['value'];

            case self::NODE_VARIABLE:
                return '{{ ' . $node['expression'] . ' }}';

            case self::NODE_FOR:
                $output = '{% for ' . $node['itemVariable'];
                if ($node['keyVariable']) {
                    $output = '{% for ' . $node['keyVariable'] . ', ' . $node['itemVariable'];
                }
                $output .= ' in ' . $node['iterable'] . ' %}';
                $output .= $this->regenerateNodes($node['children']);
                if (!empty($node['elseChildren'])) {
                    $output .= '{% else %}';
                    $output .= $this->regenerateNodes($node['elseChildren']);
                }
                $output .= '{% endfor %}';
                return $output;

            case self::NODE_IF:
                $output = '';
                foreach ($node['branches'] as $i => $branch) {
                    if ($i === 0) {
                        $output .= '{% if ' . $branch['condition'] . ' %}';
                    } elseif ($branch['type'] === 'elseif') {
                        $output .= '{% elseif ' . $branch['condition'] . ' %}';
                    } else {
                        $output .= '{% else %}';
                    }
                    $output .= $this->regenerateNodes($branch['children']);
                }
                $output .= '{% endif %}';
                return $output;

            case self::NODE_SET:
                return '{% set ' . $node['name'] . ' = ' . $node['value'] . ' %}';

            case self::NODE_BLOCK:
                return '{% block ' . $node['name'] . ' %}' .
                       $this->regenerateNodes($node['children']) .
                       '{% endblock %}';

            case self::NODE_INCLUDE:
                $template = $node['template'];
                $output = '{% include "' . $template['template'] . '"';
                if (!empty($template['variables'])) {
                    $output .= ' with ' . $template['variables'];
                }
                if ($template['only']) {
                    $output .= ' only';
                }
                if ($template['ignoreMissing']) {
                    $output .= ' ignore missing';
                }
                $output .= ' %}';
                return $output;

            case self::NODE_COMMENT:
                return '{# ' . $node['value'] . ' #}';

            case self::NODE_MACRO:
                $args = implode(', ', $node['arguments']);
                return '{% macro ' . $node['name'] . '(' . $args . ') %}' .
                       $this->regenerateNodes($node['children']) .
                       '{% endmacro %}';

            case self::NODE_APPLY:
                return '{% apply ' . $node['filter'] . ' %}' .
                       $this->regenerateNodes($node['children']) .
                       '{% endapply %}';

            case self::NODE_SPACELESS:
                return '{% spaceless %}' .
                       $this->regenerateNodes($node['children']) .
                       '{% endspaceless %}';

            case self::NODE_VERBATIM:
                return '{% verbatim %}' .
                       $this->regenerateNodes($node['children']) .
                       '{% endverbatim %}';

            case self::NODE_RAW:
                return $node['raw'] ?? '';

            default:
                if (isset($node['children'])) {
                    return $this->regenerateNodes($node['children']);
                }
                return '';
        }
    }
}
