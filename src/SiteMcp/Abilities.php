<?php
/**
 * WordPress abilities, seen from the site MCP.
 *
 * Plugins register what they can do through the Abilities API (WordPress
 * 6.9+). Elementor 4.3 ships its whole editor as abilities: build a
 * composition, edit elements, manage classes, variables, default styles,
 * components, publish, preview. Those abilities run in-process, as the
 * administrator this server already runs as, so a site with Elementor 4.3+
 * gets native, editor-faithful page building through WPOS without Elementor's
 * own MCP page, application passwords or a second connection.
 *
 * Elementor's abilities are reached by an access ladder (elementorAccess()):
 *
 *   registry       Elementor's own ability registry (Introspect\ElementorRegistry),
 *                  whatever its "Elementor MCP" setting says
 *   abilities_api  WordPress's registry, where Elementor puts them only with
 *                  that setting on
 *   none           Elementor missing, older than 4.3, or WordPress older than 6.9
 *
 * Scope is decided here:
 *
 *   readonly ability, or a resource          → read
 *   Elementor ability listed in the engine's  → the scope it names (one table with el_ability)
 *   contracts/ability-scopes.json
 *   any other mutating ability               → admin (a write of unknown reach could do anything)
 *
 * and the ability's own permission_callback still runs for the user the call
 * is made as, so this grants nothing an administrator in the editor lacks.
 *
 * @package WPOS\SiteMcp
 */

namespace WPOS\SiteMcp;

defined('ABSPATH') || exit;

use Mcp\Exception\ToolCallException;
use WPOS\Introspect\AbilitiesBridge;
use WPOS\Introspect\ElementorRegistry;
use WPOS\ElementorEngine\Contract\ToolContracts;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught and returned as JSON data, never printed as HTML.

final class Abilities
{
    private const RUN_ROUTE = '/' . \WPOS\Core\LegacyProtocol::NS_V1 . '/introspect/ability-run';

    public const ELEMENTOR_NAMESPACE = 'elementor';
    /** The ability whose presence means "Elementor 4.3+ abilities reachable". */
    public const ELEMENTOR_PROBE = 'elementor/build-composition';
    public const ELEMENTOR_MIN_VERSION = '4.3';
    private const ELEMENTOR_ATOMIC_EXPERIMENT = 'e_atomic_elements';

    public const ACCESS_REGISTRY = 'registry';
    public const ACCESS_ABILITIES_API = 'abilities_api';
    public const ACCESS_NONE = 'none';

    public static function supported(): bool
    {
        return function_exists('wp_has_ability') && function_exists('wp_get_ability');
    }

    /**
     * The ability a run would execute, by the same lookup AbilitiesBridge uses:
     * Elementor's registry first, then WordPress's.
     */
    private static function find(string $name): ?\WP_Ability
    {
        if (!AbilitiesBridge::isValidName($name)) {
            return null;
        }
        $ability = ElementorRegistry::ability($name);
        if ($ability !== null) {
            return $ability;
        }
        if (!self::supported() || !wp_has_ability($name)) {
            return null;
        }
        $ability = wp_get_ability($name);

        return $ability instanceof \WP_Ability ? $ability : null;
    }

    /** The scope a token needs to run this ability. Unknown abilities need admin: the route then says why. */
    public static function scopeFor(string $name): string
    {
        $ability = self::find($name);
        if ($ability === null) {
            return AccessTokens::SCOPE_ADMIN;
        }

        $meta = (array) $ability->get_meta();
        $mcp = isset($meta['mcp']) && is_array($meta['mcp']) ? $meta['mcp'] : [];
        $resource = ElementorRegistry::kind($name) === ElementorRegistry::KIND_RESOURCE
            || ($mcp['type'] ?? null) === ElementorRegistry::KIND_RESOURCE;

        if ($resource || AbilitiesBridge::annotations($meta)['readonly'] === true) {
            return AccessTokens::SCOPE_READ;
        }

        // One table for the whole plugin: the engine's contracts/ability-scopes.json
        // (ElementorEngine\Ability::scopeFor), so wp_run_ability can never allow
        // what el_ability refuses. publish-document, update-page-settings and
        // create-page are admin there: they bypass the draft (no base_hash, no
        // lock check); a write token publishes through el_publish instead, and
        // the typed elementor_publish_document / elementor_update_page_settings
        // tools are aliases of el_publish / el_settings. Abilities the table
        // does not list need admin.
        $table = ToolContracts::abilityScopes();
        $scope = $table['abilities'][$name]['scope'] ?? null;

        return in_array($scope, AccessTokens::SCOPES, true) ? $scope : AccessTokens::SCOPE_ADMIN;
    }

