<?php
/**
 * el_push (03 §3): replace the whole tree and, when settings is present,
 * merge document settings. base_hash required unless force (OpParser
 * enforces presence; Writer compares). Only new and changed nodes are
 * validated (02 §3.4). An identical tree and settings is outcome noop.
 *
 * What this class does itself, all of it pure (plan()), before the Writer
 * validates and saves:
 * - refuses a tree carrying `elements_truncated` or `read_reduced` (a
 *   reduced el_get full read, 01 §6) with el_invalid_input, and Elementor's
 *   special settings in the settings patch (assertPageSettings), before any
 *   lock is taken;
 * - node shape needed to walk the tree (object, `elements` a list), ids:
 *   a supplied id is kept (it must match 01 §2 unless the current tree
 *   already holds it), a missing id is minted (7 hex, unique against the
 *   pushed and the current tree), duplicates are el_duplicate_id;
 *   `ref` is mapped to the id and stripped at every depth (01 §2);
 * - a pushed node whose own data (every key but `elements`) is canonically
 *   equal to the current node of the same id (BaseHash::canonicalJson: key
 *   order, `{}` vs `[]`, 1.0 vs 1) is replaced by the stored node, so it is
 *   byte-identical and Tree::changedIds leaves it out of revalidation;
 * - settings: the current page settings with the patch applied, top-level
 *   keys, `null` deletes (02 §3.5 "Settings are merged by the engine");
 * - noop: tree and settings canonically equal to the current ones, the
 *   writer gets the current tree back with `changed: false` (05 §4: pull,
 *   then push unchanged, is noop).
 *
 * `elements: []` is how a document is emptied (03 §3; el_build content needs
 * a node). plan() accepts it like any tree; where it can be stored is the
 * Writer's rule: a publish/private document whose live tree has elements
 * cannot be emptied through its draft, because Elementor shows the live
 * elements for an autosave without elements (Document::get_elements_data,
 * Elementor 4.3.5 core/base/document.php:1139-1167), so that draft save is
 * el_invalid_input and the caller empties it with target "live".
 *
 * Everything else (unknown types, elType consistency, nesting, unknown
 * nodes, V4 validation of the changed nodes, limits, locks, base_hash and
 * el_conflict with a diff, the draft model, dry_run, verify) is the Writer's.
 *
 * @package WPOS\ElementorEngine\Ops
 */

