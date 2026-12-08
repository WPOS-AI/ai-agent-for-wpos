<?php
/**
 * el_apply execution (03 §2): groups consecutive ops by driver. A V3 group
 * (every op except V4 set, on any node version) is applied in memory by
 * Tree, validated and saved once by Writer; a V4 group (consecutive V4 set
 * ops) is manage-elements calls of up to 50. All-V3 batches are atomic; a
 * mixed or V4 batch stops at the first failing group and reports partial.
 * dry_run runs everything except saves; V4 ops then report el_dry_run_shallow.
 * mode:replace and target:live on a V4 set are el_invalid_input.
 *
 * How a batch runs:
 * - Refusals that need no Elementor call (target live or mode replace on a
 *   V4 set, a V4 set manage-elements' input schema would refuse, style /
 *   classes / interactions on a set routed to the V3 writer) are checked
 *   for every group before anything is saved.
 * - One group that is V3 (every all-V3 batch, convert included) is one
 *   Writer::write: atomic, and its result is the batch result.
 * - Otherwise the groups run in order under the document mutex (re-entrant,
 *   so the writer's own lock nests). The first group carries the caller's
 *   base_hash and draft choice; later groups carry the hash the previous
 *   group left, and the draft choice only until a group saved or resolved
 *   the draft (so a dry run, or a first group that is a noop, keeps it). A failure
 *   with nothing saved yet is thrown (nothing saved, the error envelope);
 *   after a save it fails that group's ops (a failing V3 op is `failed`, the
 *   rest of its group `skipped`; a writer refusal fails the whole group),
 *   later groups are `skipped`, and the outcome is `partial`.
 * - In a dry run each V3 group starts from the tree the previous dry-run V3
 *   group produced, so later ops see earlier ones; V4 sets are checked
 *   against manage-elements' input schema only (el_dry_run_shallow).
 * - A V4 group that runs before anything was saved does what the writer's
 *   steps 1-2 do (01 §4.3, §5): it re-resolves the document under the mutex;
 *   a stale draft is el_draft_stale unless `draft` is given, and then it is
 *   resolved for real before the manage-elements call (adopt: the autosave
 *   is made newer than the main post again; reset: it is held aside, so
 *   Elementor copies live into a fresh one, and deleted once the group
 *   saved), and undone when the group saves nothing, so a refusal leaves the
 *   draft as it was (03 §4.1), because manage-elements reads
 *   Documents_Manager::get_doc_or_auto_save, which skips a stale autosave
 *   (core/documents-manager.php:255-262, includes/utils.php get_post_autosave,
 *   Elementor 4.3.5). A stale base_hash is el_conflict unless `force`. Locks
 *   are Elementor's own guard for V4 (04 §7).
 * - Every V4 group checks the tree manage-elements will re-save for unknown
 *   nodes first (01 §3, 02 §3.4): el_unknown_node unless drop_unknown, which
 *   then reports el_unknown_dropped. manage-elements re-saves the whole tree
 *   and Elementor's Document::save drops what it cannot instantiate.
 * - After a V4 save into the acting user's draft the same step 6 as the
 *   writer runs (01 §4.2, §4.3): the autosave is made newer than the main
 *   post on a same-second tie and marked `_wpos_el_draft`.
 * - convert does not mark the post itself: Writer::saveAuto marks the main
 *   post when it is not edited in the draft, and only the autosave when it is
 *   (03 §4.4 rule 3: a published or private post stays as it is live).
 *
 * @package WPOS\ElementorEngine\Ops
 */

