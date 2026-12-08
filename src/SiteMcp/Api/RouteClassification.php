<?php
/**
 * The route classification table behind wp_api_search / wp_api_details /
 * wp_api_read / wp_api_write.
 *
 * DEFAULT DENY. A route is reachable through wp_api_* only when a row below
 * names it and says reach = open (or approval, once the approval path exists).
 * A route no row matches is unreachable AND fails the census test
 * (tests/Unit/SiteMcp/RouteClassificationTest.php and its live twin), so a new
 * route, a new plugin version or a new third-party namespace cannot become
 * reachable by being forgotten.
 *
 * Rows are matched in order, first match wins, against
 * RestBridge::forMatching($route): decoded, slash-collapsed, query-stripped,
 * lower-cased. Put the narrowest row first.
 *
 * Row keys
 *   id           stable name used in audit rows and error messages
 *   p            anchored regex over the normalised route
 *   m            HTTP methods the row applies to (null = all)
 *   class        content | builder | media | seo | commerce | commerce_money | code |
 *                users | site_config | taxonomy | introspect | fetch_url |
 *                discovery | internal | forbidden
 *   reach        open     reachable now
 *                approval reachable only with T2 WP-admin approval (path not shipped:
 *                         wp_api_write answers with a structured "needs approval" error)
 *                never    never reachable through wp_api_* (use the dedicated tool, or not at all)
 *   scope        token scope for GET (read|write|admin)
 *   wscope       token scope for POST/PUT/PATCH/DELETE
 *   tier         T0 auto | T1 confirm (confirm_token) | T2 WP-admin approval | T3 deny.
 *                Applies to mutating methods; a GET is always T0.
 *   flags        untrusted_output  response carries visitor/customer-authored text (taint)
 *                fetches_url       the route makes server-side HTTP requests (SSRF class)
 *                stores_code       the body is stored and later executed or served as code
 *                destructive       DELETE or irreversible; drives destructiveHint + confirm
 *                money             moves or can move money
 *                bulk              one call can touch many objects
 *   deny_fields  request fields wp_api_write refuses (exact names, or "prefix*")
 *   note         why, with the research citation where there is one
 *   hint         the dedicated tool to use instead, shown when the row refuses a call (GB-BRIDGE)
 *   when         null, or a condition the row applies under (WHEN_GB_ENGINE); otherwise the
 *                next matching row decides
 *
 * Scope floor: RestBridge::scopeFor() stays authoritative. The audit test
 * asserts this table is never LESS strict than it for any known route, so the
 * table can only tighten.
 *
 * @package WPOS\SiteMcp\Api
 */

namespace WPOS\SiteMcp\Api;

defined('ABSPATH') || exit;

use WPOS\SiteMcp\RestBridge;

final class RouteClassification
{
    public const REACH_OPEN = 'open';
    public const REACH_APPROVAL = 'approval';
    public const REACH_NEVER = 'never';

    public const CLASSES = [
        'content', 'builder', 'media', 'seo', 'commerce', 'commerce_money', 'code', 'users',
        'site_config', 'taxonomy', 'introspect', 'fetch_url', 'discovery', 'internal', 'forbidden',
    ];

    private const READ_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    /** @var list<array<string,mixed>>|null */
    private static ?array $rules = null;

    /** The engine tool each GB-BRIDGE row points to (06 §8). */
    public const GB_HINTS = [
        'templates' => 'Edit block templates and template parts with the gb_* tools: gb_get, then gb_apply / gb_build / gb_push on doc "template:<theme>//<slug>" or "template_part:<theme>//<slug>" (drafted in an override draft, live after gb_publish); gb_create kind template / template_part for a new one; gb_discard what "customization" resets one to the theme file. Guide gutenberg-engine.',
        'global-styles' => 'Change global styles with gb_kit (staged; read them with gb_kit_get), then gb_publish items ["kit"] to make them live. Guide gutenberg-engine.',
        'navigation' => 'Edit navigation menus with the gb_* tools: gb_create kind navigation for a new one, gb_get / gb_apply / gb_push on doc "navigation:<id>" for an existing one. Guide gutenberg-engine.',
        'blocks' => 'Edit synced patterns with the gb_* tools: gb_create kind pattern for a new one, gb_get / gb_apply / gb_push on doc "pattern:<id>" for an existing one, gb_publish to make a draft live. Guide gutenberg-engine.',
    ];

