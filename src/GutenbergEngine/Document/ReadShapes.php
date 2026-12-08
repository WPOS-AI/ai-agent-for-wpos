<?php
/**
 * gb_get: the outline, tree, full and markup views with path/depth/fields and reduced-read flags (01
 * §8).
 *
 * The source's stored content (Sources) is parsed into a Tree (parse_blocks() shape, innerContent kept)
 * and shown as nodes (01 §2.1):
 * - top-level parsed blocks with a null name and only whitespace are gaps, not nodes; with other content
 *   they are `core/freeform` nodes whose html is that content (01 §4);
 * - a block whose type is not registered (WP_Block_Type_Registry::is_registered) is `unknown: true`;
 * - attrs are the delimiter attributes plus those sourced from markup (Catalog\Sourcing, 01 §2.2); names
 *   that could not be sourced are listed in `unsourced`;
 * - `bid` = Addressing::bid( base_hash, pre-order index ) over the whole document (01 §3.2), so a subtree
 *   read gives the same bids as a whole read.
 *
 * Reduced reads (01 §8): `path` limits the view to that subtree (its root is d 0; paths stay absolute),
 * `depth` limits nesting (a cut node keeps `inner: []` and gains `inner_truncated`), `fields` limits attrs.
 * The root of a path read gains `read_reduced: ["path"]` and every node of a fields read
 * `read_reduced: ["fields"]`, in the tree and full views alike, so gb_push refuses either (the spec names
 * full; tree nodes are node_input-shaped too, so they carry the flags as well). `markup` refuses path,
 * depth and fields.
 *
 * Until GB-CATALOG builds Sourcing and GB-ADDR builds Addressing::bid (both placeholders when this was
 * written), sourced attributes are reported as `unsourced` and bids use the 01 §3.2 formula directly;
 * both switch over by themselves once those land (WORKPLAN.md gaps, GB-DOC/GB-READ).
 *
 * Owner: GB-READ. Spec: 01 §8.
 *
 * @package WPOS\GutenbergEngine\Document
 */

