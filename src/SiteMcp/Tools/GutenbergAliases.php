<?php
/**
 * The legacy Gutenberg tools as aliases of the engine (spec/gutenberg-engine/09 §3, GB-ALIAS).
 *
 * While the engine flag wpos_gb_engine is on (Engine::enabled()), the five gutenberg_* site-MCP tools
 * (BuilderTools) and their REST routes (/wpcursor-ewb/v2/gutenberg/block-types,
 * /gutenberg/(pages|posts)/{id}/blocks[/{index}], WpEndpoints) call the engine here instead of
 * BlockSerializer. While it is off they behave exactly as before; nothing here runs.
 *
 * | Alias | Engine call |
 * |---|---|
 * | gutenberg_list_block_types | the merged block schema (Gutenberg\BlockSchema, EWB #668), every row extended with its gb_blocks facts (save, markup_path, generator_proven, render) |
 * | gutenberg_get_page_blocks | gb_get view markup on post:<id>, answered in the old {index, blockName, attrs, innerHTML, innerBlocks} shape |
 * | gutenberg_set_page_blocks | gb_push force: true, markup = the serialized input (or node_input blocks when an object item has no innerHTML) |
 * | gutenberg_add_page_block | gb_apply one insert at the root position (gb_build markup for a serialized-string block) |
 * | gutenberg_remove_page_block | gb_apply one remove of the index-th named top-level block |
 *
 * Draft, not live (09 §3): the engine edits a published or private page in the acting user's draft, where the
 * legacy code wrote post_content. The write aliases follow 09: they never pass target "live"; the result carries
 * has_draft, source and a hint naming gb_publish, which makes the draft live.
 *
 * - Old input and output keys are kept; the engine's document fields (doc, source, has_draft, base_hash,
 *   outcome, counts, undo, edit_url) and its `warnings` are added, with gb_deprecated naming the replacement.
 * - `index` counts named top-level blocks, as before. Classic (freeform) content between blocks is no longer
 *   dropped: reads list it as a row with blockName null and index null, and writes keep it.
 * - innerHTML of a block with inner blocks carries <!--wpos:inner--> where each inner block sits (02 §2.1), so
 *   a get → edit → set round trip keeps the nesting; innerHTML without the marker still works (the slots go
 *   inside the outer element when it holds only whitespace, else after the markup).
 * - core/html and core/freeform: the legacy tools wrote whatever block they were given, so an item that names
 *   one is sent with allow_html (the caller asked for that block by name). Nothing else is.
 * - Refusals: the BlockPostResolver checks of the legacy routes stay (templates, navigation, patterns and other
 *   structural types are refused as not found, post_type must match); engine refusals are the 07 envelope
 *   unchanged (MCP: isError result; REST: {success:false, error, code, engine_error}).
 *
 * The input/output mappings are pure static helpers, unit-tested without WordPress
 * (tests/Unit/SiteMcp/GutenbergAliasesTest.php). This class has no #[McpTool] attributes.
 *
 * @package WPOS\SiteMcp\Tools
 */

namespace WPOS\SiteMcp\Tools;

defined('ABSPATH') || exit;

use Mcp\Schema\Result\CallToolResult;
use WPOS\Gutenberg\BlockPostResolver;
use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\Engine;
use WPOS\GutenbergEngine\EngineError;
use WPOS\GutenbergEngine\Ops\ApplyExecutor;
use WPOS\GutenbergEngine\Result;
use WPOS\GutenbergEngine\Tree\Tree;
use WPOS\SiteMcp\RequestContext;
use WPOS\SiteMcp\RestBridge;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught and returned as JSON data, never printed as HTML.

final class GutenbergAliases
{
    /** Alias => the replacement its gb_deprecated warning names (09 §3). */
    public const REPLACEMENTS = [
        'gutenberg_list_block_types' => 'gb_blocks',
        'gutenberg_get_page_blocks' => 'gb_get',
        'gutenberg_set_page_blocks' => 'gb_push',
        'gutenberg_add_page_block' => 'gb_apply',
        'gutenberg_remove_page_block' => 'gb_apply',
    ];

