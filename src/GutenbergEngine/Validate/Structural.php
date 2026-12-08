<?php
/**
 * L0 structural validation of a tree before every save: registered types, nesting, multiple, locks,
 * attribute types and enums, html-sourced attributes present, kses-safe encoding (03 §5.1).
 *
 * check() runs the rules over the new and changed blocks ($changedPaths; every block when null), rule by
 * rule, so the first failure in 03 §5.1 order is the error ("type checked before nesting"):
 *  1. type registered (gb_unknown_type); null-name top-level blocks (classic content) have no type;
 *  2. nesting (Tree\Rules::nestingProblem, then the parent instance's allowedBlocks attribute; a block
 *     under the top level that is classic content; core/block or core/template-part including its own
 *     document) (gb_bad_nesting). The top level of a navigation document counts as inside core/navigation. The children of a changed block are checked too: their parent changed;
 *  3. supports.multiple false and a second instance anywhere in the document (gb_multiple_forbidden);
 *  4. locks are per action, so they are checked by the executor through Rules::checkLock() for each op
 *     (a tree alone does not say which action made it);
 *  5. attribute types and enums of block.json (gb_attr_invalid); keys the type does not register warn
 *     (gb_attr_unknown);
 *  6. markup the engine did not keep (caller, generator) re-parses to one block with the expected slots
 *     and every html-sourced attribute is present in it with the value sent, or with the rich-text normal
 *     form of it the editor writes (Markup\RichText::normalize()) (markupProblem(), called by the writer
 *     once the markup is made, gb_markup_mismatch);
 *  7. core/html and core/freeform only with allow_html (gb_html_not_allowed); then references to other
 *     documents resolve (core/block, core/navigation: Document\Kinds\References, gb_not_found);
 *  8. kses-safe encoding: every attribute value is valid UTF-8 JSON, which serialize_block_attributes()
 *     (wp-includes/blocks.php) then escapes so it can never close the comment; the kses filter itself is
 *     predicted by the writer on the serialized content.
 * The whole-document re-parse check (rule 9) is the writer's (reparseProblem()).
 *
 * The attributes checked are the block's whole attribute set when the writer is to make its markup
 * (Writer::KEY_MAKE, sourced attributes included), else its delimiter attributes.
 *
 * Owner: GB-RULES. Spec: 03 §5.1.
 *
 * @package WPOS\GutenbergEngine\Validate
 */

