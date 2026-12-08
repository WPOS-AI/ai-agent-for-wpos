<?php
/**
 * Orientation and the generic REST escape hatch.
 *
 * @package WPOS\SiteMcp\Tools
 */

namespace WPOS\SiteMcp\Tools;

defined('ABSPATH') || exit;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use WPOS\Abilities\Providers\Gates;
use WPOS\SiteMcp\Abilities;
use WPOS\SiteMcp\AccessTokens;
use WPOS\SiteMcp\RequestContext;
use WPOS\SiteMcp\RestBridge;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught and returned as JSON data, never printed as HTML.

final class SiteTools
{
    /**
     * Describe this site and what the current token may do. Call this first.
     */
    #[McpTool(
        name: 'wpos_site_info',
        description: 'Describe this WordPress site (versions, theme, active page builder, plugins) and what the current token may do. Call this first.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function siteInfo(): array
    {
        RequestContext::requireScope(AccessTokens::SCOPE_READ, 'wpos_site_info');

        $theme = wp_get_theme();
        $editor = \WPOS\Chat\Settings::storedPreferredEditor();
        if ($editor === '') {
            $editor = defined('ELEMENTOR_VERSION') ? 'elementor' : 'gutenberg';
        }

        $plugins = [];
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        foreach (get_plugins() as $file => $meta) {
            if (is_plugin_active($file)) {
                $plugins[] = ['name' => $meta['Name'], 'version' => $meta['Version'], 'file' => $file];
            }
        }

        return [
            'site' => [
                'name'        => get_bloginfo('name'),
                'tagline'     => get_bloginfo('description'),
                'home_url'    => home_url(),
                'admin_url'   => admin_url(),
                'rest_url'    => rest_url(),
                'language'    => get_locale(),
                'timezone'    => wp_timezone_string(),
                'multisite'   => is_multisite(),
            ],
            'versions' => [
                'wordpress' => get_bloginfo('version'),
                'php'       => PHP_VERSION,
                'wpos'      => WPOS_VERSION,
            ],
            'theme' => [
                'name'     => $theme->get('Name'),
                'version'  => $theme->get('Version'),
                'slug'     => $theme->get_stylesheet(),
                'is_block' => function_exists('wp_is_block_theme') && wp_is_block_theme(),
            ],
            'editor' => $editor,
            'builders' => [
                'elementor'     => defined('ELEMENTOR_VERSION') ? ELEMENTOR_VERSION : null,
                'elementor_pro' => defined('ELEMENTOR_PRO_VERSION') ? ELEMENTOR_PRO_VERSION : null,
                'divi'          => defined('ET_BUILDER_VERSION') ? ET_BUILDER_VERSION : null,
                'woocommerce'   => defined('WC_VERSION') ? WC_VERSION : null,
                'acf'           => function_exists('acf_get_field_groups'),
            ],
            'elementor_native' => self::elementorNativeSummary(),
            'active_plugins' => $plugins,
            'token' => [
                'name'  => RequestContext::tokenName(),
                'scope' => RequestContext::scope(),
                'scopes_explained' => [
                    'read'  => 'list and fetch content, media, builder trees, SEO data, diagnostics',
                    'write' => 'read + create, update and delete content, media, builder elements, SEO data',
                    'admin' => 'write + users, options, code snippets and one-off PHP, filesystem/database introspection, themes, imports',
                ],
            ],
            'tool_families' => [
                'wp_*'         => 'pages, posts, media, users, options, snippets, site header/footer, diagnostics',
                'gb_*'         => 'Gutenberg engine: block pages, templates, parts, patterns, menus and global styles, edited in drafts (listed while gb_status engine.enabled is true; guide gutenberg-engine)',
                'gutenberg_*'  => 'block-based page editing (deprecated aliases of gb_* while the Gutenberg engine is on)',
                'elementor_*'  => 'Elementor: native V4 abilities on Elementor 4.3+ (elementor_build_composition, elementor_manage_elements, design system), legacy element tree otherwise',
                'seo_*'        => 'WPOS SEO metadata, redirects, robots',
                'wp_rest_*'    => 'discover and call any REST route on the site',
                'wp_*_abilit*' => 'list and run any WordPress Abilities API ability (Elementor Pro, other plugins)',
            ],
        ];
    }

