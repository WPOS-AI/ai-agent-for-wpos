<?php
/**
 * MCP resources: the guide index, each guide, and the live site profile.
 *
 * @package WPOS\SiteMcp\Context
 */

namespace WPOS\SiteMcp\Context;

defined('ABSPATH') || exit;

use Mcp\Capability\Attribute\McpResource;
use Mcp\Capability\Attribute\McpResourceTemplate;
use Mcp\Exception\ResourceNotFoundException;
use Mcp\Schema\Content\TextResourceContents;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught and returned as JSON data, never printed as HTML.

final class ContextResources
{
    #[McpResource(
        uri: 'wpos://guides',
        name: 'wpos_guides_index',
        description: 'Index of the WPOS agent guides: slug, title and summary of each. Read wpos://guide/{slug} for the full text.',
        mimeType: 'application/json'
    )]
    public function guidesIndex(): TextResourceContents
    {
        return new TextResourceContents(
            'wpos://guides',
            'application/json',
            (string) wp_json_encode(['guides' => GuideLibrary::index()], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        );
    }

    #[McpResourceTemplate(
        uriTemplate: 'wpos://guide/{slug}',
        name: 'wpos_guide',
        description: 'A WPOS agent guide in markdown. Slugs: start-here, safety-and-billing, elementor-pages, gutenberg-engine, gutenberg-pages, wpos-widgets, content-media, seo, site-ops, diagnostics, rest-routes.',
        mimeType: 'text/markdown'
    )]
    public function guide(string $slug): TextResourceContents
    {
        $text = GuideLibrary::read($slug);
        if ($text === null) {
            throw new ResourceNotFoundException(sprintf(
                'No guide "%s". Available: %s.',
                $slug,
                implode(', ', GuideLibrary::slugs())
            ));
        }

        return new TextResourceContents("wpos://guide/{$slug}", 'text/markdown', $text);
    }

    #[McpResource(
        uri: 'wpos://site/profile',
        name: 'wpos_site_profile',
        description: 'Live profile of this site: editor, builders, theme, plugins, content counts per post type, menus, site header/footer, WPOS widget library, snippets, front page, and which guides to read.',
        mimeType: 'application/json'
    )]
    public function siteProfile(): TextResourceContents
    {
        return new TextResourceContents(
            'wpos://site/profile',
            'application/json',
            (string) wp_json_encode(SiteProfile::build(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        );
    }
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
