<?php
/**
 * gb_build: insert content from a tree, markup, GBX, HTML or Markdown (03 §3.1).
 *
 * - The content becomes node_input nodes (contentNodes()): `tree` as given; `markup` parsed with
 *   parse_blocks() (Tree::parse), each block taken as caller markup (its delimiter attributes and its
 *   own html with INNER markers), checked at L0 by the writer; `gbx`, `html` and `markdown` through
 *   their converters (Convert\Gbx, Convert\HtmlToBlocks, Convert\Markdown, P6). A converter that is not
 *   built yet answers gb_unsupported_feature naming the format.
 * - The write is one gb_apply batch (ApplyExecutor): `mode: append` (default) is one insert at the
 *   placement; `replace_children` first removes `parent`'s children (the whole document when `parent`
 *   is null or absent), with locks and drop_unknown as remove (the approval gate is the gateway's, 06 §5).
 * - Op rows are one per inserted top-level block, op `build` (03 §3.1), `i` counting them.
 *
 * Owner: GB-BUILD. Spec: 03 §3.1.
 *
 * @package WPOS\GutenbergEngine\Ops
 */

namespace WPOS\GutenbergEngine\Ops;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\Document\DocumentRef;
use WPOS\GutenbergEngine\EngineError;
use WPOS\GutenbergEngine\Result;
use WPOS\GutenbergEngine\Tree\Tree;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Build
{
    /**
     * @param ApplyExecutor|null $executor the batch runner (tests pass one with seams)
     * @param \Closure|null $convert fn(string $format, string $content, string $css, bool $allowHtml): array{blocks:list<array>,unmapped?:list,fidelity?:float} for gbx/html/markdown
     */
    public function __construct(
        private readonly ?ApplyExecutor $executor = null,
        private readonly ?\Closure $convert = null,
    ) {
    }

    /**
     * The gb_build result (write_result).
     */
    public function build(DocumentRef $doc, array $in, WriteOptions $opts): array
    {
        // The converter's report (html: unmapped regions, gb_raw_value, gb_custom_css) rides on the result (P6, GB-HTML).
        $report = null;
        $convert = static function (string $format, string $content, string $css, bool $allowHtml) use (&$report): array {
            $report = self::converted($format, $content, $css, $allowHtml, null);
            return $report;
        };
        if ($this->convert !== null) {
            $inner = $this->convert;
            $convert = static function (string $format, string $content, string $css, bool $allowHtml) use (&$report, $inner): array {
                $report = $inner($format, $content, $css, $allowHtml);
                return $report;
            };
        }
        $nodes = self::contentNodes((string) $in['format'], $in['content'], (string) ($in['css'] ?? ''), $opts->allowHtml, $convert);
        if ($nodes === []) {
            throw EngineError::invalidInput('the content holds no blocks', ['format' => $in['format']]);
        }

        $ops = [];
        if (($in['mode'] ?? 'append') === 'replace_children') {
            $ops[] = ['op' => ApplyExecutor::OP_CLEAR, 'parent' => $in['parent'] ?? null];
        }
        $insert = ['op' => 'insert', 'nodes' => $nodes];
        foreach (['parent', 'position', 'before', 'after'] as $k) {
            if (array_key_exists($k, $in)) {
                $insert[$k] = $in[$k];
            }
        }
        $ops[] = $insert;

        $result = ($this->executor ?? new ApplyExecutor())->apply($doc, $ops, $opts);
        if (is_array($report)) {
            $result['warnings'] = Result::dedupe(array_merge(
                (array) ($result['warnings'] ?? []),
                (array) ($report['warnings'] ?? []),
                Convert::conversionWarnings($nodes, array_values((array) ($report['unmapped'] ?? [])), (array) ($result['warnings'] ?? []), $doc->doc)
            ));
        }
        return self::buildRows($result);
    }

    // ------------------------------------------------------------------
    // Pure static helpers
    // ------------------------------------------------------------------

    /**
     * node_input nodes from a content input (03 §3.1; gb_create content, 03 §7).
     *
     * @param array<int,mixed>|string $content
     * @param \Closure|null $convert see the constructor
     * @return list<array<string,mixed>>
     */
    public static function contentNodes(string $format, array|string $content, string $css = '', bool $allowHtml = false, ?\Closure $convert = null): array
    {
        if ($format === 'tree') {
            if (!is_array($content)) {
                throw EngineError::invalidInput('format tree takes an array of nodes');
            }
            return array_values($content);
        }
        if (!is_string($content)) {
            throw EngineError::invalidInput("format {$format} takes a string");
        }
        if ($format === 'markup') {
            // parse_blocks() (wp-includes/blocks.php): each block keeps its own markup as caller html.
            return ApplyExecutor::nodesOfBlocks(Tree::parse($content)->blocks());
        }
        $converted = self::converted($format, $content, $css, $allowHtml, $convert);
        return array_values((array) ($converted['blocks'] ?? []));
    }

    /**
     * The gb_apply result as gb_build's: one row per inserted top-level block, op `build`.
     *
     * @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    public static function buildRows(array $result): array
    {
        $rows = (array) ($result['ops'] ?? []);
        $insert = null;
        foreach ($rows as $row) {
            if (($row['op'] ?? null) === 'insert') {
                $insert = $row;
            }
        }
        if ($insert === null) {
            return $result;
        }
        $paths = isset($insert['paths']) ? (array) $insert['paths'] : (isset($insert['path']) ? [(string) $insert['path']] : []);
        $out = [];
        foreach ($paths as $k => $path) {
            $out[] = Result::blockOp($k, 'build', (string) $insert['outcome'], (string) $path, null, null, count($paths) === 1 ? (array) ($insert['markup'] ?? []) : []);
        }
        if (count($paths) > 1 && isset($insert['markup'])) {
            // The markup counts of the whole insert ride on the first row (common.json op_result.markup).
            $out[0]['markup'] = $insert['markup'];
        }
        $result['ops'] = $out;
        return $result;
    }

    /**
     * @param \Closure|null $convert
     * @return array<string,mixed>
     */
    private static function converted(string $format, string $content, string $css, bool $allowHtml, ?\Closure $convert): array
    {
        if ($convert !== null) {
            return $convert($format, $content, $css, $allowHtml);
        }
        try {
            switch ($format) {
                case 'gbx':
                    return ['blocks' => (new \WPOS\GutenbergEngine\Convert\Gbx())->parse($content)];
                case 'html':
                    return (new \WPOS\GutenbergEngine\Convert\HtmlToBlocks())->convert($content, $css, true, $allowHtml);
                case 'markdown':
                    return (new \WPOS\GutenbergEngine\Convert\Markdown())->convert($content);
            }
        } catch (EngineError $e) {
            if ($e->isNotImplemented()) {
                // GBX (GB-GBX), HTML (GB-HTML) and Markdown (GB-MD) are P6.
                throw new EngineError(ErrorCodes::GB_UNSUPPORTED_FEATURE, ['feature' => "format {$format} (P6)", 'format' => $format]);
            }
            throw $e;
        }
        throw EngineError::invalidInput("unknown format \"{$format}\"", ['format' => $format]);
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
