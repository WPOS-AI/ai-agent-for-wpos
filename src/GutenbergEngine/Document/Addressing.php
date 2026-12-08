<?php
/**
 * Path, bid and selector resolution against a tree (01 §3); bids bound to base_hash.
 *
 * - path `"0.2.1"`: the tree passed (the batch's running state). No block there is
 *   gb_block_not_found `{address, doc}`.
 * - bid `"b9f2c-1k"` = "b" + base_hash[0:4] + "-" + base36(pre-order index) (decision B). A prefix
 *   other than the current base_hash's is gb_conflict `{doc, base_hash (the bid's prefix),
 *   current_base_hash, bid}`, or gb_block_not_found with force. The index names the node of the
 *   batch's start state: in a tree tagged with Tree::tag() (the executor tags the start state
 *   once), the node carrying that Tree::KEY_INDEX wherever earlier ops moved it; in an untagged
 *   tree, the pre-order index itself. A bid whose block an earlier op removed is
 *   gb_block_not_found (the executor adds `removed_by`).
 * - `{anchor}`: the `anchor` attribute, from the delimiter or (as the anchor support saves it) the
 *   `id` of the block's root element. `{name}`: `metadata.name`. Both exact and case-sensitive;
 *   more than one match is gb_ambiguous_selector `{selector, count, paths (≤ 20), doc}`.
 * - `{block, nth}`: the nth (default 0) block of that type in pre-order; a name without a
 *   namespace means `core/`.
 *
 * The executor adds `i` to the error data. refs() maps inserted nodes' `ref` (Tree::KEY_REF) to
 * paths (01 §3.4).
 *
 * Owner: GB-ADDR. Spec: 01 §3.
 *
 * @package WPOS\GutenbergEngine\Document
 */

