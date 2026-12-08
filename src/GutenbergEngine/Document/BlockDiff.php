<?php
/**
 * gb_diff (draft vs live, staged kit vs live) and conflict diffs, built on
 * src/Engine/Document/TreeDiff (04 §7).
 *
 * Blocks have no ids in stored content (D5), so the two trees are first matched "by position and
 * content" (04 §7), then handed to the shared TreeDiff with those ids. Matching, in order, each
 * pass over the nodes still unmatched (pre-order, deterministic):
 *   1. same path and identical subtree (name, delimiter attributes, own markup, children);
 *   2. identical subtree anywhere (a moved block), its descendants paired with it;
 *   3. identical own content (name, attributes, own markup with inner-block slots), same path
 *      first (a container whose children changed);
 *   4. same name under matched parents, in sibling order (a block whose content changed).
 * The rest are added / removed. TreeDiff then reports `added` / `removed` (top of a subtree only),
 * `moved` (parent changed or out of order, fewest moves) and `changed` with `keys`: the
 * delimiter attribute keys that differ, then `html` when the own markup differs.
 *
 * Rows (contracts/tools/gb_diff.json): `{type, path, name}` with `from_path` for `moved` and
 * `keys` for `changed`; paths are the proposed/draft tree's, the current/live tree's for
 * `removed` and `from_path`. Document settings rows are `{type: "settings", key, before, after}`;
 * kit rows `{type: "kit", key, before, after}` per changed leaf (lists are leaves).
 *
 * Owner: GB-DIFF. Spec: 04 §7, 01 §7.
 *
 * @package WPOS\GutenbergEngine\Document
 */

namespace WPOS\GutenbergEngine\Document;

defined('ABSPATH') || exit;

use WPOS\Engine\Document\TreeDiff;
use WPOS\GutenbergEngine\Kit\GlobalStyles;
use WPOS\GutenbergEngine\Kit\SectionStyles;
use WPOS\GutenbergEngine\Kit\Staging;
use WPOS\GutenbergEngine\Tree\Tree;

final class BlockDiff
{
    /** The conflict diff's default bound (01 §7). */
    public const CONFLICT_LIMIT = TreeDiff::MAX_CHANGES;

    private readonly BaseHash $hash;

    private readonly TreeDiff $tree;

    /** @var \Closure(DocumentRef): string */
    private readonly \Closure $content;

    /** @var \Closure(DocumentRef): array */
    private readonly \Closure $settings;

    /** @var \Closure(DocumentRef): string */
    private readonly \Closure $baseHash;

    /** @var \Closure(DocumentRef): ?int */
    private readonly \Closure $staleAutosave;

    /** @var \Closure(): array{staged:?array,live:array,live_registrations:array,staged_registrations:array,kit_hash:?string} */
    private readonly \Closure $kit;

    /** @var \Closure(string): Tree */
    private readonly \Closure $parse;

    /**
     * Every seam defaults to the component that owns it; tests inject closures.
     *
     * @param (\Closure(DocumentRef): string)|null $content Sources::content
     * @param (\Closure(DocumentRef): array)|null $settings Sources::settings
     * @param (\Closure(DocumentRef): string)|null $baseHash Sources::baseHash
     * @param (\Closure(DocumentRef): ?int)|null $staleAutosave the acting user's autosave id of a stale draft (wp_get_post_autosave)
     * @param (\Closure(): array)|null $kit the live user layer, the staged option, both section-style registrations and kit_hash
     * @param (\Closure(string): Tree)|null $parse Tree::parse
     */
    public function __construct(
        ?\Closure $content = null,
        ?\Closure $settings = null,
        ?\Closure $baseHash = null,
        ?\Closure $staleAutosave = null,
        ?\Closure $kit = null,
        ?\Closure $parse = null,
    ) {
        $this->hash = new BaseHash();
        $this->tree = new TreeDiff($this->hash, 'id', 'inner', 'attrs', static fn (array $n): string => (string) ($n['name'] ?? ''));
        $sources = null;
        $source = static function () use (&$sources): Sources {
            return $sources ??= new Sources();
        };
        $this->content = $content ?? static fn (DocumentRef $d): string => $source()->content($d);
        $this->settings = $settings ?? static fn (DocumentRef $d): array => $source()->settings($d);
        $this->baseHash = $baseHash ?? static fn (DocumentRef $d): string => $source()->baseHash($d);
        $this->staleAutosave = $staleAutosave ?? static function (DocumentRef $d): ?int {
            if ($d->postId === null || !function_exists('wp_get_post_autosave')) {
                return null;
            }
            // wp_get_post_autosave( $post_id, $user_id ) (wp-includes/revision.php): the acting user's autosave.
            $autosave = wp_get_post_autosave($d->postId, get_current_user_id());
            return $autosave instanceof \WP_Post ? (int) $autosave->ID : null;
        };
        $this->kit = $kit ?? static function (): array {
            $staging = new Staging();
            $staged = $staging->staged();
            if ($staged === null) {
                return ['staged' => null, 'live' => [], 'live_registrations' => [], 'staged_registrations' => [], 'kit_hash' => $staging->kitHash()];
            }
            // Registrations keyed by name: live now against live once the staged kit is published (GB-KIT).
            $rows = (new SectionStyles())->rows();
            $strip = static fn (array $set): array => array_map(static fn (array $r): array => ['label' => $r['label'], 'block_types' => $r['block_types']], $set);
            return [
                'staged' => $staged,
                'live' => (new GlobalStyles())->userLayer(),
                'live_registrations' => $strip(SectionStyles::liveOf($rows)),
                'staged_registrations' => $strip(SectionStyles::effectiveOf($rows)),
                'kit_hash' => $staging->kitHash(),
            ];
        };
        $this->parse = $parse ?? static fn (string $c): Tree => Tree::parse($c);
    }

