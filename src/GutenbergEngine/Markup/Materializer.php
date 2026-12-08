<?php
/**
 * Third-party static blocks: queue them for the editor runtime, accept the runtime's save() output,
 * track unmaterialized blocks (02 §5.4-§5.5). Also the `migrate` job kind for deprecated stored markup.
 *
 * Jobs (02 §5.4). A runtime job is `{job, url, expires_at, calls}` from Validate\EditorBridge, where `job`
 * signs (doc, base_hash, calls) and nothing is stored. So a result is accepted only when the calls can be
 * rebuilt from the document as it is now:
 *   - materialize: one call `{fn: "materialize", input: [{path, name, attrs, inner_count}]}` over the
 *     document's unmaterialized paths (`_wpos_gb_draft.unmaterialized`, in that order, the first
 *     EditorBridge::MAX_BLOCKS; the writer queues them after every write that leaves some), or over the one
 *     path being accepted;
 *   - migrate: one call `{fn: "migrate", input: <the document's stored content>}` (migrateJob()).
 * A job that verifies for neither is gb_conflict (02 §5.4: "else gb_conflict"); a stale job is one of those,
 * since base_hash is in the signature.
 *
 * accept() results (02 §1 path 4):
 *   - materialize: `html` is the block's own markup with `<!--wpos:inner-->` per inner block, as
 *     `wposGb.materialize` returns it. L0 rule 6 (Structural::markupProblem) runs on it here, and the block is
 *     handed back marked Writer::KEY_MAKE with all its attributes and that html, so the writer makes the
 *     delimiter (sourced attributes and defaults out, the JS attribute order) and checks it once more as it
 *     does caller markup. A made block is no longer in the writer's unmaterialized list. `html: ""` is the
 *     runtime's `save: "none"`: the block goes back marked Writer::MAKE_DYNAMIC and is stored as a void
 *     delimiter (the dynamic path, 02 §1 path 1), never as content; with inner blocks it is gb_markup_mismatch.
 *   - migrate: `html` is the whole block as the runtime re-serialized it (`serialize( parse( content ) )`,
 *     delimiter and inner blocks included). It must parse to exactly one block of the same type; L0
 *     (Validate\Structural::check) runs on the new subtree in place, and its bytes are kept as given (a
 *     normal write of kept markup; the writer's re-parse check still applies).
 *
 * Every accepted result is recorded for gb_status runtime.last_used_* (Validate\RuntimeHost::recordUse(), with
 * the door's RuntimeHost::via()).
 *
 * Owner: GB-MATERIALIZE. Spec: 02 §5.4-§5.5.
 *
 * @package WPOS\GutenbergEngine\Markup
 */

