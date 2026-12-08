<?php
/**
 * Validates a gb_* tool input against its contract
 * (contracts/tools/<tool>.json input_schema) and the cross-field rules the
 * schemas cannot express (06 §3), and returns it normalised (defaults
 * applied).
 *
 * Refusals are gb_invalid_input with data {reason, errors[]}: reason is the
 * first problem in plain words, errors lists up to MAX_ERRORS {path, message}.
 *
 * Batch sizes are limits, not input errors (06 §6): the contract's maxItems on
 * the arrays in Limits::BATCH_FIELDS documents the default; Limits (with its
 * filters) enforces it as gb_too_large, so this parser skips that maxItems.
 *
 * Cross-field rules (06 §3 and the sections named):
 * - gb_push: exactly one of blocks, markup (03 §3.2); base_hash or force: true.
 * - gb_publish, gb_discard: items or site (04 §3, §4).
 * - gb_preview: exactly one of doc, path (04 §6).
 * - gb_validate: doc or content (03 §5).
 * - gb_theme: name, slug, activate only with create_child; no dry_run / skip_pending with status;
 *   no activate with dry_run (01 §9).
 * - gb_settings: at least one field besides doc and the flags (03 §10).
 * - gb_convert: html/markdown need content, classic/elementor need doc;
 *   into=same needs doc, into=doc needs target_doc (03 §9).
 * - gb_build: at most one of position, before, after; replace_children takes
 *   no before/after (03 §3.1).
 * - gb_apply insert/replace: exactly one of node, nodes; insert, move, copy,
 *   insert_pattern: at most one of position, before, after (03 §2).
 *
 * Op-level rules (GB-APPLY, 03 §2, 01 §3.4, 02 §2.1), for every node_input the call
 * carries (gb_apply nodes and wrappers, gb_build and gb_create tree content, gb_push blocks):
 * - `ref` is unique in the call (01 §3.4); `html` has either no `<!--wpos:inner-->` marker or
 *   exactly one per inner node (02 §2.1).
 * - set: at least one of attrs, html; `job` only with `html` (02 §5.4).
 * - wrap: `with` has no `inner` (03 §2.8).
 * - lock: at least one of lock, template_lock (03 §2.13).
 * - bind: no `args` when `source` is null (the binding is removed, 03 §2.12).
 * - insert_pattern: `pattern` is a registered name (namespace/slug) or `wp_block:<id>`; `synced`
 *   only with `wp_block:<id>`; `overrides` only with `synced` (03 §2.11).
 * - gb_build / gb_create content: `tree` takes an array of nodes, every other format a string;
 *   `css` only with `html` (03 §3.1).
 * - gb_create: fields per kind (03 §7): slug for templates and parts (required), area for parts,
 *   description for templates and parts, sync, categories and from for patterns (from and content
 *   exclusive, GB-PATTERNS-WRITE), seed and menu_id for
 *   navigation (menu_id required by and only with seed classic_menu; seed and content exclusive),
 *   post_type and template for posts; templates, parts and navigation take status draft or publish.
 *
 * Semantic checks that need the document (addresses, nesting, a parent that
 * is not the sibling's parent) belong to the executors.
 *
 * Owner after GB-FOUND: GB-APPLY (op-level rules it adds go in crossField()).
 *
 * @package WPOS\GutenbergEngine\Ops
 */