    /**
     * Classify one request. null = unclassified = unreachable.
     *
     * @return array<string,mixed>|null the matching row plus resolved `scope`, `tier`, `reach`
     */
    public static function classify(string $method, string $route): ?array
    {
        $method = strtoupper($method);
        $norm = RestBridge::forMatching($route);

        // Dot segments, control characters, backslashes and double encoding are
        // never a legitimate REST path. WordPress does not resolve ".." itself,
        // so a prefix-matching row must not be allowed to vouch for a path that
        // means something else downstream.
        if (self::pathRefusal($route) !== null) {
            return self::resolve(self::row('path-guard', '#.#', null, 'forbidden', 'never', 'admin', 'admin', 'T3', [], [], (string) self::pathRefusal($route)), $method);
        }

        // The bridge's own forbidden list stays the single source of truth for
        // credentials, migration, handover and self-MCP routes.
        if (RestBridge::isForbidden($route)) {
            return self::resolve(self::row('bridge-forbidden', '#.#', null, 'forbidden', 'never', 'admin', 'admin', 'T3', [], [], 'RestBridge::FORBIDDEN_PATTERNS'), $method);
        }

        foreach (self::rules() as $rule) {
            if ($rule['m'] !== null && !in_array($method, $rule['m'], true)) {
                continue;
            }
            if (!self::applies($rule)) {
                continue;
            }
            if (preg_match($rule['p'], $norm) === 1) {
                return self::resolve($rule, $method);
            }
        }
        return null;
    }

    /** Why a route string is refused before classification, or null when it is acceptable. */
    public static function pathRefusal(string $route): ?string
    {
        if (preg_match('/[\x00-\x1f\x7f]/', $route) === 1) {
            return 'control character in route';
        }
        if (str_contains($route, '\\')) {
            return 'backslash in route';
        }
        $once = rawurldecode($route);
        if (preg_match('/[\x00-\x1f\x7f]/', $once) === 1) {
            return 'encoded control character in route';
        }
        if (str_contains($once, '%')) {
            return 'double-encoded route';
        }
        $path = (string) preg_replace('#[?\#].*$#', '', $once);
        foreach (explode('/', str_replace('\\', '/', $path)) as $seg) {
            if ($seg === '.' || $seg === '..') {
                return 'dot segment in route';
            }
        }
        return null;
    }

    /** Is this request reachable through wp_api_*? (Approval-only counts as not reachable until it ships.) */
    public static function isReachable(string $method, string $route): bool
    {
        $c = self::classify($method, $route);
        return $c !== null && $c['reach'] === self::REACH_OPEN;
    }

    /**
     * @param array<string,mixed> $rule
     * @return array<string,mixed>
     */
    private static function resolve(array $rule, string $method): array
    {
        $read = in_array($method, self::READ_METHODS, true);
        $rule['method'] = $method;
        $rule['resolved_scope'] = $read ? $rule['scope'] : $rule['wscope'];
        $rule['resolved_tier'] = $read ? 'T0' : $rule['tier'];
        // A mutating call on a row that needs approval is not open today.
        $reach = $rule['reach'];
        if (!$read && $reach === self::REACH_OPEN) {
            if ($rule['tier'] === 'T3') {
                $reach = self::REACH_NEVER;      // writes denied on a read-only row
            } elseif ($rule['tier'] === 'T2') {
                $reach = self::REACH_APPROVAL;   // needs WP-admin approval, which has not shipped
            }
        }
        $rule['resolved_reach'] = $reach;
        $rule['reach'] = $rule['resolved_reach'];
        return $rule;
    }

    /**
     * Turn a route PATTERN as WordPress reports it (regex groups intact) into a
     * concrete sample route, so a pattern from the route census can be run
     * through classify(). Named groups become 1 (ids) or a plausible slug.
     */
    public static function sampleFor(string $pattern): string
    {
        $out = '';
        $n = strlen($pattern);
        for ($i = 0; $i < $n; $i++) {
            $ch = $pattern[$i];
            if ($ch === '(' ) {
                // find the balanced end of the group
                $depth = 0;
                $j = $i;
                for (; $j < $n; $j++) {
                    if ($pattern[$j] === '\\') {
                        $j++;
                        continue;
                    }
                    if ($pattern[$j] === '(') {
                        $depth++;
                    } elseif ($pattern[$j] === ')') {
                        $depth--;
                        if ($depth === 0) {
                            break;
                        }
                    }
                }
                $group = substr($pattern, $i, $j - $i + 1);
                $out .= self::sampleGroup($group);
                $i = $j;
                // swallow a quantifier right after the group
                if ($i + 1 < $n && in_array($pattern[$i + 1], ['?', '*', '+'], true)) {
                    $i++;
                }
                continue;
            }
            if ($ch === '\\' && $i + 1 < $n) {
                $out .= $pattern[$i + 1];
                $i++;
                continue;
            }
            $out .= $ch;
        }
        return $out;
    }