    /** The legacy REST routes (09 §3 shims): route label => the alias whose call it makes. */
    public const ROUTES = [
        'GET /' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/gutenberg/block-types' => 'gutenberg_list_block_types',
        'GET /' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/gutenberg/pages/{id}/blocks' => 'gutenberg_get_page_blocks',
        'PUT /' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/gutenberg/pages/{id}/blocks' => 'gutenberg_set_page_blocks',
        'POST /' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/gutenberg/pages/{id}/blocks' => 'gutenberg_add_page_block',
        'DELETE /' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/gutenberg/pages/{id}/blocks/{index}' => 'gutenberg_remove_page_block',
    ];

    /** Rows of gutenberg_list_block_types that get attributes and supports from gb_schema (09 §3). */
    public const SCHEMA_ROWS = 50;

    /** gb_blocks per_page maximum (contract) and the pages read at most. */
    private const BLOCKS_PER_PAGE = 500;
    private const BLOCKS_MAX_PAGES = 10;

    /** The ref the add alias puts on the node it inserts. */
    public const REF = 'block';

    /** Blocks that need allow_html (03 §4.1, safety floor rule 7). */
    public const HTML_BLOCKS = ['core/html', 'core/freeform'];

    /** Whether the aliases are in force: the engine flag (06 §3). */
    public static function active(): bool
    {
        return Engine::enabled();
    }

    // ------------------------------------------------------------ MCP doors

    /** @param array<string,mixed> $args name, include_children, detail, limit, offset (EWB #668) */
    public static function listBlockTypes(?string $category, ?string $search, array $args = [])
    {
        return self::mcp('gutenberg_list_block_types', null, null, false, static fn (Engine $e): array => self::mergedBlockTypes($e, $category, $search, 'gutenberg_list_block_types', $args));
    }

    public static function getPageBlocks(int $id, ?string $postType)
    {
        return self::mcp('gutenberg_get_page_blocks', $id, $postType, false, static fn (Engine $e): array => self::pageBlocks($e, $id, 'gutenberg_get_page_blocks'));
    }

    /** @param array<int,mixed> $blocks */
    public static function setPageBlocks(int $id, array $blocks, ?string $postType)
    {
        return self::mcp('gutenberg_set_page_blocks', $id, $postType, true, static fn (Engine $e): array => self::setBlocks($e, $id, $blocks, 'gutenberg_set_page_blocks'));
    }

    /**
     * @param array<string,mixed>|string $block
     * @param int|string|null $position
     */
    public static function addPageBlock(int $id, $block, $position, ?string $postType)
    {
        return self::mcp('gutenberg_add_page_block', $id, $postType, true, static fn (Engine $e): array => self::addBlock($e, $id, $block, $position, 'gutenberg_add_page_block'));
    }

    public static function removePageBlock(int $id, int $index, ?string $postType)
    {
        return self::mcp('gutenberg_remove_page_block', $id, $postType, true, static fn (Engine $e): array => self::removeBlock($e, $id, $index, 'gutenberg_remove_page_block'));
    }

    /**
     * Run an alias for the site MCP: the replacement's scope (06 §4), the acting user of the gb_* tools
     * (GutenbergEngineTools::actingUser), the legacy post guard, then $body; an EngineError becomes the
     * isError result with the 07 envelope.
     *
     * @param \Closure(Engine): array<string,mixed> $body
     * @return array<string,mixed>|CallToolResult
     */
    private static function mcp(string $alias, ?int $postId, ?string $postType, bool $write, \Closure $body)
    {
        RequestContext::requireScope(GutenbergEngineTools::scopeFor(self::REPLACEMENTS[$alias], []), $alias);

        $previous = get_current_user_id();
        try {
            $runAs = GutenbergEngineTools::actingUser(
                RequestContext::isSet(),
                RequestContext::credential(),
                RequestContext::boundUserId(),
                RestBridge::runUserId(),
                static fn (int $id): bool => get_userdata($id) instanceof \WP_User
            );
        } catch (EngineError $e) {
            RequestContext::markRefused();
            return GutenbergEngineTools::errorResult($e);
        }
        if ($runAs > 0 && $runAs !== $previous) {
            wp_set_current_user($runAs);
        }
        try {
            if ($postId !== null) {
                self::guard($postId, $postType, $write);
            }
            return $body(new Engine());
        } catch (EngineError $e) {
            return GutenbergEngineTools::errorResult($e);
        } finally {
            if ($runAs > 0 && $runAs !== $previous) {
                wp_set_current_user($previous);
            }
        }
    }

