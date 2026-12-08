<?php
/**
 * el_build (03 §3): format=xml through elementor/build-composition (V4;
 * a position/before/after is a following V3-writer move of the returned
 * root_element_ids), format=json through the V3 writer with V4 nodes
 * validated. mode=replace_children clears parent's children (or the page).
 *
 * Both formats run inside Writer::write, so the writer's steps 1-3 (draft
 * state, locks, base_hash, mutex) and 5-9 (save, draft marker, editor sync,
 * CSS, new base_hash, verify) hold for both (02 §3.5).
 *
 * format=xml: elementor/build-composition compiles the XML and saves on its
 * own (Elementor 4.3.5 modules/mcp/abilities/build-composition-ability.php
 * execute(), build-composition/composition-persister.php insert_and_save →
 * Document_Mutation_Save::elements_preserving_live_status → Document_Mutator::
 * save_as_draft( ..., true )). The engine then reads the subtrees it built
 * (root_element_ids) from the document Elementor saved and places them in the
 * writer's tree at the caller's placement with one V3-writer tree insert,
 * which the writer saves: the root ids end where position/before/after say
 * (the "following move" of 02 §2), and the writer's tree stays the truth
 * (draft: reset builds on live, not on the stale autosave Elementor picks
 * through Documents_Manager::get_doc_or_auto_save, core/documents-manager.php:255).
 * Before build-composition is called, the writer's $beforeElementorSave runs:
 * unknown nodes of the current tree refuse the build (el_unknown_node, unless
 * drop_unknown), and draft "adopt" makes the stale autosave live again, so
 * Elementor builds on the staged draft instead of copying live over it (its
 * page settings, template and title included; 01 §4.3).
 *
 * @package WPOS\ElementorEngine\Ops
 */

