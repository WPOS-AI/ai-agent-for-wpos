<?php
/**
 * gb_validate: L0-L2 on a document or arbitrary markup, without writing; records editor verdicts sent
 * back with job + results (03 §5, 02 §5.4).
 *
 * - L0 (03 §5.1) always: Validate\Structural over every block, every problem reported (not only the first,
 *   03 §5.1 last paragraph): the whole tree is checked, and when it refuses, each block alone. `content` is
 *   checked as if pushed to an empty post document (unknown types gb_unknown_type, core/html and
 *   core/freeform gb_html_not_allowed); a document's existing unknown blocks are kept bytes (a gb_unknown_block
 *   warning, 01 §4) and its html blocks are not problems. Then the re-parse check: serialize( parse() ) must
 *   parse back to the same tree (gb_reparse_mismatch). Kses prediction (rule 8) is the writer's and is not run.
 * - L1 is reported, not run (it is CI's, 03 §5 table): `n/a` when no block has static markup, `proven` when
 *   every static block has a PHP generator whose fingerprint is proven (BlockRegistry generator_proven, filter
 *   wpos_gb_generator_proven as the writer uses it), else `unproven` (those blocks rely on caller, materialized
 *   or kept markup, which only L2 checks). Unmaterialized blocks (`_wpos_gb_draft.unmaterialized`) are L1
 *   problems gb_unmaterialized.
 * - L2 (02 §5.4):
 *   - `mode: "editor"` without `job`: a runtime job `[{fn: validate, input: <content>}]` signed for
 *     (doc, base_hash) is returned as `runtime`, `levels.l2: "pending"`, `valid: null`. No job can be issued:
 *     gb_runtime_unavailable (the error).
 *   - `job` + `results`: the job must verify for the content as it is now (else gb_invalid_input
 *     `{reason: "job"}`, which is also what a stale job gets: base_hash is in the signature). Each result's
 *     path must be a block of the content (gb_invalid_input `{reason: "results"}`). Invalid blocks are L2
 *     problems gb_invalid_block; valid-only-through-a-deprecation ones warn gb_deprecated, and a `migrate` job
 *     for the document is returned as `runtime` when one can be issued. For a document the verdict is stored
 *     (VERDICT_TTL) in the transient Publish reads: Publish::VERDICT_PREFIX . md5( doc | base_hash ) =
 *     `{base_hash, job, at, invalid: [paths], deprecated: [paths], results: [{path, name, valid, deprecated}]}`.
 *   - otherwise `skipped`, or the stored verdict for the document's current base_hash (`pass` / `fail`).
 *   Markup (`content`) is signed as doc CONTENT_DOC with base_hash = the first 16 hex of sha256( content ); its
 *   verdict is reported, not stored.
 * - `valid`: null while L2 is pending, else no problem at any level.
 *
 * Owner: GB-VALIDATE. Spec: 03 §5, 02 §5.4.
 *
 * @package WPOS\GutenbergEngine\Ops
 */

