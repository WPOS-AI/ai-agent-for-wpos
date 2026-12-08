<?php
/**
 * The site MCP server — what an owner's own agents connect to.
 *
 * One server per site, discovered from the tool classes in src/SiteMcp/Tools.
 * Sessions live in the uploads directory like the ACF server's do; the SDK
 * needs somewhere to keep the initialize handshake between HTTP requests.
 *
 * @package WPOS\SiteMcp
 */

namespace WPOS\SiteMcp;

defined('ABSPATH') || exit;

use Mcp\Capability\Registry;
use Mcp\Capability\Registry\Container;
use Mcp\Capability\Registry\ReferenceHandler;
use Mcp\Server;
use Mcp\Server\Builder;
use Mcp\Server\Handler\Request\CallToolHandler;
use Mcp\Server\Session\FileSessionStore;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class SiteMcpServer
{
    public const NAME = 'wpos-site';
    public const VERSION = '1.0.0';

    /**
     * A fresh server for every request.
     *
     * The SDK binds a Server to exactly one transport for its lifetime
     * ("Protocol already connected to a transport" otherwise), and a transport
     * is one HTTP exchange. Under PHP-FPM that is one process per request so
     * caching would buy nothing; in-process (tests, wp-cli) it would break the
     * second call. Discovery over src/SiteMcp/Tools is the only cost, and it
     * is a handful of files.
     */
    public static function create(?LoggerInterface $logger = null): Server
    {
        return self::build($logger ?? new NullLogger());
    }

    /** Kept for symmetry with AcfMcpServer; nothing is cached any more. */
    public static function reset(): void
    {
    }

    private static function build(LoggerInterface $logger): Server
    {
        $uploadDir = wp_upload_dir();
        $sessionDir = \WPOS\Core\UploadDirs::resolve((string) $uploadDir['basedir'], 'wpos-mcp-sessions');

        // One registry shared with the metering handler, so it can tell an
        // unknown tool (free, "method not found") from a real one.
        $registry = new Registry(null, $logger);
        $meter = new MeteredCallToolHandler(
            new CallToolHandler($registry, new ReferenceHandler(new Container()), $logger),
            $registry
        );

        // The wp_api_* tools join only when the v2 surface is switched on for this site (default off).
        $scanDirs = ['src/SiteMcp/Tools', 'src/SiteMcp/Context'];
        if (\WPOS\SiteMcp\Api\ApiGateway::siteMcpEnabled()) {
            $scanDirs[] = 'src/SiteMcp/ApiSurface';
        }

        $builder = (new Builder())
            ->setRegistry($registry)
            ->addRequestHandler($meter)
            ->setServerInfo(
                name: self::NAME,
                version: self::VERSION,
                description: 'Control this WordPress site — content, media, page builders, SEO, users, options, code and diagnostics — through WPOS.'
            )
            ->setLogger($logger)
            // Eighty-odd tools: hand them over in one page. Clients that never
            // follow nextCursor would otherwise see the first fifty only.
            ->setPaginationLimit(500)
            ->setSession(new FileSessionStore($sessionDir, 3600))
            ->setDiscovery(
                basePath: dirname(__DIR__, 2),
                scanDirs: $scanDirs,
                excludeDirs: ['vendor']
            )
            ->setInstructions(self::instructions());

        // Every enabled WordPress ability outside the typed families becomes
        // its own tool, so plugins that speak the Abilities API are usable
        // the day they are installed. See AbilityTools.
        AbilityTools::register($builder);

        // The Elementor Engine el_* tools, from the contracts (schemas must match
        // them exactly, so they are not #[McpTool] methods). el_status is always
        // listed; the other 17 only when Elementor is active.
        \WPOS\SiteMcp\Tools\ElementorEngineTools::register($builder);

        // The Gutenberg Engine gb_* tools, from the contracts (spec/gutenberg-engine/06 §3).
        // gb_status is always listed; the other 22 only while the flag wpos_gb_engine is on.
        \WPOS\SiteMcp\Tools\GutenbergEngineTools::register($builder);

        return $builder->build();
    }

    public static function instructions(): string
    {
        $site = get_bloginfo('name');
        $home = home_url();
        try {
            $summary = \WPOS\SiteMcp\Context\SiteProfile::summary();
        } catch (\Throwable $e) {
            $summary = "{$site} ({$home}).";
        }
        $guides = '';
        foreach (\WPOS\SiteMcp\Context\GuideLibrary::index() as $g) {
            $guides .= "- `{$g['slug']}` — {$g['title']}\n";
        }

        return "# WPOS site MCP — {$site}

You are operating a live WordPress site through the WPOS plugin, as an administrator, with
the scope your token carries. Each tools/call spends one WPOS credit; reading guides and the
site profile is free.

This site: {$summary}

## Before you act
1. `wpos_site_info` (or the `wpos://site/profile` resource / `wpos_site_profile` tool) —
   confirm the editor, builders and your scope.
2. Read `wpos_guide(\"start-here\")` once per session, then the guide for the task. The guides
   are the operating manual; they are short and they replace guessing.
3. Read before you write; verify after; report ids and URLs.

## Guides (`wpos_guide(slug)` or `wpos://guide/{slug}`)
{$guides}
## Workflows
Prompts `build_page`, `edit_page`, `create_widget`, `seo_pass`, `site_audit` and `fix_issue`
frame a task with its guides and this site's facts already attached. Use them when your client
supports prompts.

## Tool families
`wpos_*` orientation, guides and widgets · `wp_*` content, media, users, options, code,
diagnostics · `gb_*` block documents, templates, parts, patterns, menus and global styles through the
Gutenberg engine while it is on (start with `gb_status`; guide `gutenberg-engine`; edits stay in drafts until
`gb_publish`) · `gutenberg_*` blocks (deprecated aliases of `gb_*` while the engine is on) · `el_*` Elementor documents, classic (V3) and atomic (V4), through one
engine: read, edit in a draft, publish, verify, preview for your own check only (start with `el_status`;
guide `elementor-engine`; the 17 tools besides `el_status` are listed only while Elementor is active) ·
`elementor_*` legacy element trees and Elementor 4.3 ability wrappers (guides `elementor-pages`,
`elementor-native`), being replaced by `el_*`: prefer `el_*` where it is listed · `seo_*` metadata,
redirects, robots · `wp_rest_*` any REST route on the site.

## Non-negotiables
- Drafts by default; permanent deletion only when asked; never change site URL, theme,
  permalinks or the front page as a side effect.
- Never put credentials into content, options or snippets. Routes that manage this site's own
  licence, keys, handover and MCP tokens are unreachable by design.
- A refusal names the scope, credit or route problem. Read it; do not retry unchanged.";
    }
}