namespace WPOS\GutenbergEngine\Document;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Catalog\Sourcing;
use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\EngineError;
use WPOS\GutenbergEngine\Limits;
use WPOS\GutenbergEngine\Result;
use WPOS\GutenbergEngine\Tree\Tree;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class ReadShapes
{
    /** The marker of an inner-block slot in `html` (02 §2.1). */
    public const INNER_MARKER = '<!--wpos:inner-->';

    /** Sources whose value is text a label can show (01 §8). */
    public const TEXT_SOURCES = ['html', 'rich-text', 'text'];

    /** Label length (01 §8). */
    public const LABEL_LENGTH = 60;

    public const VIEWS = ['outline', 'tree', 'full', 'markup'];

    private Sources $sources;
    private Limits $limits;
    private ?Sourcing $sourcing;
    private bool $sourcingBuilt = true;
    private bool $bidBuilt = true;

    /** @var array<string,array<string,array<string,mixed>>|null> registered attribute definitions by block name (null: unregistered) */
    private array $types = [];

    public function __construct(?Sources $sources = null, ?Limits $limits = null, ?Sourcing $sourcing = null)
    {
        $this->sources = $sources ?? new Sources();
        $this->limits = $limits ?? new Limits();
        $this->sourcing = $sourcing ?? new Sourcing();
    }

    /**
     * The gb_get result (contracts/tools/gb_get.json output_schema).
     *
     * @param array<string,mixed> $in contract-valid gb_get input
     * @return array<string,mixed>
     * @throws EngineError gb_invalid_input, gb_block_not_found, gb_too_large
     */
    public function get(DocumentRef $doc, array $in): array
    {
        $view = (string) ($in['view'] ?? 'outline');
        if (!in_array($view, self::VIEWS, true)) {
            throw EngineError::invalidInput("unknown view \"{$view}\"", ['view' => $view]);
        }
        $path = isset($in['path']) ? (string) $in['path'] : null;
        $depth = isset($in['depth']) ? (int) $in['depth'] : null;
        $fields = isset($in['fields']) ? array_values(array_map('strval', (array) $in['fields'])) : [];
        if ($view === 'markup' && ($path !== null || $depth !== null || array_key_exists('fields', $in))) {
            throw EngineError::invalidInput('view markup is the whole stored content; it takes no path, depth or fields', ['view' => 'markup']);
        }

        $content = $this->sources->content($doc);
        $baseHash = $this->sources->baseHash($doc);
        $nodes = $this->nodes(Tree::parse($content)->blocks(), $baseHash, $this->unmaterializedPaths($doc));

        $counts = self::counts($nodes);
        $out = ['document' => $doc->toArray() + ['base_hash' => $baseHash, 'counts' => $counts]];

        if ($view === 'markup') {
            $out['markup'] = $content;
        } else {
            $roots = $nodes;
            if ($path !== null) {
                $node = self::find($nodes, $path);
                if ($node === null) {
                    throw new EngineError(ErrorCodes::GB_BLOCK_NOT_FOUND, ['address' => $path, 'doc' => $doc->doc]);
                }
                $roots = [$node];
            }
            if ($view === 'outline') {
                $out['outline'] = self::outline($roots, $depth);
            } else {
                $out['blocks'] = self::render($roots, $view === 'full', $depth, $fields, $path !== null);
                if ($view === 'full') {
                    $out['settings'] = (object) $this->sources->settings($doc);
                }
            }
        }

        $warnings = $this->warnings($doc, $nodes, $counts);
        if ($warnings !== []) {
            $out['warnings'] = $warnings;
        }

        $this->limits->checkResponseBytes(Limits::jsonBytes($out), $counts['blocks']);

        return $out;
    }

    // ------------------------------------------------------------------
    // Building nodes
    // ------------------------------------------------------------------

    /**
     * Internal nodes of a parse_blocks() list: {path, bid, name, attrs, unsourced, html, markup, unknown,
     * freeform, label, inner}. Pre-order indexes count every node (01 §3.2).
     *
     * @param list<array<string,mixed>> $blocks
     * @param array<string,true> $unmaterialized
     * @return list<array<string,mixed>>
     */
    public function nodes(array $blocks, string $baseHash, array $unmaterialized = []): array
    {
        $index = 0;

        return $this->level($blocks, '', $baseHash, $unmaterialized, $index, true);
    }

    /**
     * @param list<array<string,mixed>> $blocks
     * @param array<string,true> $unmaterialized
     * @return list<array<string,mixed>>
     */
    private function level(array $blocks, string $prefix, string $baseHash, array $unmaterialized, int &$index, bool $top): array
    {
        $out = [];
        $position = 0;
        foreach ($blocks as $block) {
            $name = $block['blockName'] ?? null;
            $innerHtml = (string) ($block['innerHTML'] ?? '');
            if ($name === null || $name === '') {
                // parse_blocks() gives null-name blocks only for top-level HTML between delimiters
                // (wp-includes/class-wp-block-parser.php); whitespace-only ones are gaps (01 §4).
                if (!$top || trim($innerHtml) === '') {
                    continue;
                }
            }
            $path = $prefix === '' ? (string) $position : $prefix . '.' . $position;
            $position++;
            $bid = $this->bid($baseHash, $index);
            $index++;

            if ($name === null || $name === '') {
                $out[] = [
                    'path' => $path, 'bid' => $bid, 'name' => 'core/freeform',
                    'attrs' => ['content' => $innerHtml], 'unsourced' => [], 'html' => $innerHtml,
                    'markup' => 'freeform', 'unknown' => false, 'freeform' => true,
                    'label' => self::label(self::plainText($innerHtml)), 'inner' => [],
                ];
                continue;
            }

            $attrs = is_array($block['attrs'] ?? null) ? $block['attrs'] : [];
            $definitions = $this->attributeDefinitions((string) $name);
            $unknown = $definitions === null;
            $unsourced = [];
            $sourced = [];
            if (!$unknown) {
                [$sourced, $unsourced] = $this->sourced((string) $name, $innerHtml, $definitions);
                $attrs = $attrs + $sourced;
            }

            $inner = $this->level(is_array($block['innerBlocks'] ?? null) ? $block['innerBlocks'] : [], $path, $baseHash, $unmaterialized, $index, false);

            $label = '';
            foreach ((array) $definitions as $attr => $def) {
                if (in_array($def['source'] ?? null, self::TEXT_SOURCES, true)) {
                    if (isset($sourced[$attr]) && is_string($sourced[$attr]) && trim(self::plainText($sourced[$attr])) !== '') {
                        $label = self::plainText($sourced[$attr]);
                        break;
                    }
                    if (!$this->sourcingBuilt && $inner === []) {
                        // Without Sourcing, a leaf's text is its text-like attribute.
                        $label = self::plainText($innerHtml);
                        break;
                    }
                }
            }
            if (trim($label) === '') {
                $label = (string) ($attrs['metadata']['name'] ?? ($attrs['anchor'] ?? ''));
            }

            $out[] = [
                'path' => $path,
                'bid' => $bid,
                'name' => (string) $name,
                'attrs' => $attrs,
                'unsourced' => $unsourced,
                'html' => self::html($block),
                'markup' => $unknown ? 'unknown' : (isset($unmaterialized[$path]) ? 'unmaterialized' : 'kept'),
                'unknown' => $unknown,
                'freeform' => $name === 'core/freeform',
                'label' => self::label($label),
                'inner' => $inner,
            ];
        }

        return $out;
    }

    /**
     * [sourced attrs, unsourced names] of one block.
     *
     * @param array<string,array<string,mixed>> $definitions
     * @return array{0:array<string,mixed>,1:list<string>}
     */
    private function sourced(string $name, string $innerHtml, array $definitions): array
    {
        $names = [];
        foreach ($definitions as $attr => $def) {
            if (isset($def['source'])) {
                $names[] = (string) $attr;
            }
        }
        if ($names === []) {
            return [[], []];
        }
        if ($this->sourcingBuilt && $this->sourcing !== null) {
            try {
                $r = $this->sourcing->sourced($name, $innerHtml);
                return [(array) ($r['attrs'] ?? []), array_values(array_map('strval', (array) ($r['unsourced'] ?? [])))];
            } catch (EngineError $e) {
                if (!$e->isNotImplemented()) {
                    throw $e;
                }
                $this->sourcingBuilt = false;
            }
        }

        return [[], $names];
    }

    private function bid(string $baseHash, int $index): string
    {
        if ($this->bidBuilt) {
            try {
                return Addressing::bid($baseHash, $index);
            } catch (EngineError $e) {
                if (!$e->isNotImplemented()) {
                    throw $e;
                }
                $this->bidBuilt = false;
            }
        }

        return self::bidOf($baseHash, $index);
    }

    /** The 01 §3.2 bid: "b" + base_hash[0:4] + "-" + base36(pre-order index). */
    public static function bidOf(string $baseHash, int $index): string
    {
        return 'b' . substr($baseHash, 0, 4) . '-' . base_convert((string) $index, 10, 36);
    }

    /**
     * Attribute definitions of a registered block type, or null when it is not registered
     * (wp-includes/class-wp-block-type-registry.php).
     *
     * @return array<string,array<string,mixed>>|null
     */
    private function attributeDefinitions(string $name): ?array
    {
        if (!array_key_exists($name, $this->types)) {
            $type = \WP_Block_Type_Registry::get_instance()->get_registered($name);
            $this->types[$name] = $type instanceof \WP_Block_Type ? (array) ($type->attributes ?? []) : null;
        }

        return $this->types[$name];
    }

    /**
     * Paths the engine left unmaterialized in the source (`_wpos_gb_draft.unmaterialized`, 02 §5.5).
     *
     * @return array<string,true>
     */
    private function unmaterializedPaths(DocumentRef $doc): array
    {
        if ($doc->targetId === null) {
            return [];
        }
        // get_metadata( 'post', … ) on what may be an autosave id (01 §5.1).
        [$marker] = DocumentResolver::decodeMarker(get_metadata('post', $doc->targetId, DocumentResolver::DRAFT_META, true));
        $out = [];
        foreach ((array) ($marker['unmaterialized'] ?? []) as $path) {
            if (is_string($path) && Result::isPath($path)) {
                $out[$path] = true;
            }
        }

        return $out;
    }

    /**
     * gb_html_block and gb_unknown_block (once per document, listing the names) (01 §4).
     *
     * @param list<array<string,mixed>> $nodes
     * @param array<string,int> $counts
     * @return list<array<string,mixed>>
     */
    private function warnings(DocumentRef $doc, array $nodes, array $counts): array
    {
        $out = [];
        if ($counts['html_blocks'] > 0) {
            $out[] = Result::blockWarning(ErrorCodes::GB_HTML_BLOCK, ['count' => $counts['html_blocks']], doc: $doc->doc);
        }
        $names = [];
        self::walk($nodes, static function (array $n) use (&$names): void {
            if ($n['unknown']) {
                $names[$n['name']] = true;
            }
        });
        if ($names !== []) {
            $list = array_keys($names);
            $out[] = Result::blockWarning(ErrorCodes::GB_UNKNOWN_BLOCK, ['names' => implode(', ', $list), 'blocks' => $list], doc: $doc->doc);
        }

        return $out;
    }

    // ------------------------------------------------------------------
    // Pure shaping (unit-tested without WordPress)
    // ------------------------------------------------------------------

    /**
     * A block's stored markup without its delimiters, each inner block replaced by the marker (01 §2.1).
     *
     * @param array<string,mixed> $block a parse_blocks() block
     */
    public static function html(array $block): string
    {
        $parts = is_array($block['innerContent'] ?? null) ? $block['innerContent'] : [(string) ($block['innerHTML'] ?? '')];
        $out = '';
        foreach ($parts as $part) {
            $out .= is_string($part) ? $part : self::INNER_MARKER;
        }

        return $out;
    }

    /**
     * common.json counts of internal nodes.
     *
     * @param list<array<string,mixed>> $nodes
     * @return array{blocks:int,html_blocks:int,freeform:int,unknown:int,unmaterialized:int}
     */
    public static function counts(array $nodes): array
    {
        $c = ['blocks' => 0, 'html_blocks' => 0, 'freeform' => 0, 'unknown' => 0, 'unmaterialized' => 0];
        self::walk($nodes, static function (array $n) use (&$c): void {
            $c['blocks']++;
            if ($n['freeform']) {
                $c['freeform']++;
            }
            if ($n['freeform'] || $n['name'] === 'core/html') {
                $c['html_blocks']++;
            }
            if ($n['unknown']) {
                $c['unknown']++;
            }
            if ($n['markup'] === 'unmaterialized') {
                $c['unmaterialized']++;
            }
        });

        return $c;
    }

    /**
     * The node at $path, or null.
     *
     * @param list<array<string,mixed>> $nodes
     * @return array<string,mixed>|null
     */
    public static function find(array $nodes, string $path): ?array
    {
        $level = $nodes;
        $node = null;
        foreach (explode('.', $path) as $i) {
            $node = $level[(int) $i] ?? null;
            if ($node === null || (string) (int) $i !== $i) {
                return null;
            }
            $level = $node['inner'];
        }

        return $node;
    }

    /**
     * Outline lines {d, p, b, n, l?, m?} of $roots (d 0) down to $depth (01 §8).
     *
     * @param list<array<string,mixed>> $roots
     * @return list<array<string,mixed>>
     */
    public static function outline(array $roots, ?int $depth): array
    {
        $out = [];
        $visit = static function (array $nodes, int $d) use (&$visit, &$out, $depth): void {
            foreach ($nodes as $n) {
                $line = ['d' => $d, 'p' => $n['path'], 'b' => $n['bid'], 'n' => $n['name']];
                if ($n['label'] !== '') {
                    $line['l'] = $n['label'];
                }
                $marker = self::marker($n);
                if ($marker !== null) {
                    $line['m'] = $marker;
                }
                $out[] = $line;
                if ($depth === null || $d < $depth) {
                    $visit($n['inner'], $d + 1);
                }
            }
        };
        $visit($roots, 0);

        return $out;
    }

    /**
     * Tree or full nodes of $roots (common.json node) (01 §2.1, §8).
     *
     * @param list<array<string,mixed>> $roots
     * @param list<string> $fields attrs to keep; [] keeps all
     * @return list<array<string,mixed>>
     */
    public static function render(array $roots, bool $full, ?int $depth, array $fields, bool $byPath): array
    {
        $render = static function (array $n, int $d, bool $root) use (&$render, $full, $depth, $fields, $byPath): array {
            $attrs = $fields === [] ? $n['attrs'] : array_intersect_key($n['attrs'], array_flip($fields));
            $out = ['path' => $n['path'], 'bid' => $n['bid'], 'name' => $n['name'], 'attrs' => (object) $attrs, 'inner' => []];
            if ($depth !== null && $d >= $depth) {
                $left = self::descendants($n);
                if ($left > 0) {
                    $out['inner_truncated'] = $left;
                }
            } else {
                foreach ($n['inner'] as $child) {
                    $out['inner'][] = $render($child, $d + 1, false);
                }
            }
            if ($full) {
                $out['html'] = $n['html'];
                $out['markup'] = $n['markup'];
            }
            if ($n['unknown']) {
                $out['unknown'] = true;
            }
            if ($n['unsourced'] !== []) {
                $out['unsourced'] = $n['unsourced'];
            }
            $reduced = [];
            if ($root && $byPath) {
                $reduced[] = 'path';
            }
            if ($fields !== []) {
                $reduced[] = 'fields';
            }
            if ($reduced !== []) {
                $out['read_reduced'] = $reduced;
            }
            return $out;
        };

        return array_map(static fn (array $n): array => $render($n, 0, true), $roots);
    }

    /** Outline marker (01 §8): unknown, unmaterialized, freeform or html. */
    public static function marker(array $n): ?string
    {
        if ($n['unknown']) {
            return 'unknown';
        }
        if ($n['markup'] === 'unmaterialized') {
            return 'unmaterialized';
        }
        if ($n['freeform']) {
            return 'freeform';
        }

        return $n['name'] === 'core/html' ? 'html' : null;
    }

    /** Label text: HTML stripped, whitespace collapsed, cut to 60 characters (01 §8). */
    public static function label(string $text): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($text) > self::LABEL_LENGTH ? mb_substr($text, 0, self::LABEL_LENGTH) : $text;
    }

    /** Text of an HTML fragment (tags, comments, scripts and styles removed; entities decoded). */
    public static function plainText(string $html): string
    {
        $html = (string) preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $html);
        $html = (string) preg_replace('#<!--.*?-->#s', ' ', $html);
        $text = strip_tags(str_replace('<', ' <', $html)); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- plain text/emptiness test; wp_strip_all_tags() would also drop script/style text and trim, changing conversion results.

        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** @param array<string,mixed> $n */
    private static function descendants(array $n): int
    {
        $count = 0;
        self::walk($n['inner'], static function () use (&$count): void {
            $count++;
        });

        return $count;
    }

    /** @param list<array<string,mixed>> $nodes */
    private static function walk(array $nodes, callable $fn): void
    {
        foreach ($nodes as $n) {
            $fn($n);
            self::walk($n['inner'], $fn);
        }
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
