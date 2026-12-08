<?php
/**
 * Pages and posts.
 *
 * @package WPOS\SiteMcp\Tools
 */

namespace WPOS\SiteMcp\Tools;

defined('ABSPATH') || exit;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;
use WPOS\SiteMcp\RestBridge;

final class ContentTools
{
    private const V2 = '/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2;

    // ------------------------------------------------------------------ pages

    /**
     * @param string|null $status publish, draft, pending, private, trash or "any".
     * @param string|null $search Title/content search.
     * @param int $per_page Page size (max 100).
     * @param int $page Page number.
     * @param string|null $orderby title, date, modified, menu_order or ID.
     * @param string|null $order asc or desc.
     * @param bool $elementor_only Only pages built with Elementor.
     */
    #[McpTool(
        name: 'wp_list_pages',
        description: 'List pages with id, title, slug, status, URL, template and which builder edits them.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function listPages(?string $status = null, ?string $search = null, int $per_page = 20, int $page = 1, ?string $orderby = null, ?string $order = null, bool $elementor_only = false)
    {
        return RestBridge::get(self::V2 . '/pages', compact('status', 'search', 'per_page', 'page', 'orderby', 'order') + ['elementor_only' => $elementor_only ?: null]);
    }

    /**
     * @param string $query Words to look for in titles (and content when search_content is true).
     * @param bool $search_content Also search inside page content.
     * @param bool $include_drafts Include drafts and pending pages.
     * @param int $limit Maximum results.
     */
    #[McpTool(
        name: 'wp_search_pages',
        description: 'Find pages by words in their title or content. Faster than listing when you know what you are looking for.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function searchPages(string $query, bool $search_content = false, bool $include_drafts = true, int $limit = 20)
    {
        return RestBridge::get(self::V2 . '/pages/search', compact('query', 'search_content', 'include_drafts', 'limit'));
    }

    /**
     * @param int $id Page ID.
     */
    #[McpTool(
        name: 'wp_get_page',
        description: 'Fetch one page: content, status, template, parent, featured image, builder data and edit/preview URLs.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function getPage(int $id)
    {
        return RestBridge::get(self::V2 . "/pages/{$id}");
    }