    private static function sampleGroup(string $group): string
    {
        if (preg_match('/^\(\?P?<(\w+)>/', $group, $m)) {
            $name = $m[1];
            if (str_contains($group, '\\d') || str_contains($group, '0-9]') && !str_contains($group, 'a-z')) {
                return '1';
            }
            return match (true) {
                $name === 'post_type' || $name === 'type' || $name === 'taxonomy' => 'post',
                str_contains($name, 'uuid') => '11111111-1111-1111-1111-111111111111',
                $name === 'plugin' => 'hello-dolly/hello',
                $name === 'stylesheet' => 'twentytwentyfive',
                $name === 'namespace' => 'core',
                default => 'x1',
            };
        }
        return 'x1';
    }

    /** All rows, validated once. @return list<array<string,mixed>> */
    public static function rules(): array
    {
        return self::$rules ??= self::build();
    }

    /**
     * @param list<string> $flags
     * @param list<string> $deny
     * @return array<string,mixed>
     */
    private static function row(string $id, string $p, ?array $m, string $class, string $reach, string $scope, string $wscope, string $tier, array $flags = [], array $deny = [], string $note = '', string $hint = '', ?string $when = null): array
    {
        return ['id' => $id, 'p' => $p, 'm' => $m, 'class' => $class, 'reach' => $reach, 'scope' => $scope, 'wscope' => $wscope,
            'tier' => $tier, 'flags' => $flags, 'deny_fields' => $deny, 'note' => $note, 'hint' => $hint, 'when' => $when];
    }

    /**
     * Rows that apply only while a condition holds. WHEN_GB_ENGINE: the Gutenberg Engine flag
     * wpos_gb_engine (GB-BRIDGE, spec/gutenberg-engine/06 §8): while it is off the gb_* tools are not
     * listed, so raw writes keep their previous rows and nothing changes.
     */
    public const WHEN_GB_ENGINE = 'gb_engine';

    /** Test seam: force the Gutenberg Engine condition (null = Engine::enabled()). */
    private static ?bool $gbEngine = null;

    public static function forceGbEngine(?bool $on): void
    {
        self::$gbEngine = $on;
    }

    public static function gbEngineOn(): bool
    {
        return self::$gbEngine ?? \WPOS\GutenbergEngine\Engine::enabled();
    }

    /** @param array<string,mixed> $rule */
    private static function applies(array $rule): bool
    {
        return match ($rule['when'] ?? null) {
            null => true,
            self::WHEN_GB_ENGINE => self::gbEngineOn(),
            default => false,
        };
    }