namespace WPOS\GutenbergEngine\Validate;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Catalog\Sourcing;
use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\Document\DocumentRef;
use WPOS\GutenbergEngine\Document\Kinds\References;
use WPOS\GutenbergEngine\EngineError;
use WPOS\GutenbergEngine\Markup\RichText;
use WPOS\GutenbergEngine\Result;
use WPOS\GutenbergEngine\Tree\Rules;
use WPOS\GutenbergEngine\Tree\Tree;
use WPOS\GutenbergEngine\Writer;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Structural
{
    /** Blocks written only with allow_html (03 §5.4 rule 7). */
    public const HTML_BLOCKS = ['core/html', 'core/freeform'];

    /** Text blocks that sit at the content width of a constrained layout unless aligned (gb_layout_mismatch). */
    public const CONTENT_WIDTH_TEXT = ['core/heading', 'core/paragraph', 'core/list', 'core/buttons'];

    /**
     * The direct children of a constrained-layout block that do not line up (EVAL-F1, visual grading of briefs
     * 02-06): content-width text beside `align: wide` / `full` siblings. Null when they line up.
     *
     * @param array<string,mixed> $block
     * @return array{text:list<int>,wide:list<int>}|null child indexes
     */
    public static function layoutMismatch(array $block): ?array
    {
        $layout = Tree::attrsOf($block)['layout'] ?? null;
        $pending = $block[Writer::KEY_MAKE]['attrs']['layout'] ?? null;
        $layout = is_array($pending) ? $pending : $layout;
        if (!is_array($layout) || ($layout['type'] ?? null) !== 'constrained') {
            return null;
        }
        $text = [];
        $wide = [];
        foreach (array_values(Tree::innerOf($block)) as $k => $child) {
            $attrs = is_array($child[Writer::KEY_MAKE]['attrs'] ?? null) ? $child[Writer::KEY_MAKE]['attrs'] : Tree::attrsOf($child);
            $align = $attrs['align'] ?? null;
            if ($align === 'wide' || $align === 'full') {
                $wide[] = $k;
            } elseif (($align === null || $align === '') && in_array(Tree::nameOf($child), self::CONTENT_WIDTH_TEXT, true)) {
                $text[] = $k;
            }
        }
        return $text !== [] && $wide !== [] ? ['text' => $text, 'wide' => $wide] : null;
    }

    /** Attributes WordPress's block supports add to a type (align.php, anchor.php, colors.php, typography.php, ...). */
    public const SUPPORT_ADDED = ['align', 'anchor', 'className', 'style', 'backgroundColor', 'textColor', 'gradient', 'borderColor', 'fontSize', 'fontFamily', 'layout', 'ariaLabel', 'lock', 'metadata', 'allowedBlocks', 'shadow'];

    /** An attribute a newer release replaced, and what replaces it (gb_attr_unknown says so). */
    public const INSTEAD = ['textAlign' => 'style.typography.textAlign (set_style {"typography":{"textAlign":"center"}})'];

    /** Sources whose value is markup the block must carry (rule 6). */
    private const HTML_SOURCES = ['html', 'rich-text'];

    private Rules $rules;

    private ?Sourcing $sourcing;

    /**
     * @param DocumentRef|null $doc the document written (self-inclusion of core/block and core/template-part)
     */
    public function __construct(?Rules $rules = null, private readonly ?DocumentRef $doc = null, ?Sourcing $sourcing = null, private readonly ?References $references = null)
    {
        $this->rules = $rules ?? new Rules();
        $this->sourcing = $sourcing;
    }

    /**
     * Refuse the first L0 problem among $changedPaths (all blocks when null); returns warnings.
     *
     * @param list<string>|null $changedPaths
     * @return list<array<string,mixed>> warning rows (gb_attr_unknown)
     */
    public function check(Tree $tree, ?array $changedPaths = null, bool $allowHtml = false): array
    {
        $entries = Tree::preorder($tree->blocks());
        $byPath = [];
        foreach ($entries as $e) {
            $byPath[$e['path']] = $e;
        }
        $changed = [];
        if ($changedPaths === null) {
            $changed = $byPath;
        } else {
            foreach ($changedPaths as $p) {
                if (isset($byPath[(string) $p])) {
                    $changed[(string) $p] = $byPath[(string) $p];
                }
            }
        }
        // Nesting is also checked for the children of a changed block (their parent may be new or another type).
        $nesting = $changed;
        foreach ($entries as $e) {
            if ($e['parent'] !== null && isset($changed[$e['parent']])) {
                $nesting[$e['path']] = $e;
            }
        }

        // Rule 1: registered types.
        foreach ($changed as $e) {
            $name = $e['block']['blockName'] ?? null;
            if ($name !== null && !$this->rules->registered((string) $name)) {
                throw new EngineError(ErrorCodes::GB_UNKNOWN_TYPE, ['name' => (string) $name, 'path' => $e['path']]);
            }
        }

        // Rule 2: nesting.
        foreach ($nesting as $e) {
            $this->checkNesting($e, $byPath);
        }

        // Rule 3: supports.multiple.
        $counts = [];
        foreach ($entries as $e) {
            $n = $e['block']['blockName'] ?? null;
            if ($n !== null) {
                $counts[(string) $n] = ($counts[(string) $n] ?? 0) + 1;
            }
        }
        foreach ($changed as $e) {
            $name = $e['block']['blockName'] ?? null;
            if ($name === null) {
                continue;
            }
            $supports = $this->rules->supports((string) $name);
            if (array_key_exists('multiple', $supports) && $supports['multiple'] === false && ($counts[(string) $name] ?? 0) > 1) {
                throw new EngineError(ErrorCodes::GB_MULTIPLE_FORBIDDEN, ['name' => (string) $name, 'path' => $e['path'], 'count' => $counts[(string) $name]]);
            }
        }

        // Rule 5 (and 8): attribute types, enums, encoding.
        $warnings = [];
        foreach ($changed as $e) {
            $name = $e['block']['blockName'] ?? null;
            if ($name === null) {
                continue;
            }
            $schemas = (array) $this->rules->attributes((string) $name);
            foreach (self::attrsToCheck($e['block']) as $key => $value) {
                $key = (string) $key;
                $schema = $schemas[$key] ?? null;
                if (!is_array($schema)) {
                    if (in_array($key, self::SUPPORT_ADDED, true) && $this->rules->supports((string) $name) === []) {
                        // A type registered in PHP without its supports (they live in its JS registration, e.g.
                        // CoBlocks): block supports add these attributes in the editor, so they are not unknown.
                        continue;
                    }
                    $row = Result::blockWarning(ErrorCodes::GB_ATTR_UNKNOWN, ['key' => $key, 'name' => (string) $name], null, $e['path']);
                    $instead = self::INSTEAD[$key] ?? null;
                    if ($instead !== null && is_array($schemas) && !isset($schemas[$key])) {
                        // WordPress 7.1 moved heading/paragraph textAlign to the typography support (EVAL-F1).
                        $row['message'] .= ' Use ' . $instead . ' instead.';
                        $row['data']['use'] = $instead;
                    }
                    $warnings[] = $row;
                    continue;
                }
                $problem = self::attrProblem($value, $schema);
                if ($problem !== null) {
                    throw new EngineError(ErrorCodes::GB_ATTR_INVALID, ['key' => $key, 'name' => (string) $name, 'expected' => $problem, 'path' => $e['path']]);
                }
            }
        }

        // Layout: constrained containers that mix content-width text with wide / full siblings (warning).
        $groups = [];
        foreach ($changed as $p => $e) {
            foreach ([$p, $e['parent']] as $g) {
                if ($g !== null && isset($byPath[$g])) {
                    $groups[$g] = $byPath[$g];
                }
            }
        }
        foreach ($groups as $g => $e) {
            $mix = self::layoutMismatch($e['block']);
            if ($mix !== null) {
                $warnings[] = Result::blockWarning(ErrorCodes::GB_LAYOUT_MISMATCH, [
                    'name' => Tree::nameOf($e['block']),
                    'text' => array_map(static fn (int $k): string => $g . '.' . $k, $mix['text']),
                    'wide' => array_map(static fn (int $k): string => $g . '.' . $k, $mix['wide']),
                ], null, (string) $g);
            }
        }

        // Rule 7: html blocks only on request.
        if (!$allowHtml) {
            foreach ($changed as $e) {
                if (in_array(Tree::nameOf($e['block']), self::HTML_BLOCKS, true)) {
                    throw new EngineError(ErrorCodes::GB_HTML_NOT_ALLOWED, ['path' => $e['path'], 'name' => Tree::nameOf($e['block'])]);
                }
            }
        }

        // References to other documents resolve (core/block ref and overrides, core/navigation ref and
        // overlay; Document\Kinds\References, GB-NAV / GB-PATTERNS-WRITE).
        $references = $this->references ?? new References();
        if ($references->active()) {
            foreach ($changed as $e) {
                $name = $e['block']['blockName'] ?? null;
                if ($name === 'core/block' || $name === 'core/navigation') {
                    $references->check((string) $name, self::attrsToCheck($e['block']), $e['path']);
                }
            }
        }

        return $warnings;
    }

    /**
     * Rule 6 for one block's own markup (INNER markers for its slots): null when it is consistent with
     * $attrs, else the reason (gb_markup_mismatch's {reason}).
     *
     * @param array<string,mixed> $attrs every attribute of the block, sourced ones included
     */
    public function markupProblem(string $name, array $attrs, string $html, int $innerCount): ?string
    {
        $slots = substr_count($html, Tree::INNER_MARKER);
        if ($slots !== $innerCount) {
            return "the markup has {$slots} inner-block slots for {$innerCount} inner blocks";
        }
        $bare = str_replace(Tree::INNER_MARKER, '', $html);
        // Any block delimiter inside would re-parse as more blocks (WP_Block_Parser, wp-includes/class-wp-block-parser.php).
        if (preg_match('~<!--\s+/?wp:~', $bare) === 1) {
            return 'the markup contains a block delimiter, so it would not re-parse as one block';
        }
        $schemas = (array) $this->rules->attributes($name);
        $wanted = [];
        $rich = [];
        foreach ($schemas as $key => $schema) {
            if (is_array($schema) && in_array($schema['source'] ?? null, self::HTML_SOURCES, true) && array_key_exists((string) $key, $attrs)
                && is_string($attrs[$key]) && $attrs[$key] !== '') {
                $wanted[(string) $key] = $attrs[$key];
                // Only core/code's save() keeps white space (code/utils.js toHTMLString( { preserveWhiteSpace: true } )).
                $rich[(string) $key] = $name === 'core/code';
            }
        }
        if ($wanted === []) {
            return null;
        }
        $read = ($this->sourcing ??= new Sourcing())->sourced($name, $bare);
        foreach ($wanted as $key => $value) {
            if (in_array($key, $read['unsourced'], true)) {
                continue;
            }
            if (!array_key_exists($key, $read['attrs'])) {
                return "attribute \"{$key}\" is not in the markup";
            }
            $got = self::normalizeHtml((string) $read['attrs'][$key]);
            if ($got === self::normalizeHtml($value)) {
                continue;
            }
            // The editor writes a rich-text value in its normal form (`&` → `&amp;`, `\n` → `<br>`, empty
            // formats dropped, format attributes reordered: Markup\RichText, P3-M 66), so the markup carries
            // that form of the value sent, which is the same rich text.
            $normal = RichText::normalize($value, $rich[$key]);
            if ($normal === null || $got !== self::normalizeHtml($normal)) {
                return "attribute \"{$key}\" reads back differently from the markup";
            }
        }
        return null;
    }

    // ------------------------------------------------------------------
    // Pure static helpers
    // ------------------------------------------------------------------

    /**
     * Why $value does not fit a block.json attribute schema (`type`, `enum`), or null. null values are
     * an unset attribute and always fit.
     *
     * @param array<string,mixed> $schema
     */
    public static function attrProblem(mixed $value, array $schema): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!self::encodable($value)) {
            return 'valid UTF-8 text';
        }
        $types = $schema['type'] ?? null;
        if ($types !== null) {
            $types = is_array($types) ? $types : [$types];
            $ok = false;
            foreach ($types as $t) {
                if (self::fitsType($value, (string) $t)) {
                    $ok = true;
                    break;
                }
            }
            if (!$ok) {
                return 'a value of type ' . implode(' or ', array_map('strval', $types));
            }
        }
        if (isset($schema['enum']) && is_array($schema['enum'])) {
            foreach ($schema['enum'] as $allowed) {
                if ($allowed === $value || (is_numeric($allowed) && is_numeric($value) && !is_string($value) && !is_string($allowed) && $allowed == $value)) {
                    return null;
                }
            }
            return 'one of ' . implode(', ', array_map(static fn ($v): string => (string) json_encode($v), $schema['enum']));
        }
        return null;
    }

    /** JSON schema types as block.json uses them; `rich-text` (7.0+) holds a string. */
    public static function fitsType(mixed $value, string $type): bool
    {
        return match ($type) {
            'string', 'rich-text' => is_string($value),
            'boolean' => is_bool($value),
            'integer' => is_int($value) || (is_float($value) && floor($value) === $value),
            'number' => is_int($value) || is_float($value),
            'object' => is_array($value) && ($value === [] || !array_is_list($value)) || $value instanceof \stdClass,
            'array' => is_array($value) && array_is_list($value),
            'null' => $value === null,
            default => true,
        };
    }

    /**
     * The first structural difference between the intended top level and a re-parse of what would be
     * stored: names, attributes, nesting and order (03 §5.4 rule 2), or null. With $bytes, the markup
     * (innerContent strings and slot positions) must be identical too.
     *
     * @param list<array<string,mixed>> $intended
     * @param list<array<string,mixed>> $reparsed
     */
    public static function reparseProblem(array $intended, array $reparsed, bool $bytes = false): ?string
    {
        $a = Tree::normalizeTop(array_values($intended));
        $b = Tree::normalizeTop(array_values($reparsed));
        if (!$bytes) {
            $a = Tree::nodesOf($a);
            $b = Tree::nodesOf($b);
        }
        return self::listProblem($a, $b, '', $bytes);
    }

    /**
     * Paths whose own markup differs between two structurally equal block lists (gb_html_filtered rows).
     *
     * @param list<array<string,mixed>> $intended
     * @param list<array<string,mixed>> $filtered
     * @return list<string>
     */
    public static function markupChanges(array $intended, array $filtered): array
    {
        $out = [];
        $a = Tree::preorder(Tree::normalizeTop(array_values($intended)));
        $b = Tree::preorder(Tree::normalizeTop(array_values($filtered)));
        foreach ($a as $k => $e) {
            if (!isset($b[$k])) {
                break;
            }
            if (Tree::html($e['block']) !== Tree::html($b[$k]['block'])) {
                $out[] = $e['path'];
            }
        }
        return $out;
    }

    /** Attribute values as parse_blocks() would give them back (a JSON round trip), for comparison. */
    public static function normalAttrs(mixed $attrs): mixed
    {
        if (!is_array($attrs) && !is_object($attrs)) {
            return $attrs;
        }
        $json = json_encode($attrs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        if ($json === false) {
            return null;
        }
        $decoded = json_decode($json, true);
        return self::sortKeys(is_array($decoded) ? $decoded : []);
    }

    /** @param array<string,mixed> $block @return array<string,mixed> */
    private static function attrsToCheck(array $block): array
    {
        $make = $block[Writer::KEY_MAKE] ?? null;
        if (is_array($make) && is_array($make['attrs'] ?? null)) {
            return $make['attrs'];
        }
        return Tree::attrsOf($block);
    }

    /**
     * @param array{path:string,parent:?string,block:array<string,mixed>} $e
     * @param array<string,array{path:string,parent:?string,block:array<string,mixed>}> $byPath
     */
    private function checkNesting(array $e, array $byPath): void
    {
        $name = $e['block']['blockName'] ?? null;
        $parentEntry = $e['parent'] !== null ? ($byPath[$e['parent']] ?? null) : null;
        $parentName = $parentEntry !== null ? Tree::nameOf($parentEntry['block']) : null;
        if ($name === null) {
            if ($parentName !== null) {
                throw new EngineError(ErrorCodes::GB_BAD_NESTING, ['child' => Tree::FREEFORM, 'parent' => $parentName, 'reason' => 'classic (freeform) content exists only at the top level', 'path' => $e['path']]);
            }
            return;
        }
        $name = (string) $name;
        $ancestors = [];
        $p = $e['parent'];
        while ($p !== null && isset($byPath[$p])) {
            array_unshift($ancestors, Tree::nameOf($byPath[$p]['block']));
            $p = $byPath[$p]['parent'];
        }
        if ($parentEntry === null && $this->doc !== null && $this->doc->kind === DocumentRef::KIND_NAVIGATION) {
            // A wp_navigation post holds the inner blocks of core/navigation (the block renders them from
            // its `ref`, wp-includes/blocks/navigation.php), so its top level sits inside core/navigation.
            $reason = $this->rules->nestingProblem($name, 'core/navigation', ['core/navigation']);
        } else {
            $reason = $this->rules->nestingProblem($name, $parentName, $ancestors);
        }
        if ($reason === null && $parentEntry !== null) {
            $allowed = Rules::allowedByAttribute(Tree::attrsOf($parentEntry['block']), $this->rules->attributes((string) $parentName), $name);
            if ($allowed === false) {
                $reason = "this \"{$parentName}\" block allows only the blocks in its allowedBlocks attribute";
            }
        }
        if ($reason === null) {
            $reason = $this->selfInclusion($name, self::attrsToCheck($e['block']));
        }
        if ($reason !== null) {
            throw new EngineError(ErrorCodes::GB_BAD_NESTING, ['child' => $name, 'parent' => $parentName ?? '(document root)', 'reason' => $reason, 'path' => $e['path']]);
        }
    }

    /** A synced pattern or template part that would include the document it is in (03 §5.1 rule 2). */
    private function selfInclusion(string $name, array $attrs): ?string
    {
        $doc = $this->doc;
        if ($doc === null) {
            return null;
        }
        if ($name === 'core/block' && $doc->kind === DocumentRef::KIND_PATTERN && (int) ($attrs['ref'] ?? 0) === (int) $doc->postId) {
            return 'a synced pattern cannot include itself';
        }
        if ($name === 'core/template-part' && $doc->kind === DocumentRef::KIND_TEMPLATE_PART) {
            [$theme, $slug] = array_pad(explode('//', $doc->id, 2), 2, '');
            if (($attrs['slug'] ?? null) === $slug && (!isset($attrs['theme']) || $attrs['theme'] === $theme)) {
                return 'a template part cannot include itself';
            }
        }
        return null;
    }

    /**
     * @param list<array<string,mixed>> $a
     * @param list<array<string,mixed>> $b
     */
    private static function listProblem(array $a, array $b, string $prefix, bool $bytes): ?string
    {
        if (count($a) !== count($b)) {
            return ($prefix === '' ? 'the document' : 'block ' . $prefix) . ' has ' . count($b) . ' blocks after the re-parse instead of ' . count($a);
        }
        foreach (array_values($a) as $i => $x) {
            $y = $b[$i];
            $path = $prefix === '' ? (string) $i : $prefix . '.' . $i;
            if (($x['blockName'] ?? null) !== ($y['blockName'] ?? null)) {
                return "block {$path} is " . (string) ($y['blockName'] ?? 'classic content') . ' after the re-parse instead of ' . (string) ($x['blockName'] ?? 'classic content');
            }
            if (self::normalAttrs(Tree::attrsOf($x)) !== self::normalAttrs(Tree::attrsOf($y))) {
                return "the attributes of block {$path} change in the re-parse";
            }
            if ($bytes && Tree::contentOf($x) !== Tree::contentOf($y) && ($x['blockName'] ?? null) !== null) {
                return "the markup of block {$path} changes in the re-parse";
            }
            if ($bytes && ($x['blockName'] ?? null) === null && Tree::html($x) !== Tree::html($y)) {
                return "the classic content at {$path} changes in the re-parse";
            }
            $inner = self::listProblem(Tree::innerOf($x), Tree::innerOf($y), $path, $bytes);
            if ($inner !== null) {
                return $inner;
            }
        }
        return null;
    }

    private static function encodable(mixed $value): bool
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !== false;
    }

    private static function sortKeys(array $v): array
    {
        if (!array_is_list($v)) {
            ksort($v, SORT_STRING);
        }
        foreach ($v as $k => $x) {
            if (is_array($x)) {
                $v[$k] = self::sortKeys($x);
            }
        }
        return $v;
    }

    /** HTML as WP_HTML_Processor serializes it (6.7+), so equal markup compares equal whatever its spelling. */
    private static function normalizeHtml(string $html): string
    {
        $html = trim($html);
        if (class_exists('\WP_HTML_Processor') && method_exists('\WP_HTML_Processor', 'normalize')) {
            $n = \WP_HTML_Processor::normalize($html);
            if (is_string($n)) {
                return $n;
            }
        }
        return $html;
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