namespace WPOS\GutenbergEngine\Markup;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\Document\DocumentRef;
use WPOS\GutenbergEngine\Document\DocumentResolver;
use WPOS\GutenbergEngine\Document\Sources;
use WPOS\GutenbergEngine\EngineError;
use WPOS\GutenbergEngine\Tree\Rules;
use WPOS\GutenbergEngine\Tree\Tree;
use WPOS\GutenbergEngine\Validate\EditorBridge;
use WPOS\GutenbergEngine\Validate\RuntimeHost;
use WPOS\GutenbergEngine\Validate\Structural;
use WPOS\GutenbergEngine\Writer;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Materializer
{
    /** Runtime functions (common.json runtime_job calls[].fn, 02 §5.1). */
    public const FN_VALIDATE = 'validate';
    public const FN_MATERIALIZE = 'materialize';
    public const FN_MIGRATE = 'migrate';

    /** What a verified job was for (accept()). */
    public const KIND_MATERIALIZE = 'materialize';
    public const KIND_MIGRATE = 'migrate';

    private ?Sources $sources;
    private ?Rules $rules;

    /**
     * Test seams (null = the real component):
     * @param \Closure|null $job fn(string $doc, string $baseHash, array $calls): array (EditorBridge::job)
     * @param \Closure|null $verify fn(string $job, string $doc, string $baseHash, array $calls): bool (EditorBridge::verifyJob)
     * @param \Closure|null $content fn(DocumentRef): string, the stored content (Sources::content)
     * @param \Closure|null $marker fn(DocumentRef): array, the decoded `_wpos_gb_draft` of the source
     */
    public function __construct(
        private readonly ?\Closure $job = null,
        private readonly ?\Closure $verify = null,
        private readonly ?\Closure $content = null,
        private readonly ?\Closure $marker = null,
        ?Sources $sources = null,
        ?Rules $rules = null,
    ) {
        $this->sources = $sources;
        $this->rules = $rules;
    }

    /**
     * The runtime job (common.json runtime_job) for blocks the write left unmaterialized, or null when
     * none.
     *
     * @param list<string> $paths unmaterialized paths of $doc's stored content at $baseHash
     * @throws EngineError gb_runtime_unavailable when no job can be issued (no MCP key, runtime not served)
     */
    public function queue(DocumentRef $doc, string $baseHash, array $paths): ?array
    {
        // One job carries at most EditorBridge::MAX_BLOCKS blocks; the rest get the next write's job.
        $paths = array_slice(array_values(array_map('strval', $paths)), 0, EditorBridge::MAX_BLOCKS);
        if ($paths === []) {
            return null;
        }
        $tree = Tree::parse($this->contentOf($doc));
        $calls = self::materializeCalls($tree->blocks(), $paths);
        if ($calls === []) {
            return null;
        }
        return $this->issue($doc->doc, $baseHash, $calls);
    }

    /**
     * A `migrate` job for $doc's stored content at $baseHash (deprecated markup re-serialized by the runtime).
     *
     * @throws EngineError gb_runtime_unavailable
     */
    public function migrateJob(DocumentRef $doc, string $baseHash): array
    {
        return $this->issue($doc->doc, $baseHash, self::migrateCalls($this->contentOf($doc)));
    }

    /**
     * Accept a materialize result for $path when $job verifies against $baseHash (gb_conflict otherwise);
     * returns the parse_blocks()-shaped block.
     */
    public function accept(DocumentRef $doc, string $baseHash, string $job, string $path, string $html): array
    {
        $content = $this->contentOf($doc);
        $tree = Tree::parse($content);
        $block = Tree::blockAt($tree->blocks(), $path);
        $kind = $this->verifiedKind($doc, $baseHash, $job, $path, $tree, $content);
        if ($kind === null) {
            throw new EngineError(ErrorCodes::GB_CONFLICT, [
                'doc' => $doc->doc,
                'base_hash' => $baseHash,
                'path' => $path,
                'reason' => 'job',
                'message' => 'the job does not belong to this document at this base_hash: re-read and run the runtime job the last write returned',
            ]);
        }
        if ($block === null || ($block['blockName'] ?? null) === null) {
            throw new EngineError(ErrorCodes::GB_BLOCK_NOT_FOUND, ['doc' => $doc->doc, 'path' => $path]);
        }
        $name = Tree::nameOf($block);

        if ($kind === self::KIND_MIGRATE) {
            $migrated = $this->migrated($doc, $tree, $block, $path, $html);
            RuntimeHost::recordUse(RuntimeHost::via());
            return $migrated;
        }

        $attrs = Tree::attrsOf($block);
        $n = count(Tree::innerOf($block));
        if ($html === '') {
            // The runtime's `save: "none"` (P4-R 8: getSaveElement() is null): a dynamic block, stored as a void
            // delimiter (02 §1 path 1), not as empty content. There is no markup to read sourced attributes back
            // from, and the editor would not serialize inner blocks of such a save().
            if ($n > 0) {
                throw new EngineError(ErrorCodes::GB_MARKUP_MISMATCH, ['path' => $path, 'name' => $name, 'reason' => "materialized: save \"none\" (empty html) for a block with {$n} inner blocks"]);
            }
            $made = Writer::markChanged($block, $attrs, '');
            $made[Writer::KEY_MAKE][Writer::MAKE_DYNAMIC] = true;
            RuntimeHost::recordUse(RuntimeHost::via());
            return $made;
        }
        $problem = (new Structural($this->rules(), $doc))->markupProblem($name, $attrs, $html, $n);
        if ($problem !== null) {
            throw new EngineError(ErrorCodes::GB_MARKUP_MISMATCH, ['path' => $path, 'name' => $name, 'reason' => 'materialized: ' . $problem]);
        }
        RuntimeHost::recordUse(RuntimeHost::via());
        return Writer::markChanged($block, $attrs, $html);
    }

    // ------------------------------------------------------------------
    // Pure static helpers
    // ------------------------------------------------------------------

    /**
     * The materialize call for $paths of $blocks: `[{fn: materialize, input: [{path, name, attrs, inner_count}]}]`,
     * paths that hold no named block left out; [] when none is left.
     *
     * @param list<array<string,mixed>> $blocks parse_blocks() shape
     * @param list<string> $paths
     * @return list<array{fn:string,input:mixed}>
     */
    public static function materializeCalls(array $blocks, array $paths): array
    {
        // Parents before their inner blocks (document order). The runtime writes the results back in this order
        // in one gb_apply, and a `set {html}` on a container re-makes its inner blocks: a child set before its
        // parent would be unmaterialized again by the parent's set (the writer lists paths children first).
        $paths = array_values(array_map('strval', $paths));
        usort($paths, static function (string $a, string $b): int {
            $x = Tree::steps($a) ?? [];
            $y = Tree::steps($b) ?? [];
            for ($i = 0, $n = min(count($x), count($y)); $i < $n; $i++) {
                if ($x[$i] !== $y[$i]) {
                    return $x[$i] <=> $y[$i];
                }
            }
            return count($x) <=> count($y);
        });
        $input = [];
        foreach ($paths as $path) {
            $block = Tree::blockAt($blocks, (string) $path);
            if ($block === null || ($block['blockName'] ?? null) === null) {
                continue;
            }
            $input[] = [
                'path' => (string) $path,
                'name' => Tree::nameOf($block),
                // Unmaterialized blocks carry every attribute in the delimiter (02 §5.5), sourced ones included.
                'attrs' => (object) Tree::attrsOf($block),
                'inner_count' => count(Tree::innerOf($block)),
            ];
        }
        return $input === [] ? [] : [['fn' => self::FN_MATERIALIZE, 'input' => $input]];
    }

    /** @return list<array{fn:string,input:string}> */
    public static function migrateCalls(string $content): array
    {
        return [['fn' => self::FN_MIGRATE, 'input' => $content]];
    }

    /** @return list<array{fn:string,input:string}> */
    public static function validateCalls(string $content): array
    {
        return [['fn' => self::FN_VALIDATE, 'input' => $content]];
    }

    /**
     * The unmaterialized paths a draft marker lists (P3-W 64: `unmaterialized` holds paths).
     *
     * @param array<string,mixed> $marker
     * @return list<string>
     */
    public static function markerPaths(array $marker): array
    {
        $out = [];
        foreach ((array) ($marker['unmaterialized'] ?? []) as $p) {
            if (is_string($p) && Tree::steps($p) !== null) {
                $out[] = $p;
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------

    /**
     * Which job $job is for $doc at $baseHash: materialize (over the marker's paths, or $path alone), migrate,
     * or null.
     */
    private function verifiedKind(DocumentRef $doc, string $baseHash, string $job, string $path, Tree $tree, string $content): ?string
    {
        $listed = array_slice(self::markerPaths($this->markerOf($doc)), 0, EditorBridge::MAX_BLOCKS);
        $candidates = [];
        if (in_array($path, $listed, true)) {
            $candidates[] = $listed;
        }
        $candidates[] = [$path];
        foreach ($candidates as $paths) {
            $calls = self::materializeCalls($tree->blocks(), $paths);
            if ($calls !== [] && $this->verifies($job, $doc->doc, $baseHash, $calls)) {
                return self::KIND_MATERIALIZE;
            }
        }
        if ($this->verifies($job, $doc->doc, $baseHash, self::migrateCalls($content))) {
            return self::KIND_MIGRATE;
        }
        return null;
    }

    /** @param array<string,mixed> $block the block at $path */
    private function migrated(DocumentRef $doc, Tree $tree, array $block, string $path, string $html): array
    {
        $name = Tree::nameOf($block);
        $parsed = Tree::nodesOf(Tree::parse($html)->blocks());
        if (count($parsed) !== 1 || ($parsed[0]['blockName'] ?? null) !== $name) {
            throw new EngineError(ErrorCodes::GB_MARKUP_MISMATCH, ['path' => $path, 'name' => $name, 'reason' => 'migrated: the html must be exactly one serialized ' . $name . ' block']);
        }
        $new = $parsed[0];
        // L0 on the migrated subtree, in place (nesting is checked against its real parent).
        $blocks = self::replaced($tree->blocks(), $path, $new);
        $changed = [];
        foreach (Tree::preorder($blocks) as $e) {
            if ($e['path'] === $path || str_starts_with($e['path'], $path . '.')) {
                $changed[] = $e['path'];
            }
        }
        (new Structural($this->rules(), $doc))->check(Tree::derive($tree, $blocks), $changed, true);
        return $new;
    }

    /**
     * $blocks with the node at $path replaced (top-level gaps kept in place).
     *
     * @param list<array<string,mixed>> $blocks
     * @return list<array<string,mixed>>
     */
    private static function replaced(array $blocks, string $path, array $new): array
    {
        $steps = (array) Tree::steps($path);
        $walk = static function (array $list, array $steps, bool $top) use (&$walk, $new): array {
            $want = array_shift($steps);
            $i = 0;
            foreach ($list as $k => $b) {
                if (!is_array($b) || ($top && Tree::isGap($b))) {
                    continue;
                }
                if ($i === $want) {
                    if ($steps === []) {
                        $list[$k] = $new;
                    } else {
                        $b['innerBlocks'] = $walk(Tree::innerOf($b), $steps, false);
                        $list[$k] = $b;
                    }
                    break;
                }
                $i++;
            }
            return array_values($list);
        };
        return $walk($blocks, $steps, true);
    }

    /** @param list<array<string,mixed>> $calls */
    private function issue(string $doc, string $baseHash, array $calls): array
    {
        try {
            $job = $this->job !== null ? ($this->job)($doc, $baseHash, $calls) : (new EditorBridge())->job($doc, $baseHash, $calls);
        } catch (EngineError $e) {
            if ($e->isNotImplemented()) {
                throw EngineError::make(ErrorCodes::GB_RUNTIME_UNAVAILABLE, ['reason' => 'editor_runtime_not_built', 'doc' => $doc], 'The editor runtime cannot issue jobs on this site yet.');
            }
            throw $e;
        }
        return (array) $job;
    }

    /** @param list<array<string,mixed>> $calls */
    private function verifies(string $job, string $doc, string $baseHash, array $calls): bool
    {
        try {
            return $this->verify !== null
                ? (bool) ($this->verify)($job, $doc, $baseHash, $calls)
                : (new EditorBridge())->verifyJob($job, $doc, $baseHash, $calls);
        } catch (EngineError $e) {
            if ($e->isNotImplemented()) {
                throw EngineError::make(ErrorCodes::GB_RUNTIME_UNAVAILABLE, ['reason' => 'editor_runtime_not_built', 'doc' => $doc], 'The editor runtime cannot verify jobs on this site yet.');
            }
            throw $e;
        }
    }

    private function contentOf(DocumentRef $doc): string
    {
        return $this->content !== null ? (string) ($this->content)($doc) : ($this->sources ??= new Sources())->content($doc);
    }

    /** @return array<string,mixed> */
    private function markerOf(DocumentRef $doc): array
    {
        if ($this->marker !== null) {
            return (array) ($this->marker)($doc);
        }
        $target = $doc->targetId;
        if ($target === null || !function_exists('get_metadata')) {
            return [];
        }
        [$marker] = DocumentResolver::decodeMarker(get_metadata('post', (int) $target, DocumentResolver::DRAFT_META, true));
        return is_array($marker) ? $marker : [];
    }

    private function rules(): Rules
    {
        return $this->rules ??= new Rules();
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