    /**
     * Run any ability under the scope it needs. Returns the route's envelope:
     * {ok, data: {name, ran_as_user_id, result}, took_ms}.
     *
     * @param array<string,mixed>|null $input
     * @return mixed
     */
    public static function run(string $name, ?array $input = null)
    {
        return RestBridge::call('POST', self::RUN_ROUTE, [
            'name'            => $name,
            'input'           => ($input === null || $input === []) ? new \stdClass() : $input,
            'allow_mutations' => true,
        ], self::scopeFor($name));
    }

    // ------------------------------------------------------------ Elementor

    /** The first rung of the access ladder that reaches Elementor's abilities. */
    public static function elementorAccess(): string
    {
        if (ElementorRegistry::ability(self::ELEMENTOR_PROBE) !== null) {
            return self::ACCESS_REGISTRY;
        }
        if (self::supported() && wp_has_ability(self::ELEMENTOR_PROBE)) {
            return self::ACCESS_ABILITIES_API;
        }

        return self::ACCESS_NONE;
    }

    /** Can Elementor's abilities be run at all (V4 ones also need the Atomic Editor)? */
    public static function elementorAvailable(): bool
    {
        return self::elementorAccess() !== self::ACCESS_NONE;
    }

    /**
     * Run one of Elementor's abilities and return just its result.
     *
     * Null arguments are dropped so an omitted optional stays omitted for the
     * ability's schema; nested nulls are kept (manage-elements uses a null
     * setting to mean "remove this key").
     *
     * @param array<string,mixed> $input
     * @return mixed
     */
    public static function elementor(string $ability, array $input = [])
    {
        if (!self::elementorAvailable()) {
            throw new ToolCallException(self::elementorUnavailableMessage());
        }

        $input = array_filter($input, static fn ($v): bool => $v !== null);
        $envelope = self::run($ability, $input);

        if (is_array($envelope) && isset($envelope['data']) && is_array($envelope['data']) && array_key_exists('result', $envelope['data'])) {
            return $envelope['data']['result'];
        }

        return $envelope;
    }

    /** Is the Atomic Editor on? Null when Elementor cannot say. */
    public static function elementorAtomicEditor(): ?bool
    {
        // Elementor 4.3.5 modules/mcp/utils/mcp-v4-gate.php:36-38 is the check the
        // abilities themselves apply; the experiment is the same one before 4.3.
        $gate = '\Elementor\Modules\Mcp\Utils\Mcp_V4_Gate';
        try {
            if (class_exists($gate) && method_exists($gate, 'is_atomic_editor_active')) {
                return (bool) $gate::is_atomic_editor_active();
            }
            if (class_exists('\Elementor\Plugin') && isset(\Elementor\Plugin::$instance->experiments)) {
                return (bool) \Elementor\Plugin::$instance->experiments->is_feature_active(self::ELEMENTOR_ATOMIC_EXPERIMENT);
            }
        } catch (\Throwable $e) {
            return null;
        }

        return null;
    }

    /**
     * Elementor's "Elementor MCP" setting (option elementor_mcp_enabled). Only
     * informational: it decides whether Elementor registers its abilities with
     * WordPress and serves its own MCP server, not whether WPOS can reach them.
     */
    public static function elementorMcpSetting(): ?bool
    {
        // vendor/elementor/elementor-mcp-composer/src/Admin/McpSettingsController.php:131-139 (4.3.5).
        $controller = '\Elementor\MCP\Composer\Admin\McpSettingsController';
        if (class_exists($controller) && method_exists($controller, 'is_enabled')) {
            try {
                return (bool) $controller::is_enabled();
            } catch (\Throwable $e) {
                return null;
            }
        }

        return defined('ELEMENTOR_VERSION') ? (bool) get_option('elementor_mcp_enabled', false) : null;
    }