    /**
     * gb_diff of a document: draft (override draft, stale autosave) against live.
     */
    public function diff(DocumentRef $doc, int $maxChanges): array
    {
        $out = ['doc' => $doc->doc, 'has_draft' => $doc->hasDraft, 'stale_draft' => $doc->staleDraft];
        [$draft, $live] = $this->pair($doc);
        $rows = [];
        if ($draft !== null) {
            $rows = $this->blockRows(($this->parse)(($this->content)($live)), ($this->parse)(($this->content)($draft)));
            $rows = array_merge($rows, $this->settingsRows(($this->settings)($live), ($this->settings)($draft)));
        }
        $out['base_hash'] = ($this->baseHash)($doc);
        if ($draft !== null) {
            $out['live_hash'] = ($this->baseHash)($live);
        }

        return $out + self::bounded($rows, $maxChanges);
    }

    /**
     * gb_diff doc "kit": staged user layer against live.
     */
    public function kitDiff(int $maxChanges): array
    {
        $kit = ($this->kit)();
        $staged = $kit['staged'] ?? null;
        $out = ['doc' => 'kit', 'has_draft' => $staged !== null];
        if (is_string($kit['kit_hash'] ?? null) && $kit['kit_hash'] !== '') {
            $out['base_hash'] = $kit['kit_hash'];
        }
        $rows = [];
        if ($staged !== null) {
            $layer = is_array($staged['layer'] ?? null) ? $staged['layer'] : [];
            foreach (self::leafChanges((array) ($kit['live'] ?? []), $layer, '') as [$key, $before, $after]) {
                $rows[] = ['type' => 'kit', 'key' => $key, 'before' => $before, 'after' => $after];
            }
            foreach (self::leafChanges((array) ($kit['live_registrations'] ?? []), (array) ($kit['staged_registrations'] ?? []), 'section_styles') as [$key, $before, $after]) {
                $rows[] = ['type' => 'kit', 'key' => $key, 'before' => $before, 'after' => $after];
            }
        }

        return $out + self::bounded($rows, $maxChanges);
    }

    /**
     * The conflict diff of current vs proposed (at most $limit changes, truncated/total) for gb_conflict
     * data.diff (01 §7).
     */
    public function conflict(Tree $current, Tree $proposed, int $limit = 50): array
    {
        return self::bounded($this->blockRows($current, $proposed), $limit);
    }

    // ------------------------------------------------------------------
    // Pure static helpers
    // ------------------------------------------------------------------