    /**
     * The short form of elementor_capabilities, so the first call already says
     * which Elementor path to take.
     *
     * @return array<string,mixed>
     */
    private static function elementorNativeSummary(): array
    {
        if (!defined('ELEMENTOR_VERSION')) {
            return ['available' => false, 'reason' => 'Elementor is not active.'];
        }

        $status = Abilities::elementorStatus();

        return [
            'available'            => $status['available'],
            'atomic_editor_active' => $status['atomic_editor_active'],
            'blockers'             => $status['blockers'],
            'abilities'            => count($status['abilities']),
            'use'                  => $status['available']
                ? 'el_status → el_get (outline) → el_build / el_apply on the draft → el_verify → el_publish (guide elementor-engine)'
                : 'el_status → el_get → el_apply / el_build with classic (V3) widgets → el_publish (guide elementor-engine); V4 building needs Elementor 4.3+',
        ];
    }

    /**
     * List REST routes registered on this site.
     *
     * @param string|null $namespace Only routes under this namespace, e.g. "wp/v2", "wpcursor-ewb/v2", "wc/v3".
     * @param string|null $search Substring the route path must contain.
     * @param int $limit Maximum routes to return (default 200).
     */
    #[McpTool(
        name: 'wp_rest_list_routes',
        description: 'List REST API routes registered on this site, with their methods. Filter by namespace (wp/v2, ' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . ', wc/v3, ...) or a path substring. Use wp_rest_describe_route for a route\'s arguments and wp_rest_call to invoke it.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function listRoutes(?string $namespace = null, ?string $search = null, int $limit = 200): array
    {
        RequestContext::requireScope(AccessTokens::SCOPE_READ, 'wp_rest_list_routes');

        $rows = [];
        $namespaces = [];
        foreach (rest_get_server()->get_routes() as $route => $handlers) {
            $ns = self::namespaceOf($route);
            $namespaces[$ns] = ($namespaces[$ns] ?? 0) + 1;

            if ($namespace !== null && $namespace !== '' && $ns !== trim($namespace, '/')) {
                continue;
            }
            if ($search !== null && $search !== '' && stripos($route, $search) === false) {
                continue;
            }
            if (RestBridge::isForbidden($route)) {
                continue;
            }

            $methods = [];
            foreach ($handlers as $handler) {
                foreach (array_keys((array) ($handler['methods'] ?? [])) as $m) {
                    $methods[$m] = true;
                }
            }
            $rows[] = ['route' => $route, 'methods' => array_keys($methods)];
        }

        $total = count($rows);
        $rows = array_slice($rows, 0, max(1, min($limit, 1000)));

        return [
            'namespaces' => $namespaces,
            'total'      => $total,
            'returned'   => count($rows),
            'routes'     => $rows,
        ];
    }

    /**
     * Describe one REST route: its methods and declared arguments.
     *
     * @param string $route The route as listed, e.g. "/wp/v2/posts" or "/wpcursor-ewb/v2/pages/(?P<id>\d+)". A concrete path like "/wp/v2/posts/12" is matched to its pattern.
     */
    #[McpTool(
        name: 'wp_rest_describe_route',
        description: 'Show the methods and declared arguments (names, types, required, enum, description) of one REST route, so wp_rest_call can be used correctly.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function describeRoute(string $route): array
    {
        RequestContext::requireScope(AccessTokens::SCOPE_READ, 'wp_rest_describe_route');

        $route = '/' . ltrim($route, '/');
        $routes = rest_get_server()->get_routes();
        $match = null;

        if (isset($routes[$route])) {
            $match = $route;
        } else {
            foreach ($routes as $pattern => $handlers) {
                if (preg_match('#^' . $pattern . '$#i', $route)) {
                    $match = $pattern;
                    break;
                }
            }
        }

        if ($match === null || RestBridge::isForbidden($match)) {
            throw new ToolCallException("No reachable REST route matches {$route}. Use wp_rest_list_routes to discover routes.");
        }

        $endpoints = [];
        foreach ($routes[$match] as $handler) {
            $args = [];
            foreach ((array) ($handler['args'] ?? []) as $name => $spec) {
                $spec = is_array($spec) ? $spec : [];
                $args[$name] = array_filter([
                    'type'        => $spec['type'] ?? null,
                    'required'    => $spec['required'] ?? null,
                    'default'     => $spec['default'] ?? null,
                    'enum'        => $spec['enum'] ?? null,
                    'description' => $spec['description'] ?? null,
                ], static fn ($v) => $v !== null);
            }
            $endpoints[] = [
                'methods' => array_keys((array) ($handler['methods'] ?? [])),
                'args'    => $args,
            ];
        }

        return [
            'route'     => $match,
            'scope'     => [
                'GET'    => RestBridge::scopeFor('GET', $match),
                'POST'   => RestBridge::scopeFor('POST', $match),
                'DELETE' => RestBridge::scopeFor('DELETE', $match),
            ],
            'endpoints' => $endpoints,
        ];
    }

