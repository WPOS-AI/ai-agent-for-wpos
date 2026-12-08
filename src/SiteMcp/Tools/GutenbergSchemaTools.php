<?php
/**
 * gutenberg_validate_blocks (EWB #668): check Gutenberg blocks before telling the user a page is done.
 *
 * Calls POST /wpcursor-ewb/v2/gutenberg/validate (WpEndpoints::validateGutenbergBlocks,
 * Gutenberg\BlockValidation). It writes nothing, so it runs with read scope whatever the method.
 * It is a tool of its own, not one of the legacy gutenberg_* aliases of the Gutenberg Engine (GutenbergAliases).
 *
 * @package WPOS\SiteMcp\Tools
 */

namespace WPOS\SiteMcp\Tools;

defined('ABSPATH') || exit;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Schema\ToolAnnotations;
use WPOS\SiteMcp\RestBridge;

final class GutenbergSchemaTools
{
    public const ROUTE = '/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/gutenberg/validate';

    /**
     * @param int|null $id Post ID whose saved blocks to check (any page, blog post or custom post type entry you may edit).
     * @param array<int,mixed>|null $blocks Dry run: blocks as you would send them to gutenberg_set_page_blocks; they are serialised the same way and checked without saving.
     * @param string|null $content Dry run: serialized block markup to check without saving.
     * @param string|null $post_type Optional post type slug to double-check the ID (refused if the ID is a different type).
     */
    #[McpTool(
        name: 'gutenberg_validate_blocks',
        description: 'Check Gutenberg blocks without changing anything: a saved post (id) or a dry run (blocks or content). Returns status valid / invalid / unverified, per-block rows (path, name, valid, issues) and lints: unknown_block, parent_violation (a child block outside its parent), sourced_attr_in_json (a value the editor reads from the HTML was put in attrs), type_mismatch, dynamic_with_html, schema_unverified. Only the block editor can confirm that third-party block markup matches its save(): when the editor verdict is not available the status is "unverified" and the message says what to do. Never tell the user a page is done while the status is invalid, and say "unverified" when it is.',
        annotations: new ToolAnnotations(readOnlyHint: true, idempotentHint: true)
    )]
    public function validateBlocks(?int $id = null, ?array $blocks = null, ?string $content = null, ?string $post_type = null)
    {
        return RestBridge::call('POST', self::ROUTE, array_filter(compact('id', 'blocks', 'content', 'post_type'), static fn ($v): bool => $v !== null), 'read');
    }
}