    /**
     * The legacy routes' post guard (BlockPostResolver, kept for the aliases by 09 §3) for the current user.
     *
     * @throws EngineError gb_not_found / gb_forbidden with the legacy message
     */
    public static function guard(int $postId, ?string $postType, bool $write): void
    {
        $post = get_post($postId);
        $typeObject = $post ? get_post_type_object($post->post_type) : null;
        $blockEditor = null;
        if ($post && $typeObject) {
            if (!function_exists('use_block_editor_for_post_type') && defined('ABSPATH') && is_readable(ABSPATH . 'wp-admin/includes/post.php')) {
                require_once ABSPATH . 'wp-admin/includes/post.php';
            }
            // post_type_supports() and use_block_editor_for_post_type() (wp-admin/includes/post.php), as WpEndpoints::supportsBlockEditor.
            $blockEditor = post_type_supports($post->post_type, 'editor')
                && (!function_exists('use_block_editor_for_post_type') || use_block_editor_for_post_type($post->post_type));
        }
        $verdict = BlockPostResolver::check(
            $post ?: null,
            $typeObject ?: null,
            $postType,
            $write,
            static fn (string $cap, int $id): bool => current_user_can($cap, $id),
            $blockEditor
        );
        if (!$verdict['ok']) {
            throw self::guardError($verdict, $postId);
        }
    }

    /** @param array{ok:false,status:int,error:string} $verdict */
    public static function guardError(array $verdict, int $postId): EngineError
    {
        $code = (int) $verdict['status'] === 403 ? ErrorCodes::GB_FORBIDDEN : ErrorCodes::GB_NOT_FOUND;
        return EngineError::make($code, ['doc' => self::doc($postId)], (string) $verdict['error']);
    }

    // ------------------------------------------------- engine calls (MCP and REST)

    /**
     * gutenberg_list_block_types while the engine is on: the merged block schema (Gutenberg\BlockSchema, EWB
     * #668: server registry + block.json/JS scan + editor snapshot, with provenance per block), each row
     * extended with the engine's catalogue facts from gb_blocks (save, markup_path, generator_proven, render).
     *
     * @param array<string,mixed> $args name, include_children, detail, limit, offset
     * @return array<string,mixed> {success, block_types, total, schema, warnings}
     */
    public static function mergedBlockTypes(Engine $engine, ?string $category, ?string $search, string $alias, array $args = []): array
    {
        $facts = [];
        for ($page = 1; $page <= self::BLOCKS_MAX_PAGES; $page++) {
            $out = $engine->run('gb_blocks', self::blocksInput(null, null, $page));
            foreach ((array) ($out['blocks'] ?? []) as $row) {
                if (is_array($row) && isset($row['name'])) {
                    $facts[(string) $row['name']] = array_intersect_key($row, array_flip(['save', 'markup_path', 'generator_proven', 'render']));
                }
            }
            if (count($facts) >= (int) ($out['total'] ?? 0) || ($out['blocks'] ?? []) === []) {
                break;
            }
        }
        $result = \WPOS\Gutenberg\BlockSchema::listBlockTypes(['category' => $category, 'search' => $search] + $args, $facts);
        return self::deprecate($result, $alias);
    }

    /**
     * gutenberg_list_block_types → gb_blocks, then gb_schema for the first SCHEMA_ROWS rows (the 09 §3 alias
     * shape; mergedBlockTypes() is what the tool and route answer since EWB #668).
     *
     * @return array<string,mixed> {success, block_types, total, warnings}
     */
    public static function blockTypes(Engine $engine, ?string $category, ?string $search, string $alias): array
    {
        $rows = [];
        $total = 0;
        for ($page = 1; $page <= self::BLOCKS_MAX_PAGES; $page++) {
            $out = $engine->run('gb_blocks', self::blocksInput($category, $search, $page));
            $total = (int) ($out['total'] ?? 0);
            $rows = array_merge($rows, array_values((array) ($out['blocks'] ?? [])));
            if (count($rows) >= $total || ($out['blocks'] ?? []) === []) {
                break;
            }
        }
        $types = [];
        foreach ($rows as $k => $row) {
            $schema = null;
            if ($k < self::SCHEMA_ROWS) {
                try {
                    $schema = $engine->run('gb_schema', ['block' => (string) $row['name']]);
                } catch (EngineError $e) {
                    $schema = null; // a type gb_schema cannot describe keeps its catalogue row
                }
            }
            $types[] = self::blockTypeRow($row, $schema);
        }

        return self::deprecate(['success' => true, 'block_types' => $types, 'total' => $total], $alias);
    }

