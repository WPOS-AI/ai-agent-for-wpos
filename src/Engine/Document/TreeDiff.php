<?php
/**
 * Node-level diff of two document trees, shared by the engines (the core of
 * Elementor's el_diff and of the bounded diff a conflict error carries,
 * spec/elementor-engine 03 §1, 01 §5).
 *
 * An engine describes its node shape: the key of a node's id, the key of its
 * children list, the key of its settings bag (or none) and how to name a
 * node's type. Elementor: id / elements / settings / widgetType-or-elType.
 *
 * Change rules (trees()):
 * - Nodes are matched by id across the whole tree, so a node that changes
 *   parent is one `moved` change, not a remove plus an add. A node without a
 *   string or integer id is skipped (its children hang under the nearest
 *   identified ancestor); a duplicated id counts at its first position in
 *   document order.
 * - `added` / `removed` name the top of an added or removed subtree only; the
 *   descendants are implied (a removed container removes its children).
 * - `moved`: the parent changed, or the node is out of order among the
 *   siblings that stayed under the same parent, with the fewest moves (the
 *   siblings of a longest common subsequence keep their place). Inserting or
 *   removing a sibling does not move the others.
 * - `changed`: the node's own content differs; `keys` lists the settings
 *   keys that differ, then any other node field that differs, each group
 *   sorted. Values compare by canonical JSON (BaseHash), so `{}` and `[]` are
 *   equal and key order does not matter. A node can be both moved and
 *   changed (two entries).
 * - Order: document order of $after for added/moved/changed, then removed in
 *   document order of $before. Deterministic, so truncation is too.
 *
 * Pure: no WordPress, no builder.
 *
 * @package WPOS\Engine\Document
 */

namespace WPOS\Engine\Document;

defined('ABSPATH') || exit;

class TreeDiff
{
    public const MAX_CHANGES = 50;

    /** @var callable(array<string,mixed>): string */
    private $typeOf;

    /**
     * @param BaseHash $hash canonical JSON for value comparison
     * @param string $idKey node key of the id (Elementor "id")
     * @param string $childrenKey node key of the child list (Elementor "elements")
     * @param string|null $settingsKey node key of the settings bag whose keys are reported one by one (Elementor "settings"); null = none
     * @param callable(array<string,mixed>): string $typeOf a node's reported type ('' = none)
     */
    public function __construct(
        private readonly BaseHash $hash,
        private readonly string $idKey,
        private readonly string $childrenKey,
        private readonly ?string $settingsKey,
        callable $typeOf,
    ) {
        $this->typeOf = $typeOf;
    }

    /**
     * Node-level changes from $before to $after (added, removed, moved,
     * changed), at most $limit entries plus a truncated flag.
     *
     * @param list<array<string,mixed>> $before
     * @param list<array<string,mixed>> $after
     * @return array{changes:list<array<string,mixed>>,truncated:bool,total:int}
     */
    public function trees(array $before, array $after, int $limit = self::MAX_CHANGES): array
    {
        $old = $this->index($before);
        $new = $this->index($after);

        // Surviving nodes that keep their place among their siblings.
        $stays = [];
        foreach ($new['children'] as $parent => $kids) {
            $parent = (string) $parent;
            $kept = [];
            foreach ($kids as $id) {
                if (isset($old['nodes'][$id]) && $old['nodes'][$id]['parent'] === $parent) {
                    $kept[] = $old['nodes'][$id]['pos'];
                }
            }
            foreach (self::longestIncreasing($kept) as $pos) {
                $stays[$old['children'][$parent][$pos]] = true;
            }
        }

        $changes = [];
        foreach ($new['order'] as $id) {
            $node = $new['nodes'][$id];
            if (!isset($old['nodes'][$id])) {
                if ($node['parent'] === '' || isset($old['nodes'][$node['parent']])) {
                    $changes[] = self::entry('added', $id, $node['type']);
                }
                continue;
            }
            if (!isset($stays[$id])) {
                $changes[] = self::entry('moved', $id, $node['type']);
            }
            $keys = $this->nodeKeys($old['nodes'][$id]['node'], $node['node']);
            if ($keys !== []) {
                $changes[] = self::entry('changed', $id, $node['type']) + ['keys' => $keys];
            }
        }

        foreach ($old['order'] as $id) {
            $node = $old['nodes'][$id];
            if (!isset($new['nodes'][$id]) && ($node['parent'] === '' || isset($new['nodes'][$node['parent']]))) {
                $changes[] = self::entry('removed', $id, $node['type']);
            }
        }

        $total = count($changes);
        $limit = max(0, $limit);

        return [
            'changes' => $total > $limit ? array_slice($changes, 0, $limit) : $changes,
            'truncated' => $total > $limit,
            'total' => $total,
        ];
    }