namespace WPOS\GutenbergEngine\Document;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\EngineError;
use WPOS\GutenbergEngine\Tree\Tree;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Addressing
{
    /** common.json bid. */
    public const BID_PATTERN = '/^b([0-9a-f]{4})-([0-9a-z]{1,6})$/';

    /** At most this many paths in gb_ambiguous_selector data (01 §3.3). */
    public const MAX_PATHS = 20;

    /** @param string $doc the document reference, for error data */
    public function __construct(private readonly string $doc = '')
    {
    }

    /**
     * The bid of the node at pre-order $index of a tree read with $baseHash: "b" + hash[0:4] + "-" +
     * base36(index) (01 §3.2).
     */
    public static function bid(string $baseHash, int $index): string
    {
        if ($index < 0 || preg_match('/^[0-9a-f]{4}/', $baseHash) !== 1) {
            throw EngineError::invalidInput('a bid needs a base_hash and a pre-order index >= 0', ['base_hash' => $baseHash, 'index' => $index]);
        }

        return 'b' . substr($baseHash, 0, 4) . '-' . base_convert((string) $index, 10, 36);
    }

    /**
     * The path an address names in $tree (path string, bid, {anchor}, {name} or {block, nth}).
     * gb_block_not_found, gb_ambiguous_selector, gb_conflict for a bid of another hash (gb_block_not_found
     * with $force).
     */
    public function resolve(Tree $tree, string|array $address, string $baseHash, bool $force = false): string
    {
        if (is_string($address)) {
            if (Tree::steps($address) !== null) {
                if (Tree::blockAt($tree->blocks(), $address) === null) {
                    throw $this->notFound($address);
                }
                return $address;
            }
            if (preg_match(self::BID_PATTERN, $address, $m) === 1) {
                return $this->byBid($tree, $address, $m[1], (int) base_convert($m[2], 36, 10), $baseHash, $force);
            }
            throw EngineError::invalidInput("\"{$address}\" is neither a path nor a bid", ['address' => $address]);
        }

        $keys = array_keys($address);
        sort($keys);
        if ($keys === ['anchor'] && is_string($address['anchor']) && $address['anchor'] !== '') {
            return $this->unique($tree, $address, static fn (array $b): bool => self::anchorOf($b) === $address['anchor']);
        }
        if ($keys === ['name'] && is_string($address['name']) && $address['name'] !== '') {
            return $this->unique($tree, $address, static fn (array $b): bool => (Tree::attrsOf($b)['metadata']['name'] ?? null) === $address['name']);
        }
        if (($keys === ['block'] || $keys === ['block', 'nth']) && is_string($address['block']) && $address['block'] !== ''
            && (!isset($address['nth']) || (is_int($address['nth']) && $address['nth'] >= 0))) {
            $name = str_contains($address['block'], '/') ? $address['block'] : 'core/' . $address['block'];
            $nth = (int) ($address['nth'] ?? 0);
            $seen = 0;
            foreach (Tree::preorder($tree->blocks()) as $entry) {
                if (Tree::nameOf($entry['block']) === $name && $seen++ === $nth) {
                    return $entry['path'];
                }
            }
            throw $this->notFound($address);
        }

        throw EngineError::invalidInput('an address is a path, a bid, {anchor}, {name} or {block, nth}', ['address' => $address]);
    }

    // ------------------------------------------------------------------
    // Pure static helpers
    // ------------------------------------------------------------------

    /**
     * The bid of every node of a tree read with $baseHash, by path, in pre-order (for reads).
     *
     * @return array<string,string>
     */
    public static function bids(Tree $tree, string $baseHash): array
    {
        $out = [];
        foreach (Tree::preorder($tree->blocks()) as $entry) {
            $out[$entry['path']] = self::bid($baseHash, $entry['index']);
        }

        return $out;
    }

    /**
     * `ref` → path of every inserted node that carries one (Tree::KEY_REF), in the given tree
     * (the saved tree for a result's `refs`, 01 §3.4).
     *
     * @return array<string,string>
     */
    public static function refs(Tree $tree): array
    {
        $out = [];
        foreach (Tree::preorder($tree->blocks()) as $entry) {
            $ref = $entry['block'][Tree::KEY_REF] ?? null;
            if (is_string($ref) && $ref !== '' && !isset($out[$ref])) {
                $out[$ref] = $entry['path'];
            }
        }

        return $out;
    }

    /**
     * A block's anchor: the delimiter `anchor`, else the `id` of its root element (the anchor
     * support's attribute source, `{source: attribute, selector: *, attribute: id}`).
     */
    public static function anchorOf(array $block): ?string
    {
        $anchor = Tree::attrsOf($block)['anchor'] ?? null;
        if (is_string($anchor) && $anchor !== '') {
            return $anchor;
        }
        if (($block['blockName'] ?? null) === null) {
            return null;
        }
        $first = Tree::contentOf($block)[0] ?? null;
        if (!is_string($first) || $first === '') {
            return null;
        }
        if (class_exists('WP_HTML_Tag_Processor')) {
            // WP_HTML_Tag_Processor::next_tag() / get_attribute() (wp-includes/html-api, 6.2+).
            $p = new \WP_HTML_Tag_Processor($first);
            if (!$p->next_tag()) {
                return null;
            }
            $id = $p->get_attribute('id');
            return is_string($id) && $id !== '' ? $id : null;
        }
        if (preg_match('~^\s*<[a-zA-Z][a-zA-Z0-9-]*\b[^>]*?\sid\s*=\s*(?:"([^"]*)"|\'([^\']*)\')~', $first, $m) === 1) {
            $id = html_entity_decode($m[1] !== '' ? $m[1] : ($m[2] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            return $id !== '' ? $id : null;
        }

        return null;
    }

    // ------------------------------------------------------------------
    // Private
    // ------------------------------------------------------------------

    private function byBid(Tree $tree, string $bid, string $prefix, int $index, string $baseHash, bool $force): string
    {
        if ($prefix !== substr($baseHash, 0, 4)) {
            if ($force) {
                throw $this->notFound($bid);
            }
            throw EngineError::make('gb_conflict', [
                'doc' => $this->docLabel(),
                'base_hash' => $prefix,
                'current_base_hash' => $baseHash,
                'bid' => $bid,
            ]);
        }
        $entries = Tree::preorder($tree->blocks());
        $tagged = false;
        foreach ($entries as $entry) {
            if (array_key_exists(Tree::KEY_INDEX, $entry['block'])) {
                $tagged = true;
                break;
            }
        }
        if ($tagged) {
            foreach ($entries as $entry) {
                if (($entry['block'][Tree::KEY_INDEX] ?? null) === $index) {
                    return $entry['path'];
                }
            }
            throw $this->notFound($bid);
        }
        if (!isset($entries[$index])) {
            throw $this->notFound($bid);
        }

        return $entries[$index]['path'];
    }

    /** @param callable(array): bool $match */
    private function unique(Tree $tree, array $selector, callable $match): string
    {
        $paths = [];
        foreach (Tree::preorder($tree->blocks()) as $entry) {
            if ($match($entry['block'])) {
                $paths[] = $entry['path'];
            }
        }
        if ($paths === []) {
            throw $this->notFound($selector);
        }
        if (count($paths) > 1) {
            throw EngineError::make('gb_ambiguous_selector', [
                'selector' => $selector,
                'count' => count($paths),
                'paths' => array_slice($paths, 0, self::MAX_PATHS),
                'doc' => $this->docLabel(),
            ]);
        }

        return $paths[0];
    }

    private function notFound(string|array $address): EngineError
    {
        return EngineError::make('gb_block_not_found', ['address' => $address, 'doc' => $this->docLabel()]);
    }

    private function docLabel(): string
    {
        return $this->doc !== '' ? $this->doc : 'the document';
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