    /** @return array<string,mixed> gb_blocks input */
    public static function blocksInput(?string $category, ?string $search, int $page = 1): array
    {
        $in = ['include_hidden' => true, 'per_page' => self::BLOCKS_PER_PAGE, 'page' => $page];
        if ($category !== null && $category !== '') {
            $in['category'] = $category;
        }
        if ($search !== null && $search !== '') {
            $in['search'] = $search;
        }
        return $in;
    }

    /**
     * One gutenberg_list_block_types row: the gb_blocks row, with `attributes` and `supports` from gb_schema
     * when given (the keys the legacy rows carried).
     *
     * @param array<string,mixed> $row gb_blocks row
     * @param array<string,mixed>|null $schema gb_schema result
     * @return array<string,mixed>
     */
    public static function blockTypeRow(array $row, ?array $schema): array
    {
        $out = $row;
        $out['title'] = (string) ($row['title'] ?? $row['name']);
        if ($schema !== null) {
            $out['attributes'] = (object) (array) ($schema['attributes'] ?? []);
            $out['supports'] = (object) (array) ($schema['supports'] ?? []);
        }
        return $out;
    }

    /**
     * gutenberg_get_page_blocks → gb_get view markup on post:<id>, in the legacy shape.
     *
     * @return array<string,mixed>
     */
    public static function pageBlocks(Engine $engine, int $id, string $alias): array
    {
        $read = $engine->run('gb_get', ['doc' => self::doc($id), 'view' => 'markup']);
        $document = (array) ($read['document'] ?? []);
        $rows = self::legacyRows(Tree::parse((string) ($read['markup'] ?? ''))->blocks());

        return self::deprecate(array_merge(self::postFields($id, $document), [
            'page_title' => (string) ($document['title'] ?? ''),
            'post_title' => (string) ($document['title'] ?? ''),
            'blocks' => $rows,
            'total' => count($rows),
        ], self::documentFields($document)) + ['warnings' => (array) ($read['warnings'] ?? [])], $alias);
    }

    /**
     * Legacy rows of parse_blocks() output: {index, blockName, attrs, innerHTML, innerBlocks}. Top-level
     * whitespace gaps are left out; top-level classic content is a row with blockName null and index null.
     * innerHTML is the block's own markup with INNER_MARKER for each inner block.
     *
     * @param list<array<string,mixed>> $blocks
     * @return list<array<string,mixed>>
     */
    public static function legacyRows(array $blocks, bool $top = true): array
    {
        $out = [];
        $index = 0;
        foreach ($blocks as $block) {
            if (!is_array($block) || ($top && Tree::isGap($block))) {
                continue;
            }
            $name = $block['blockName'] ?? null;
            if (!is_string($name) || $name === '') {
                if (!$top) {
                    continue;
                }
                // Trimmed: the whitespace around classic content is the separator set writes back between items.
                $out[] = ['index' => null, 'blockName' => null, 'attrs' => (object) [], 'innerHTML' => trim(Tree::html($block)), 'innerBlocks' => []];
                continue;
            }
            $out[] = [
                'index' => $index++,
                'blockName' => $name,
                'attrs' => (object) Tree::attrsOf($block),
                'innerHTML' => Tree::html($block),
                'innerBlocks' => self::legacyRows(Tree::innerOf($block), false),
            ];
        }
        return $out;
    }

    /**
     * gutenberg_set_page_blocks → gb_push force: true (09 §3).
     *
     * @param array<int,mixed> $items
     * @return array<string,mixed>
     */
    public static function setBlocks(Engine $engine, int $id, array $items, string $alias): array
    {
        $input = self::pushInput($id, $items);
        $result = $engine->run('gb_push', $input);

        return self::deprecate(self::writeFields($id, $result, ['blocks_count' => count($items)]), $alias);
    }