    /** @return list<array<string,mixed>> */
    private static function build(): array
    {
        $r = [];
        $add = static function (string $id, string $p, string $class, string $reach, string $scope, string $wscope, string $tier, array $flags = [], array $deny = [], string $note = '', ?array $m = null, string $hint = '', ?string $when = null) use (&$r): void {
            $r[] = self::row($id, $p, $m, $class, $reach, $scope, $wscope, $tier, $flags, $deny, $note, $hint, $when);
        };

        /* ---- 1. NEVER: reachable-by-default hazards (security-of-loosening 2.3) ---- */
        $add('core-plugins', '#^/wp/v2/plugins#', 'forbidden', 'never', 'admin', 'admin', 'T3', [], [], 'plugin install/activate by slug is remote code execution as admin; refused until the plugin-updates HITL path exists');
        $add('core-themes', '#^/wp/v2/themes#', 'forbidden', 'never', 'admin', 'admin', 'T3', [], [], 'same class as plugins');
        $add('core-block-directory', '#^/wp/v2/block-directory#', 'forbidden', 'never', 'admin', 'admin', 'T3', [], [], 'installs third-party block plugins');
        $add('core-user-sessions', '#^/wp/v2/users/[^/]+/(sessions|application-passwords)#', 'forbidden', 'never', 'admin', 'admin', 'T3');
        $add('core-batch', '#^/batch/v1#', 'forbidden', 'never', 'admin', 'admin', 'T3', [], [], 'sub-requests would skip this table');
        $add('core-abilities-rest', '#^/wp-abilities/v1#', 'forbidden', 'never', 'admin', 'admin', 'T3', [], [], 'ability runs have their own scope gate (wp_run_ability); the REST door would bypass it');
        $add('core-url-details', '#^/wp-block-editor/v1/url-details#', 'fetch_url', 'never', 'read', 'read', 'T3', ['fetches_url'], [], 'SSRF primitive at read scope; reachable only after DNS-pinned public-only fetch exists (publicHttp.js approach)');
        $add('core-oembed-proxy', '#^/oembed/1\.0/proxy#', 'fetch_url', 'never', 'read', 'read', 'T3', ['fetches_url'], [], 'SSRF primitive');
        $add('ewb-datasource-fetch', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/datasource/(test|preview)#', 'fetch_url', 'never', 'admin', 'admin', 'T3', ['fetches_url'], [], 'fetches arbitrary URLs and (per Atif review) can read options; use datasource_test once guarded');
        $add('woo-legacy-ns', '#^/wc/v[12](/|$)#', 'forbidden', 'never', 'admin', 'admin', 'T3', [], [], 'legacy namespaces: use wc/v3');
        $add('woo-store-api', '#^/wc/store(/|$)#', 'forbidden', 'never', 'read', 'admin', 'T3', [], [], 'shopper session API (cart, checkout, payment initiation); not an operator API');
        $add('woo-admin', '#^/wc-admin(/|$)#', 'forbidden', 'never', 'admin', 'admin', 'T3', [], [], 'includes onboarding plugin installs');
        $add('ewb-seo-engine-ops', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/seo/(engine|migrate|canary|verify-parity)#', 'internal', 'never', 'admin', 'admin', 'T3', [], [], 'changes what renders <head> on every page; operators/UI only');
        $add('ewb-bundles-export', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/bundles/export#', 'code', 'never', 'admin', 'admin', 'T3', ['stores_code', 'bulk'], [], 'exports whole code bundles; dedicated widget_bundle tool');
        $add('agentseo-public-docs', '#^/agentseo/v1/(openapi|well-known)#', 'internal', 'never', 'read', 'admin', 'T3', [], [], 'public discovery documents served by the SEO engine; no agent use');
        $add('ewb-bundles-import', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/(bundles/(import|preview)|widgets/(import|sync))#', 'code', 'never', 'admin', 'admin', 'T3', ['stores_code', 'bulk'], [], 'imports code-bearing bundles; dedicated widget_bundle tool + approval');
        $add('ewb-introspect-api', '#^/' . \WPOS\Core\LegacyProtocol::NS_V1 . '/introspect/api#i', 'introspect', 'never', 'admin', 'admin', 'T3', [], [], 'the wp_api_* door itself (ApiGateway); never a target of wp_rest_call or of wp_api_*, and only registered-as-open while the v2 tool surface is on for the site');
        $add('ewb-introspect', '#^/' . \WPOS\Core\LegacyProtocol::NS_V1 . '/introspect#', 'introspect', 'never', 'admin', 'admin', 'T3', [], [], 'dedicated tools (wp_db_query, wp_fs_*, wp_log_tail, ...) own this; no second door');

        /* ---- 2. WPOS plugin namespaces (matrix families) ---- */
        $add('ewb-wc-templates', '#^/' . \WPOS\Core\LegacyProtocol::NS_V1 . '/wc-templates#', 'commerce', 'open', 'read', 'write', 'T1', ['stores_code'], [], 'Twig override templates run through the sandbox', null);
        $add('ewb-v1-reference', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V1 . '/reference#', 'discovery', 'open', 'read', 'read', 'T0', [], [], 'static reference data');
        $add('ewb-v1-template-part-mtimes', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V1 . '/template-part-mtimes#', 'internal', 'never', 'read', 'read', 'T3');
        $add('ewb-v1-rest', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V1 . '(/|$)#', 'internal', 'never', 'admin', 'admin', 'T3', [], [], 'health, mcp, oauth, keys, update cache, ultra provisioning: namespace is wholly infrastructure');
        $add('ewb-v1-main', '#^/' . \WPOS\Core\LegacyProtocol::NS_V1 . '(/|$)#', 'internal', 'never', 'admin', 'admin', 'T3', [], [], 'chat, license, handoff, hosting, composio, google, jotform, migrate, transfer, skills, settings: wholly infrastructure');
        $add('bridge-ns', '#^/' . \WPOS\Core\LegacyProtocol::NS_BRIDGE_V1 . '(/|$)#', 'internal', 'never', 'admin', 'admin', 'T3', [], [], 'builder bridge is backend-only (see RestBridge note)');

        $add('ewb-users', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/users#', 'users', 'open', 'admin', 'admin', 'T2', ['untrusted_output'], ['roles', 'role', 'password', 'capabilities', 'caps', 'allcaps', 'user_pass', 'meta_input'], 'writes need WP-admin approval; privilege fields are refused outright (security-of-loosening 2.3 item 2)');
        $add('ewb-options', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/(options|options-|permalink-structure|privacy)#', 'site_config', 'open', 'admin', 'admin', 'T1', ['destructive'], ['siteurl', 'home', 'active_plugins', 'default_role', 'users_can_register', 'admin_email', 'template', 'stylesheet', 'wpos_*', 'wpos_abilities_mcp_public'], 'OptionsEndpoints BLOCKED_EXACT/PREFIXES remain the authority; field names here are a second layer');
        $add('ewb-snippets-exec', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/snippets/(execute-once|validate)$#', 'code', 'open', 'admin', 'admin', 'T2', ['stores_code'], [], 'one-shot PHP: approval bound to code hash');
        $add('ewb-snippets', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/snippets#', 'code', 'open', 'admin', 'admin', 'T2', ['stores_code', 'destructive'], [], 'persistent code is the RCE boundary: activation = T2');
        $add('ewb-file-editor', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/file-editor#', 'code', 'open', 'admin', 'admin', 'T2', ['stores_code'], [], 'plugin file editor (PluginFileGuard); writes T2');
        $add('ewb-themes', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/themes#', 'builder', 'open', 'admin', 'admin', 'T1', ['stores_code'], [], 'WPOS design themes (not WP themes)');
        $add('ewb-templates', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/templates#', 'builder', 'open', 'read', 'write', 'T1', ['stores_code'], [], 'WPOS display templates (stored only, not rendered on the front end; use cpt-templates or the site header/footer); stored Twig is sandboxed');
        $add('ewb-components', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/components#', 'builder', 'open', 'read', 'write', 'T1', ['stores_code']);
        $add('ewb-widgets-delete', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/(widgets|pages/[^/]+/widgets|preview-page)(/|$)#', 'builder', 'open', 'read', 'write', 'T1', ['stores_code', 'destructive'], [], 'unfiltered_html second capability stays in RouteCapabilityGate', ['DELETE']);
        $add('ewb-widgets-bulk', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/widgets/bulk-#', 'builder', 'open', 'read', 'write', 'T1', ['stores_code', 'bulk']);
        $add('ewb-widgets', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/(widgets|pages/[^/]+/widgets|preview-page|search/code)(/|$)#', 'builder', 'open', 'read', 'write', 'T0', ['stores_code'], [], 'unfiltered_html second capability stays in RouteCapabilityGate');
        $add('ewb-debug', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/debug(/|$)#', 'introspect', 'open', 'admin', 'admin', 'T0', [], [], 'widget/page diagnostics (read)');
        $add('ewb-design-system', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/design-system$#', 'introspect', 'open', 'admin', 'admin', 'T0', [], [], 'read-only snapshot of the site design (theme.json, Global Styles, kit) for the Command Center');
        $add('ewb-builder-delete', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/(elementor/|gutenberg/)#', 'builder', 'open', 'read', 'write', 'T1', ['destructive'], [], 'removes an element or block from a page: confirm like widget deletes', ['DELETE']);
        $add('ewb-content-delete', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/(pages|posts|media|images|fonts|seo/redirects)(/|$)#', 'content', 'open', 'read', 'write', 'T1', ['destructive'], [], 'DELETE may be permanent (force=true; attachments, fonts, post meta and redirects have no trash): confirm like widget deletes', ['DELETE']);
        $add('ewb-seo-schema-regenerate', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/seo/schema/regenerate-generated$#', 'seo', 'open', 'read', 'write', 'T1', ['bulk'], [], 'site-wide rebuild of stored JSON-LD (up to 100 posts per call): confirm_token on wp_api_write; the dedicated seo_regenerate_generated_schema tool is the normal path');
        $add('ewb-seo-meta', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/seo(/|$)#', 'seo', 'open', 'read', 'write', 'T0', ['untrusted_output'], [], 'engine ops are matched earlier and never reachable');
        $add('ewb-images', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/images(/|$)#', 'media', 'open', 'read', 'write', 'T0', ['bulk']);
        $add('ewb-optimization', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/optimization(/|$)#', 'site_config', 'open', 'admin', 'admin', 'T1', ['fetches_url'], [], 'pagespeed fetches the public site URL only; keep admin');
        // EWB #668: the editor posts its block schema snapshot here (cookie + nonce, manage_options); over MCP a
        // write would replace the schema every agent reads, so it is admin. gutenberg/validate stays on the generic row
        // (a raw POST is write, as RestBridge::scopeFor says); the dedicated read-only tool gutenberg_validate_blocks
        // asks for read scope itself.
        $add('ewb-gutenberg-block-schema', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/gutenberg/block-schema(/|$)#', 'builder', 'open', 'admin', 'admin', 'T1', [], [], 'the block editor schema snapshot every agent reads: admin');
        $add('ewb-gutenberg', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/gutenberg(/|$)#', 'content', 'open', 'read', 'write', 'T0');
        // Elementor Engine (spec/elementor-engine/06 §1, §3). Kit writes and raw abilities are admin
        // whatever the method (RestBridge::ADMIN_PATTERNS follow-up in the engine WORKPLAN);
        // whole-tree replace and draft discard are destructive.
        $add('ewb-el-admin', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/el/(kit/ops|abilities/)#', 'builder', 'open', 'admin', 'admin', 'T1', [], [], 'site-wide design system writes and raw Elementor abilities: admin scope (06 §3)');
        $add('ewb-el-destructive', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/el/documents/\d+/(tree|discard)$#', 'builder', 'open', 'read', 'write', 'T1', ['destructive'], [], 'el_push replaces the whole tree; el_discard deletes the draft (06 §2 delete classification)');
        $add('ewb-el', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/el(/|$)#', 'builder', 'open', 'read', 'write', 'T0', [], [], 'Elementor Engine el_* routes; writes stage in the acting user\'s draft and are undoable');
        // Gutenberg Engine (spec/gutenberg-engine/06 §1, §4, §5). Kit writes, whole-site plans and raw
        // abilities are admin whatever the method (RestBridge::ADMIN_PATTERNS); whole-tree replace and
        // discard are destructive (06 §5).
        $add('ewb-gb-admin', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/gb/(kit/ops|site|theme|abilities/)#', 'builder', 'open', 'admin', 'admin', 'T1', [], [], 'global styles writes, whole-site plans, theme files and raw abilities: admin scope (06 §4); POST /gb/theme action "status" is read (RestBridge::scopeForCall)');
        $add('ewb-gb-destructive', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/gb/(document/tree|discard)$#', 'builder', 'open', 'read', 'write', 'T1', ['destructive'], [], 'gb_push replaces the whole tree; gb_discard deletes drafts or resets a template (06 §5)');
        $add('ewb-gb', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/gb(/|$)#', 'builder', 'open', 'read', 'write', 'T0', [], [], 'Gutenberg Engine gb_* routes; writes stage in drafts and are undoable');
        $add('ewb-elementor-elements','#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/elementor/#', 'builder', 'open', 'read', 'write', 'T0', [], [], 'legacy V3 element tree: deleted when native abilities are verified');
        $add('ewb-media', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/media(/|$)#', 'media', 'open', 'read', 'write', 'T0', ['fetches_url'], [], 'upload by URL fetches: SSRF guard required before agents may pass URLs here');
        $add('ewb-preview-link', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/posts/\d+/preview-link$#', 'content', 'open', 'write', 'write', 'T0', [], [], 'mints a single-use URL that shows unpublished content to anyone holding it: write scope (PG-096)');
        $add('ewb-content', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/(pages|posts|post-types|fonts|cpt-post-types)(/|$)#', 'content', 'open', 'read', 'write', 'T0', ['untrusted_output']);
        $add('ewb-site-parts', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/(site-header|site-footer|site-header-footer|site-404|cpt-templates)(/|$)#', 'builder', 'open', 'read', 'write', 'T1');
        $add('ewb-page-cache', '#^/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/cache(/|$)#', 'site_config', 'open', 'read', 'write', 'T0', [], [], 'host page cache / CDN: which caches the site has, and a purge (PG-059); a purge changes no content');

        /* ---- 3. WordPress core ---- */
        // Elementor's post types on core's REST controller (spec/elementor-engine/06 §6: Elementor's editor
        // routes are admin). Elementor itself allows them to manage_options only: the template library through
        // a rest_pre_dispatch guard (includes/template-library/sources/local.php:268-271, 1901-1911, 4.3.5),
        // floating buttons through their post capabilities (modules/floating-buttons/module.php:390-424, 4.3.5).
        // Pro's custom code is code injected into every page (modules/custom-code/module.php:178-186, Pro 4.3.2).
        // Elementor registers _elementor_data / _elementor_page_settings / _elementor_conditions as REST meta
        // (modules/wp-rest/classes/elementor-post-meta.php:14-160, 4.3.5); writing them here would skip the
        // engine's writer, CSS and draft rules, so they are refused: el_* is the door for Elementor content.
        $add('elementor-cpt-snippets', '#^/wp/v2/elementor_snippet(/|$)#', 'code', 'open', 'admin', 'admin', 'T2', ['stores_code', 'destructive'], ['_elementor_*'], 'Elementor Pro custom code: head/body code on every page; writes need approval');
        $add('elementor-cpt-delete', '#^/wp/v2/(elementor_library|e-floating-buttons)(/|$)#', 'builder', 'open', 'admin', 'admin', 'T1', ['stores_code', 'destructive'], ['_elementor_*'], 'deleting a template or floating button removes it from every page that shows it', ['DELETE']);
        $add('elementor-cpt', '#^/wp/v2/(elementor_library|e-floating-buttons)(/|$)#', 'builder', 'open', 'admin', 'admin', 'T1', ['stores_code'], ['_elementor_*'], 'Elementor templates (theme-builder headers, footers, popups) and floating buttons render site-wide; content goes through el_*, so Elementor meta is refused');
        // ElementsKit Lite's post types on core's REST controller, classified like elementor_library and
        // e-floating-buttons above: header/footer templates render site-wide (modules/header-footer/cpt.php:34-49,
        // ElementsKit Lite 4.0.8) and its content items are Elementor documents shown inside mega menus and tabs
        // (modules/dynamic-content/cpt.php:52-73); both are 'elementor'-supporting, so Elementor's document meta
        // is REST meta on them too and is refused: el_* is the door for their content.
        $add('elementskit-cpt-delete', '#^/wp/v2/(elementskit-template|elementskit-content)(/|$)#', 'builder', 'open', 'admin', 'admin', 'T1', ['stores_code', 'destructive'], ['_elementor_*'], 'deleting an ElementsKit header/footer template or content item removes it from every page that shows it', ['DELETE']);
        $add('elementskit-cpt', '#^/wp/v2/(elementskit-template|elementskit-content)(/|$)#', 'builder', 'open', 'admin', 'admin', 'T1', ['stores_code'], ['_elementor_*'], 'ElementsKit header/footer templates render site-wide and its content items render inside widgets; content goes through el_*, so Elementor meta is refused');
        $add('core-users', '#^/wp/v2/users(/|$)#', 'users', 'open', 'admin', 'admin', 'T2', ['untrusted_output'], ['roles', 'role', 'password', 'capabilities', 'caps', 'allcaps', 'meta'], 'creating or promoting users is privilege escalation; roles/password/capabilities refused outright');
        $add('core-settings', '#^/wp/v2/settings$#', 'site_config', 'open', 'admin', 'admin', 'T1', [], ['url', 'email', 'siteurl', 'home', 'default_role', 'users_can_register', 'admin_email', 'active_plugins', 'template', 'stylesheet', 'wpos_*'], 'core exposes a short fixed list but plugins add options to it; deny security options by name');
        $add('core-comments', '#^/wp/v2/comments(/|$)#', 'content', 'open', 'read', 'write', 'T1', ['untrusted_output', 'bulk'], [], 'visitor-authored text: taint source; writes T1 (injection-loop channel, security-of-loosening 2.3 item 8)');
        // Elementor document meta (_elementor_data, ...) is REST meta on every Elementor post type (Elementor 4.3.5
        // modules/wp-rest/classes/elementor-post-meta.php): refused here (RestBridge::ELEMENTOR_DOCUMENT_META).
        // GB-BRIDGE (spec/gutenberg-engine/06 §8, 09 §3): while the Gutenberg Engine is on, raw writes to block
        // templates, parts, global styles, navigation and synced patterns need WP-admin approval (T2) and name the
        // gb_* tool that does the job with drafts, validation and undo. Reads (GET) fall through to the rows below.
        $w = ['POST', 'PUT', 'PATCH', 'DELETE'];
        $add('core-gb-templates-write', '#^/wp/v2/(templates|template-parts)(/|$)#', 'builder', 'open', 'read', 'write', 'T2', ['stores_code', 'destructive'], [], 'block templates and parts are edited through the Gutenberg Engine (gb_*), which drafts them in an override and never deletes a theme file', $w,
            self::GB_HINTS['templates'], self::WHEN_GB_ENGINE);
        $add('core-gb-global-styles-write', '#^/wp/v2/global-styles(/|$)#', 'builder', 'open', 'read', 'write', 'T2', ['stores_code'], [], 'global styles change every page; the Gutenberg Engine stages them (gb_kit) and publishes them in one undoable save', $w,
            self::GB_HINTS['global-styles'], self::WHEN_GB_ENGINE);
        $add('core-gb-navigation-write', '#^/wp/v2/(navigation|wp_navigation)(/|$)#', 'content', 'open', 'read', 'write', 'T2', ['destructive'], RestBridge::ELEMENTOR_DOCUMENT_META, 'navigation menus are block documents edited through the Gutenberg Engine (gb_*)', $w,
            self::GB_HINTS['navigation'], self::WHEN_GB_ENGINE);
        $add('core-gb-blocks-write', '#^/wp/v2/(blocks|wp_block)(/|$)#', 'content', 'open', 'read', 'write', 'T2', ['destructive'], RestBridge::ELEMENTOR_DOCUMENT_META, 'synced patterns render on every page that uses them; edited through the Gutenberg Engine (gb_*)', $w,
            self::GB_HINTS['blocks'], self::WHEN_GB_ENGINE);
        $add('core-delete-permanent', '#^/wp/v2/(posts|pages|media|blocks|navigation|wp_block|wp_navigation|categories|tags|taxonomies|wp_pattern_category)(/|$)#', 'content', 'open', 'read', 'write', 'T1', ['destructive'], RestBridge::ELEMENTOR_DOCUMENT_META, 'DELETE is permanent for attachments and for terms, and for any post with force=true: confirm like widget deletes', ['DELETE']);
        $add('core-posts-pages-media', '#^/wp/v2/(posts|pages|media|blocks|navigation|wp_block|wp_navigation)(/|$)#', 'content', 'open', 'read', 'write', 'T0', ['untrusted_output'], RestBridge::ELEMENTOR_DOCUMENT_META, 'Elementor content goes through el_*: Elementor document meta is refused');
        $add('core-templates', '#^/wp/v2/(templates|template-parts|global-styles|font-families|font-collections)(/|$)#', 'builder', 'open', 'read', 'write', 'T1', ['stores_code'], [], 'global styles and templates change the whole site look');
        $add('core-menus', '#^/wp/v2/(menus|menu-items|menu-locations|sidebars|widgets|widget-types)(/|$)#', 'site_config', 'open', 'read', 'write', 'T1');
        $add('core-taxonomy', '#^/wp/v2/(categories|tags|taxonomies|wp_pattern_category)(/|$)#', 'taxonomy', 'open', 'read', 'write', 'T0');
        $add('core-block-renderer', '#^/wp/v2/block-renderer(/|$)#', 'discovery', 'open', 'read', 'write', 'T0', [], [], 'server-side render of a block (POST carries attributes; no persistence)');
        $add('core-meta-types', '#^/wp/v2/(types|statuses|search|block-types|block-patterns|pattern-directory)(/|$)#', 'discovery', 'open', 'read', 'read', 'T0', ['untrusted_output']);
        $add('core-icons-view-config', '#^/wp/v2/(icons|icon-collections|view-config)(/|$)#', 'discovery', 'open', 'read', 'read', 'T0', [], [], 'WordPress 7.x icon registry and view configuration: static, read-only discovery data');
        $add('core-entity-actions-fields', '#^/wp/v2/(entity-actions|entity-fields)$#', 'discovery', 'open', 'read', 'read', 'T0', [], [], 'WordPress 7.2 DataViews action and field definitions of a post type, taxonomy or root entity (GET ?kind=&name=; core requires the entity\'s edit or manage capability): read-only discovery data');
        $add('core-site-health', '#^/wp-site-health/v1(/|$)#', 'introspect', 'open', 'admin', 'admin', 'T0', [], [], 'site health tests (read); dedicated wp_diagnostics also exists');
        $add('core-block-editor-misc', '#^/wp-block-editor/v1(/|$)#', 'discovery', 'open', 'read', 'read', 'T0');
        $add('core-oembed', '#^/oembed/1\.0(/|$)#', 'discovery', 'open', 'read', 'read', 'T0', ['fetches_url']);
        $add('core-root', '#^/(wp/v2|wp-site-health/v1|wp-block-editor/v1|oembed/1\.0|wp-abilities/v1|' . \WPOS\Core\LegacyProtocol::NS_EWB_V2 . '|wc/v3|wc-analytics|wc/store/v1|wc/store|wc-admin|wc/v[12]|' . \WPOS\Core\LegacyProtocol::NS_EWB_V1 . '|' . \WPOS\Core\LegacyProtocol::NS_V1 . '|' . \WPOS\Core\LegacyProtocol::NS_BRIDGE_V1 . ')?$#', 'discovery', 'open', 'read', 'read', 'T0', [], [], 'namespace index documents');

        /* ---- 4. WooCommerce wc/v3 ---- */
        $add('woo-webhooks', '#^/wc/v3/webhooks#', 'commerce_money', 'open', 'admin', 'admin', 'T2', ['destructive'], [], 'a webhook is an exfiltration channel: create/update/delete need approval');
        $add('woo-gateways', '#^/wc/v3/payment_gateways#', 'commerce_money', 'open', 'admin', 'admin', 'T2', ['money']);
        $add('woo-refunds', '#^/wc/v3/(orders/[^/]+/refunds|refunds)(/|$)#', 'commerce_money', 'open', 'read', 'write', 'T2', ['money', 'destructive']);
        $add('woo-settings', '#^/wc/v3/settings#', 'commerce_money', 'open', 'admin', 'admin', 'T2', ['money']);
        $add('woo-system-status', '#^/wc/v3/system_status#', 'commerce', 'open', 'admin', 'admin', 'T2', [], [], 'GET status is fine; running tools mutates (T2)');
        $add('woo-orders-customers', '#^/wc/v3/(orders|customers)(/|$)#', 'commerce', 'open', 'read', 'write', 'T1', ['untrusted_output', 'destructive'], [], 'order notes and customer fields are visitor-authored (taint); PII is not redacted');
        $add('woo-reviews', '#^/wc/v3/products/reviews#', 'commerce', 'open', 'read', 'write', 'T1', ['untrusted_output']);
        $add('woo-catalog', '#^/wc/v3/(products|coupons|taxes|shipping|shipping_methods|data|reports)(/|$)#', 'commerce', 'open', 'read', 'write', 'T1', ['destructive']);
        $add('woo-analytics-read', '#^/wc-analytics(/|$)#', 'commerce', 'open', 'read', 'read', 'T3', [], [], 'read-only reports; writes denied', null);
        $add('woo-v3-rest', '#^/wc/v3(/|$)#', 'commerce', 'never', 'admin', 'admin', 'T3', [], [], 'unknown wc/v3 route: add a row deliberately');

        return $r;
    }
}