    /**
     * Call any REST route on this site.
     *
     * @param string $method HTTP method: GET, POST, PUT, PATCH or DELETE.
     * @param string $route Concrete route path, e.g. "/wp/v2/posts/12" or "/wpcursor-ewb/v2/pages".
     * @param array<string,mixed>|null $params Query parameters for GET/DELETE, JSON body for the rest.
     */
    #[McpTool(
        name: 'wp_rest_call',
        description: 'Invoke any REST route on this site as an administrator: WordPress core (/wp/v2/...), this plugin (/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/...), WooCommerce (/wc/v3/...) and other plugins. GET needs read scope, other methods write scope, and routes touching users, options, code, themes or raw data need admin scope. Routes that manage the site\'s own credentials, install code, or reach Elementor\'s abilities around their scope (/elementor/v1/mcp-proxy, /elementor/mcp, /wp-abilities/v1/.../run) are never reachable; Elementor\'s own REST namespaces need admin.',
        annotations: new ToolAnnotations(openWorldHint: false)
    )]
    public function restCall(
        string $method,
        string $route,
        #[Schema(type: 'object')]
        ?array $params = null
    ) {
        $method = strtoupper(trim($method));
        if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            throw new ToolCallException('method must be one of GET, POST, PUT, PATCH, DELETE.');
        }
        return RestBridge::call($method, $route, $params ?? []);
    }

    /**
     * List abilities registered through the WordPress Abilities API (WP 6.9+).
     *
     * @param string|null $search Substring to match against ability names and descriptions.
     * @param bool $with_schemas Include input/output schemas.
     */
    #[McpTool(
        name: 'wp_list_abilities',
        description: 'List abilities plugins registered through the WordPress Abilities API (WordPress 6.9+), each with the token scope wp_run_ability needs for it. Elementor 4.3+ registers its editor here only when its own MCP setting is on; elementor_capabilities lists Elementor\'s abilities either way. Returns supported:false on older WordPress.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function listAbilities(?string $search = null, bool $with_schemas = false): array
    {
        // A listing is a read whatever the verb the route takes.
        $payload = RestBridge::call('POST', '/' . \WPOS\Core\LegacyProtocol::NS_V1 . '/introspect/abilities-list', [
            'search'       => $search,
            'with_schemas' => $with_schemas,
        ], AccessTokens::SCOPE_READ);

        // The route answers for wp-introspect, whose "runnable" means
        // read-only. Over the site MCP a token's scope decides, so say which.
        if (is_array($payload) && isset($payload['data']['abilities']) && is_array($payload['data']['abilities'])) {
            foreach ($payload['data']['abilities'] as &$row) {
                if (!is_array($row) || !isset($row['name'])) {
                    continue;
                }
                $row['scope'] = Abilities::scopeFor((string) $row['name']);
                $row['runnable'] = !empty($row['exposed']);
            }
            unset($row);
        }

        return $payload;
    }

    /**
     * Run an ability registered through the WordPress Abilities API.
     *
     * @param string $name Ability name, e.g. "elementor/manage-site-parts" or "my-plugin/get-stats".
     * @param array<string,mixed>|null $input Input matching the ability's input schema (wp_list_abilities with with_schemas:true shows it).
     */
    #[McpTool(
        name: 'wp_run_ability',
        description: 'Run any ability a plugin exposed through the WordPress Abilities API. Elementor\'s abilities run whether or not Elementor registered them with WordPress. Scope: read-only abilities and resources need read; Elementor\'s document edits (build-composition, manage-elements, create-preview-link) need write; publish-document and update-page-settings change the live page without a draft and need admin (to publish with write, use el_publish / el_settings); every other mutating ability, Elementor\'s kit-level ones included, needs admin. The Elementor abilities also have typed elementor_* tools; use this for the rest (Elementor Pro site parts, list-posts, create-page, other plugins).'
    )]
    public function runAbility(
        string $name,
        #[Schema(type: 'object')]
        ?array $input = null
    ): array {
        $envelope = Abilities::run($name, $input);

        return is_array($envelope) ? $envelope : ['result' => $envelope];
    }

    /**
     * What stands between this site's plugins and their abilities.
     *
     * @param bool $rescan Re-read every active plugin's source instead of the per-version cache.
     */
    #[McpTool(
        name: 'wp_abilities_gates',
        description: 'Plugins on this site that can register WordPress abilities but are gated: known providers (ACF, Jetpack, Elementor Atomic Editor, Stripe, PayPal, Fluent Forms, UAE, ...) with the exact gate and whether WPOS can open it; dormant plugins whose source ships Abilities API code yet registers nothing (with the files to read); stored rules; the owner\'s exposure overrides. A provider with gated=false and callable_now=true needs nothing: use its tools. Call this when a plugin\'s abilities are missing from wp_list_abilities.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function abilitiesGates(bool $rescan = false): array
    {
        RequestContext::requireScope(AccessTokens::SCOPE_READ, 'wp_abilities_gates');

        return Gates::status($rescan);
    }

    /**
     * Open (or close) a gate so a plugin's abilities register.
     *
     * @param string|null $provider Known provider id from wp_abilities_gates, e.g. "acf", "jetpack", "elementor".
     * @param bool $enabled true to open, false to close (providers, rules and expose).
     * @param array<string,mixed>|null $rule A new rule for a plugin WPOS does not know: {type:"filter_true"|"filter_false", hook, label, plugin} | {type:"option", option, value, label, plugin} | {type:"constant", name, value, label, plugin} | {type:"php", code, label, plugin}. Applied at plugins_loaded priority 0 on every request.
     * @param string|null $rule_id An existing rule to enable/disable (with enabled) or delete (with delete:true).
     * @param bool $delete Delete rule_id.
     * @param string|null $expose An ability name whose author left it unexposed; with enabled:true WPOS flips show_in_rest at registration so agents can run it (and mcp.public too when mcp_public is on).
     * @param bool|null $mcp_public Offer WPOS's own abilities to WordPress's official MCP adapter (true) or stop (false). Off by default: calls through that adapter skip WPOS credits, scopes and audit. Only with the owner's explicit say-so.
     */
    #[McpTool(
        name: 'wp_abilities_open_gate',
        description: 'Turn a plugin\'s abilities on. For a known provider pass its id. For a dormant plugin, first read its source (wp_fs_read on the ability_files from wp_abilities_gates), find what guards add_action(\'wp_abilities_api_init\', ...) — an option, a filter defaulting to false, a constant — and pass a rule that opens it. Then call wp_list_abilities to verify, and delete the rule if nothing registered. Needs admin scope: rules run as site code on every request. Rules exist only where the edition includes the rules engine; the WordPress.org edition (AI Agent for WPOS) refuses them, so there pass a known provider id only, and otherwise tell the user how to enable the plugin\'s abilities in its own settings. mcp_public:true|false (owner\'s say-so only) switches whether WPOS\'s own abilities appear on WordPress\'s official MCP adapter, which skips WPOS credits, scopes and audit; off by default.'
    )]
    public function abilitiesOpenGate(
        ?string $provider = null,
        bool $enabled = true,
        #[Schema(type: 'object')] ?array $rule = null,
        ?string $rule_id = null,
        bool $delete = false,
        ?string $expose = null,
        ?bool $mcp_public = null
    ): array {
        RequestContext::requireScope(AccessTokens::SCOPE_ADMIN, 'wp_abilities_open_gate');

        $result = null;
        if ($provider !== null && $provider !== '') {
            $result = Gates::setProvider($provider, $enabled);
        } elseif ($rule !== null) {
            $result = Gates::addRule($rule, 'agent');
        } elseif ($rule_id !== null && $rule_id !== '') {
            $result = $delete ? Gates::deleteRule($rule_id) : Gates::setRuleEnabled($rule_id, $enabled);
        } elseif ($expose !== null && $expose !== '') {
            $result = Gates::expose($expose, $enabled);
        } elseif ($mcp_public !== null) {
            Gates::setMcpPublic($mcp_public);
            \WPOS\Chat\Security::logEventAlways($mcp_public ? 'abilities_mcp_adapter_enabled' : 'abilities_mcp_adapter_disabled', ['via' => 'site_mcp']);
            $result = true;
        } else {
            throw new ToolCallException('Pass one of: provider, rule, rule_id, expose or mcp_public.');
        }

        if (is_wp_error($result)) {
            throw new ToolCallException($result->get_error_message());
        }

        return [
            'done'   => true,
            'rule'   => is_array($result) ? $result : null,
            'note'   => 'Gates open at plugins_loaded, so the change shows on the next request: call wp_list_abilities now to verify.',
            'gates'  => Gates::status(),
        ];
    }

    private static function namespaceOf(string $route): string
    {
        $parts = explode('/', ltrim($route, '/'));
        if (count($parts) >= 2 && preg_match('/^v\d+/', $parts[1])) {
            return $parts[0] . '/' . $parts[1];
        }
        return $parts[0] ?? '';
    }
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