    /**
     * What this site can do natively with Elementor, and what stands in the way.
     *
     * @return array<string,mixed>
     */
    public static function elementorStatus(): array
    {
        $elementorVersion = defined('ELEMENTOR_VERSION') ? (string) ELEMENTOR_VERSION : null;
        $wpVersion = isset($GLOBALS['wp_version']) ? (string) $GLOBALS['wp_version'] : '';
        $access = self::elementorAccess();
        $available = $access !== self::ACCESS_NONE;
        $atomic = self::elementorAtomicEditor();

        $blockers = [];
        if (!$available) {
            // Why not, in the order a reader can act on. A pre-release such as
            // 4.3.0-beta3 sorts below 4.3.0 for version_compare, so the floor
            // is the minor version.
            if ($elementorVersion === null) {
                $blockers[] = 'Elementor is not installed or not active.';
            } elseif (version_compare($elementorVersion, self::ELEMENTOR_MIN_VERSION, '<')) {
                $blockers[] = sprintf('Elementor %s is older than %s, which introduced the abilities. Update Elementor.', $elementorVersion, self::ELEMENTOR_MIN_VERSION);
            }
            if (!self::supported()) {
                $blockers[] = sprintf('WordPress %s has no Abilities API; 6.9 or newer is needed.', $wpVersion);
            }
            if ($blockers === []) {
                $blockers[] = sprintf('Elementor %s is active, but its ability registry could not be reached (its MCP module did not load) and none of its abilities are registered with WordPress.', (string) $elementorVersion);
            }
        }
        if ($available && $atomic === false) {
            $blockers[] = 'The Atomic Editor is off, so the V4 abilities (build-composition, manage-elements, classes, variables, default styles, components, widget schemas, preview links) refuse. Turn it on in WP Admin → Elementor → Settings → Atomic Editor (it changes the editor for every user, so ask the site owner first). list-posts, create-page, page settings and publish still run.';
        }

        return [
            'available'             => $available,
            'access'                => $access,
            'elementor_version'     => $elementorVersion,
            'elementor_pro_version' => defined('ELEMENTOR_PRO_VERSION') ? (string) ELEMENTOR_PRO_VERSION : null,
            'wordpress_version'     => $wpVersion,
            'abilities_api'         => self::supported(),
            'atomic_editor'         => $atomic,
            'atomic_editor_active'  => $atomic,
            'mcp_setting'           => self::elementorMcpSetting(),
            'blockers'              => $blockers,
            'abilities'             => self::elementorAbilityRows($access),
            // The engine tools (spec/elementor-engine 09 §3): every elementor_* tool is an alias of one of them.
            'tools'                 => $available
                ? 'el_status, el_documents, el_get, el_apply, el_build, el_push, el_settings, el_verify, el_diff, el_publish, el_discard, el_preview, el_widgets, el_schema, el_kit_get, el_kit, el_ability (guide elementor-engine); the elementor_* tools are deprecated aliases of these; any elementor/* ability through el_ability'
                : 'el_status, el_documents, el_get, el_apply, el_build, el_push, el_settings, el_verify, el_diff, el_publish, el_discard, el_preview, el_widgets, el_schema, el_kit_get, el_kit, el_ability (guide elementor-engine); the elementor_* tools are deprecated aliases of these; V4 abilities need Elementor 4.3+ on WordPress 6.9+',
        ];
    }

    /**
     * Every Elementor ability on the rung in use, with its scope.
     *
     * @return list<array<string,mixed>>
     */
    private static function elementorAbilityRows(string $access): array
    {
        $names = [];
        if ($access === self::ACCESS_REGISTRY) {
            $names = ElementorRegistry::ids();
        } elseif (self::supported() && function_exists('wp_get_abilities')) {
            foreach (wp_get_abilities() as $ability) {
                if ($ability instanceof \WP_Ability && strstr((string) $ability->get_name(), '/', true) === self::ELEMENTOR_NAMESPACE) {
                    $names[] = (string) $ability->get_name();
                }
            }
        }
        sort($names);

        // Elementor 4.3.5 modules/mcp/utils/mcp-v4-gate.php:52-58: which ids need the Atomic Editor.
        $gate = '\Elementor\Modules\Mcp\Utils\Mcp_V4_Gate';
        $gated = class_exists($gate) && method_exists($gate, 'is_gated');

        $rows = [];
        foreach (array_values(array_unique($names)) as $name) {
            $row = ['name' => $name, 'scope' => self::scopeFor($name)];
            $kind = ElementorRegistry::kind($name);
            if ($kind !== null) {
                $row['kind'] = $kind;
            }
            if ($gated) {
                try {
                    $row['needs_atomic_editor'] = (bool) $gate::is_gated($name);
                } catch (\Throwable $e) {
                    // Leave it out rather than guess.
                }
            }
            $rows[] = $row;
        }

        return $rows;
    }

    public static function elementorUnavailableMessage(): string
    {
        $status = self::elementorStatus();
        $why = $status['blockers'] !== []
            ? implode(' ', $status['blockers'])
            : 'Elementor\'s native abilities cannot be reached on this site.';

        return $why . ' Elementor 4.3+ on WordPress 6.9+ provides them (WPOS reaches them whether or not Elementor\'s own MCP setting is on). Until then build classic (V3) content with the el_* tools: '
            . 'el_get, el_apply, el_build (guide elementor-engine).';
    }
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
