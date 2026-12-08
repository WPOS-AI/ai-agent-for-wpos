<?php
/**
 * el_get: the four read shapes (01 §6): outline (default), tree, full
 * (round-trips through el_push), v4 (Elementor's get-page-structure with
 * include_content). element_id limits to a subtree, depth limits nesting,
 * fields limits keys. tree/full over the response limit answer el_too_large
 * with the node count (06 §4).
 *
 * Readings of the spec where it is silent (reported to the coordinator):
 * - `d` in outline lines and `depth` count from the returned root: with
 *   element_id the subtree root is depth 0. `depth: 0` returns the root
 *   level only.
 * - In tree/full a node cut by `depth` keeps `elements: []` and gains
 *   `elements_truncated` (how many nodes were left out below it), so a cut
 *   tree is never mistaken for a childless one.
 * - In tree/full a read reduced by `element_id` marks its root with
 *   `read_reduced: ["element_id"]`, and one reduced by `fields` marks every
 *   node with "fields": such a read carries the whole document's base_hash,
 *   so without the marker el_push could not tell it from a whole tree (01 §6).
 * - `fields` in tree/full: a name that is a node key (settings, styles,
 *   isInner, editor_settings, interactions, version, …) keeps that key;
 *   any other name keeps that settings key. id, elType, widgetType and
 *   elements are always kept. In outline it can only drop `l` (d, id, v, t
 *   are required by common.json outline_line).
 * - el_unknown_node is reported once per unknown node of the whole
 *   document (not only of the returned subtree), since a write refuses on
 *   any of them (01 §3).
 * - The response limit (06 §4) is checked for every view; tree/full carry
 *   the node count of what was asked for.
 *
 * @package WPOS\ElementorEngine\Document
 */

