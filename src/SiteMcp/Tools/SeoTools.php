<?php
/**
 * WPOS SEO: metadata, redirects, robots, analysis.
 *
 * @package WPOS\SiteMcp\Tools
 */

namespace WPOS\SiteMcp\Tools;

defined('ABSPATH') || exit;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;
use WPOS\SiteMcp\RestBridge;

final class SeoTools
{
    private const V2 = '/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2;

    #[McpTool(name: 'seo_dashboard', description: 'Site-wide SEO overview: scores, pages missing metadata, recent audits.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function dashboard()
    {
        return RestBridge::get(self::V2 . '/seo/dashboard');
    }

    /**
     * @param int $id Post/page ID, term ID (object_type term) or user ID (object_type user). Use 0 with archive_post_type.
     * @param string $object_type post (posts and pages), term (category, tag or custom taxonomy archive), user (author archive) or archive (post-type archive).
     * @param string $archive_post_type With object_type archive: the post type whose archive this is, e.g. "product".
     */
    #[McpTool(name: 'seo_get_metadata', description: 'Read SEO metadata for a post/page, a category/tag/taxonomy term archive, an author archive or a post-type archive: title, description, canonical, robots, Open Graph, Twitter, schema and scores.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function getMetadata(int $id, string $object_type = 'post', string $archive_post_type = '')
    {
        return RestBridge::get(self::V2 . "/seo/metadata/{$id}", ['object_type' => $object_type] + ($archive_post_type !== '' ? ['archive_post_type' => $archive_post_type] : []));
    }