    /**
     * Top-level keys whose values differ (a key present on one side only
     * counts), compared by canonical JSON, sorted by byte order.
     *
     * @param array<array-key,mixed> $before
     * @param array<array-key,mixed> $after
     * @return list<string>
     */
    public function changedKeys(array $before, array $after): array
    {
        $keys = [];
        foreach ($before + $after as $key => $unused) {
            $inBefore = array_key_exists($key, $before);
            if ($inBefore !== array_key_exists($key, $after)
                || $this->hash->canonicalJson($before[$key]) !== $this->hash->canonicalJson($after[$key])) {
                $keys[] = (string) $key;
            }
        }
        sort($keys, SORT_STRING);

        return $keys;
    }

    /**
     * Positions (values of $seq) forming one longest strictly increasing
     * subsequence, O(n log n). With unique sibling ids this is the longest
     * common subsequence of the old and new sibling orders.
     *
     * @param list<int> $seq
     * @return list<int>
     */
    public static function longestIncreasing(array $seq): array
    {
        $tails = [];   // index into $seq of the smallest tail of each length
        $prev = [];
        foreach ($seq as $i => $v) {
            $lo = 0;
            $hi = count($tails);
            while ($lo < $hi) {
                $mid = intdiv($lo + $hi, 2);
                if ($seq[$tails[$mid]] < $v) {
                    $lo = $mid + 1;
                } else {
                    $hi = $mid;
                }
            }
            $prev[$i] = $lo > 0 ? $tails[$lo - 1] : -1;
            $tails[$lo] = $i;
        }
        if ($tails === []) {
            return [];
        }
        $out = [];
        for ($i = $tails[count($tails) - 1]; $i >= 0; $i = $prev[$i]) {
            $out[] = $seq[$i];
        }

        return array_reverse($out);
    }

    /**
     * Flatten a tree: nodes by id (type, parent id or '' for the root, the
     * position among the parent's identified children, the node without its
     * children), children ids per parent, document order.
     *
     * @param list<array<string,mixed>> $tree
     * @return array{nodes:array<string,array{type:string,parent:string,pos:int,node:array<string,mixed>}>,children:array<string,list<string>>,order:list<string>}
     */
    private function index(array $tree): array
    {
        $out = ['nodes' => [], 'children' => [], 'order' => []];
        // Iterative pre-order walk: [nodes, parent id, next index].
        $stack = [[array_values($tree), '', 0]];
        while ($stack !== []) {
            $top = count($stack) - 1;
            [$list, $parent, $i] = $stack[$top];
            if ($i >= count($list)) {
                array_pop($stack);
                continue;
            }
            $stack[$top][2] = $i + 1;
            $node = $list[$i];
            if (!is_array($node)) {
                continue;
            }
            $rawId = $node[$this->idKey] ?? null;
            $id = is_string($rawId) || is_int($rawId) ? (string) $rawId : '';
            $kids = is_array($node[$this->childrenKey] ?? null) ? array_values($node[$this->childrenKey]) : [];
            if ($id === '' || isset($out['nodes'][$id])) {
                if ($kids !== []) {
                    $stack[] = [$kids, $parent, 0];
                }
                continue;
            }
            $own = $node;
            unset($own[$this->childrenKey]);
            $out['nodes'][$id] = [
                'type' => (string) ($this->typeOf)($node),
                'parent' => $parent,
                'pos' => count($out['children'][$parent] ?? []),
                'node' => $own,
            ];
            $out['children'][$parent][] = $id;
            $out['order'][] = $id;
            if ($kids !== []) {
                $stack[] = [$kids, $id, 0];
            }
        }

        return $out;
    }

    /**
     * Keys that differ between two versions of one node: settings keys, then
     * the other fields (the id and the children excluded), each group sorted.
     *
     * @param array<string,mixed> $before
     * @param array<string,mixed> $after
     * @return list<string>
     */
    private function nodeKeys(array $before, array $after): array
    {
        $settingsBefore = [];
        $settingsAfter = [];
        if ($this->settingsKey !== null) {
            $settingsBefore = is_array($before[$this->settingsKey] ?? null) ? $before[$this->settingsKey] : [];
            $settingsAfter = is_array($after[$this->settingsKey] ?? null) ? $after[$this->settingsKey] : [];
            unset($before[$this->settingsKey], $after[$this->settingsKey]);
        }
        unset($before[$this->idKey], $after[$this->idKey]);

        return array_merge($this->changedKeys($settingsBefore, $settingsAfter), $this->changedKeys($before, $after));
    }

    /** @return array<string,mixed> */
    private static function entry(string $change, string $id, string $type): array
    {
        $entry = ['change' => $change, 'id' => $id];
        if ($type !== '') {
            $entry['type'] = $type;
        }

        return $entry;
    }
}