namespace WPOS\GutenbergEngine\Ops;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Catalog\BlockRegistry;
use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\Document\DocumentRef;
use WPOS\GutenbergEngine\Document\DocumentResolver;
use WPOS\GutenbergEngine\Document\Sources;
use WPOS\GutenbergEngine\EngineError;
use WPOS\GutenbergEngine\Markup\CoreSave;
use WPOS\GutenbergEngine\Markup\Materializer;
use WPOS\GutenbergEngine\Publish;
use WPOS\GutenbergEngine\Result;
use WPOS\GutenbergEngine\Tree\Rules;
use WPOS\GutenbergEngine\Tree\Tree;
use WPOS\GutenbergEngine\Validate\EditorBridge;
use WPOS\GutenbergEngine\Validate\RuntimeHost;
use WPOS\GutenbergEngine\Validate\Structural;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Validate
{
    /** The `doc` a job for arbitrary markup is signed with. */
    public const CONTENT_DOC = 'content';

    /** 02 §5.4: the verdict transient lives 24 h. */
    public const VERDICT_TTL = 86400;

    private ?Sources $sources;
    private ?Rules $rules;
    private ?BlockRegistry $registry;

    /**
     * Test seams (null = the real component):
     * @param \Closure|null $job fn(string $doc, string $baseHash, array $calls): array (EditorBridge::job)
     * @param \Closure|null $verify fn(string $job, string $doc, string $baseHash, array $calls): bool (EditorBridge::verifyJob)
     */
    public function __construct(
        private readonly ?\Closure $job = null,
        private readonly ?\Closure $verify = null,
        ?Sources $sources = null,
        ?Rules $rules = null,
        ?BlockRegistry $registry = null,
    ) {
        $this->sources = $sources;
        $this->rules = $rules;
        $this->registry = $registry;
    }

    /**
     * The gb_validate result. $doc is null when $in has content instead.
     */
    public function validate(?DocumentRef $doc, array $in): array
    {
        $job = isset($in['job']) ? (string) $in['job'] : null;
        $results = isset($in['results']) && is_array($in['results']) ? array_values($in['results']) : null;
        if (($job === null) !== ($results === null)) {
            throw EngineError::make(ErrorCodes::GB_INVALID_INPUT, ['reason' => 'job'], 'job and results are sent together (the results of that runtime job).');
        }
        $mode = (string) ($in['mode'] ?? 'structure');

        if ($doc !== null) {
            $sources = $this->sources ??= new Sources();
            $content = $sources->content($doc);
            $baseHash = $sources->baseHash($doc);
            $signAs = $doc->doc;
            $marker = self::markerOf($doc);
        } else {
            if (!isset($in['content']) || !is_string($in['content'])) {
                throw EngineError::invalidInput('pass doc or content');
            }
            $content = $in['content'];
            $baseHash = self::contentHash($content);
            $signAs = self::CONTENT_DOC;
            $marker = [];
        }

        $tree = Tree::parse($content);
        $problems = [];
        $warnings = [];
        [$l0, $w0] = $this->l0($tree, $doc);
        $problems = array_merge($problems, $l0);
        $warnings = array_merge($warnings, $w0);
        [$l1Level, $l1] = $this->l1($tree, $marker);
        $problems = array_merge($problems, $l1);

        $runtime = null;
        if ($job !== null) {
            if (!$this->verifies($job, $signAs, $baseHash, Materializer::validateCalls($content))) {
                throw EngineError::make(ErrorCodes::GB_INVALID_INPUT, ['reason' => 'job', 'base_hash' => $baseHash], 'The job does not belong to this content at this base_hash: run gb_validate mode "editor" again and send the new job\'s results.');
            }
            $verdict = self::verdictOf($tree, (array) $results);
            // An accepted runtime result (gb_status runtime.last_used_*).
            RuntimeHost::recordUse(RuntimeHost::via());
            foreach ($verdict['problems'] as $p) {
                $problems[] = $p;
            }
            foreach ($verdict['deprecated'] as $path) {
                $warnings[] = Result::blockWarning(ErrorCodes::GB_DEPRECATED, ['name' => $verdict['names'][$path] ?? null, 'fix' => 'run the runtime migrate job, then send each block back with gb_apply set {html, job}'], null, $path, null, $doc?->doc);
            }
            $l2 = $verdict['invalid'] === [] ? 'pass' : 'fail';
            if ($doc !== null) {
                self::store($doc->doc, $baseHash, $job, $verdict);
                if ($verdict['deprecated'] !== [] || $verdict['invalid'] !== []) {
                    $runtime = $this->optionalJob(fn (): array => $this->issue($doc->doc, $baseHash, Materializer::migrateCalls($content)));
                }
            }
        } elseif ($mode === 'editor') {
            $runtime = $this->issue($signAs, $baseHash, Materializer::validateCalls($content));
            $l2 = 'pending';
        } else {
            $l2 = 'skipped';
            if ($doc !== null) {
                [$has, $invalid] = Publish::verdict(self::stored($doc->doc, $baseHash), $baseHash);
                if ($has) {
                    $l2 = $invalid > 0 ? 'fail' : 'pass';
                }
            }
        }

        $counts = $tree->counts();
        $counts['unmaterialized'] = count(Materializer::markerPaths($marker));
        $out = [
            'valid' => $l2 === 'pending' ? null : $problems === [] && $l2 !== 'fail',
            'levels' => ['l0' => $l0 === [] ? 'pass' : 'fail', 'l1' => $l1Level, 'l2' => $l2],
            'problems' => $problems,
            'counts' => $counts,
            'warnings' => $warnings,
        ];
        if ($doc !== null) {
            $out['base_hash'] = $baseHash;
        }
        if ($runtime !== null) {
            $out['runtime'] = $runtime;
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Pure static helpers
    // ------------------------------------------------------------------

    /** The base_hash a job for arbitrary markup is signed with. */
    public static function contentHash(string $content): string
    {
        return substr(hash('sha256', $content), 0, 16);
    }

    /** The verdict transient's name (the one Publish reads). */
    public static function verdictKey(string $doc, string $baseHash): string
    {
        return Publish::VERDICT_PREFIX . md5($doc . '|' . $baseHash);
    }

    /**
     * The L2 verdict of runtime $results over $tree: problems, invalid and deprecated paths, names per path.
     * A result whose path is not a block of $tree is gb_invalid_input {reason: "results"}.
     *
     * @param list<array<string,mixed>> $results gb_validate results
     * @return array{problems:list<array<string,mixed>>,invalid:list<string>,deprecated:list<string>,names:array<string,string>,results:list<array<string,mixed>>}
     */
    public static function verdictOf(Tree $tree, array $results): array
    {
        $names = [];
        foreach (Tree::preorder($tree->blocks()) as $e) {
            $names[$e['path']] = Tree::nameOf($e['block']);
        }
        $out = ['problems' => [], 'invalid' => [], 'deprecated' => [], 'names' => [], 'results' => []];
        foreach ($results as $r) {
            $path = (string) ($r['path'] ?? '');
            if (!isset($names[$path])) {
                throw EngineError::make(ErrorCodes::GB_INVALID_INPUT, ['reason' => 'results', 'path' => $path], "Result path {$path} is not a block of this content.");
            }
            $name = $names[$path];
            if (isset($r['name']) && is_string($r['name']) && $r['name'] !== $name) {
                throw EngineError::make(ErrorCodes::GB_INVALID_INPUT, ['reason' => 'results', 'path' => $path], "Result {$path} names {$r['name']}; the block there is {$name}.");
            }
            $valid = ($r['valid'] ?? false) === true;
            $deprecated = ($r['deprecated'] ?? false) === true;
            $out['names'][$path] = $name;
            $out['results'][] = ['path' => $path, 'name' => $name, 'valid' => $valid, 'deprecated' => $deprecated];
            if (!$valid) {
                $out['invalid'][] = $path;
                $issues = array_values(array_filter((array) ($r['issues'] ?? []), 'is_string'));
                $out['problems'][] = [
                    'level' => 'l2',
                    'code' => ErrorCodes::GB_INVALID_BLOCK,
                    'path' => $path,
                    'name' => $name,
                    'message' => $issues === [] ? 'the block editor finds this block invalid' : implode('; ', $issues),
                ];
            } elseif ($deprecated) {
                $out['deprecated'][] = $path;
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------

    /**
     * L0: every problem (03 §5.1), and warnings.
     *
     * @return array{0:list<array<string,mixed>>,1:list<array<string,mixed>>}
     */
    private function l0(Tree $tree, ?DocumentRef $doc): array
    {
        $structural = new Structural($this->rules(), $doc);
        $entries = Tree::preorder($tree->blocks());
        $warnings = [];
        $unknown = [];
        $skip = [];
        $paths = [];
        foreach ($entries as $e) {
            foreach ($skip as $s) {
                if (str_starts_with($e['path'], $s . '.')) {
                    continue 2;
                }
            }
            if ($doc !== null && ($e['block']['blockName'] ?? null) !== null && Tree::isUnknown($tree, $e['block'])) {
                // 01 §4: a document's unknown blocks are kept byte for byte, subtree included.
                $unknown[Tree::nameOf($e['block'])] = true;
                $skip[] = $e['path'];
                continue;
            }
            $paths[$e['path']] = $e;
        }
        if ($unknown !== []) {
            $names = array_keys($unknown);
            sort($names, SORT_STRING);
            $warnings[] = Result::blockWarning(ErrorCodes::GB_UNKNOWN_BLOCK, ['names' => $names], null, null, null, $doc?->doc);
        }
        $allowHtml = $doc !== null;
        $problems = [];
        try {
            $warnings = array_merge($warnings, $structural->check($tree, array_map('strval', array_keys($paths)), $allowHtml));
        } catch (EngineError $whole) {
            // Report every problem: each block alone.
            foreach ($paths as $path => $e) {
                try {
                    $warnings = array_merge($warnings, $structural->check($tree, [(string) $path], $allowHtml));
                } catch (EngineError $err) {
                    $problems[] = self::problem('l0', $err, (string) $path, Tree::nameOf($e['block']));
                }
            }
            if ($problems === []) {
                $problems[] = self::problem('l0', $whole, null, null);
            }
        }

        // Rule 9 (safety floor rule 2): serialize() of the parse must parse back to the same tree.
        try {
            $again = Tree::parse($tree->serialize())->blocks();
            $reason = Structural::reparseProblem($tree->blocks(), $again);
            if ($reason !== null) {
                $problems[] = ['level' => 'l0', 'code' => ErrorCodes::GB_REPARSE_MISMATCH, 'message' => $reason];
            }
        } catch (EngineError $err) {
            $problems[] = self::problem('l0', $err, null, null);
        }
        return [$problems, $warnings];
    }

    /**
     * L1 as reported (03 §5 table): [level, problems].
     *
     * @param array<string,mixed> $marker
     * @return array{0:string,1:list<array<string,mixed>>}
     */
    private function l1(Tree $tree, array $marker): array
    {
        $static = 0;
        $unproven = 0;
        $facts = [];
        foreach (Tree::preorder($tree->blocks()) as $e) {
            $name = $e['block']['blockName'] ?? null;
            if ($name === null || $name === Tree::FREEFORM) {
                continue;
            }
            $name = (string) $name;
            $f = $facts[$name] ??= $this->facts($name);
            if ($f === false) {
                continue; // unknown type: kept bytes, nothing to prove
            }
            $fingerprint = is_array($f) ? ($f['fingerprint'] ?? null) : null;
            $save = CoreSave::save($name, is_string($fingerprint) ? $fingerprint : null);
            if ($save === CoreSave::NONE || $save === CoreSave::INNER_ONLY || (is_array($f) && in_array($f['save'] ?? null, ['none', 'inner_only'], true))) {
                continue; // dynamic (02 §1 path 1)
            }
            $static++;
            if (!$this->proven($name, $f)) {
                $unproven++;
            }
        }
        $problems = [];
        foreach (Materializer::markerPaths($marker) as $path) {
            $block = Tree::blockAt($tree->blocks(), $path);
            $problems[] = [
                'level' => 'l1',
                'code' => ErrorCodes::GB_UNMATERIALIZED,
                'path' => $path,
                'name' => $block !== null ? Tree::nameOf($block) : '',
                'message' => 'stored without its markup: run the runtime job the last write returned (02 §5.5)',
            ];
        }
        $level = $static === 0 ? 'n/a' : ($unproven === 0 ? 'proven' : 'unproven');
        return [$level, $problems];
    }

    /** @return array<string,mixed>|false|null catalogue facts; false for an unregistered type; null without a registry */
    private function facts(string $name)
    {
        if (!class_exists('\WP_Block_Type_Registry')) {
            return null;
        }
        if (!\WP_Block_Type_Registry::get_instance()->is_registered($name)) {
            return false;
        }
        try {
            return ($this->registry ??= new BlockRegistry())->type($name);
        } catch (EngineError $e) {
            return null;
        }
    }

    /** A proven generator covers $name (the writer's rule: generator_proven, filter wpos_gb_generator_proven). */
    private function proven(string $name, $facts): bool
    {
        if (!in_array($name, BlockRegistry::generatorBlocks(), true)) {
            return false;
        }
        $proven = is_array($facts) && !empty($facts['generator_proven']);
        return function_exists('apply_filters')
            ? (bool) apply_filters('wpos_gb_generator_proven', $proven, $name, is_array($facts) ? ($facts['fingerprint'] ?? null) : null)
            : $proven;
    }

    /** @param list<array<string,mixed>> $calls */
    private function issue(string $doc, string $baseHash, array $calls): array
    {
        try {
            return (array) ($this->job !== null ? ($this->job)($doc, $baseHash, $calls) : (new EditorBridge())->job($doc, $baseHash, $calls));
        } catch (EngineError $e) {
            if ($e->isNotImplemented()) {
                throw EngineError::make(ErrorCodes::GB_RUNTIME_UNAVAILABLE, ['reason' => 'editor_runtime_not_built', 'doc' => $doc], 'The editor runtime is not available on this site yet, so mode "editor" cannot run. mode "structure" works.');
            }
            throw $e;
        }
    }

    /** A job when one can be issued, else null (gb_runtime_unavailable is not an error here). */
    private function optionalJob(callable $fn): ?array
    {
        try {
            return $fn();
        } catch (EngineError $e) {
            if ($e->errorCode() === ErrorCodes::GB_RUNTIME_UNAVAILABLE) {
                return null;
            }
            throw $e;
        }
    }

    /** @param list<array<string,mixed>> $calls */
    private function verifies(string $job, string $doc, string $baseHash, array $calls): bool
    {
        try {
            return $this->verify !== null ? (bool) ($this->verify)($job, $doc, $baseHash, $calls) : (new EditorBridge())->verifyJob($job, $doc, $baseHash, $calls);
        } catch (EngineError $e) {
            if ($e->isNotImplemented()) {
                throw EngineError::make(ErrorCodes::GB_RUNTIME_UNAVAILABLE, ['reason' => 'editor_runtime_not_built', 'doc' => $doc], 'The editor runtime is not available on this site yet, so its results cannot be checked.');
            }
            throw $e;
        }
    }

    /** @param array<string,mixed> $verdict verdictOf() */
    private static function store(string $doc, string $baseHash, string $job, array $verdict): void
    {
        if (!function_exists('set_transient')) {
            return;
        }
        set_transient(self::verdictKey($doc, $baseHash), [
            'base_hash' => $baseHash,
            'job' => $job,
            'at' => time(),
            'invalid' => $verdict['invalid'],
            'deprecated' => $verdict['deprecated'],
            'results' => $verdict['results'],
        ], self::VERDICT_TTL);
    }

    /** @return mixed the stored verdict, false when none */
    private static function stored(string $doc, string $baseHash)
    {
        return function_exists('get_transient') ? get_transient(self::verdictKey($doc, $baseHash)) : false;
    }

    /** @return array<string,mixed> */
    private static function markerOf(DocumentRef $doc): array
    {
        if ($doc->source === DocumentRef::SOURCE_LIVE || $doc->targetId === null || !function_exists('get_metadata')) {
            return [];
        }
        [$marker] = DocumentResolver::decodeMarker(get_metadata('post', (int) $doc->targetId, DocumentResolver::DRAFT_META, true));
        return is_array($marker) ? $marker : [];
    }

    /** @return array<string,mixed> */
    private static function problem(string $level, EngineError $e, ?string $path, ?string $name): array
    {
        $data = $e->data();
        $p = ['level' => $level, 'code' => $e->errorCode()];
        $path = $path ?? (isset($data['path']) ? (string) $data['path'] : null);
        if ($path !== null) {
            $p['path'] = $path;
        }
        $name = $name ?? (isset($data['name']) ? (string) $data['name'] : null);
        if ($name !== null && $name !== '') {
            $p['name'] = $name;
        }
        $p['message'] = $e->getMessage();
        return $p;
    }

    private function rules(): Rules
    {
        return $this->rules ??= new Rules();
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