namespace WPOS\ElementorEngine\Ops;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Contract\ErrorCodes;
use WPOS\ElementorEngine\Document\BaseHash;
use WPOS\ElementorEngine\Document\DocumentRef;
use WPOS\ElementorEngine\Document\ReadShapes;
use WPOS\ElementorEngine\Driver\V3\Ported\IdMinter;
use WPOS\ElementorEngine\Driver\V3\Writer;
use WPOS\ElementorEngine\EngineError;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Push
{
    /** Ids the engine accepts on input (01 §2); same rule as Tree. */
    private const ID_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/';

    /** common.json node.ref maxLength. */
    private const REF_MAX = 64;

    /**
     * @param \Closure|null $randomInt (int $min, int $max): int id source for minting (unit tests); random_int by default
     */
    public function __construct(
        private readonly Writer $writer = new Writer(),
        private readonly ?\Closure $randomInt = null,
    ) {
    }

    /**
     * @param list<array<string,mixed>> $elements native nodes
     * @param array<string,mixed>|null $settings page settings patch (null deletes a key), or null for none
     * @return array<string,mixed> write_result
     *
     * @see spec/elementor-engine/03-operations.md §3
     */
    public function push(DocumentRef $doc, array $elements, ?array $settings, WriteOptions $opts): array
    {
        // Refused before the writer takes locks: nothing about the document can make it valid.
        self::assertWhole($elements);
        self::assertPageSettings($settings);
        $randomInt = $this->randomInt;
        // A popup's triggers and timing are not page settings (PopupDisplay::refuseStraySettings, 03 §4.2):
        // refused when the push sets them to anything but what the source already holds.
        $popup = PopupDisplay::isPopup($doc);

        return $this->writer->write(
            $doc,
            $opts,
            static function (array $tree, array $pageSettings) use ($elements, $settings, $randomInt, $popup): array {
                if ($popup) {
                    PopupDisplay::refuseStraySettings($settings, $pageSettings);
                }
                return self::plan($tree, $pageSettings, $elements, $settings, $randomInt);
            },
            true,
        );
    }

    /**
     * Refuse a tree that is not a whole document: any node at any depth
     * carrying `elements_truncated` (03 §3, 01 §6).
     *
     * @param array<mixed> $elements
     * @throws EngineError el_invalid_input
     */
    public static function assertWhole(array $elements): void
    {
        $found = self::truncatedPath($elements, 'elements');
        if ($found !== null) {
            [$path, $key] = $found;
            throw EngineError::invalidInput(
                $path . ' carries ' . $key . ' (a reduced el_get view=full read); pushing it would delete what the read left out. Pull the whole document with el_get view=full without element_id, depth or fields',
                ['path' => $path, 'key' => $key],
            );
        }
    }

    /**
     * Refuse Elementor's special settings in the settings patch
     * (Settings::SPECIAL_KEYS: id, post_title, post_status, template,
     * post_excerpt, post_featured_image, menu_order, comment_status).
     * Document::save() hands them to Page\Manager::ajax_before_save_settings,
     * which writes them into the post (core/base/document.php:1824-1827,
     * core/settings/page/manager.php:99-160, Elementor 4.3.5): post_status
     * would publish outside el_publish (04 §3) and post_featured_image would
     * reach the live post from a draft (03 §4.4 rules 3 and 7). Title and
     * template are el_settings fields; a pulled document never holds any of
     * them (Elementor does not store them in _elementor_page_settings).
     *
     * @param array<string,mixed>|null $settings
     * @throws EngineError el_invalid_input
     */
    public static function assertPageSettings(?array $settings): void
    {
        foreach (array_keys((array) $settings) as $key) {
            $key = (string) $key;
            if (!in_array($key, Settings::SPECIAL_KEYS, true)) {
                continue;
            }
            $where = match ($key) {
                'post_title' => 'set the title with el_settings title',
                'template' => 'set the template with el_settings template',
                'post_status' => 'publish with el_publish',
                default => 'el_push does not write post fields',
            };
            throw EngineError::invalidInput(
                "settings.{$key} is one of Elementor's special settings, a post field rather than a page setting ({$where})",
                ['key' => $key, 'path' => 'settings.' . $key],
            );
        }
    }

    /**
     * The Writer's $mutate result for a push (Writer::write): the new tree,
     * the merged settings (null = unchanged), refs, and whether anything changed.
     *
     * @param list<array<string,mixed>> $currentTree the write target's tree
     * @param array<string,mixed> $currentSettings the write target's page settings
     * @param array<mixed> $elements the pushed nodes
     * @param array<string,mixed>|null $settings the settings patch, or null for none
     * @param \Closure|null $randomInt id source for minting
     * @return array{tree:list<array<string,mixed>>,settings:array<string,mixed>|null,ops:list<array<string,mixed>>,refs:array<string,string>,warnings:list<array<string,mixed>>,changed:bool}
     * @throws EngineError el_invalid_input, el_bad_node, el_duplicate_id
     */
    public static function plan(array $currentTree, array $currentSettings, array $elements, ?array $settings, ?\Closure $randomInt = null): array
    {
        self::assertWhole($elements);
        self::assertPageSettings($settings);
        if ($elements !== [] && !array_is_list($elements)) {
            throw EngineError::invalidInput('elements must be an array of nodes', ['path' => 'elements']);
        }
        $hash = new BaseHash();
        $currentTree = array_values($currentTree);

        $current = [];
        self::index($currentTree, $current);

        // Pass 1: shapes, supplied ids (validity, duplicates), refs.
        $supplied = [];
        $refNames = [];
        foreach ($elements as $i => $node) {
            self::collect($node, 'elements[' . $i . ']', $current, $supplied, $refNames);
        }

        // Pass 2: mint missing ids, map refs, keep unchanged nodes as stored.
        $taken = array_merge(self::keys($supplied), self::keys($current));
        $minter = new IdMinter($randomInt, $taken);
        $refs = [];
        $tree = [];
        foreach ($elements as $node) {
            $tree[] = self::build($node, $current, $minter, $refs, $hash);
        }

        $treeChanged = $hash->canonicalJson($tree) !== $hash->canonicalJson($currentTree);

        $merged = null;
        if ($settings !== null) {
            $candidate = self::mergeSettings($currentSettings, $settings);
            if ($hash->canonicalJson($candidate) !== $hash->canonicalJson($currentSettings)) {
                $merged = $candidate;
            }
        }

        return [
            'tree' => $treeChanged ? $tree : $currentTree,
            'settings' => $merged,
            'ops' => [],
            'refs' => $refs,
            'warnings' => [],
            'changed' => $treeChanged || $merged !== null,
        ];
    }

    /**
     * Page settings with a patch applied: top-level keys set, `null` deletes
     * (02 §3.5). Values are never coerced.
     *
     * @param array<string,mixed> $current
     * @param array<string,mixed> $patch
     * @return array<string,mixed>
     */
    public static function mergeSettings(array $current, array $patch): array
    {
        foreach ($patch as $key => $value) {
            if ($value === null) {
                unset($current[$key]);
            } else {
                $current[$key] = $value;
            }
        }
        return $current;
    }

    /**
     * Path and marker key of the first node carrying elements_truncated or
     * read_reduced, or null.
     *
     * @param array<mixed> $nodes
     * @return array{0:string,1:string}|null
     */
    private static function truncatedPath(array $nodes, string $path): ?array
    {
        foreach ($nodes as $i => $node) {
            if (!is_array($node)) {
                continue;
            }
            $here = $path . '[' . $i . ']';
            foreach ([ReadShapes::TRUNCATED_KEY, ReadShapes::REDUCED_KEY] as $key) {
                if (array_key_exists($key, $node)) {
                    return [$here, $key];
                }
            }
            if (isset($node['elements']) && is_array($node['elements'])) {
                $found = self::truncatedPath($node['elements'], $here . '.elements');
                if ($found !== null) {
                    return $found;
                }
            }
        }
        return null;
    }

    /**
     * Each current node by id; first occurrence wins.
     *
     * @param list<mixed> $nodes
     * @param array<string,array<string,mixed>> $out 'i' . id => node
     */
    private static function index(array $nodes, array &$out): void
    {
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $id = $node['id'] ?? null;
            if (is_string($id) && $id !== '' && !isset($out['i' . $id])) {
                $out['i' . $id] = $node;
            }
            if (isset($node['elements']) && is_array($node['elements'])) {
                self::index(array_values($node['elements']), $out);
            }
        }
    }

    /**
     * Ids of an index keyed 'i' . id.
     *
     * @param array<string,mixed> $index
     * @return list<string>
     */
    private static function keys(array $index): array
    {
        return array_map(static fn (string $k): string => substr($k, 1), array_keys($index));
    }

    /**
     * Pass 1 over one node and its subtree.
     *
     * @param array<string,array<string,mixed>> $current
     * @param array<string,true> $supplied 'i' . id => true
     * @param array<string,true> $refNames 'r' . ref => true
     * @throws EngineError el_bad_node, el_duplicate_id, el_invalid_input
     */
    private static function collect(mixed $node, string $path, array $current, array &$supplied, array &$refNames): void
    {
        if (!is_array($node) || ($node !== [] && array_is_list($node))) {
            throw self::badNode($path, 'a node must be an object');
        }
        $name = isset($node['ref']) && is_string($node['ref']) && $node['ref'] !== '' ? $node['ref'] : $path;

        if (array_key_exists('ref', $node)) {
            $ref = $node['ref'];
            if (!is_string($ref) || $ref === '' || strlen($ref) > self::REF_MAX) {
                throw self::badNode($path, 'ref must be a string of 1 to ' . self::REF_MAX . ' characters');
            }
            if (isset($refNames['r' . $ref])) {
                throw EngineError::invalidInput('ref "' . $ref . '" is used twice', ['ref' => $ref]);
            }
            $refNames['r' . $ref] = true;
        }

        if (array_key_exists('id', $node)) {
            $id = $node['id'];
            // An id the document already holds is accepted as stored (only new and changed nodes are validated, 02 §3.4).
            $known = is_string($id) && isset($current['i' . $id]);
            if (!is_string($id) || (!$known && preg_match(self::ID_PATTERN, $id) !== 1)) {
                throw self::badNode($name, 'id must match ^[A-Za-z0-9_-]{1,64}$');
            }
            if (isset($supplied['i' . $id])) {
                throw EngineError::make(ErrorCodes::EL_DUPLICATE_ID, ['id' => $id]);
            }
            $supplied['i' . $id] = true;
        }

        if (array_key_exists('elements', $node)) {
            if (!is_array($node['elements']) || ($node['elements'] !== [] && !array_is_list($node['elements']))) {
                throw self::badNode($name, 'elements must be an array');
            }
            foreach ($node['elements'] as $k => $child) {
                self::collect($child, $path . '.elements[' . $k . ']', $current, $supplied, $refNames);
            }
        }
    }

    /**
     * Pass 2 over one (already checked) node: id minted if missing, ref
     * mapped and stripped, own data taken from the stored node when equal.
     *
     * @param array<string,mixed> $node
     * @param array<string,array<string,mixed>> $current
     * @param array<string,string> $refs
     * @return array<string,mixed>
     */
    private static function build(array $node, array $current, IdMinter $minter, array &$refs, BaseHash $hash): array
    {
        $ref = $node['ref'] ?? null;
        unset($node['ref']);
        if (!array_key_exists('id', $node)) {
            $node = ['id' => $minter->next()] + $node;
        }
        $id = (string) $node['id'];
        if (is_string($ref)) {
            $refs[$ref] = $id;
        }

        $children = null;
        if (array_key_exists('elements', $node)) {
            $children = [];
            foreach ($node['elements'] as $child) {
                $children[] = self::build($child, $current, $minter, $refs, $hash);
            }
        }

        $stored = $current['i' . $id] ?? null;
        if ($stored !== null && $hash->canonicalJson(self::own($stored)) === $hash->canonicalJson(self::own($node))) {
            // Unchanged: keep the stored bytes, so the writer does not revalidate it (02 §3.4).
            $node = $stored;
            if ($children !== null || array_key_exists('elements', $stored)) {
                $node['elements'] = $children ?? [];
            }
            return $node;
        }

        if ($children !== null) {
            $node['elements'] = $children;
        }
        return $node;
    }

    /**
     * @param array<string,mixed> $node
     * @return array<string,mixed>
     */
    private static function own(array $node): array
    {
        unset($node['elements']);
        return $node;
    }

    private static function badNode(string $refOrIndex, string $reason): EngineError
    {
        return EngineError::make(ErrorCodes::EL_BAD_NODE, ['ref_or_index' => $refOrIndex, 'reason' => $reason]);
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