    /**
     * gb_push input for a legacy block list: `markup` (string items as given, object items serialized with
     * core serialize_blocks()) when every object item carries its markup; otherwise `blocks` (node_input),
     * so the engine makes the markup of items sent without innerHTML. Always force: true (the legacy tool
     * had no hash); allow_html only when an item names core/html or core/freeform.
     *
     * @param array<int,mixed> $items
     * @return array<string,mixed>
     */
    public static function pushInput(int $id, array $items): array
    {
        if (!array_is_list($items)) {
            throw EngineError::invalidInput('Blocks must be an array', ['field' => 'blocks']);
        }
        foreach ($items as $k => $item) {
            if (!is_string($item) && !is_array($item)) {
                throw EngineError::invalidInput("blocks[{$k}] must be a block object or a serialized block string", ['field' => "blocks[{$k}]"]);
            }
        }
        $in = ['doc' => self::doc($id), 'force' => true];
        if (self::allCarryMarkup($items)) {
            $parts = [];
            foreach ($items as $item) {
                $parts[] = is_string($item) ? $item : serialize_blocks([self::legacyBlock($item)]);
            }
            $in['markup'] = implode("\n\n", $parts);
        } else {
            $nodes = [];
            foreach ($items as $item) {
                $nodes = array_merge($nodes, self::nodesOf($item));
            }
            $in['blocks'] = $nodes;
        }
        if (self::namesHtml($items)) {
            $in['allow_html'] = true;
        }
        return $in;
    }

    /**
     * True when every object item (and its inner blocks) carries a non-empty innerHTML, so the list can be
     * sent as markup. String items always can.
     *
     * @param array<int,mixed> $items
     */
    public static function allCarryMarkup(array $items): bool
    {
        foreach ($items as $item) {
            if (is_string($item)) {
                continue;
            }
            if (!is_array($item) || !is_string($item['innerHTML'] ?? null) || trim($item['innerHTML']) === '') {
                return false;
            }
            if (!self::allCarryMarkup(array_values((array) ($item['innerBlocks'] ?? [])))) {
                return false;
            }
        }
        return true;
    }

    /**
     * A legacy block object as a parse_blocks()-shaped block (Tree::make): delimiter attributes, its own
     * markup with slots, its inner blocks. blockName null is classic content.
     *
     * @param array<string,mixed> $item
     * @return array<string,mixed>
     */
    public static function legacyBlock(array $item): array
    {
        $name = $item['blockName'] ?? null;
        $html = is_string($item['innerHTML'] ?? null) ? $item['innerHTML'] : '';
        if (!is_string($name) || $name === '') {
            return Tree::freeformBlock($html);
        }
        $inner = [];
        foreach (array_values((array) ($item['innerBlocks'] ?? [])) as $child) {
            if (is_array($child)) {
                $inner[] = self::legacyBlock($child);
            }
        }
        return Tree::make(self::blockName($name), self::legacyAttrs($item), $inner, self::slotted($html, count($inner)));
    }

    /**
     * node_input nodes for one legacy item: a string is parsed and kept as caller markup
     * (ApplyExecutor::nodesOfBlocks, as gb_build format markup); an object becomes {name, attrs, inner,
     * html?}: html only when innerHTML is given, so the engine's generator makes the rest.
     *
     * @param array<string,mixed>|string $item
     * @return list<array<string,mixed>>
     */
    public static function nodesOf($item): array
    {
        if (is_string($item)) {
            return ApplyExecutor::nodesOfBlocks(Tree::parse($item)->blocks());
        }
        return [self::nodeOf($item)];
    }

    /**
     * @param array<string,mixed> $item
     * @return array<string,mixed>
     */
    public static function nodeOf(array $item): array
    {
        $name = $item['blockName'] ?? null;
        $html = is_string($item['innerHTML'] ?? null) ? $item['innerHTML'] : '';
        if (!is_string($name) || $name === '') {
            return ['name' => Tree::FREEFORM, 'html' => $html];
        }
        $node = ['name' => self::blockName($name)];
        $attrs = self::legacyAttrs($item);
        if ($attrs !== []) {
            $node['attrs'] = $attrs;
        }
        $inner = [];
        foreach (array_values((array) ($item['innerBlocks'] ?? [])) as $child) {
            if (is_array($child)) {
                $inner[] = self::nodeOf($child);
            }
        }
        if ($inner !== []) {
            $node['inner'] = $inner;
        }
        if (trim($html) !== '') {
            $node['html'] = self::slotted($html, count($inner));
            if ($node['name'] === 'core/html' && !isset($node['attrs']['content'])) {
                // core/html's content is sourced "raw" from its markup (block-library html/block.json): the
                // legacy innerHTML is that content.
                $node['attrs'] = ($node['attrs'] ?? []) + ['content' => $html];
            }
        }
        return $node;
    }