namespace WPOS\GutenbergEngine\Ops;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Contract\SchemaValidator;
use WPOS\GutenbergEngine\Contract\ToolContracts;
use WPOS\GutenbergEngine\EngineError;
use WPOS\GutenbergEngine\Limits;
use WPOS\GutenbergEngine\Tree\Tree;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class OpParser
{
    public const MAX_ERRORS = 10;

    /** gb_settings fields besides doc and the flags (03 §10). */
    private const SETTINGS_FIELDS = ['title', 'slug', 'excerpt', 'template', 'featured_image', 'meta', 'description', 'area', 'sync'];

    /**
     * @param array<string,mixed> $input decoded JSON (objects as arrays)
     * @return array<string,mixed> the input with defaults applied
     * @throws EngineError gb_invalid_input
     *
     * @see spec/gutenberg-engine/06-transport.md §3
     */
    public function parse(string $tool, array $input): array
    {
        $contract = ToolContracts::tool($tool);
        if ($contract === null) {
            throw EngineError::invalidInput("unknown operation \"{$tool}\"");
        }
        $skip = isset(Limits::BATCH_FIELDS[$tool]) ? [Limits::BATCH_FIELDS[$tool]] : [];
        [$value, $errors] = (new SchemaValidator(null, $skip))->validate($input, $contract['input_schema']);
        if ($errors !== []) {
            throw $this->refuse($errors);
        }

        $problems = $this->crossField($tool, $value);
        if ($problems !== []) {
            throw $this->refuse($problems);
        }
        return $value;
    }

    /**
     * The runtime rules the contract schemas cannot express (see class doc).
     *
     * @param array<string,mixed> $in a schema-valid input
     * @return list<array{path:string,message:string}>
     */
    public function crossField(string $tool, array $in): array
    {
        $p = [];
        $has = static fn (string $k): bool => array_key_exists($k, $in);
        switch ($tool) {
            case 'gb_push':
                if ($has('blocks') === $has('markup')) {
                    $p[] = ['path' => '(input)', 'message' => 'pass exactly one of blocks, markup'];
                }
                if (!isset($in['base_hash']) && empty($in['force'])) {
                    $p[] = ['path' => 'base_hash', 'message' => 'is required unless force is true (send the base_hash from gb_get view=full)'];
                }
                break;

            case 'gb_publish':
            case 'gb_discard':
                if (!$has('items') && !$has('site')) {
                    $p[] = ['path' => '(input)', 'message' => 'pass items (document references and/or "kit") or site'];
                }
                break;

            case 'gb_preview':
                if ($has('doc') === $has('path')) {
                    $p[] = ['path' => '(input)', 'message' => 'pass exactly one of doc, path'];
                }
                break;

            case 'gb_theme':
                $action = (string) ($in['action'] ?? '');
                foreach (['name', 'slug', 'activate'] as $k) {
                    if ($has($k) && $in[$k] !== false && $action !== 'create_child') {
                        $p[] = ['path' => $k, 'message' => 'is for action create_child only'];
                    }
                }
                if ($action === 'status' && (!empty($in['dry_run']) || !empty($in['skip_pending']))) {
                    $p[] = ['path' => '(input)', 'message' => 'status takes no dry_run or skip_pending'];
                }
                if (!empty($in['dry_run']) && !empty($in['activate'])) {
                    $p[] = ['path' => 'activate', 'message' => 'a dry run activates nothing; leave activate out'];
                }
                break;

            case 'gb_validate':
                if (!$has('doc') && !$has('content')) {
                    $p[] = ['path' => '(input)', 'message' => 'pass doc or content'];
                }
                break;

            case 'gb_settings':
                if (array_intersect(self::SETTINGS_FIELDS, array_keys($in)) === []) {
                    $p[] = ['path' => '(input)', 'message' => 'pass at least one of ' . implode(', ', self::SETTINGS_FIELDS)];
                }
                break;

            case 'gb_convert':
                $from = $in['from'] ?? null;
                if (in_array($from, ['html', 'markdown'], true) && !$has('content')) {
                    $p[] = ['path' => 'content', 'message' => "is required for from={$from}"];
                }
                if (in_array($from, ['classic', 'elementor'], true) && !$has('doc')) {
                    $p[] = ['path' => 'doc', 'message' => "is required for from={$from}"];
                }
                $into = $in['into'] ?? 'new';
                if ($into === 'same' && !$has('doc')) {
                    $p[] = ['path' => 'doc', 'message' => 'is required for into=same'];
                }
                if ($into === 'doc' && !$has('target_doc')) {
                    $p[] = ['path' => 'target_doc', 'message' => 'is required for into=doc'];
                }
                break;

            case 'gb_build':
                $this->placement($in, '', $p);
                if (($in['mode'] ?? 'append') === 'replace_children' && ($has('before') || $has('after'))) {
                    $p[] = ['path' => 'mode', 'message' => 'replace_children takes parent, not before/after'];
                }
                break;

            case 'gb_apply':
                $refs = [];
                foreach ($in['ops'] as $i => $op) {
                    $path = "ops[{$i}]";
                    $name = (string) ($op['op'] ?? '');
                    if (in_array($name, ['insert', 'replace'], true) && array_key_exists('node', $op) === array_key_exists('nodes', $op)) {
                        $p[] = ['path' => $path, 'message' => "{$name} needs exactly one of node, nodes"];
                    }
                    if (in_array($name, ['insert', 'move', 'copy', 'insert_pattern'], true)) {
                        $this->placement($op, $path, $p);
                    }
                    $this->opRules($name, $op, $path, $p, $refs);
                }
                break;
        }
        if ($tool === 'gb_push' && is_array($in['blocks'] ?? null)) {
            $refs = [];
            $this->nodes($in['blocks'], 'blocks', $p, $refs);
        }
        if ($tool === 'gb_build') {
            $refs = [];
            $this->content($in, '', $p, $refs);
        }
        if ($tool === 'gb_create') {
            $this->createRules($in, $p);
            if (is_array($in['content'] ?? null)) {
                $refs = [];
                $this->content($in['content'], 'content.', $p, $refs);
            }
        }
        return $p;
    }

    /** A registered pattern name (namespace/slug, WP_Block_Patterns_Registry) or a synced pattern reference. */
    public const PATTERN_REF = '~^(wp_block:[1-9][0-9]*|[a-z0-9][a-z0-9_-]*/[A-Za-z0-9_./-]+)$~';

    /**
     * The op-level rules of one gb_apply op (see class doc).
     *
     * @param array<string,mixed> $op
     * @param list<array{path:string,message:string}> $p
     * @param array<string,string> $refs ref => where it was first given
     */
    private function opRules(string $name, array $op, string $path, array &$p, array &$refs): void
    {
        $has = static fn (string $k): bool => array_key_exists($k, $op);
        switch ($name) {
            case 'insert':
            case 'replace':
                if (is_array($op['node'] ?? null)) {
                    $this->nodes([$op['node']], "{$path}.node", $p, $refs, true);
                }
                if (is_array($op['nodes'] ?? null)) {
                    $this->nodes($op['nodes'], "{$path}.nodes", $p, $refs);
                }
                break;
            case 'set':
                if (!$has('attrs') && !$has('html')) {
                    $p[] = ['path' => $path, 'message' => 'set needs attrs or html'];
                }
                if ($has('job') && !$has('html')) {
                    $p[] = ['path' => "{$path}.job", 'message' => 'job comes with the html of its materialize result'];
                }
                break;
            case 'wrap':
                if (is_array($op['with'] ?? null)) {
                    if (array_key_exists('inner', $op['with'])) {
                        $p[] = ['path' => "{$path}.with.inner", 'message' => 'the wrapper takes no inner blocks; the targets become its children'];
                    }
                    $this->nodes([$op['with']], "{$path}.with", $p, $refs, true);
                }
                break;
            case 'lock':
                if (!$has('lock') && !$has('template_lock')) {
                    $p[] = ['path' => $path, 'message' => 'lock needs lock or template_lock (null clears either)'];
                }
                break;
            case 'bind':
                if (($op['source'] ?? null) === null && $has('args')) {
                    $p[] = ['path' => "{$path}.args", 'message' => 'source null removes the binding and takes no args'];
                }
                break;
            case 'copy':
                if (is_string($op['ref'] ?? null)) {
                    $this->ref($op['ref'], "{$path}.ref", $p, $refs);
                }
                break;
            case 'insert_pattern':
                $pattern = (string) ($op['pattern'] ?? '');
                if (preg_match(self::PATTERN_REF, $pattern) !== 1) {
                    $p[] = ['path' => "{$path}.pattern", 'message' => 'is a registered pattern name (namespace/slug) or "wp_block:<id>"'];
                }
                $mode = $op['mode'] ?? 'copy';
                if ($mode === 'synced' && !str_starts_with($pattern, 'wp_block:')) {
                    $p[] = ['path' => "{$path}.mode", 'message' => 'synced needs a synced pattern, "wp_block:<id>"'];
                }
                if ($has('overrides') && $mode !== 'synced') {
                    $p[] = ['path' => "{$path}.overrides", 'message' => 'overrides apply to mode synced only'];
                }
                if (is_string($op['ref'] ?? null)) {
                    $this->ref($op['ref'], "{$path}.ref", $p, $refs);
                }
                break;
        }
    }

    /**
     * gb_build input or gb_create content: tree takes nodes, the other formats a string; css only with html.
     *
     * @param array<string,mixed> $in
     * @param list<array{path:string,message:string}> $p
     * @param array<string,string> $refs
     */
    private function content(array $in, string $prefix, array &$p, array &$refs): void
    {
        $format = (string) ($in['format'] ?? '');
        $content = $in['content'] ?? null;
        if ($format === 'tree' && !is_array($content)) {
            $p[] = ['path' => "{$prefix}content", 'message' => 'format tree takes an array of nodes'];
        }
        if ($format !== 'tree' && $format !== '' && !is_string($content)) {
            $p[] = ['path' => "{$prefix}content", 'message' => "format {$format} takes a string"];
        }
        if ($format === 'tree' && is_array($content) && $content === [] && $prefix === '') {
            $p[] = ['path' => "{$prefix}content", 'message' => 'needs at least one node'];
        }
        if (array_key_exists('css', $in) && $format !== 'html') {
            $p[] = ['path' => "{$prefix}css", 'message' => 'css comes with format html only'];
        }
        if ($format === 'tree' && is_array($content)) {
            $this->nodes($content, "{$prefix}content", $p, $refs);
        }
    }

    /**
     * node_input rules at every depth: unique refs, inner markers matching the inner nodes.
     *
     * @param list<mixed> $nodes
     * @param list<array{path:string,message:string}> $p
     * @param array<string,string> $refs
     */
    private function nodes(array $nodes, string $path, array &$p, array &$refs, bool $single = false): void
    {
        foreach (array_values($nodes) as $k => $node) {
            if (!is_array($node)) {
                continue;
            }
            $at = $single ? $path : "{$path}[{$k}]";
            if (is_string($node['ref'] ?? null)) {
                $this->ref($node['ref'], "{$at}.ref", $p, $refs);
            }
            $inner = is_array($node['inner'] ?? null) ? $node['inner'] : [];
            if (is_string($node['html'] ?? null)) {
                $markers = substr_count($node['html'], Tree::INNER_MARKER);
                if ($markers > 0 && $markers !== count($inner)) {
                    $p[] = ['path' => "{$at}.html", 'message' => sprintf('has %d %s markers for %d inner nodes', $markers, Tree::INNER_MARKER, count($inner))];
                }
            }
            if ($inner !== []) {
                $this->nodes($inner, "{$at}.inner", $p, $refs);
            }
        }
    }

    /**
     * @param list<array{path:string,message:string}> $p
     * @param array<string,string> $refs
     */
    private function ref(string $ref, string $path, array &$p, array &$refs): void
    {
        if (isset($refs[$ref])) {
            $p[] = ['path' => $path, 'message' => "ref \"{$ref}\" is already used at {$refs[$ref]}; refs are unique in a call"];
            return;
        }
        $refs[$ref] = $path;
    }

    /**
     * gb_create fields per kind (03 §7).
     *
     * @param array<string,mixed> $in
     * @param list<array{path:string,message:string}> $p
     */
    private function createRules(array $in, array &$p): void
    {
        $kind = (string) ($in['kind'] ?? '');
        $has = static fn (string $k): bool => array_key_exists($k, $in);
        $only = [
            'post_type' => ['post'],
            'template' => ['post'],
            'area' => ['template_part'],
            'description' => ['template', 'template_part'],
            'sync' => ['pattern'],
            'categories' => ['pattern'],
            'from' => ['pattern'],
            'seed' => ['navigation'],
            'menu_id' => ['navigation'],
        ];
        foreach ($only as $field => $kinds) {
            // Defaults (post_type page, sync synced, seed none) are applied by the schema; only a value the caller set matters.
            if (!$has($field) || in_array($kind, $kinds, true)) {
                continue;
            }
            if (($field === 'post_type' && $in[$field] === 'page') || ($field === 'sync' && $in[$field] === 'synced') || ($field === 'seed' && $in[$field] === 'none')) {
                continue;
            }
            $p[] = ['path' => $field, 'message' => "applies to kind " . implode(', ', $kinds) . ", not {$kind}"];
        }
        if ($has('from') && $has('content')) {
            $p[] = ['path' => 'from', 'message' => 'pass content or from, not both'];
        }
        if (in_array($kind, ['template', 'template_part'], true) && !$has('slug')) {
            $p[] = ['path' => 'slug', 'message' => "is required for kind {$kind}"];
        }
        if (in_array($kind, ['template', 'template_part', 'navigation'], true) && !in_array($in['status'] ?? 'draft', ['draft', 'publish'], true)) {
            $p[] = ['path' => 'status', 'message' => "kind {$kind} takes draft or publish"];
        }
        if ($kind === 'navigation') {
            $seed = $in['seed'] ?? 'none';
            if ($seed === 'classic_menu' && !$has('menu_id')) {
                $p[] = ['path' => 'menu_id', 'message' => 'is required for seed classic_menu'];
            }
            if ($seed !== 'classic_menu' && $has('menu_id')) {
                $p[] = ['path' => 'menu_id', 'message' => 'comes with seed classic_menu only'];
            }
            if ($seed !== 'none' && $has('content')) {
                $p[] = ['path' => 'content', 'message' => "pass content or seed {$seed}, not both"];
            }
        }
    }

    /**
     * @param array<string,mixed> $in
     * @param list<array{path:string,message:string}> $p
     */
    private function placement(array $in, string $path, array &$p): void
    {
        $given = array_values(array_filter(['position', 'before', 'after'], static fn (string $k): bool => array_key_exists($k, $in)));
        if (count($given) > 1) {
            $p[] = ['path' => $path === '' ? '(input)' : $path, 'message' => 'use only one of position, before, after (got ' . implode(', ', $given) . ')'];
        }
    }

    /** @param list<array{path:string,message:string}> $errors */
    private function refuse(array $errors): EngineError
    {
        $first = $errors[0];
        $reason = ($first['path'] === '(input)' ? '' : $first['path'] . ' ') . $first['message'];
        if (count($errors) > 1) {
            $reason .= sprintf(' (and %d more)', count($errors) - 1);
        }
        return EngineError::invalidInput($reason, ['errors' => array_slice($errors, 0, self::MAX_ERRORS)]);
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