namespace WPOS\ElementorEngine\Document;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Contract\ErrorCodes;
use WPOS\ElementorEngine\Driver\V4\V4Driver;
use WPOS\ElementorEngine\EngineError;
use WPOS\ElementorEngine\Limits;
use WPOS\ElementorEngine\Ops\PopupDisplay;
use WPOS\ElementorEngine\Result;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class ReadShapes
{
    public const VIEWS = ['outline', 'tree', 'full', 'v4'];

    /** Outline label length (01 §6). */
    public const LABEL_MAX = 60;

    /** Text-like settings, in label order (01 §6: title, text, editor, button text, alt). */
    public const LABEL_KEYS = ['title', 'text', 'editor', 'button_text', 'alt'];

    /** Node keys kept whatever `fields` says: the tree's structure. */
    public const STRUCTURE_KEYS = ['id', 'elType', 'widgetType', 'elements'];

    /** Key added to a tree/full node whose children were cut by `depth`. */
    public const TRUNCATED_KEY = 'elements_truncated';

    /**
     * Key added to tree/full nodes of a read reduced by `element_id` (the
     * returned root: ["element_id"]) or `fields` (every node: ["fields"]), so
     * el_push can refuse a tree that is not the whole document (01 §6).
     */
    public const REDUCED_KEY = 'read_reduced';

    /** Outline line keys `fields` may drop (the others are required by common.json outline_line). */
    private const OUTLINE_OPTIONAL = ['l'];

    public function __construct(
        private readonly DocumentResolver $documents = new DocumentResolver(),
        private readonly NodeVersions $versions = new NodeVersions(),
        private readonly V4Driver $v4 = new V4Driver(),
        private readonly Limits $limits = new Limits(),
        private readonly PopupDisplay $popups = new PopupDisplay(),
    ) {
    }

    /**
     * el_get (contracts/tools/el_get.json output_schema).
     *
     * @param array<string,mixed> $input validated el_get input (view, element_id, depth, source, fields)
     * @return array<string,mixed>
     * @throws EngineError el_element_not_found, el_too_large, el_v4_unavailable
     *
     * @see spec/elementor-engine/01-document-model.md §6
     */
    public function get(DocumentRef $doc, array $input): array
    {
        $tree = $this->documents->elements($doc);
        $view = (string) ($input['view'] ?? 'outline');
        $settings = $view === 'full' ? $this->documents->pageSettings($doc) : [];

        $v4 = null;
        if ($view === 'v4') {
            $elementId = isset($input['element_id']) && $input['element_id'] !== '' ? (string) $input['element_id'] : null;
            if ($elementId !== null) {
                // The same refusal as every other view, before Elementor is asked.
                self::subtree($tree, $elementId, $doc->postId);
            }
            $v4 = fn (): array => $this->v4->pageStructure($doc, $elementId);
        }

        $out = self::render(
            $doc,
            $tree,
            $settings,
            $this->documents->baseHash($doc),
            $this->classifier(),
            $input,
            $v4,
            $this->limits,
        );
        if ($view === 'full' && PopupDisplay::isPopup($doc)) {
            $popup = $this->popup($doc);
            if ($popup !== null) {
                $out['popup'] = $popup;
            }
        }

        return $out;
    }

    /**
     * A popup's triggers and timing (el_settings `popup`, PopupDisplay) in the shape el_settings takes:
     * per part, the groups that are on with their stored options. Pro keeps one copy, on the main post,
     * so it is the same for source draft and live. Null when Pro did not load the popup document.
     *
     * @return array<string,object>|null
     */
    private function popup(DocumentRef $doc): ?array
    {
        try {
            $document = $this->popups->document($doc);
            $typed = PopupDisplay::typed($this->popups->stored($document), $this->popups->registry($document));
        } catch (EngineError $e) {
            return null;
        }
        // Objects on the wire, also when empty (el_get output_schema `popup`).
        $out = [];
        foreach ($typed as $part => $groups) {
            $out[$part] = (object) array_map(static fn (array $options): object => (object) $options, $groups);
        }
        return $out;
    }

    /**
     * Outline lines {d, id, v, t, l} (01 §6), depth-first.
     *
     * @param list<array<string,mixed>> $tree
     * @return list<array{d:int,id:string,v:int|string,t:string,l?:string}>
     */
    public function outline(array $tree, ?int $depth = null): array
    {
        return self::outlineOf($tree, $this->classifier(), $depth);
    }

    /**
     * Outline label: first text-like setting (title, text, editor, button
     * text, alt) stripped of HTML and cut to 60 characters, or Elementor's
     * element title for V4 nodes (01 §6).
     *
     * @param array<string,mixed> $node
     */
    public function label(array $node): string
    {
        return self::labelOf($node, $this->versions->classify($node));
    }

    // -----------------------------------------------------------------
    // Pure helpers (no WordPress; Elementor only when it is loaded)
    // -----------------------------------------------------------------

    /**
     * The el_get result from data already read. Pure apart from $v4 (the
     * get-page-structure call) and $classify.
     *
     * @param list<array<string,mixed>> $tree the whole document tree of the source
     * @param array<string,mixed> $pageSettings document settings (used by view full)
     * @param callable(array<string,mixed>):(int|string) $classify node → 3, 4 or "unknown"
     * @param array<string,mixed> $input validated el_get input
     * @param (callable():array<string,mixed>)|null $v4 the view-v4 payload
     * @return array<string,mixed>
     * @throws EngineError el_element_not_found, el_too_large
     */
    public static function render(
        DocumentRef $doc,
        array $tree,
        array $pageSettings,
        string $baseHash,
        callable $classify,
        array $input,
        ?callable $v4 = null,
        ?Limits $limits = null
    ): array {
        $view = (string) ($input['view'] ?? 'outline');
        if (!in_array($view, self::VIEWS, true)) {
            throw EngineError::invalidInput("view \"{$view}\" is not one of " . implode(', ', self::VIEWS));
        }
        $depth = isset($input['depth']) ? max(0, (int) $input['depth']) : null;
        $fields = isset($input['fields']) && is_array($input['fields'])
            ? array_values(array_filter(array_map('strval', $input['fields']), static fn (string $f): bool => $f !== ''))
            : null;
        if ($fields === []) {
            // An empty list (a client's default) means no limit, never "keep no keys":
            // a full read with it pushed back through el_push would wipe every setting.
            $fields = null;
        }
        $elementId = isset($input['element_id']) && $input['element_id'] !== '' ? (string) $input['element_id'] : null;

        $versions = [];
        $unknown = [];
        $idless = 0;
        self::walk($tree, static function (array $node) use ($classify, &$versions, &$unknown, &$idless): void {
            $v = $classify($node);
            if ($v === 3 || $v === 4) {
                $versions[$v] = true;
            } elseif (isset($node['id']) && is_scalar($node['id']) && (string) $node['id'] !== '') {
                $unknown[] = (string) $node['id'];
            } else {
                $idless++;
            }
        });
        ksort($versions);

        $out = ['document' => self::documentFields($doc, $baseHash, array_keys($versions), self::countNodes($tree))];

        $roots = $elementId !== null ? [self::subtree($tree, $elementId, $doc->postId)] : $tree;
        $returned = null;
        switch ($view) {
            case 'outline':
                $lines = self::outlineOf($roots, $classify, $depth);
                $out['outline'] = $fields === null ? $lines : self::outlineFields($lines, $fields);
                break;
            case 'tree':
            case 'full':
                $nodes = self::limitDepth($roots, $depth);
                if ($fields !== null) {
                    $nodes = self::limitFields($nodes, $fields);
                }
                $nodes = self::markReduced($nodes, $elementId !== null, $fields !== null);
                $out['elements'] = self::objectKeys($nodes);
                if ($view === 'full') {
                    // Empty settings are an object on the wire (output_schema `settings: object`).
                    $out['settings'] = $pageSettings === [] ? new \stdClass() : $pageSettings;
                }
                $returned = self::countNodes($nodes);
                break;
            case 'v4':
                // output_schema `v4: object`: never a JSON list.
                $payload = $v4 !== null ? $v4() : [];
                $out['v4'] = $payload === [] ? new \stdClass() : $payload;
                break;
        }

        $out['warnings'] = array_map(
            static fn (string $id): array => Result::warning(ErrorCodes::EL_UNKNOWN_NODE, ['post_id' => $doc->postId, 'ids' => [$id]], null, $id),
            array_values(array_unique($unknown))
        );
        if ($idless > 0) {
            // Unknown nodes without an id are still reported (01 §3): one
            // warning, no `id` field, the message naming how many.
            $what = $idless === 1 ? '1 element without an id' : "{$idless} elements without an id";
            $out['warnings'][] = Result::warning(ErrorCodes::EL_UNKNOWN_NODE, ['post_id' => $doc->postId, 'ids' => [$what]]);
        }

        ($limits ?? new Limits())->checkResponseBytes(Limits::jsonBytes($out), $returned);

        return $out;
    }

    /**
     * The common.json `document` fields of a read (01 §1), contract order.
     *
     * @param list<int> $versions
     * @return array<string,mixed>
     */
    public static function documentFields(DocumentRef $doc, string $baseHash, array $versions, int $elementCount): array
    {
        $base = $doc->toArray();
        $out = [];
        foreach (['post_id', 'title', 'post_type', 'status', 'doc_type', 'edit_url', 'view_url'] as $k) {
            if (array_key_exists($k, $base)) {
                $out[$k] = $base[$k];
            }
        }
        $out['versions'] = array_values($versions);
        foreach (['source', 'has_draft', 'stale_draft'] as $k) {
            if (array_key_exists($k, $base)) {
                $out[$k] = $base[$k];
            }
        }
        $out['base_hash'] = $baseHash;
        $out['locked_by'] = $base['locked_by'] ?? null;
        $out['element_count'] = $elementCount;
        return $out + $base;
    }

    /**
     * Outline lines of a tree (01 §6), depth-first, `d` from 0 at $tree's level.
     *
     * @param list<array<string,mixed>> $tree
     * @param callable(array<string,mixed>):(int|string) $classify
     * @return list<array{d:int,id:string,v:int|string,t:string,l?:string}>
     */
    public static function outlineOf(array $tree, callable $classify, ?int $depth = null): array
    {
        $lines = [];
        $visit = static function (array $nodes, int $d) use (&$visit, &$lines, $classify, $depth): void {
            foreach ($nodes as $node) {
                if (!is_array($node)) {
                    continue;
                }
                $v = $classify($node);
                $line = [
                    'd' => $d,
                    'id' => isset($node['id']) && is_scalar($node['id']) ? (string) $node['id'] : '',
                    'v' => $v === 3 || $v === 4 ? $v : NodeVersions::UNKNOWN,
                    't' => self::typeOf($node),
                ];
                $label = self::labelOf($node, $v);
                if ($label !== '') {
                    $line['l'] = $label;
                }
                $lines[] = $line;
                $children = $node['elements'] ?? [];
                if (is_array($children) && $children !== [] && ($depth === null || $d < $depth)) {
                    $visit($children, $d + 1);
                }
            }
        };
        $visit($tree, 0);
        return $lines;
    }

    /** The outline `t`: widgetType for widgets, else elType. @param array<string,mixed> $node */
    public static function typeOf(array $node): string
    {
        $widget = $node['widgetType'] ?? null;
        if (is_string($widget) && $widget !== '') {
            return $widget;
        }
        $el = $node['elType'] ?? null;
        return is_string($el) ? $el : '';
    }

    /**
     * The label of a node whose version is known (01 §6): V4 nodes take
     * Elementor's element title, others the first text-like setting.
     *
     * @param array<string,mixed> $node
     * @param int|string $version 3, 4 or "unknown"
     */
    public static function labelOf(array $node, int|string $version): string
    {
        if ($version === 4) {
            $title = self::clean(self::v4Title($node));
            if ($title !== '') {
                return $title;
            }
        }
        $settings = isset($node['settings']) && is_array($node['settings']) ? $node['settings'] : [];
        return self::textLabel($settings);
    }

    /**
     * First text-like setting (title, text, editor, button_text, alt; then an
     * image control's alt), HTML stripped, cut to 60 characters (01 §6).
     *
     * @param array<string,mixed> $settings
     */
    public static function textLabel(array $settings): string
    {
        foreach (self::LABEL_KEYS as $key) {
            $plain = self::plainString($settings[$key] ?? null);
            if ($plain !== null) {
                $label = self::clean($plain);
                if ($label !== '') {
                    return $label;
                }
            }
        }
        // The stored `image.alt` of a media control value. Elementor itself
        // reads $instance['alt'] only for an image inserted from a URL (no id)
        // and an attachment's _wp_attachment_image_alt meta otherwise
        // (includes/controls/media.php Control_Media::get_image_alt,
        // lines 479-491, Elementor 4.3.5); the label uses the stored value
        // either way, so it needs no database read.
        $image = $settings['image'] ?? null;
        if (is_array($image)) {
            $plain = self::plainString($image['alt'] ?? null);
            if ($plain !== null) {
                return self::clean($plain);
            }
        }
        return '';
    }

    /**
     * Elementor's own title of a V4 node: Element_Structure_Title::resolve
     * (modules/atomic-widgets/utils/element-structure-title.php, Elementor
     * 4.3.5: editor_settings.title, settings _title / presetTitle, then the
     * element type's get_title(); the title get-page-structure reports).
     * Without that class (feature-detected), the same steps short of the
     * type title.
     *
     * @param array<string,mixed> $node
     */
    public static function v4Title(array $node): string
    {
        $class = '\\Elementor\\Modules\\AtomicWidgets\\Utils\\Element_Structure_Title';
        if (class_exists($class) && method_exists($class, 'resolve')) {
            try {
                $title = $class::resolve($node);
                return is_string($title) ? $title : '';
            } catch (\Throwable $e) {
                // Fall through to the local reading.
                unset($e);
            }
        }
        $editor = $node['editor_settings']['title'] ?? null;
        if (is_string($editor) && $editor !== '') {
            return $editor;
        }
        $settings = isset($node['settings']) && is_array($node['settings']) ? $node['settings'] : [];
        foreach (['_title', 'presetTitle'] as $key) {
            $plain = self::plainString($settings[$key] ?? null);
            if ($plain !== null) {
                return $plain;
            }
        }
        return '';
    }

    /**
     * HTML stripped (the steps of wp_strip_all_tags), entities decoded,
     * whitespace collapsed, cut to LABEL_MAX characters.
     */
    public static function clean(string $text): string
    {
        $text = (string) preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', $text);
        $text = strip_tags($text); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Script/style content is removed above, so this is wp_strip_all_tags' own step; kept as-is so the output does not change.
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = (string) mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        }
        $text = trim((string) preg_replace('/[\s\x{00A0}\x{200B}]+/u', ' ', $text));
        return mb_substr($text, 0, self::LABEL_MAX, 'UTF-8');
    }

    /**
     * The subtree rooted at $id.
     *
     * @param list<array<string,mixed>> $tree
     * @return array<string,mixed>
     * @throws EngineError el_element_not_found
     */
    public static function subtree(array $tree, string $id, int $postId): array
    {
        $found = self::find($tree, $id);
        if ($found === null) {
            throw new EngineError(ErrorCodes::EL_ELEMENT_NOT_FOUND, ['id' => $id, 'post_id' => $postId]);
        }
        return $found;
    }

    /**
     * Nodes cut below $depth (root level = 0). A cut node keeps
     * `elements: []` and gains TRUNCATED_KEY with the number of nodes left
     * out below it.
     *
     * @param list<array<string,mixed>> $nodes
     * @return list<array<string,mixed>>
     */
    public static function limitDepth(array $nodes, ?int $depth, int $d = 0): array
    {
        if ($depth === null) {
            return $nodes;
        }
        $out = [];
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $children = isset($node['elements']) && is_array($node['elements']) ? $node['elements'] : null;
            if ($children !== null && $children !== []) {
                if ($d >= $depth) {
                    $node['elements'] = [];
                    $node[self::TRUNCATED_KEY] = self::countNodes($children);
                } else {
                    $node['elements'] = self::limitDepth($children, $depth, $d + 1);
                }
            }
            $out[] = $node;
        }
        return $out;
    }

    /**
     * REDUCED_KEY on the nodes of a reduced read: the roots of an
     * `element_id` read get "element_id", every node of a `fields` read gets
     * "fields". Nodes of a whole read are returned as they are.
     *
     * @param list<array<string,mixed>> $nodes
     * @return list<array<string,mixed>>
     */
    public static function markReduced(array $nodes, bool $byElementId, bool $byFields, bool $root = true): array
    {
        if (!$byFields && !($byElementId && $root)) {
            return $nodes;
        }
        $out = [];
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $why = [];
            if ($byElementId && $root) {
                $why[] = 'element_id';
            }
            if ($byFields) {
                $why[] = 'fields';
                if (isset($node['elements']) && is_array($node['elements']) && $node['elements'] !== []) {
                    $node['elements'] = self::markReduced(array_values($node['elements']), false, true, false);
                }
            }
            $node[self::REDUCED_KEY] = $why;
            $out[] = $node;
        }
        return $out;
    }

    /**
     * Nodes reduced to the asked keys (see the class comment).
     *
     * @param list<array<string,mixed>> $nodes
     * @param list<string> $fields
     * @return list<array<string,mixed>>
     */
    public static function limitFields(array $nodes, array $fields): array
    {
        $wantSettings = in_array('settings', $fields, true);
        $out = [];
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $kept = [];
            $settingKeys = [];
            foreach ($fields as $f) {
                if ($f === 'settings') {
                    continue;
                }
                if (array_key_exists($f, $node)) {
                    $kept[$f] = true;
                } else {
                    $settingKeys[$f] = true;
                }
            }
            $row = [];
            foreach ($node as $k => $v) {
                $k = (string) $k;
                if (in_array($k, self::STRUCTURE_KEYS, true) || $k === self::TRUNCATED_KEY || isset($kept[$k])) {
                    $row[$k] = $v;
                } elseif ($k === 'settings' && is_array($v)) {
                    if ($wantSettings) {
                        $row[$k] = $v;
                    } elseif ($settingKeys !== []) {
                        $picked = array_intersect_key($v, $settingKeys);
                        $row[$k] = $picked === [] ? new \stdClass() : $picked;
                    }
                }
            }
            if (isset($row['elements']) && is_array($row['elements'])) {
                $row['elements'] = self::limitFields($row['elements'], $fields);
            }
            $out[] = $row;
        }
        return $out;
    }

    /** Node keys that are JSON objects (common.json node), even when empty. */
    public const OBJECT_KEYS = ['settings', 'styles', 'editor_settings'];

    /**
     * Nodes with every empty OBJECT_KEYS value turned into an empty object,
     * at every depth. The stored tree is decoded with json_decode(..., true)
     * and Elementor stores empty settings as `[]`, so without this an empty
     * `settings` would go out as a JSON list. Run last: the other helpers
     * expect arrays.
     *
     * @param list<array<string,mixed>> $nodes
     * @return list<array<string,mixed>>
     */
    public static function objectKeys(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                $out[] = $node;
                continue;
            }
            foreach (self::OBJECT_KEYS as $k) {
                if (array_key_exists($k, $node) && $node[$k] === []) {
                    $node[$k] = new \stdClass();
                }
            }
            if (isset($node['elements']) && is_array($node['elements'])) {
                $node['elements'] = self::objectKeys($node['elements']);
            }
            $out[] = $node;
        }
        return $out;
    }

    /**
     * Outline lines reduced by `fields` (only optional keys can go).
     *
     * @param list<array<string,mixed>> $lines
     * @param list<string> $fields
     * @return list<array<string,mixed>>
     */
    public static function outlineFields(array $lines, array $fields): array
    {
        $drop = array_diff(self::OUTLINE_OPTIONAL, $fields);
        if ($drop === []) {
            return $lines;
        }
        $flip = array_flip($drop);
        return array_map(static fn (array $l): array => array_diff_key($l, $flip), $lines);
    }

    /** Nodes in a tree, at every depth. @param list<array<string,mixed>> $tree */
    public static function countNodes(array $tree): int
    {
        $n = 0;
        self::walk($tree, static function () use (&$n): void {
            $n++;
        });
        return $n;
    }

    /**
     * Depth-first visit of every node.
     *
     * @param list<array<string,mixed>> $tree
     * @param callable(array<string,mixed>):void $fn
     */
    public static function walk(array $tree, callable $fn): void
    {
        foreach ($tree as $node) {
            if (!is_array($node)) {
                continue;
            }
            $fn($node);
            if (isset($node['elements']) && is_array($node['elements'])) {
                self::walk($node['elements'], $fn);
            }
        }
    }

    // -----------------------------------------------------------------

    /**
     * NodeVersions::classify memoised by type for one read: the class
     * depends on elType/widgetType only (01 §3).
     *
     * @return \Closure(array<string,mixed>):(int|string)
     */
    private function classifier(): \Closure
    {
        $memo = [];
        return function (array $node) use (&$memo) {
            $key = (is_string($node['elType'] ?? null) ? $node['elType'] : '') . '|' . (is_string($node['widgetType'] ?? null) ? $node['widgetType'] : '');
            if (!array_key_exists($key, $memo)) {
                $memo[$key] = $this->versions->classify($node);
            }
            return $memo[$key];
        };
    }

    /**
     * @param list<array<string,mixed>> $tree
     * @return array<string,mixed>|null
     */
    private static function find(array $tree, string $id): ?array
    {
        foreach ($tree as $node) {
            if (!is_array($node)) {
                continue;
            }
            if (isset($node['id']) && is_scalar($node['id']) && (string) $node['id'] === $id) {
                return $node;
            }
            if (isset($node['elements']) && is_array($node['elements'])) {
                $hit = self::find($node['elements'], $id);
                if ($hit !== null) {
                    return $hit;
                }
            }
        }
        return null;
    }

    /** A non-empty string, or the `value` of a V4 prop {"$$type", "value"}. @param mixed $value */
    private static function plainString($value): ?string
    {
        if (is_string($value) && $value !== '') {
            return $value;
        }
        if (is_array($value) && isset($value['value']) && is_string($value['value']) && $value['value'] !== '') {
            return $value['value'];
        }
        return null;
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