namespace WPOS\ElementorEngine\Ops;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Contract\ErrorCodes;
use WPOS\ElementorEngine\Document\DocumentRef;
use WPOS\ElementorEngine\Document\DocumentResolver;
use WPOS\ElementorEngine\Document\NodeVersions;
use WPOS\ElementorEngine\Driver\V3\Tree;
use WPOS\ElementorEngine\Driver\V3\Writer;
use WPOS\ElementorEngine\Driver\V4\V4Driver;
use WPOS\ElementorEngine\EngineError;
use WPOS\ElementorEngine\Result;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Build
{
    public const MODE_APPEND = 'append';
    public const MODE_REPLACE_CHILDREN = 'replace_children';

    /** Elementor's ability id (Elementor 4.3.5 build-composition-ability.php get_ability_id()). */
    private const ABILITY = 'elementor/build-composition';

    /** Elementor's per-document meta (core/base/document.php, Elementor 3.0-4.3.5). */
    private const DATA_META = '_elementor_data';

    /**
     * @param \Closure|null $write test seam: fn(DocumentRef, WriteOptions, callable $mutate): array
     *                             in place of Writer::write (same contract)
     * @param \Closure|null $savedTrees test seam: fn(DocumentRef): list<list<array>> the trees
     *                                  build-composition may have saved, most likely first
     * @param \Closure|null $currentHash test seam: fn(DocumentRef): string the base_hash of the
     *                                   write target now (in place of re-resolving it)
     */
    public function __construct(
        private readonly Writer $writer = new Writer(),
        private readonly Tree $tree = new Tree(),
        private readonly V4Driver $v4 = new V4Driver(),
        private readonly DocumentResolver $documents = new DocumentResolver(),
        private readonly ?\Closure $write = null,
        private readonly ?\Closure $savedTrees = null,
        private readonly ?\Closure $currentHash = null,
    ) {
    }

    /**
     * @param array<string,mixed> $input validated el_build input
     * @return array<string,mixed> write_result
     *
     * @see spec/elementor-engine/03-operations.md §3
     */
    public function build(DocumentRef $doc, array $input, WriteOptions $opts): array
    {
        $mode = (string) ($input['mode'] ?? self::MODE_APPEND);
        if ($mode !== self::MODE_APPEND && $mode !== self::MODE_REPLACE_CHILDREN) {
            throw EngineError::invalidInput("mode {$mode} is not append or replace_children");
        }
        $at = Placement::fromInput($input);
        if ($mode === self::MODE_REPLACE_CHILDREN && $at->bySibling()) {
            // replace_children clears the parent first, so the named sibling would be gone.
            throw EngineError::invalidInput('before/after cannot be used with mode replace_children (it removes the sibling); give parent and position');
        }

        if (($input['format'] ?? null) === 'xml') {
            return $this->buildXml($doc, $input, $at, $mode, $opts);
        }
        return $this->buildJson($doc, $input, $at, $mode, $opts);
    }

    /**
     * format=json: the nodes go into the tree with Tree::insert; the writer
     * validates (V4 nodes with AtomicValidator, 02 §3.4) and saves.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function buildJson(DocumentRef $doc, array $input, Placement $at, string $mode, WriteOptions $opts): array
    {
        $content = $input['content'] ?? null;
        if (!is_array($content) || ($content !== [] && !array_is_list($content))) {
            throw EngineError::invalidInput('content must be an array of nodes for format=json');
        }
        if ($content === [] && $mode !== self::MODE_REPLACE_CHILDREN) {
            throw EngineError::invalidInput('content holds no nodes');
        }
        $postId = $doc->postId;
        return $this->runWrite($doc, $opts, function (array $tree) use ($content, $at, $mode, $opts, $postId): array {
            return $this->place($tree, $content, $at, $mode, $opts->dryRun, $postId, 'v3');
        });
    }

    /**
     * format=xml: build-composition inside the writer's mutex, then the built
     * subtrees placed in the writer's tree.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function buildXml(DocumentRef $doc, array $input, Placement $at, string $mode, WriteOptions $opts): array
    {
        if ($opts->live()) {
            // build-composition always stages through Document_Mutator::save_as_draft( ..., true )
            // (Elementor 4.3.5 composition-persister.php:60, document-mutation-save.php:22): it cannot write live.
            throw EngineError::invalidInput('format=xml cannot target live: Elementor\'s build-composition always saves the draft; build, then el_publish');
        }
        $xml = $input['content'] ?? null;
        if (!is_string($xml)) {
            throw EngineError::invalidInput('content must be an XML string for format=xml');
        }
        $extras = $input['extras'] ?? [];
        $extras = is_object($extras) ? (array) $extras : $extras;
        if (!is_array($extras)) {
            throw EngineError::invalidInput('extras must be an object');
        }

        $elementor = [];
        $mutate = function (array $tree, array $settings = [], ?DocumentRef $base = null, ?callable $beforeElementorSave = null) use ($doc, $xml, $extras, $at, $mode, $opts, &$elementor): array {
            // Where Elementor builds: the caller's parent, or the sibling's parent (checked on the
            // writer's tree first, so a bad placement is refused before Elementor saves anything).
            $parent = $this->effectiveParent($tree, $at, $doc->postId);
            // Nesting before Elementor saves (02 §3.2, 03 §4.1 el_bad_nesting): build-composition
            // inserts under any parent element and saves, and Document::save then drops what that
            // parent cannot hold, so a build into a V3 section or column would stage a draft that has
            // silently lost it (see refuseUnplaceableRoots()).
            if ($parent !== null) {
                $this->refuseUnplaceableRoots($tree, $parent, $xml, $doc->postId);
            }
            // A stale base_hash is refused before Elementor is called: build-composition saves on its
            // own (Composition_Persister::insert_and_save -> Document_Mutator::save_as_draft, Elementor
            // 4.3.5 composition-persister.php:60, document-mutator.php:224-231), so the writer's own
            // step-2 refusal after $mutate would come after Elementor had written (03 §4.1). The writer
            // turns this throw into its el_conflict with the current hash.
            $this->assertBaseHash($doc, $opts);
            // Before Elementor saves (Writer::write): unknown nodes of the current tree are refused
            // (el_unknown_node, 02 §3.4 "handled before any save"; Elementor's Document::save would
            // drop them), and draft "adopt" makes the stale autosave live again, so build-composition's
            // save_as_draft builds on it instead of overwriting it with a copy of live (01 §4.3).
            $undoDraftStep = $beforeElementorSave !== null ? $beforeElementorSave() : null;
            try {
                $built = $this->v4->buildComposition($doc, $xml, $extras, $parent, $mode, $opts->dryRun);
            } catch (EngineError $e) {
                if (is_callable($undoDraftStep)) {
                    $undoDraftStep();
                }
                throw $e;
            }
            $elementor = $built['result'];

            if ($opts->dryRun) {
                // build-composition's dry run compiles without saving and returns no ids
                // (Elementor 4.3.5 build-composition-ability.php:108-111).
                $cleared = $mode === self::MODE_REPLACE_CHILDREN ? $this->clear($tree, $parent, $doc->postId) : ['tree' => $tree, 'removed' => []];
                return [
                    'tree' => $cleared['tree'],
                    'settings' => null,
                    'ops' => [Result::op(0, 'build', 'dry_run', 'v4')],
                    'refs' => [],
                    'warnings' => [],
                    'changed' => true,
                ];
            }

            $subtrees = $this->builtSubtrees($doc, $built['root_element_ids']);
            return $this->place($tree, $subtrees, $at, $mode, false, $doc->postId, 'v4');
        };
        $result = $this->runWrite($doc, $opts, $mutate);

        if ($opts->dryRun && ($result['outcome'] ?? null) === 'noop') {
            // An append dry run leaves the writer's tree as it is (build-composition's dry run
            // returns no ids), which the writer reports as noop; the build was compiled, not
            // skipped, so it is a dry run (03 §3).
            $result['outcome'] = 'dry_run';
            if (isset($result['ops']) && is_array($result['ops'])) {
                foreach ($result['ops'] as $k => $row) {
                    if (is_array($row) && ($row['outcome'] ?? null) === 'noop') {
                        $result['ops'][$k]['outcome'] = 'dry_run';
                    }
                }
            }
        }

        $warnings = isset($elementor['warnings']) && is_array($elementor['warnings']) ? array_values($elementor['warnings']) : [];
        if ($warnings !== [] && !array_key_exists('elementor', $result)) {
            // Elementor's own compile warnings (unresolved classes, dropped attributes, ...) have no
            // engine warning code; they are passed through as given (Elementor 4.3.5 build_response()).
            $result['elementor'] = ['warnings' => $warnings];
        }
        return $result;
    }

    /**
     * The mutation both formats share: clear for replace_children, insert
     * $nodes at $at, one op row per inserted top-level node.
     *
     * @param list<array<string,mixed>> $tree
     * @param list<array<string,mixed>> $nodes
     * @return array<string,mixed> the $mutate answer of Writer::write
     */
    private function place(array $tree, array $nodes, Placement $at, string $mode, bool $dryRun, int $postId, string $driver): array
    {
        $removed = [];
        try {
            if ($mode === self::MODE_REPLACE_CHILDREN) {
                $cleared = $this->clear($tree, $at->parentGiven ? $at->parent : null, $postId);
                $tree = $cleared['tree'];
                $removed = $cleared['removed'];
            }
            $ids = [];
            $refs = [];
            if ($nodes !== []) {
                try {
                    $inserted = $this->tree->insert($tree, $nodes, $at);
                } catch (EngineError $e) {
                    if ($e->errorCode() === ErrorCodes::EL_BAD_NESTING) {
                        // Types before nesting (02 §3.2): Writer::refuseTypeProblems.
                        $versions = new NodeVersions();
                        Writer::refuseTypeProblems($nodes, static fn (string $el, ?string $w): bool => $versions->isRegistered($el, $w));
                    }
                    throw $e;
                }
                $tree = $inserted['tree'];
                $ids = $inserted['ids'];
                $refs = $inserted['refs'];
            }
        } catch (EngineError $e) {
            throw self::withPostId($e, $postId);
        }

        $outcome = $dryRun ? 'dry_run' : 'saved';
        $ops = [];
        foreach ($ids as $k => $id) {
            $ref = isset($nodes[$k]['ref']) && is_string($nodes[$k]['ref']) && $nodes[$k]['ref'] !== '' ? $nodes[$k]['ref'] : null;
            $ops[] = Result::op($k, 'build', $outcome, $driver, $id, $ref);
        }
        if ($ops === [] && $removed !== []) {
            $ops[] = Result::op(0, 'build', $outcome, $driver);
        }

        return [
            'tree' => $tree,
            'settings' => null,
            'ops' => $ops,
            'refs' => $refs,
            'warnings' => [],
            'changed' => $ids !== [] || $removed !== [],
        ];
    }

    /**
     * Remove every child of $parent (null = the whole document).
     *
     * @param list<array<string,mixed>> $tree
     * @return array{tree:list<array<string,mixed>>,removed:list<string>}
     * @throws EngineError el_element_not_found
     */
    private function clear(array $tree, ?string $parent, int $postId): array
    {
        if ($parent === null) {
            $removed = [];
            foreach ($tree as $node) {
                if (is_array($node) && isset($node['id'])) {
                    $removed[] = (string) $node['id'];
                }
            }
            return ['tree' => [], 'removed' => $removed];
        }
        $node = $this->tree->find($tree, $parent);
        if ($node === null) {
            throw EngineError::make(ErrorCodes::EL_ELEMENT_NOT_FOUND, ['id' => $parent, 'post_id' => $postId]);
        }
        $removed = self::childIds($node);
        foreach ($removed as $id) {
            $tree = $this->tree->remove($tree, $id);
        }
        return ['tree' => $tree, 'removed' => $removed];
    }

    /**
     * The parent build-composition builds under: the sibling's parent for
     * before/after, else the given parent (null = root). Checked on $tree.
     *
     * @param list<array<string,mixed>> $tree
     * @throws EngineError el_element_not_found, el_invalid_input
     */
    private function effectiveParent(array $tree, Placement $at, int $postId): ?string
    {
        try {
            if ($at->bySibling()) {
                $sibling = (string) ($at->before ?? $at->after);
                $parent = $this->tree->parentOf($tree, $sibling);
                if ($at->parentGiven && $at->parent !== $parent) {
                    throw EngineError::invalidInput('the before/after element is not a child of parent', ['sibling' => $sibling, 'parent' => $at->parent]);
                }
                return $parent;
            }
            $parent = $at->parentGiven ? $at->parent : null;
            if ($parent !== null && $this->tree->find($tree, $parent) === null) {
                throw EngineError::make(ErrorCodes::EL_ELEMENT_NOT_FOUND, ['id' => $parent]);
            }
            return $parent;
        } catch (EngineError $e) {
            throw self::withPostId($e, $postId);
        }
    }

    /**
     * el_bad_nesting, before build-composition runs, when a top-level element
     * of the composition could not sit under $parent.
     *
     * Elementor 4.3.5 does not check this itself: Composition_Persister::
     * insert_and_save puts each subtree under parent_id with Document_Mutator::
     * insert_subtree, whose only parent check is allowed_child_types, which V3
     * sections and columns do not list (build-composition/composition-persister.php:
     * 51-60, core/utils/document/document-mutator.php:91-121 and :456-481), then
     * saves. Document::save builds each child with its parent's child type
     * (Element_Base::add_child, includes/base/element-base.php:394-411): a
     * column answers false for an element that is neither a section, a
     * container nor a widget, such as e-flexbox, so it is dropped, and a
     * section answers column for every child, so it would be built as a
     * column (includes/elements/column.php:1072-1087, section.php:1592-1594).
     * Either way the draft Elementor saves is not the build it reports.
     * Root placement needs no check here: Document_Mutator refuses widgets
     * at the document root itself before saving (document-mutator.php:96-101).
     *
     * @param list<array<string,mixed>> $tree
     * @throws EngineError el_bad_nesting
     */
    private function refuseUnplaceableRoots(array $tree, string $parent, string $xml, int $postId): void
    {
        foreach (self::compositionRoots($xml) as $node) {
            try {
                $this->tree->checkChildOf($tree, $parent, $node);
            } catch (EngineError $e) {
                throw self::withPostId($e, $postId);
            }
        }
    }

    /**
     * The composition's top-level elements as id-less nodes, typed the way
     * build-composition types a tag: a registered widget type first, then a
     * registered element type (build-composition/xml-parser.php parse() wraps
     * the XML in <composition-root>; widget-type-resolver.php
     * resolve_type_config(), Elementor 4.3.5). XML that does not parse and tags
     * this site does not register are left out: build-composition refuses those
     * itself before saving (invalid_xml, elementor_unknown_type).
     *
     * @return list<array<string,mixed>>
     */
    public static function compositionRoots(string $xml): array
    {
        if (!class_exists('\DOMDocument') || !class_exists('\Elementor\Plugin')
            || !isset(\Elementor\Plugin::$instance->widgets_manager, \Elementor\Plugin::$instance->elements_manager)) {
            return [];
        }
        $previous = libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        // No LIBXML_NOENT: only tag names are read, so entities are never expanded here.
        $loaded = $dom->loadXML('<composition-root>' . $xml . '</composition-root>', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded || $dom->documentElement === null) {
            return [];
        }
        $nodes = [];
        foreach ($dom->documentElement->childNodes as $child) {
            if (!$child instanceof \DOMElement) {
                continue;
            }
            $tag = $child->tagName;
            if (\Elementor\Plugin::$instance->widgets_manager->get_widget_types($tag)) {
                $nodes[] = ['elType' => 'widget', 'widgetType' => $tag, 'settings' => [], 'elements' => []];
            } elseif (\Elementor\Plugin::$instance->elements_manager->get_element_types($tag)) {
                $nodes[] = ['elType' => $tag, 'settings' => [], 'elements' => []];
            }
        }
        return $nodes;
    }

    /**
     * The subtrees build-composition saved, in root_element_ids order.
     *
     * @param list<string> $rootIds
     * @return list<array<string,mixed>>
     * @throws EngineError el_ability_error when a reported id is not in what Elementor saved
     */
    private function builtSubtrees(DocumentRef $doc, array $rootIds): array
    {
        if ($rootIds === []) {
            return [];
        }
        $candidates = $this->savedTrees !== null ? ($this->savedTrees)($doc) : $this->defaultSavedTrees($doc);
        foreach ($candidates as $saved) {
            $found = self::pick($saved, $rootIds);
            if ($found !== null) {
                return $found;
            }
        }
        // An unreadable answer from a writing ability is el_ability_error: it may have saved (02 §2).
        $message = 'build-composition reported elements that are not in the saved document';
        throw new EngineError(ErrorCodes::EL_ABILITY_ERROR, [
            'elementor_message' => $message,
            'elementor' => ['ability' => self::ABILITY, 'code' => 'unexpected_answer', 'message' => $message, 'root_element_ids' => $rootIds],
        ]);
    }

    /**
     * The nodes with $ids at any depth of $tree, in $ids order; null when
     * one is missing. Pure.
     *
     * @param list<array<string,mixed>> $tree
     * @param list<string> $ids
     * @return list<array<string,mixed>>|null
     */
    public static function pick(array $tree, array $ids): ?array
    {
        $index = [];
        $walk = static function (array $nodes) use (&$walk, &$index): void {
            foreach ($nodes as $node) {
                if (!is_array($node)) {
                    continue;
                }
                if (isset($node['id']) && (is_string($node['id']) || is_int($node['id']))) {
                    $index[(string) $node['id']] ??= $node;
                }
                if (isset($node['elements']) && is_array($node['elements'])) {
                    $walk($node['elements']);
                }
            }
        };
        $walk($tree);
        $out = [];
        foreach ($ids as $id) {
            if (!isset($index[$id])) {
                return null;
            }
            $out[] = $index[$id];
        }
        return $out;
    }

    /**
     * Ids of a node's direct children. Pure.
     *
     * @param array<string,mixed> $node
     * @return list<string>
     */
    public static function childIds(array $node): array
    {
        $ids = [];
        foreach (is_array($node['elements'] ?? null) ? $node['elements'] : [] as $child) {
            if (is_array($child) && isset($child['id'])) {
                $ids[] = (string) $child['id'];
            }
        }
        return $ids;
    }

    /**
     * Where build-composition may have saved: the re-resolved write target,
     * the acting user's autosave (Documents_Manager::get_doc_or_auto_save picks
     * any autosave of the user, core/documents-manager.php:255-262, Elementor
     * 4.3.5), then the main post.
     *
     * @return list<list<array<string,mixed>>>
     */
    private function defaultSavedTrees(DocumentRef $doc): array
    {
        $trees = [];
        $now = $this->documents->resolve($doc->postId, DocumentResolver::INTENT_WRITE);
        $trees[] = $this->documents->elements($now);
        // Reading meta of an autosave id with get_post_meta is not redirected to the parent (only writes are, 04 §5).
        foreach (array_unique(array_filter([$now->autosaveId, $doc->autosaveId, $doc->postId])) as $postId) {
            $trees[] = DocumentResolver::decodeElements(get_post_meta((int) $postId, self::DATA_META, true));
        }
        return $trees;
    }

    /**
     * Refuse with el_conflict when the caller's base_hash is not the write
     * target's now (01 §5; force skips the check, as in the writer's step 2).
     *
     * @throws EngineError el_conflict
     */
    private function assertBaseHash(DocumentRef $doc, WriteOptions $opts): void
    {
        if ($opts->baseHash === null || $opts->force) {
            return;
        }
        if ($this->currentHash !== null) {
            $current = (string) ($this->currentHash)($doc);
        } else {
            // The same re-resolve the writer hashes in step 1-2 (Writer::locked).
            $fresh = $this->documents->resolve($doc->postId, DocumentResolver::INTENT_WRITE, 'auto', !$doc->isElementor);
            $current = $this->documents->baseHash($fresh);
        }
        if (!hash_equals($current, $opts->baseHash)) {
            throw new EngineError(ErrorCodes::EL_CONFLICT, ['post_id' => $doc->postId, 'base_hash' => $opts->baseHash, 'current_base_hash' => $current]);
        }
    }

    /**
     * @param callable(list<array<string,mixed>>, array<string,mixed>): array<string,mixed> $mutate
     * @return array<string,mixed>
     */
    private function runWrite(DocumentRef $doc, WriteOptions $opts, callable $mutate): array
    {
        if ($this->write !== null) {
            return ($this->write)($doc, $opts, $mutate);
        }
        return $this->writer->write($doc, $opts, $mutate);
    }

    /** Tree is pure and sets only `id` on el_element_not_found; the message needs {post_id} (WORKPLAN hand-off). */
    private static function withPostId(EngineError $e, int $postId): EngineError
    {
        if ($e->errorCode() !== ErrorCodes::EL_ELEMENT_NOT_FOUND || array_key_exists('post_id', $e->data())) {
            return $e;
        }
        return new EngineError($e->errorCode(), $e->data() + ['post_id' => $postId], null, $e);
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
