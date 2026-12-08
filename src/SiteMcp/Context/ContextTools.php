<?php
/**
 * Tools that hand an agent its context: the same guides and profile the
 * resources serve, for clients that only call tools.
 *
 * Neither is billed: CreditMeter skips them, because reading the manual must
 * never cost more than skipping it.
 *
 * @package WPOS\SiteMcp\Context
 */

namespace WPOS\SiteMcp\Context;

defined('ABSPATH') || exit;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use WPOS\SiteMcp\AccessTokens;
use WPOS\SiteMcp\RequestContext;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught and returned as JSON data, never printed as HTML.

final class ContextTools
{
    /** Tool names the credit meter must not bill. */
    public const FREE_TOOLS = ['wpos_guide', 'wpos_site_profile', 'wp_api_search', 'wp_api_details'];

    /**
     * @param string $topic A guide slug (start-here, elementor-pages, wpos-widgets, seo, ...) or a plain topic ("widgets", "seo", "menus"). Empty returns the index.
     * @param string $slug Same as topic (an alias).
     */
    #[McpTool(
        name: 'wpos_guide',
        description: 'Read a WPOS agent guide before working: how to build Elementor or Gutenberg pages, author WPOS widgets, manage content, media, SEO, site operations, diagnose problems, use any REST route, and what the scopes, credits and safety rules are. Pass a slug or topic; empty lists all guides. Free: not billed.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function guide(string $topic = '', string $slug = ''): array
    {
        RequestContext::requireScope(AccessTokens::SCOPE_READ, 'wpos_guide');

        // The SDK maps arguments by name and drops the rest, so `{"guide": "seo"}` used to answer the index as if
        // nothing was asked. `slug` is an alias of `topic`; any other argument is refused with the right name.
        $unknown = array_diff(array_keys(RequestContext::arguments()), ['topic', 'slug']);
        if ($unknown !== []) {
            throw new ToolCallException(sprintf(
                'wpos_guide takes "topic" (a guide slug or a plain topic), not "%s". Example: {"topic": "gutenberg-engine"}; no arguments lists the guides.',
                implode('", "', $unknown)
            ));
        }
        if (trim($topic) === '') {
            $topic = $slug;
        }

        if (trim($topic) === '') {
            return [
                'guides' => GuideLibrary::index(),
                'hint'   => 'Read start-here first, then the guide for your task. Resources: wpos://guide/{slug}.',
            ];
        }

        $slug = GuideLibrary::resolve($topic);
        if ($slug === null) {
            throw new ToolCallException(sprintf(
                'No guide matches "%s". Available: %s.',
                $topic,
                implode(', ', GuideLibrary::slugs())
            ));
        }

        return [
            'slug'     => $slug,
            'markdown' => GuideLibrary::read($slug),
            'related'  => array_values(array_filter(GuideLibrary::slugs(), static fn (string $s): bool => $s !== $slug)),
        ];
    }

    #[McpTool(
        name: 'wpos_site_profile',
        description: 'Live profile of this site for planning: editor and builders, theme, active plugins, content counts per post type, menus, site header/footer, the WPOS widget library, snippets, front page, and the guides to read for this site. Free: not billed.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function siteProfile(): array
    {
        RequestContext::requireScope(AccessTokens::SCOPE_READ, 'wpos_site_profile');

        return SiteProfile::build();
    }
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