    /**
     * @param string $title Page title.
     * @param string|null $content Page content: block markup for Gutenberg, HTML otherwise. Leave empty for an Elementor page.
     * @param string $status publish, draft, pending or private.
     * @param int|null $parent Parent page ID.
     * @param int|null $menu_order Menu order.
     * @param string|null $template Page template file, e.g. "elementor_canvas" or "elementor_header_footer".
     * @param bool $elementor Prepare the page for Elementor so elementor_* tools can build it.
     */
    #[McpTool(
        name: 'wp_create_page',
        description: 'Create a page. Set elementor:true to make it an Elementor page ready for el_apply / el_build; otherwise pass block markup or HTML in content.'
    )]
    public function createPage(string $title, ?string $content = null, string $status = 'draft', ?int $parent = null, ?int $menu_order = null, ?string $template = null, bool $elementor = false)
    {
        return RestBridge::post(self::V2 . '/pages', compact('title', 'content', 'status', 'parent', 'menu_order', 'template') + ['elementor' => $elementor ?: null]);
    }

    /**
     * @param int $id Page ID.
     * @param string|null $title New title.
     * @param string|null $content New content (replaces the whole body).
     * @param string|null $status publish, draft, pending or private.
     * @param int|null $parent Parent page ID (0 for none).
     * @param int|null $menu_order Menu order.
     * @param string|null $template Page template file.
     * @param int|null $featured_image Attachment ID for the featured image (0 to remove).
     */
    #[McpTool(
        name: 'wp_update_page',
        description: 'Update a page\'s title, content, status, parent, order, template or featured image. Only the fields you pass change.'
    )]
    public function updatePage(int $id, ?string $title = null, ?string $content = null, ?string $status = null, ?int $parent = null, ?int $menu_order = null, ?string $template = null, ?int $featured_image = null)
    {
        return RestBridge::put(self::V2 . "/pages/{$id}", compact('title', 'content', 'status', 'parent', 'menu_order', 'template', 'featured_image'));
    }

    /**
     * @param int $id Page ID.
     * @param bool $force Delete permanently instead of moving to the trash.
     */
    #[McpTool(
        name: 'wp_delete_page',
        description: 'Move a page to the trash, or delete it permanently with force:true.',
        annotations: new ToolAnnotations(destructiveHint: true)
    )]
    public function deletePage(int $id, bool $force = false)
    {
        return RestBridge::delete(self::V2 . "/pages/{$id}", ['force' => $force ?: null]);
    }

    /**
     * @param int $id Page ID to copy.
     * @param string|null $new_title Title for the copy.
     * @param string $status Status for the copy.
     */
    #[McpTool(
        name: 'wp_duplicate_page',
        description: 'Duplicate a page, including its builder data, as a new draft.'
    )]
    public function duplicatePage(int $id, ?string $new_title = null, string $status = 'draft')
    {
        return RestBridge::post(self::V2 . "/pages/{$id}/duplicate", compact('new_title', 'status'));
    }

    // ------------------------------------------------------------------ posts

    /**
     * @param bool $public_only Only publicly queryable post types.
     */
    #[McpTool(
        name: 'wp_list_post_types',
        description: 'List post types on this site (post, page, product, custom types) with their labels, taxonomies and supports.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function listPostTypes(bool $public_only = true)
    {
        return RestBridge::get(self::V2 . '/post-types', ['public_only' => $public_only]);
    }

    /**
     * @param string $post_type Post type slug (post, product, or any custom type).
     * @param string|null $status publish, draft, pending, private, future, trash or "any".
     * @param string|null $search Title/content search.
     * @param int $per_page Page size (max 100).
     * @param int $page Page number.
     * @param string|null $orderby title, date, modified or ID.
     * @param string|null $order asc or desc.
     */
    #[McpTool(
        name: 'wp_list_posts',
        description: 'List posts of any post type with id, title, status, date, author, URL and taxonomies.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function listPosts(string $post_type = 'post', ?string $status = null, ?string $search = null, int $per_page = 20, int $page = 1, ?string $orderby = null, ?string $order = null)
    {
        return RestBridge::get(self::V2 . '/posts', compact('post_type', 'status', 'search', 'per_page', 'page', 'orderby', 'order'));
    }

    /**
     * @param int $id Post ID.
     * @param bool $include_acf Include ACF field values when ACF is installed.
     */
    #[McpTool(
        name: 'wp_get_post',
        description: 'Fetch one post of any type: content, excerpt, status, taxonomies, featured image, meta and optionally ACF fields.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function getPost(int $id, bool $include_acf = false)
    {
        return RestBridge::get(self::V2 . "/posts/{$id}", ['include_acf' => $include_acf ?: null]);
    }

    /**
     * @param string $title Title.
     * @param string $post_type Post type slug.
     * @param string|null $content Body (block markup or HTML).
     * @param string|null $excerpt Excerpt.
     * @param string $status publish, draft, pending, private or future.
     * @param int|null $featured_image Attachment ID.
     * @param array<string,mixed>|null $taxonomies Map of taxonomy slug to term names or IDs, e.g. {"category":["News"],"post_tag":["ai"]}.
     * @param array<string,mixed>|null $acf_fields ACF field name to value map (ACF sites only).
     */
    #[McpTool(
        name: 'wp_create_post',
        description: 'Create a post of any post type with content, excerpt, status, featured image, taxonomy terms and ACF fields.'
    )]
    public function createPost(
        string $title,
        string $post_type = 'post',
        ?string $content = null,
        ?string $excerpt = null,
        string $status = 'draft',
        ?int $featured_image = null,
        #[Schema(type: 'object')] ?array $taxonomies = null,
        #[Schema(type: 'object')] ?array $acf_fields = null
    ) {
        return RestBridge::post(self::V2 . '/posts', compact('title', 'post_type', 'content', 'excerpt', 'status', 'featured_image', 'taxonomies', 'acf_fields'));
    }

    /**
     * @param int $id Post ID.
     * @param string|null $title New title.
     * @param string|null $content New body.
     * @param string|null $excerpt New excerpt.
     * @param string|null $status publish, draft, pending, private or future.
     * @param int|null $featured_image Attachment ID (0 to remove).
     * @param array<string,mixed>|null $taxonomies Map of taxonomy slug to term names or IDs (replaces the terms of those taxonomies).
     * @param array<string,mixed>|null $acf_fields ACF field name to value map.
     */
    #[McpTool(
        name: 'wp_update_post',
        description: 'Update a post of any type. Only the fields you pass change.'
    )]
    public function updatePost(
        int $id,
        ?string $title = null,
        ?string $content = null,
        ?string $excerpt = null,
        ?string $status = null,
        ?int $featured_image = null,
        #[Schema(type: 'object')] ?array $taxonomies = null,
        #[Schema(type: 'object')] ?array $acf_fields = null
    ) {
        return RestBridge::put(self::V2 . "/posts/{$id}", compact('title', 'content', 'excerpt', 'status', 'featured_image', 'taxonomies', 'acf_fields'));
    }

    /**
     * @param int $id Post ID.
     * @param bool $force Delete permanently instead of trashing.
     */
    #[McpTool(
        name: 'wp_delete_post',
        description: 'Move a post to the trash, or delete it permanently with force:true.',
        annotations: new ToolAnnotations(destructiveHint: true)
    )]
    public function deletePost(int $id, bool $force = false)
    {
        return RestBridge::delete(self::V2 . "/posts/{$id}", ['force' => $force ?: null]);
    }

    /**
     * @param int $id Post ID to copy.
     * @param string|null $new_title Title for the copy.
     * @param string $status Status for the copy.
     */
    #[McpTool(name: 'wp_duplicate_post', description: 'Duplicate a post of any type as a new draft.')]
    public function duplicatePost(int $id, ?string $new_title = null, string $status = 'draft')
    {
        return RestBridge::post(self::V2 . "/posts/{$id}/duplicate", compact('new_title', 'status'));
    }

    // ------------------------------------------------------------------ post meta

    /**
     * @param int $id Post ID.
     * @param string|null $meta_key One key, or omit for all non-protected meta.
     */
    #[McpTool(
        name: 'wp_get_post_meta',
        description: 'Read custom fields (post meta) of a post.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function getPostMeta(int $id, ?string $meta_key = null)
    {
        return RestBridge::get(self::V2 . "/posts/{$id}/meta", ['meta_key' => $meta_key]);
    }

    /**
     * @param int $id Post ID.
     * @param array<string,mixed> $meta Map of meta key to value. Values may be strings, numbers or arrays.
     */
    #[McpTool(name: 'wp_set_post_meta', description: 'Set custom fields (post meta) on a post. Existing keys are overwritten.')]
    public function setPostMeta(
        int $id,
        #[Schema(type: 'object')] array $meta
    ) {
        return RestBridge::post(self::V2 . "/posts/{$id}/meta", ['meta' => $meta]);
    }

    /**
     * @param int $id Post ID.
     * @param string $meta_key Key to remove.
     */
    #[McpTool(name: 'wp_delete_post_meta', description: 'Remove a custom field from a post.', annotations: new ToolAnnotations(destructiveHint: true))]
    public function deletePostMeta(int $id, string $meta_key)
    {
        return RestBridge::delete(self::V2 . "/posts/{$id}/meta", ['meta_key' => $meta_key]);
    }

    /**
     * @param string $meta_key Meta key to match.
     * @param string|null $meta_value Value to match (omit to match any value).
     * @param string|null $compare =, !=, LIKE, EXISTS, NOT EXISTS, >, <.
     * @param string|null $post_type Restrict to a post type.
     * @param int $per_page Page size.
     * @param int $page Page number.
     */
    #[McpTool(
        name: 'wp_find_posts_by_meta',
        description: 'Find posts by a custom field key and value.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function findPostsByMeta(string $meta_key, ?string $meta_value = null, ?string $compare = null, ?string $post_type = null, int $per_page = 20, int $page = 1)
    {
        return RestBridge::get(self::V2 . '/posts/meta-lookup', compact('meta_key', 'meta_value', 'compare', 'post_type', 'per_page', 'page'));
    }

    // ------------------------------------------------------------------ page cache

    /**
     * @param string|null $scope "all" (every page) or "posts" (the pages of post_ids). Default: "posts" when post_ids is given, else "all".
     * @param int[]|null $post_ids Posts or pages whose cached copies to drop (up to 200).
     */
    #[McpTool(
        name: 'wp_purge_page_cache',
        description: 'Purge the host page cache and CDN so visitors see the latest version: every page, or the pages of some posts. Works with WP Engine (page cache, object cache and CDN), Cloudflare (official plugin), LiteSpeed Cache, WP Rocket, W3 Total Cache, Kinsta and SiteGround; the result lists which were detected and purged. Header, footer, template, menu, theme and global CSS changes already purge every page when they are saved, and widget changes purge the pages that show the widget; use this after other changes (options, snippets, SEO) or when a page still looks stale. Prefer post_ids: purging every page (scope all) also purges the CDN and is for administrators only; the pages of some posts need edit rights on each.'
    )]
    public function purgePageCache(#[Schema(enum: ['all', 'posts'])] ?string $scope = null, #[Schema(type: 'array', items: ['type' => 'integer'], maxItems: 200)] ?array $post_ids = null)
    {
        return RestBridge::post(self::V2 . '/cache/purge', array_filter(compact('scope', 'post_ids'), static fn($v) => $v !== null));
    }
}