    /**
     * Changed leaves from $before to $after: `[dotted key, before, after]`, keys sorted at each
     * level. Lists and scalars are leaves; values compare by canonical JSON, so `{}` equals `[]`.
     *
     * @return list<array{0:string,1:mixed,2:mixed}>
     */
    public static function leafChanges(array $before, array $after, string $prefix = ''): array
    {
        $hash = new BaseHash();
        $out = [];
        $keys = array_map('strval', array_keys($before + $after));
        sort($keys, SORT_STRING);
        foreach ($keys as $key) {
            $path = $prefix === '' ? $key : $prefix . '.' . $key;
            $b = $before[$key] ?? null;
            $a = $after[$key] ?? null;
            if (self::isMap($b) && self::isMap($a)) {
                array_push($out, ...self::leafChanges($b, $a, $path));
                continue;
            }
            if ($hash->canonicalJson($b) !== $hash->canonicalJson($a)) {
                $out[] = [$path, $b, $a];
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------
    // Private
    // ------------------------------------------------------------------

    /**
     * The draft and live sources of $doc, or [null, $doc] when there is no draft to diff.
     *
     * @return array{0:?DocumentRef,1:DocumentRef}
     */
    private function pair(DocumentRef $doc): array
    {
        if ($doc->hasDraft && $doc->source === DocumentRef::SOURCE_DRAFT) {
            // An override draft's live counterpart is the theme file (no post, 01 §5.3).
            $liveId = $doc->draftStorage === DocumentRef::STORAGE_OVERRIDE ? null : $doc->postId;
            return [$doc, self::withSource($doc, DocumentRef::SOURCE_LIVE, $liveId)];
        }
        if ($doc->staleDraft) {
            // A stale draft is read as live (01 §5.4); gb_diff still diffs the autosave against it.
            $autosave = ($this->staleAutosave)($doc);
            if ($autosave !== null) {
                return [self::withSource($doc, DocumentRef::SOURCE_DRAFT, $autosave), $doc];
            }
        }

        return [null, $doc];
    }

    private static function withSource(DocumentRef $d, string $source, ?int $targetId): DocumentRef
    {
        return new DocumentRef(
            $d->doc, $d->kind, $d->id, $d->postId, $d->postType, $d->status, $d->title, $source, $targetId,
            $d->hasDraft, $d->staleDraft, $d->draftStorage, $d->draftIsOurs,
            $source === DocumentRef::SOURCE_DRAFT ? $d->pendingSettings : [],
            $d->theme, $d->area, $d->origin, $d->hasThemeFile, $d->isElementor, $d->lockedBy, $d->editUrl, $d->viewUrl,
            $d->draftId, $d->slug,
        );
    }

    /**
     * Settings rows: every BaseHash::SETTINGS_KEYS key that differs; `pending` expands into one
     * row per staged setting (01 §5.5), `before` being the live value of that setting.
     *
     * @return list<array<string,mixed>>
     */
    private function settingsRows(array $live, array $draft): array
    {
        $rows = [];
        foreach (BaseHash::SETTINGS_KEYS as $key) {
            if ($key === 'pending') {
                continue;
            }
            $b = $live[$key] ?? null;
            $a = $draft[$key] ?? null;
            if ($this->hash->canonicalJson($b) !== $this->hash->canonicalJson($a)) {
                $rows[] = ['type' => 'settings', 'key' => $key, 'before' => $b, 'after' => $a];
            }
        }
        $pending = is_array($draft['pending'] ?? null) ? $draft['pending'] : [];
        $keys = array_map('strval', array_keys($pending));
        sort($keys, SORT_STRING);
        foreach ($keys as $key) {
            $b = $live[$key] ?? null;
            if ($this->hash->canonicalJson($b) !== $this->hash->canonicalJson($pending[$key])) {
                $rows[] = ['type' => 'settings', 'key' => $key, 'before' => $b, 'after' => $pending[$key]];
            }
        }

        return $rows;
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array{changes:list<array<string,mixed>>,truncated:bool,total:int}
     */
    private static function bounded(array $rows, int $limit): array
    {
        $total = count($rows);
        $limit = max(0, $limit);

        return ['changes' => array_slice($rows, 0, $limit), 'truncated' => $total > $limit, 'total' => $total];
    }

    /**
     * Block rows from $before to $after, unbounded.
     *
     * @return list<array<string,mixed>>
     */
    private function blockRows(Tree $before, Tree $after): array
    {
        $old = $this->flatten($before);
        $new = $this->flatten($after);
        $map = $this->match($old, $new);

        $ids = [];
        foreach ($new as $path => $e) {
            $ids[$path] = isset($map[$path]) ? 'o' . $old[$map[$path]]['i'] : 'n' . $e['i'];
        }
        $oldIds = [];
        foreach ($old as $path => $e) {
            $oldIds[$path] = 'o' . $e['i'];
        }
        $byId = ['old' => array_flip($oldIds), 'new' => array_flip($ids)];

        $result = $this->tree->trees($this->nodes($old, $oldIds, null), $this->nodes($new, $ids, null), PHP_INT_MAX);
        $rows = [];
        foreach ($result['changes'] as $c) {
            $id = (string) $c['id'];
            $side = $c['change'] === 'removed' ? 'old' : 'new';
            $path = (string) $byId[$side][$id];
            $row = ['type' => $c['change'], 'path' => $path, 'name' => (string) ($c['type'] ?? '')];
            if ($c['change'] === 'moved') {
                $row['from_path'] = (string) $byId['old'][$id];
            }
            if ($c['change'] === 'changed') {
                $row['keys'] = $c['keys'];
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Nodes by path in pre-order: index, parent, child paths, name, attrs, own html, and the own
     * and subtree content hashes.
     *
     * @return array<string,array{i:int,parent:?string,kids:list<string>,name:string,attrs:array,html:string,own:string,full:string}>
     */
    private function flatten(Tree $tree): array
    {
        $out = [];
        foreach (Tree::preorder($tree->blocks()) as $e) {
            $b = $e['block'];
            $name = Tree::nameOf($b);
            $attrs = Tree::attrsOf($b);
            $html = Tree::html($b);
            $out[$e['path']] = [
                'i' => $e['index'], 'parent' => $e['parent'], 'kids' => [],
                'name' => $name, 'attrs' => $attrs, 'html' => $html,
                'own' => hash('sha256', $name . "\0" . $this->hash->canonicalJson($attrs) . "\0" . $html),
                'full' => '',
            ];
            if ($e['parent'] !== null) {
                $out[$e['parent']]['kids'][] = $e['path'];
            }
        }
        foreach (array_reverse(array_keys($out)) as $path) {
            $kids = array_map(static fn (string $k): string => $out[$k]['full'], $out[$path]['kids']);
            $out[$path]['full'] = hash('sha256', $out[$path]['own'] . "\0" . implode(',', $kids));
        }

        return $out;
    }

    /**
     * after path => before path, per the class doc's passes.
     *
     * @return array<string,string>
     */
    private function match(array $old, array $new): array
    {
        $map = [];
        $used = [];
        $pair = static function (string $a, string $b) use (&$map, &$used, &$pair, $old, $new): void {
            $map[$a] = $b;
            $used[$b] = true;
            foreach ($new[$a]['kids'] as $k => $kid) {
                $pair($kid, $old[$b]['kids'][$k]);
            }
        };
        $free = static function (string $b) use (&$used, &$free, $old): bool {
            if (isset($used[$b])) {
                return false;
            }
            foreach ($old[$b]['kids'] as $kid) {
                if (!$free($kid)) {
                    return false;
                }
            }
            return true;
        };

        // 1. Same path, identical subtree.
        foreach ($new as $path => $e) {
            if (!isset($map[$path]) && isset($old[$path]) && $old[$path]['full'] === $e['full'] && $free($path)) {
                $pair($path, $path);
            }
        }
        // 2. Identical subtree anywhere.
        $byFull = [];
        foreach ($old as $path => $e) {
            $byFull[$e['full']][] = $path;
        }
        foreach ($new as $path => $e) {
            if (isset($map[$path])) {
                continue;
            }
            foreach ($byFull[$e['full']] ?? [] as $candidate) {
                if ($free($candidate)) {
                    $pair($path, $candidate);
                    break;
                }
            }
        }
        // 3. Identical own content, same path first.
        $byOwn = [];
        foreach ($old as $path => $e) {
            $byOwn[$e['own']][] = $path;
        }
        foreach ($new as $path => $e) {
            if (isset($map[$path])) {
                continue;
            }
            $candidates = $byOwn[$e['own']] ?? [];
            if (in_array($path, $candidates, true) && !isset($used[$path])) {
                $map[$path] = $path;
                $used[$path] = true;
                continue;
            }
            foreach ($candidates as $candidate) {
                if (!isset($used[$candidate])) {
                    $map[$path] = $candidate;
                    $used[$candidate] = true;
                    break;
                }
            }
        }
        // 4. Same name under matched parents (or both at the root), in sibling order.
        $roots = array_keys(array_filter($old, static fn (array $e): bool => $e['parent'] === null));
        foreach ($new as $path => $e) {
            if (isset($map[$path])) {
                continue;
            }
            if ($e['parent'] === null) {
                $siblings = $roots;
            } elseif (isset($map[$e['parent']])) {
                $siblings = $old[$map[$e['parent']]]['kids'];
            } else {
                continue;
            }
            foreach ($siblings as $candidate) {
                if (!isset($used[$candidate]) && $old[$candidate]['name'] === $e['name']) {
                    $map[$path] = $candidate;
                    $used[$candidate] = true;
                    break;
                }
            }
        }

        return $map;
    }

    /**
     * The TreeDiff node shape (id / inner / attrs) of the children of $parent.
     *
     * @param array<string,string> $ids path => id
     * @return list<array<string,mixed>>
     */
    private function nodes(array $flat, array $ids, ?string $parent): array
    {
        $paths = $parent === null
            ? array_keys(array_filter($flat, static fn (array $e): bool => $e['parent'] === null))
            : $flat[$parent]['kids'];
        $out = [];
        foreach ($paths as $path) {
            $e = $flat[$path];
            $out[] = [
                'id' => $ids[$path],
                'name' => $e['name'],
                'attrs' => $e['attrs'],
                'html' => $e['html'],
                'inner' => $this->nodes($flat, $ids, $path),
            ];
        }

        return $out;
    }

    private static function isMap(mixed $v): bool
    {
        return is_array($v) && $v !== [] && !array_is_list($v);
    }
}