    /**
     * @param int $id Post/page ID, term ID (object_type term) or user ID (object_type user). Use 0 with archive_post_type.
     * @param array<string,mixed> $fields Fields to set: meta_title, meta_description, canonical_url, robots_directives, og_title, og_description, og_image, og_image_id (media-library attachment ID; adds og:image width/height/type/alt), twitter_title, twitter_description, twitter_image, schema_type, focus_entities.
     * @param string $object_type post (posts and pages), term (category, tag or custom taxonomy archive), user (author archive) or archive (post-type archive).
     * @param string $archive_post_type With object_type archive: the post type whose archive this is, e.g. "product".
     */
    #[McpTool(name: 'seo_update_metadata', description: 'Set SEO metadata fields (title, description, canonical, robots, Open Graph, Twitter, schema type) on a post/page, or on a term, author or post-type archive page, which then renders them.')]
    public function updateMetadata(int $id, #[Schema(type: 'object')] array $fields, string $object_type = 'post', string $archive_post_type = '')
    {
        return RestBridge::put(self::V2 . "/seo/metadata/{$id}", $fields + ['object_type' => $object_type] + ($archive_post_type !== '' ? ['archive_post_type' => $archive_post_type] : []));
    }

    /**
     * @param string|null $object_type post, term or user.
     * @param bool $missing_meta Only objects missing a title or description.
     * @param int $per_page Page size.
     * @param int $page Page number.
     */
    #[McpTool(name: 'seo_list_metadata', description: 'List SEO metadata across content, optionally only where it is missing.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function listMetadata(?string $object_type = null, bool $missing_meta = false, int $per_page = 20, int $page = 1)
    {
        return RestBridge::get(self::V2 . '/seo/metadata', compact('object_type', 'per_page', 'page') + ['missing_meta' => $missing_meta ?: null]);
    }

    /**
     * @param int $id Post or page ID.
     */
    #[McpTool(name: 'seo_analyze_post', description: 'Run the SEO/readability analysis on a post or page and return scores and recommendations.')]
    public function analyzePost(int $id)
    {
        return RestBridge::post(self::V2 . "/seo/analyze/{$id}", ['id' => $id]);
    }

    /**
     * @param int $per_page Page size.
     * @param int $page Page number.
     */
    #[McpTool(name: 'seo_list_redirects', description: 'List redirects managed by WPOS SEO. Rows with served_by "engine" or "legacy" are live; "legacy_only" rows (served: false) were saved but are not served (re-create one to make it live). Pass a row\'s source_url when deleting it.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function listRedirects(int $per_page = 50, int $page = 1)
    {
        return RestBridge::get(self::V2 . '/seo/redirects', compact('per_page', 'page'));
    }

    /**
     * @param string $source_url Path or URL to redirect from, e.g. "/old-page".
     * @param string $target_url Path or URL to redirect to. End it with a bare "?" to drop the visitor's query string.
     * @param int $status_code 301, 302, 307 or 410.
     */
    #[McpTool(name: 'seo_create_redirect', description: 'Create a redirect. Matching is on the path only; the visitor\'s query string is carried to the target (the target\'s own params win on a clash). Same-site targets get the whole query; external targets get only utm_*, gclid, fbclid, msclkid, ref_page and ref_cta, unless the SEO setting redirect_forward_all_query is on. A target ending in a bare "?" (e.g. "https://example.com/page?") forwards nothing.')]
    public function createRedirect(string $source_url, string $target_url, int $status_code = 301)
    {
        return RestBridge::post(self::V2 . '/seo/redirects', compact('source_url', 'target_url', 'status_code'));
    }

    /**
     * @param int $id Redirect ID, as seo_list_redirects returns it.
     * @param string $source_url The source_url of that listed row. Always send it: ids can repeat across stores, a mismatch is refused (409) instead of deleting a different redirect, and with the SEO engine on a bare id that names only a served redirect is refused (409) too.
     */
    #[McpTool(name: 'seo_delete_redirect', description: 'Delete a redirect by the id and source_url seo_list_redirects returned.', annotations: new ToolAnnotations(destructiveHint: true))]
    public function deleteRedirect(int $id, string $source_url = '')
    {
        return RestBridge::delete(self::V2 . "/seo/redirects/{$id}", $source_url === '' ? [] : compact('source_url'));
    }

    #[McpTool(name: 'seo_get_robots', description: 'Read the robots.txt rules WPOS SEO serves, including AI crawler rules.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function getRobots()
    {
        return RestBridge::get(self::V2 . '/seo/robots');
    }

    /**
     * @param string|null $custom_rules Extra robots.txt lines.
     * @param array<string,mixed>|null $ai_crawler_rules Map of AI crawler name to "allow" or "block".
     */
    #[McpTool(name: 'seo_update_robots', description: 'Set custom robots.txt rules and per-AI-crawler allow/block rules.')]
    public function updateRobots(?string $custom_rules = null, #[Schema(type: 'object')] ?array $ai_crawler_rules = null)
    {
        return RestBridge::put(self::V2 . '/seo/robots', compact('custom_rules', 'ai_crawler_rules'));
    }

    #[McpTool(name: 'seo_get_llms_txt', description: 'Read the /llms.txt WPOS serves (content, url, physical-file status) and the owner-editable llms settings that feed it: summary, intro, sections, important_pages, include_pages, exclude_pages.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function getLlmsTxt()
    {
        return RestBridge::get(self::V2 . '/seo/llms-txt');
    }

    /**
     * @param string|null $summary One-line summary shown as the "> " quote under the site name. Empty string = the site tagline (the default).
     * @param string|null $intro Free text after the summary (paragraphs or "- " lines, no headings). Empty string removes it.
     * @param array<int,mixed>|null $sections Extra sections, replacing the stored list: [{title, position: "top" (after About, default) or "bottom" (end of file), items: [{title, url, description}] or plain-text notes}]. url is absolute or a site path like "/docs/". [] removes them.
     * @param array<int,mixed>|null $important_pages Page ids or paths listed first under "Important pages", in order.
     * @param array<int,mixed>|null $include_pages Page ids or paths always listed, even when a path rule (e.g. /legal) would drop them.
     * @param array<int,mixed>|null $exclude_pages Page ids or paths never listed.
     */
    #[McpTool(name: 'seo_update_llms_txt', description: 'Edit /llms.txt: summary, intro text, extra sections (links and notes), and pages to feature, include or exclude. Only the arguments you pass change; each list replaces the stored one. The file regenerates within a minute; seo_get_llms_txt shows the result.')]
    public function updateLlmsTxt(?string $summary = null, ?string $intro = null, #[Schema(type: 'array', items: ['type' => 'object', 'properties' => ['title' => ['type' => 'string'], 'position' => ['type' => 'string', 'enum' => ['top', 'bottom']], 'items' => ['type' => 'array', 'items' => ['anyOf' => [['type' => 'string'], ['type' => 'object', 'properties' => ['title' => ['type' => 'string'], 'url' => ['type' => 'string'], 'description' => ['type' => 'string']]]]]]], 'required' => ['title', 'items']])] ?array $sections = null, #[Schema(type: 'array', items: ['anyOf' => [['type' => 'integer'], ['type' => 'string']]])] ?array $important_pages = null, #[Schema(type: 'array', items: ['anyOf' => [['type' => 'integer'], ['type' => 'string']]])] ?array $include_pages = null, #[Schema(type: 'array', items: ['anyOf' => [['type' => 'integer'], ['type' => 'string']]])] ?array $exclude_pages = null)
    {
        return RestBridge::put(self::V2 . '/seo/settings', [
            'llms_summary' => $summary,
            'llms_intro' => $intro,
            'llms_sections' => $sections,
            'llms_important_pages' => $important_pages,
            'llms_include_pages' => $include_pages,
            'llms_exclude_pages' => $exclude_pages,
        ]);
    }

    /**
     * @param bool $dry_run true (default) only lists the posts that would be rebuilt; false rebuilds them.
     * @param int $limit Posts scanned per call (1-100).
     * @param int $after_id Continue after this post ID (pass the previous call's next_after_id).
     */
    #[McpTool(name: 'seo_regenerate_generated_schema', description: 'Rebuild stored JSON-LD graphs that an older WPOS schema generator wrote (e.g. Article wordCount 0, "| Site" headline, &amp; in sections). Graphs with a property the generator never writes, or a different node list, are never touched; an unstamped graph with the generator\'s node list and only property names it writes is rebuilt even if values were edited or properties removed (reason unstamped_generator_shape). Dry run by default: review candidate_posts with the user, especially unstamped_generator_shape entries, then call again with dry_run false. Paged by post ID via next_after_id; the replaced graph is kept as a backup and in the undo log.', annotations: new ToolAnnotations(destructiveHint: false, idempotentHint: true))]
    public function regenerateGeneratedSchema(bool $dry_run = true, int $limit = 25, int $after_id = 0)
    {
        return RestBridge::post(self::V2 . '/seo/schema/regenerate-generated', compact('dry_run', 'limit', 'after_id'));
    }

    /**
     * @param int $id Post or page ID.
     */
    #[McpTool(name: 'seo_suggest_links', description: 'Suggest internal links for a post or page based on the site\'s content.')]
    public function suggestLinks(int $id)
    {
        return RestBridge::post(self::V2 . "/seo/links/suggest/{$id}", ['id' => $id]);
    }
}