namespace WPOS\ElementorEngine\Ops;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Concurrency\Mutex;
use WPOS\ElementorEngine\Contract\ErrorCodes;
use WPOS\ElementorEngine\Document\DocumentRef;
use WPOS\ElementorEngine\Document\DocumentResolver;
use WPOS\ElementorEngine\Document\NodeVersions;
use WPOS\ElementorEngine\Driver\V3\GlobalWidget;
use WPOS\ElementorEngine\Driver\V3\Tree;
use WPOS\ElementorEngine\Driver\V3\Writer;
use WPOS\ElementorEngine\Driver\V4\V4Driver;
use WPOS\ElementorEngine\EngineError;
use WPOS\ElementorEngine\Limits;
use WPOS\ElementorEngine\Result;
use WPOS\ElementorEngine\Verify;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class ApplyExecutor
{
    public const DRIVER_V3 = 'v3';
    public const DRIVER_V4 = 'v4';

    /** set fields only a V4 node takes (contract el_apply: "V4 only"). */
    private const V4_ONLY_KEYS = ['style', 'style_mode', 'classes', 'interactions'];

    /** Draft steps (runDraftStep) besides 'adopt' and 'reset' (WriteOptions). */
    public const STEP_MARK = 'mark';
    public const STEP_COMMIT = 'commit';
    public const STEP_RESTORE = 'restore';

    /**
     * How to finish the last adopt/reset step: STEP_COMMIT runs `commit`,
     * STEP_RESTORE runs `restore` (Writer::holdStaleDraft, Writer::adoptBeforeElementor).
     *
     * @var array{commit:\Closure(): void,restore:\Closure(): void}|null
     */
    private ?array $draftHeld = null;

    /**
     * Test seams (all null by default, then the real component is used):
     * @param \Closure|null $write fn(DocumentRef, WriteOptions, callable $mutate): array, in place of Writer::write
     * @param \Closure|null $elements fn(DocumentRef): list, the current tree (DocumentResolver::elements)
     * @param \Closure|null $reresolve fn(DocumentRef): DocumentRef, the document after a save (DocumentResolver::resolve)
     * @param \Closure|null $baseHash fn(DocumentRef): string (DocumentResolver::baseHash)
     * @param \Closure|null $lock fn(int $postId, callable $fn): mixed (Mutex::withLock)
     * @param \Closure|null $containers fn(): bool, whether convert builds a container (Convert::containersActive)
     * @param \Closure|null $runId fn(): ?string, the undo run id (UndoRecorder::currentRunId)
     * @param \Closure|null $draftStep fn(string $step, DocumentRef $doc): void, a draft step on the acting user's
     *   autosave: 'adopt' (make it newer than the main post), 'reset' (hold it aside), 'commit' (delete the held
     *   autosave after a save), 'restore' (undo adopt/reset when nothing saved), 'mark' (step 6 after a V4 save)
     * @param GlobalWidget $globals reads a Pro global widget's template for `unlink`
     */
    public function __construct(
        private readonly DocumentResolver $documents = new DocumentResolver(),
        private readonly NodeVersions $versions = new NodeVersions(),
        private readonly Tree $tree = new Tree(),
        private readonly Writer $writer = new Writer(),
        private readonly V4Driver $v4 = new V4Driver(),
        private readonly Convert $convert = new Convert(),
        private readonly Mutex $mutex = new Mutex(),
        private readonly Verify $verifier = new Verify(),
        private readonly ?\Closure $write = null,
        private readonly ?\Closure $elements = null,
        private readonly ?\Closure $reresolve = null,
        private readonly ?\Closure $baseHash = null,
        private readonly ?\Closure $lock = null,
        private readonly ?\Closure $containers = null,
        private readonly ?\Closure $runId = null,
        private readonly ?\Closure $draftStep = null,
        private readonly GlobalWidget $globals = new GlobalWidget(),
    ) {
    }

    /**
     * @param list<array<string,mixed>> $ops validated ops (OpParser)
     * @return array<string,mixed> write_result
     *
     * @see spec/elementor-engine/03-operations.md §2
     */
    public function apply(DocumentRef $doc, array $ops, WriteOptions $opts): array
    {
        $ops = array_values($ops);
        if ($ops === []) {
            throw EngineError::invalidInput('ops is empty');
        }
        $converting = ($ops[0]['op'] ?? null) === 'convert';
        if (!$doc->isElementor && !$converting) {
            throw new EngineError(ErrorCodes::EL_NOT_ELEMENTOR, ['post_id' => $doc->postId]);
        }

        // A post that is already an Elementor document keeps its tree; convert is then a noop.
        $converted = $converting && !$doc->isElementor
            ? $this->convert->treeFromContent($doc, $this->containersOn())
            : null;
        $start = $converted ?? $this->currentTree($doc);

        $groups = $this->group($ops, $start);
        $this->precheck($groups, $opts);

        if (count($groups) === 1 && $groups[0]['driver'] === self::DRIVER_V3) {
            return $this->runV3($doc, $opts, $groups[0], $converted, null)['result'];
        }

        return $this->lockDoc($doc->postId, fn (): array => $this->runMixed($doc, $groups, $opts, $converted));
    }

    /**
     * Split ops into consecutive driver groups: [['driver' => 'v3'|'v4', 'ops' => [[i, op], ...]], ...].
     * Only a set on a V4 node is v4; V4 groups are split at Limits::V4_GROUP_OPS.
     *
     * A set target is looked up in $tree and in the nodes earlier add ops of
     * the batch insert with an explicit id (at any depth); a target found in
     * neither goes to the V3 writer, which answers el_element_not_found.
     *
     * @param list<array<string,mixed>> $ops
     * @param list<array<string,mixed>> $tree the current tree (to classify set targets)
     * @return list<array{driver:string,ops:list<array{0:int,1:array<string,mixed>}>}>
     */
    public function group(array $ops, array $tree): array
    {
        $known = [];
        self::index($tree, $known);
        $classes = [];

        $groups = [];
        foreach (array_values($ops) as $i => $op) {
            $kind = is_array($op) ? ($op['op'] ?? null) : null;
            $driver = self::DRIVER_V3;
            if ($kind === 'set' && is_string($op['id'] ?? null) && isset($known['i' . $op['id']])) {
                $key = 'i' . $op['id'];
                $classes[$key] ??= $this->versions->classify($known[$key]);
                if ($classes[$key] === 4) {
                    $driver = self::DRIVER_V4;
                }
            }
            if ($kind === 'add') {
                $nodes = array_key_exists('node', $op) ? [$op['node']] : (is_array($op['nodes'] ?? null) ? $op['nodes'] : []);
                self::index($nodes, $known);
            }

            $last = count($groups) - 1;
            $joins = $last >= 0 && $groups[$last]['driver'] === $driver
                && ($driver === self::DRIVER_V3 || count($groups[$last]['ops']) < Limits::V4_GROUP_OPS);
            if ($joins) {
                $groups[$last]['ops'][] = [$i, $op];
            } else {
                $groups[] = ['driver' => $driver, 'ops' => [[$i, $op]]];
            }
        }
        return $groups;
    }

    // ------------------------------------------------------------------
    // Pure helpers
    // ------------------------------------------------------------------

    /**
     * The V4 set ops of a group in the shape V4Driver::manageElements takes
     * (the el_apply set shape plus `i`).
     *
     * @param array{driver:string,ops:list<array{0:int,1:array<string,mixed>}>} $group
     * @return list<array<string,mixed>>
     */
    public static function v4SetOps(array $group): array
    {
        $out = [];
        foreach ($group['ops'] as [$i, $op]) {
            $out[] = ['i' => $i] + $op;
        }
        return $out;
    }

    /**
     * The id an op row reports before it ran (set/move/copy/remove: the target).
     *
     * @param array<string,mixed> $op
     */
    public static function targetId(array $op): ?string
    {
        return isset($op['id']) && is_string($op['id']) && $op['id'] !== '' ? $op['id'] : null;
    }

    // ------------------------------------------------------------------
    // Groups
    // ------------------------------------------------------------------

    /**
     * Refusals that need no Elementor call, for every group, before anything runs.
     *
     * @param list<array{driver:string,ops:list<array{0:int,1:array<string,mixed>}>}> $groups
     * @throws EngineError el_invalid_input
     */
    private function precheck(array $groups, WriteOptions $opts): void
    {
        foreach ($groups as $group) {
            if ($group['driver'] !== self::DRIVER_V4) {
                foreach ($group['ops'] as [$i, $op]) {
                    if (($op['op'] ?? null) === 'set') {
                        self::refuseV4OnlyKeys($i, $op);
                    }
                }
                continue;
            }
            if ($opts->live()) {
                [$i, $op] = $group['ops'][0];
                // 03 §4.2: Elementor always writes manage-elements results to the draft.
                throw EngineError::invalidInput(
                    "op {$i}: a set on V4 element {$op['id']} cannot target live (Elementor writes V4 sets to the draft); use target auto, then el_publish",
                    ['i' => $i, 'id' => $op['id']]
                );
            }
            // manage-elements' input schema (mode replace, empty update, shapes); 02 §2.
            V4Driver::manageElementsOperations(self::v4SetOps($group));
        }
    }

    /**
     * Groups in order (03 §2), under the document mutex.
     *
     * @param list<array{driver:string,ops:list<array{0:int,1:array<string,mixed>}>}> $groups
     * @param list<array<string,mixed>>|null $converted
     * @return array<string,mixed>
     */
    private function runMixed(DocumentRef $doc, array $groups, WriteOptions $opts, ?array $converted): array
    {
        $rows = [];
        $refs = [];
        $warnings = [];
        $runId = null;
        $savedAny = false;
        $draftResolved = false;
        $stopped = false;
        $current = $doc;
        $hash = $opts->baseHash;
        $draft = $opts->draft;
        $carry = null;

        foreach ($groups as $g => $group) {
            if ($stopped) {
                foreach ($group['ops'] as [$i, $op]) {
                    $rows[] = Result::op($i, (string) $op['op'], 'skipped', $group['driver'], self::targetId($op));
                }
                continue;
            }
            $gopts = new WriteOptions($hash, $opts->target, $draft, $opts->dryRun, false, $opts->dropUnknown, $opts->force);

            if ($group['driver'] === self::DRIVER_V3) {
                $failedRows = [];
                try {
                    $run = $this->runV3($current, $gopts, $group, $g === 0 ? $converted : null, $carry, $failedRows);
                } catch (EngineError $e) {
                    if (!$savedAny) {
                        throw $e;
                    }
                    array_push($rows, ...$failedRows);
                    $stopped = true;
                    continue;
                }
                $result = $run['result'];
                array_push($rows, ...array_values((array) ($result['ops'] ?? $run['rows'])));
                $refs = array_merge($refs, (array) ($result['refs'] ?? []));
                array_push($warnings, ...array_values((array) ($result['warnings'] ?? [])));
                $runId ??= isset($result['undo']['run_id']) ? (string) $result['undo']['run_id'] : null;
                if ($opts->dryRun) {
                    $carry = $run['tree'];
                } elseif (($result['outcome'] ?? null) === 'saved') {
                    $savedAny = true;
                    $current = $this->resolveAgain($current);
                    $hash = isset($result['base_hash']) ? (string) $result['base_hash'] : $this->hashOf($current);
                }
            } else {
                try {
                    $v4 = $this->runV4($current, $gopts, $group, !$savedAny && !$draftResolved);
                } catch (EngineError $e) {
                    if (!$savedAny) {
                        throw $e;
                    }
                    foreach ($group['ops'] as [$i, $op]) {
                        $rows[] = Result::failedOp($i, 'set', $e, self::DRIVER_V4, self::targetId($op));
                    }
                    $stopped = true;
                    continue;
                }
                array_push($warnings, ...$v4['warnings']);
                $draftResolved = $draftResolved || $v4['draftResolved'];
                if ($v4['saved'] === false && $v4['failed'] !== null && !$savedAny) {
                    // Every op of the first writing group failed: nothing is saved, so the call is refused.
                    throw $v4['failed'];
                }
                array_push($rows, ...$v4['rows']);
                if ($v4['saved']) {
                    $savedAny = true;
                }
                if ($v4['failed'] !== null) {
                    $stopped = true;
                }
                if ($v4['current'] !== null) {
                    $current = $v4['current'];
                }
                if ($v4['draftResolved'] && !$v4['saved']) {
                    // Adopt moves the source from live to draft: later groups compare against that.
                    $hash = $this->hashOf($current);
                }
                if ($v4['saved']) {
                    $current = $this->resolveAgain($current);
                    if ($current->editsInDraft() && $current->autosaveId !== null) {
                        // Step 6 for the draft manage-elements saved (01 §4.2, §4.3).
                        $this->runDraftStep(self::STEP_MARK, $current);
                        $current = $this->resolveAgain($current);
                    }
                    $hash = $this->hashOf($current);
                }
            }
            if ($savedAny || $draftResolved) {
                // The draft is ours (or live again) now; later groups must not adopt or reset it again.
                $draft = null;
            }
        }

        $verify = null;
        if ($opts->verify && !$opts->dryRun && $savedAny) {
            $verify = $this->verifier->verify($current);
            array_push($warnings, ...$this->verifier->warnings($verify));
        }
        $runId ??= $savedAny ? $this->currentRunId() : null;

        return Result::write(
            Result::outcomeOf($rows),
            $current->postId,
            $current->source,
            $this->hashOf($current),
            $rows,
            $refs,
            $warnings,
            $runId,
            $verify,
            $current->editUrl
        );
    }

    /**
     * One V3 group as one Writer::write.
     *
     * @param array{driver:string,ops:list<array{0:int,1:array<string,mixed>}>} $group
     * @param list<array<string,mixed>>|null $converted the converted tree when this group starts with a real convert
     * @param list<array<string,mixed>>|null $carry dry run: the tree the previous dry-run V3 group produced
     * @param list<array<string,mixed>> $failedRows set when the write refuses: the op rows a partial result shows for this group
     * @return array{result:array<string,mixed>,rows:list<array<string,mixed>>,tree:list<array<string,mixed>>}
     * @throws EngineError the writer's or an op's refusal (nothing of the group saved)
     */
    private function runV3(DocumentRef $doc, WriteOptions $opts, array $group, ?array $converted, ?array $carry, array &$failedRows = []): array
    {
        $state = ['failedAt' => null, 'rows' => [], 'tree' => []];
        $mutate = function (array $tree, array $settings) use ($doc, $opts, $group, $converted, $carry, &$state): array {
            return $this->mutate($doc, $opts, $group, $tree, $converted, $carry, $state);
        };

        // convert: Writer::saveAuto marks the post built with Elementor (the main post unless it is
        // edited in the draft, else only the autosave), so nothing is marked before the save.
        try {
            $result = $this->write !== null ? ($this->write)($doc, $opts, $mutate) : $this->writer->write($doc, $opts, $mutate);
        } catch (EngineError $e) {
            $failedRows = self::failedRows($group, $e, $state['failedAt']);
            throw $e;
        }
        return ['result' => $result, 'rows' => $state['rows'], 'tree' => $state['tree']];
    }

    /**
     * The in-memory edit of a V3 group (Writer's $mutate).
     *
     * @param array{driver:string,ops:list<array{0:int,1:array<string,mixed>}>} $group
     * @param list<array<string,mixed>> $tree the writer's current tree
     * @param list<array<string,mixed>>|null $converted
     * @param list<array<string,mixed>>|null $carry
     * @param array{failedAt:?int,rows:list<array<string,mixed>>,tree:list<array<string,mixed>>} $state
     * @return array<string,mixed>
     */
    private function mutate(DocumentRef $doc, WriteOptions $opts, array $group, array $tree, ?array $converted, ?array $carry, array &$state): array
    {
        $original = array_values($tree);
        $tree = $converted ?? $carry ?? $original;
        $done = $opts->dryRun ? 'dry_run' : 'saved';
        $rows = [];
        $refs = [];
        $state['failedAt'] = null;

        foreach ($group['ops'] as [$i, $op]) {
            $before = $tree;
            $id = self::targetId($op);
            $ref = null;
            try {
                switch ($op['op']) {
                    case 'convert':
                        $id = $converted !== null && isset($converted[0]['id']) ? (string) $converted[0]['id'] : null;
                        $rows[] = Result::op($i, 'convert', $converted !== null ? $done : 'noop', self::DRIVER_V3, $id);
                        continue 2;
                    case 'add':
                        $nodes = array_key_exists('node', $op) ? [$op['node']] : array_values((array) $op['nodes']);
                        try {
                            $r = $this->tree->insert($tree, $nodes, Placement::fromInput($op));
                        } catch (EngineError $e) {
                            // Types before nesting (02 §3.2, 03 §4.1): an unregistered type is el_unknown_type
                            // (el_v4_unavailable for a V4 type with V4 off), not the el_bad_nesting it causes.
                            if ($e->errorCode() === ErrorCodes::EL_BAD_NESTING) {
                                Writer::refuseTypeProblems($nodes, fn (string $el, ?string $w): bool => $this->versions->isRegistered($el, $w));
                            }
                            throw $e;
                        }
                        $tree = $r['tree'];
                        $refs = array_merge($refs, $r['refs']);
                        $id = $r['ids'][0] ?? null;
                        $ref = count($nodes) === 1 && is_array($nodes[0]) && is_string($nodes[0]['ref'] ?? null) ? $nodes[0]['ref'] : null;
                        break;
                    case 'set':
                        $tree = $this->setV3($doc, $tree, $i, $op);
                        break;
                    case 'move':
                        $tree = $this->tree->move($tree, (string) $op['id'], Placement::fromInput($op));
                        break;
                    case 'copy':
                        $r = $this->tree->copy($tree, (string) $op['id'], Placement::fromInput($op));
                        $tree = $r['tree'];
                        $id = $r['id'];
                        break;
                    case 'remove':
                        $tree = $this->tree->remove($tree, (string) $op['id']);
                        break;
                    case 'unlink':
                        [$tree, $id] = $this->unlink($doc, $tree, $i, (string) $op['id']);
                        break;
                    default:
                        throw EngineError::invalidInput("op {$i}: unknown op", ['i' => $i]);
                }
            } catch (EngineError $e) {
                $state['failedAt'] = $i;
                throw self::withPostId($e, $doc->postId);
            }
            $rows[] = Result::op($i, (string) $op['op'], $tree === $before ? 'noop' : $done, self::DRIVER_V3, $id, $ref);
        }

        $state['rows'] = $rows;
        $state['tree'] = $tree;
        return [
            'tree' => $tree,
            'settings' => null,
            'ops' => $rows,
            'refs' => $refs,
            'warnings' => [],
            'changed' => $converted !== null || $tree !== $original,
        ];
    }

    /**
     * set on a V3 (or unknown) node: Tree::setSettings; the V4-only fields are refused.
     *
     * @param list<array<string,mixed>> $tree
     * @param array<string,mixed> $op
     * @return list<array<string,mixed>>
     */
    private function setV3(DocumentRef $doc, array $tree, int $i, array $op): array
    {
        $id = (string) $op['id'];
        $node = $this->tree->find($tree, $id);
        if ($node === null) {
            throw new EngineError(ErrorCodes::EL_ELEMENT_NOT_FOUND, ['id' => $id, 'post_id' => $doc->postId]);
        }
        self::refuseV4OnlyKeys($i, $op);
        $templateId = GlobalWidget::templateIdOf($node);
        if ($templateId !== null) {
            // Pro renders the template's widget for an instance and its save puts the template's
            // settings back (widgets/global-widget.php:34-82, :117-125, Pro 4.3.2): a set would be a no-op.
            throw new EngineError(ErrorCodes::EL_GLOBAL_WIDGET, ['id' => $id, 'template_id' => $templateId, 'post_id' => $doc->postId, 'i' => $i]);
        }
        $settings = $op['settings'] ?? [];
        return $this->tree->setSettings($tree, $id, is_array($settings) ? $settings : (array) $settings, (string) ($op['mode'] ?? 'patch'));
    }

    /**
     * unlink (03 §2): Elementor Pro's "Unlink" of a global widget instance, as its editor does it
     * (GlobalWidget): a regular widget of the template's type with a copy of the template's settings
     * is created in the instance's place under a fresh id, and the instance is deleted.
     *
     * @param list<array<string,mixed>> $tree
     * @return array{0:list<array<string,mixed>>,1:string} the tree and the new widget's id
     * @throws EngineError el_element_not_found, el_invalid_input (not an instance), el_not_found / el_forbidden (template)
     */
    private function unlink(DocumentRef $doc, array $tree, int $i, string $id): array
    {
        $node = $this->tree->find($tree, $id);
        if ($node === null) {
            throw new EngineError(ErrorCodes::EL_ELEMENT_NOT_FOUND, ['id' => $id, 'post_id' => $doc->postId]);
        }
        if (GlobalWidget::templateIdOf($node) === null) {
            throw EngineError::invalidInput("op {$i}: {$id} is not a global widget instance (widgetType \"global\" with a templateID); only those can be unlinked", ['i' => $i, 'id' => $id]);
        }
        $widget = $this->globals->unlinked($node);
        // document/elements/create at the instance's index, then document/elements/delete (unlink.js).
        $r = $this->tree->insert($tree, [$widget], new Placement(false, null, null, $id));

        return [$this->tree->remove($r['tree'], $id), (string) $r['ids'][0]];
    }

    /**
     * style, style_mode, classes and interactions on a set the V3 writer runs (contract el_apply: "V4 only").
     *
     * @param array<string,mixed> $op
     * @throws EngineError el_invalid_input
     */
    private static function refuseV4OnlyKeys(int $i, array $op): void
    {
        // OpParser fills the contract default style_mode: patch into every set; only a
        // caller-chosen replace (or style itself) is a V4-only request.
        if (($op['style_mode'] ?? null) === 'patch') {
            unset($op['style_mode']);
        }
        $v4Only = array_values(array_intersect(self::V4_ONLY_KEYS, array_keys($op)));
        if ($v4Only !== []) {
            $id = (string) ($op['id'] ?? '');
            throw EngineError::invalidInput(
                "op {$i}: " . implode(', ', $v4Only) . " only apply to V4 elements; {$id} is not one (use settings)",
                ['i' => $i, 'id' => $id]
            );
        }
    }

    /**
     * One V4 group (manage-elements, 02 §2).
     *
     * @param array{driver:string,ops:list<array{0:int,1:array<string,mixed>}>} $group
     * @param bool $first nothing saved and no draft resolved yet: run the writer's steps 1-2 first
     * @return array{rows:list<array<string,mixed>>,warnings:list<array<string,mixed>>,saved:bool,failed:?EngineError,current:?DocumentRef,draftResolved:bool}
     * @throws EngineError a refusal before Elementor saved anything of this group
     */
    private function runV4(DocumentRef $doc, WriteOptions $opts, array $group, bool $first): array
    {
        $setOps = self::v4SetOps($group);
        $warnings = [];
        $current = null;
        $draftResolved = false;
        $dropped = [];

        if ($first) {
            $current = $this->prepareFirstV4($doc, $opts, $warnings, $draftResolved, $dropped);
            $doc = $current;
        } else {
            // 02 §3.4: unknown nodes are handled before any save. manage-elements re-saves the whole
            // tree through Document_Mutator::save_as_draft, and Document::save drops every element it
            // cannot instantiate (manage-elements-ability.php:263, document-mutation-save.php:22,
            // core/base/document.php save_elements, Elementor 4.3.5).
            $dropped = Writer::unknownNodes($this->currentTree($doc), $opts->dropUnknown, $this->versions)['dropped'];
        }

        if ($opts->dryRun) {
            // 03 §2: manage-elements has no dry run; precheck() already ran its input schema.
            $rows = [];
            foreach ($group['ops'] as [$i, $op]) {
                $rows[] = Result::op($i, 'set', 'dry_run', self::DRIVER_V4, self::targetId($op));
                $warnings[] = Result::warning(ErrorCodes::EL_DRY_RUN_SHALLOW, [], $i, self::targetId($op));
            }
            return ['rows' => $rows, 'warnings' => $warnings, 'saved' => false, 'failed' => null, 'current' => $current, 'draftResolved' => false];
        }

        // manage-elements saves the draft through Elementor; the live template stays put
        // (Writer::liveTemplateGuarded()).
        $manage = fn () => $this->v4->manageElements($doc, $setOps);
        try {
            $results = $doc->editsInDraft() ? Writer::liveTemplateGuarded($doc->postId, $manage) : $manage();
        } catch (\Throwable $e) {
            if ($draftResolved) {
                // A refusal saves nothing (03 §4.1): the stale draft is put back as it was.
                $this->runDraftStep(self::STEP_RESTORE, $doc);
            }
            throw $e;
        }

        $rows = [];
        $saved = false;
        $failed = null;
        $cssCleared = false;
        foreach ($group['ops'] as $n => [$i, $op]) {
            $r = $results[$n] ?? null;
            $id = self::targetId($op);
            if (!is_array($r)) {
                $e = new EngineError(ErrorCodes::EL_INTERNAL, ['reason' => 'manage-elements returned no row for op ' . $i]);
                $rows[] = Result::failedOp($i, 'set', $e, self::DRIVER_V4, $id);
                $failed ??= $e;
                continue;
            }
            if (!empty($r['ok'])) {
                $rows[] = Result::op($i, 'set', 'saved', self::DRIVER_V4, $id);
                $saved = true;
                $cssCleared = $cssCleared || !empty($r['site_css_cleared']);
                continue;
            }
            if (!empty($r['skipped']) || !isset($r['error']) || !$r['error'] instanceof EngineError) {
                $rows[] = Result::op($i, 'set', 'skipped', self::DRIVER_V4, $id);
                continue;
            }
            $rows[] = Result::failedOp($i, 'set', $r['error'], self::DRIVER_V4, $id);
            $failed ??= $r['error'];
        }
        if ($cssCleared) {
            // 03 §4.4 rule 4: Elementor 4.3.5 clears the site CSS after every manage-elements save (manage-elements-ability.php:272).
            $warnings[] = Result::warning(ErrorCodes::EL_SITE_CSS_CLEARED);
        }
        if ($saved && $dropped !== []) {
            // drop_unknown: Elementor's save dropped them (03 §4.3).
            $warnings[] = Result::warning(ErrorCodes::EL_UNKNOWN_DROPPED, ['ids' => $dropped]);
        }
        if ($draftResolved) {
            if ($saved) {
                if ($opts->draft === WriteOptions::DRAFT_RESET) {
                    // reset: the stale autosave held aside during the call goes now (Elementor saved a fresh copy of live).
                    $this->runDraftStep(self::STEP_COMMIT, $doc);
                }
            } else {
                // Nothing saved: the stale draft is put back as it was, so a refusal changes nothing (03 §4.1).
                $this->runDraftStep(self::STEP_RESTORE, $doc);
                $draftResolved = false;
                $current = $this->resolveAgain($doc);
            }
        }
        return ['rows' => $rows, 'warnings' => $warnings, 'saved' => $saved, 'failed' => $failed, 'current' => $current, 'draftResolved' => $draftResolved];
    }

    /**
     * The writer's steps 1-2 (01 §4.3, §5) for a V4 group that runs before
     * anything was saved: re-resolve under the mutex, refuse or resolve a
     * stale draft, check base_hash. Returns the document manage-elements
     * then writes to.
     *
     * The stale draft is resolved for real (not by a writer call that changes
     * nothing: Writer::locked saves nothing for an unchanged tree, so its
     * adopt/reset step would never run). Without it manage-elements would
     * read live and overwrite the stale autosave (adopt lost) via
     * Documents_Manager::get_doc_or_auto_save and Document::get_autosave( 0,
     * true ) (core/documents-manager.php:255-262, core/base/document.php:611-644,
     * Elementor 4.3.5).
     *
     * Unknown nodes of the tree manage-elements will re-save (the stale
     * autosave for adopt, live for reset, else the current source) are
     * refused (el_unknown_node) or, with drop_unknown, returned in $dropped,
     * before the draft step: a refusal must leave the draft as it is.
     *
     * The draft step is undone when the group then saves nothing (runV4,
     * STEP_RESTORE): adopt gets its old dates back; reset only holds the stale
     * autosave aside during the call and deletes it after a save (STEP_COMMIT).
     *
     * @param list<array<string,mixed>> $warnings
     * @param list<string> $dropped
     * @throws EngineError el_draft_stale, el_conflict, el_unknown_node
     */
    private function prepareFirstV4(DocumentRef $doc, WriteOptions $opts, array &$warnings, bool &$draftResolved, array &$dropped = []): DocumentRef
    {
        $fresh = $this->resolveAgain($doc);
        $stale = $fresh->staleDraft && $fresh->autosaveId !== null;
        if ($stale && $opts->draft === null) {
            throw new EngineError(ErrorCodes::EL_DRAFT_STALE, ['post_id' => $fresh->postId]);
        }
        // 01 §5: against the source the caller read (live while the draft is stale); the error carries the current hash.
        if ($opts->baseHash !== null && !$opts->force) {
            $now = $this->hashOf($fresh);
            if (!hash_equals($now, $opts->baseHash)) {
                throw new EngineError(ErrorCodes::EL_CONFLICT, [
                    'post_id' => $fresh->postId,
                    'base_hash' => $opts->baseHash,
                    'current_base_hash' => $now,
                ]);
            }
        }
        $adopt = $stale && $opts->draft === WriteOptions::DRAFT_ADOPT;
        // 02 §3.4, 03 §4.1: unknown nodes are handled before any save (and before the draft step).
        $saves = $adopt ? Writer::asDraft($fresh, (int) $fresh->autosaveId) : $fresh;
        $dropped = Writer::unknownNodes($this->currentTree($saves), $opts->dropUnknown, $this->versions)['dropped'];
        if ($fresh->editsInDraft() && !$fresh->draftIsOurs && ($fresh->hasDraft || $adopt)) {
            // 01 §4.2: manage-elements writes into this user's autosave the engine did not create.
            $warnings[] = Result::warning(ErrorCodes::EL_DRAFT_ADOPTED);
        }
        if (!$stale || $opts->dryRun) {
            return $fresh;
        }
        $this->runDraftStep($adopt ? WriteOptions::DRAFT_ADOPT : WriteOptions::DRAFT_RESET, $fresh);
        $draftResolved = true;
        return $this->resolveAgain($fresh);
    }
    /**
     * Op rows for a V3 group that did not save: the failing op failed, the
     * rest skipped; a refusal outside the ops (writer checks) fails all.
     *
     * @param array{driver:string,ops:list<array{0:int,1:array<string,mixed>}>} $group
     * @return list<array<string,mixed>>
     */
    private static function failedRows(array $group, EngineError $e, ?int $failedAt): array
    {
        $rows = [];
        foreach ($group['ops'] as [$i, $op]) {
            if ($failedAt === null || $failedAt === $i) {
                $rows[] = Result::failedOp($i, (string) $op['op'], $e, self::DRIVER_V3, self::targetId($op));
            } else {
                $rows[] = Result::op($i, (string) $op['op'], 'skipped', self::DRIVER_V3, self::targetId($op));
            }
        }
        return $rows;
    }

    /** Tree is pure and sets only `id` on el_element_not_found (WORKPLAN hand-off): add the post id. */
    private static function withPostId(EngineError $e, int $postId): EngineError
    {
        if ($e->errorCode() === ErrorCodes::EL_ELEMENT_NOT_FOUND && !isset($e->data()['post_id'])) {
            return new EngineError(ErrorCodes::EL_ELEMENT_NOT_FOUND, $e->data() + ['post_id' => $postId], null, $e);
        }
        return $e;
    }

    /**
     * Ids of nodes at any depth: 'i'.id => node.
     *
     * @param array<mixed> $nodes
     * @param array<string,array<string,mixed>> $known
     */
    private static function index(array $nodes, array &$known): void
    {
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            if (isset($node['id']) && is_string($node['id']) && $node['id'] !== '') {
                $known['i' . $node['id']] = $node;
            }
            if (isset($node['elements']) && is_array($node['elements'])) {
                self::index($node['elements'], $known);
            }
        }
    }

    // ------------------------------------------------------------------
    // WordPress / Elementor (behind the seams)
    // ------------------------------------------------------------------

    /** @return list<array<string,mixed>> */
    private function currentTree(DocumentRef $doc): array
    {
        return array_values($this->elements !== null ? (array) ($this->elements)($doc) : $this->documents->elements($doc));
    }

    private function resolveAgain(DocumentRef $doc): DocumentRef
    {
        if ($this->reresolve !== null) {
            return ($this->reresolve)($doc);
        }
        return $this->documents->resolve($doc->postId, DocumentResolver::INTENT_WRITE, 'auto', true);
    }

    private function hashOf(DocumentRef $doc): string
    {
        return $this->baseHash !== null ? (string) ($this->baseHash)($doc) : $this->documents->baseHash($doc);
    }

    /**
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function lockDoc(int $postId, callable $fn)
    {
        return $this->lock !== null ? ($this->lock)($postId, $fn) : $this->mutex->withLock($postId, $fn);
    }

    private function containersOn(): bool
    {
        return $this->containers !== null ? (bool) ($this->containers)() : Convert::containersActive();
    }

    private function currentRunId(): ?string
    {
        if ($this->runId !== null) {
            $id = ($this->runId)();
            return is_string($id) && $id !== '' ? $id : null;
        }
        return class_exists('\WPOS\Undo\UndoRecorder') ? \WPOS\Undo\UndoRecorder::currentRunId() : null;
    }

    /**
     * A draft step on the acting user's autosave of $doc (01 §4.2, §4.3), the
     * same steps Writer::locked and Writer::save run around a V3 save, through
     * the Writer's own code (so the undo ledger records the draft before each
     * change that fires no WordPress hook):
     * - adopt: Writer::adoptBeforeElementor (the autosave is made newer than
     *   the main post when it is not; Elementor's draft test is a strict `>` on
     *   post_modified_gmt, includes/utils.php get_post_autosave, Elementor
     *   3.0-4.3.5); restore gives it its old dates back;
     * - mark (after a V4 save): Writer::ensureNewer and `_wpos_el_draft`
     *   (update_metadata on the autosave id: update_post_meta would redirect to
     *   the parent, 04 §5);
     * - reset: Writer::holdStaleDraft holds the autosave aside, so the next
     *   save copies live into a fresh one (core/base/document.php:611-644
     *   get_autosave, Elementor 4.3.5); commit (after a save) deletes it
     *   through WordPress; restore (nothing saved) deletes an autosave
     *   Elementor created meanwhile and gives the held one its name back. The
     *   draft is then as it was (03 §4.1).
     */
    private function runDraftStep(string $step, DocumentRef $doc): void
    {
        if ($this->draftStep !== null) {
            ($this->draftStep)($step, $doc);
            return;
        }
        if ($step === self::STEP_COMMIT || $step === self::STEP_RESTORE) {
            $held = $this->draftHeld;
            $this->draftHeld = null;
            if ($held !== null) {
                ($step === self::STEP_COMMIT ? $held['commit'] : $held['restore'])();
            }
            return;
        }
        $autosaveId = (int) $doc->autosaveId;
        if ($autosaveId <= 0) {
            return;
        }
        if ($step === WriteOptions::DRAFT_RESET) {
            $this->draftHeld = $this->writer->holdStaleDraft($doc->postId, $autosaveId);
            return;
        }
        if ($step === WriteOptions::DRAFT_ADOPT) {
            $noop = static function (): void {
            };
            // Nothing to finish after a save; restore undoes the date change.
            $this->draftHeld = ['commit' => $noop, 'restore' => $this->writer->adoptBeforeElementor($autosaveId, $doc->postId)];
            return;
        }
        $this->writer->ensureNewer($autosaveId, $doc->postId);
        if ($step === self::STEP_MARK) {
            update_metadata('post', $autosaveId, DocumentResolver::DRAFT_META, Writer::draftMarker($this->currentRunId(), time()));
        }
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