    /**
     * The attributes of a legacy item: `attrs`, plus the legacy `content` key as the `content` attribute
     * (the text of paragraph, heading, list item, …) when attrs has none.
     *
     * @param array<string,mixed> $item
     * @return array<string,mixed>
     */
    public static function legacyAttrs(array $item): array
    {
        $attrs = is_array($item['attrs'] ?? null) ? $item['attrs'] : [];
        if (isset($item['content']) && is_string($item['content']) && $item['content'] !== '' && !array_key_exists('content', $attrs)
            && !(is_string($item['innerHTML'] ?? null) && trim($item['innerHTML']) !== '')) {
            $attrs['content'] = $item['content'];
        }
        return $attrs;
    }

    /** The legacy name normalisation: wpos/simple_hero → wpos/simple-hero (either widget namespace in, wpos/ out). */
    public static function blockName(string $name): string
    {
        $name = trim($name);
        $slug = \WPOS\Gutenberg\BlockNames::slugOf($name);
        if ($slug !== null) {
            return \WPOS\Gutenberg\BlockNames::NS . '/' . str_replace('_', '-', $slug);
        }
        return $name;
    }

    /**
     * $html with one INNER_MARKER per inner block. Markup that already has markers is left as it is; markup
     * whose outer element holds only whitespace gets the slots inside it ("\n\n" between them, the engine's
     * separator, 01 §4); any other markup is returned as is (Tree::make puts the children after it).
     */
    public static function slotted(string $html, int $inner): string
    {
        if ($inner === 0 || str_contains($html, Tree::INNER_MARKER)) {
            return $html;
        }
        if (preg_match('#^(\s*<([a-z][a-z0-9-]*)\b[^>]*>)\s*(</\2>\s*)$#is', $html, $m) === 1) {
            return $m[1] . implode("\n\n", array_fill(0, $inner, Tree::INNER_MARKER)) . $m[3];
        }
        return $html;
    }

    /**
     * True when an item (or an inner block) names core/html or core/freeform, or is classic content.
     *
     * @param array<int,mixed> $items
     */
    public static function namesHtml(array $items): bool
    {
        foreach ($items as $item) {
            if (is_string($item)) {
                if (preg_match('#<!--\s+wp:(core/)?(html|freeform)\b#', $item) === 1 || self::hasClassicText($item)) {
                    return true;
                }
                continue;
            }
            if (!is_array($item)) {
                continue;
            }
            $name = $item['blockName'] ?? null;
            if (!is_string($name) || $name === '' || in_array(self::canonical($name), self::HTML_BLOCKS, true)) {
                return true;
            }
            if (self::namesHtml(array_values((array) ($item['innerBlocks'] ?? [])))) {
                return true;
            }
        }
        return false;
    }

    /** True when serialized content has non-whitespace outside block delimiters (classic content). */
    private static function hasClassicText(string $markup): bool
    {
        if (!str_contains($markup, '<!-- wp:')) {
            return trim($markup) !== '';
        }
        foreach (Tree::parse($markup)->blocks() as $block) {
            if (($block['blockName'] ?? null) === null && !Tree::isGap($block)) {
                return true;
            }
        }
        return false;
    }

    private static function canonical(string $name): string
    {
        return str_contains($name, '/') ? $name : 'core/' . $name;
    }

    /**
     * gutenberg_add_page_block → gb_apply one insert at the root (or gb_build markup for a serialized
     * string), placed by the legacy position over named top-level blocks.
     *
     * @param array<string,mixed>|string|mixed $block
     * @param int|string|null $position
     * @return array<string,mixed>
     */
    public static function addBlock(Engine $engine, int $id, $block, $position, string $alias): array
    {
        if (is_array($block) && (!isset($block['blockName']) || !is_string($block['blockName']) || trim($block['blockName']) === '')) {
            throw EngineError::invalidInput('Block with blockName is required', ['field' => 'block']);
        }
        if (!is_array($block) && !(is_string($block) && trim($block) !== '')) {
            throw EngineError::invalidInput('Block with blockName is required', ['field' => 'block']);
        }
        $read = $engine->run('gb_get', ['doc' => self::doc($id), 'view' => 'markup']);
        $parsed = Tree::parse((string) ($read['markup'] ?? ''))->blocks();
        $tops = self::namedTopPositions($parsed);
        [$enginePosition, $blockIndex] = self::insertPosition($tops, self::topCount($parsed), $position);
        $baseHash = (string) ($read['document']['base_hash'] ?? '');

        if (is_string($block)) {
            $input = ['doc' => self::doc($id), 'format' => 'markup', 'content' => $block, 'position' => $enginePosition, 'base_hash' => $baseHash];
            if (self::namesHtml([$block])) {
                $input['allow_html'] = true;
            }
            $result = $engine->run('gb_build', $input);
        } else {
            $result = $engine->run('gb_apply', self::addInput($id, $block, $enginePosition, $baseHash));
        }

        return self::deprecate(self::writeFields($id, $result, [
            'block_index' => $blockIndex,
            'blocks_count' => count($tops) + 1,
        ]), $alias);
    }

    /**
     * @param array<string,mixed> $block
     * @param int|string $position
     * @return array<string,mixed>
     */
    public static function addInput(int $id, array $block, $position, string $baseHash): array
    {
        $node = ['ref' => self::REF] + self::nodeOf($block);
        $in = [
            'doc' => self::doc($id),
            'ops' => [['op' => 'insert', 'node' => $node, 'position' => $position]],
        ];
        if ($baseHash !== '') {
            $in['base_hash'] = $baseHash;
        }
        if (self::namesHtml([$block])) {
            $in['allow_html'] = true;
        }
        return $in;
    }

    /**
     * [engine position, legacy block_index] for a legacy position over the named top-level blocks:
     * null / "end" → last; "start" → first; an index k → before the k-th named block (last when k is past
     * the end). $tops are the engine top-level indexes of the named blocks; $topCount all top-level nodes.
     *
     * @param list<int> $tops
     * @param int|string|null $position
     * @return array{0:int|string,1:int}
     */
    public static function insertPosition(array $tops, int $topCount, $position): array
    {
        $named = count($tops);
        if ($position === null || $position === '' || $position === 'end') {
            return ['last', $named];
        }
        if ($position === 'start') {
            return ['first', 0];
        }
        if (!is_numeric($position)) {
            throw EngineError::invalidInput('position must be a zero-based index, "start" or "end"', ['field' => 'position']);
        }
        $k = max(0, (int) $position);
        if ($k >= $named) {
            return ['last', $named];
        }
        return [$tops[$k], $k];
    }

    /**
     * gutenberg_remove_page_block → gb_apply one remove of the index-th named top-level block.
     *
     * @return array<string,mixed>
     */
    public static function removeBlock(Engine $engine, int $id, int $index, string $alias): array
    {
        $read = $engine->run('gb_get', ['doc' => self::doc($id), 'view' => 'markup']);
        $tops = self::namedTopPositions(Tree::parse((string) ($read['markup'] ?? ''))->blocks());
        if ($index < 0 || $index >= count($tops)) {
            throw EngineError::make(ErrorCodes::GB_BLOCK_NOT_FOUND, ['address' => (string) $index, 'doc' => self::doc($id)], 'Block index out of range');
        }
        $result = $engine->run('gb_apply', self::removeInput($id, $tops[$index], (string) ($read['document']['base_hash'] ?? '')));

        return self::deprecate(self::writeFields($id, $result, [
            'removed_index' => $index,
            'blocks_count' => count($tops) - 1,
        ]), $alias);
    }

    /** @return array<string,mixed> */
    public static function removeInput(int $id, int $topIndex, string $baseHash): array
    {
        $in = ['doc' => self::doc($id), 'ops' => [['op' => 'remove', 'target' => (string) $topIndex]]];
        if ($baseHash !== '') {
            $in['base_hash'] = $baseHash;
        }
        return $in;
    }

    /**
     * The engine top-level index (path) of each named top-level block, in order: whitespace gaps are not
     * nodes, classic content is a node but not a legacy index (01 §3.1, 09 §3).
     *
     * @param list<array<string,mixed>> $blocks parse_blocks() output
     * @return list<int>
     */
    public static function namedTopPositions(array $blocks): array
    {
        $out = [];
        $path = 0;
        foreach ($blocks as $block) {
            if (!is_array($block) || Tree::isGap($block)) {
                continue;
            }
            $name = $block['blockName'] ?? null;
            if (is_string($name) && $name !== '') {
                $out[] = $path;
            }
            $path++;
        }
        return $out;
    }

    /** @param list<array<string,mixed>> $blocks */
    private static function topCount(array $blocks): int
    {
        return count(array_filter($blocks, static fn ($b): bool => is_array($b) && !Tree::isGap($b)));
    }

    // ------------------------------------------------------------ results

    public static function doc(int $id): string
    {
        return 'post:' . $id;
    }

    /**
     * The legacy post keys of a result.
     *
     * @param array<string,mixed> $document gb_get document (may be empty for writes)
     * @return array<string,mixed>
     */
    private static function postFields(int $id, array $document): array
    {
        $post = function_exists('get_post') ? get_post($id) : null;
        return [
            'success' => true,
            'page_id' => $id,
            'post_id' => $id,
            'post_type' => (string) ($document['post_type'] ?? ($post->post_type ?? '')),
            'post_status' => (string) ($document['status'] ?? ($post->post_status ?? '')),
        ];
    }

    /**
     * @param array<string,mixed> $document
     * @return array<string,mixed>
     */
    public static function documentFields(array $document): array
    {
        $out = [];
        foreach (['doc', 'source', 'has_draft', 'base_hash', 'edit_url', 'view_url'] as $k) {
            if (array_key_exists($k, $document)) {
                $out[$k] = $document[$k];
            }
        }
        return $out;
    }

    /**
     * A write alias result: the legacy keys, the engine's write_result, and the publish hint when the
     * change sits in a draft (09 §3).
     *
     * @param array<string,mixed> $result write_result
     * @param array<string,mixed> $legacy alias-specific legacy keys
     * @return array<string,mixed>
     */
    public static function writeFields(int $id, array $result, array $legacy): array
    {
        $out = self::postFields($id, []) + $legacy;
        $out['preview_url'] = function_exists('get_permalink') ? (get_permalink($id) ?: '') : '';
        if (isset($result['edit_url'])) {
            $out['edit_url'] = $result['edit_url'];
        } elseif (function_exists('get_edit_post_link')) {
            $out['edit_url'] = (string) get_edit_post_link($id, 'raw');
        }
        foreach (['outcome', 'doc', 'source', 'has_draft', 'base_hash', 'ops', 'refs', 'counts', 'runtime', 'undo', 'verify'] as $k) {
            if (array_key_exists($k, $result)) {
                $out[$k] = $result[$k];
            }
        }
        $out['warnings'] = array_values((array) ($result['warnings'] ?? []));
        $hint = self::draftHint($id, $result);
        if ($hint !== null) {
            $out['hint'] = $hint;
        }
        return $out;
    }

    /** @param array<string,mixed> $result */
    public static function draftHint(int $id, array $result): ?string
    {
        if (($result['source'] ?? null) !== 'draft' || empty($result['has_draft'])) {
            return null;
        }
        return sprintf(
            'Post %d is published, so this change was saved in its draft and visitors do not see it yet. Make it live with gb_publish {"items":["%s"]} when the person asks for it; gb_discard drops it.',
            $id,
            self::doc($id)
        );
    }

    /**
     * $result with gb_deprecated (07) naming the replacement appended to its warnings.
     *
     * @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    public static function deprecate(array $result, string $alias): array
    {
        $warnings = isset($result['warnings']) && is_array($result['warnings']) ? array_values($result['warnings']) : [];
        $warnings[] = self::warning($alias);
        $result['warnings'] = $warnings;
        return $result;
    }

    /** @return array<string,mixed> */
    public static function warning(string $alias): array
    {
        $replacement = self::REPLACEMENTS[$alias] ?? self::REPLACEMENTS[self::ROUTES[$alias] ?? ''] ?? 'the gb_* tools';
        return Result::blockWarning(ErrorCodes::GB_DEPRECATED, ['tool' => $alias, 'replacement' => $replacement]);
    }
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
