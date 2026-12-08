<?php
/**
 * The V4 access ladder onto Elementor's ability objects (02 §2): the first
 * rung that works of registry (modules_manager->get_modules('mcp')->registry()),
 * abilities_api (wp_get_ability) and proxy (rest_do_request POST
 * /elementor/v1/mcp-proxy), else none.
 *
 * Rules (02 §2): tools run with execute_guarded, resources with execute();
 * the permission callback is called WITH the input; WP_Error / status:error
 * become el_ability_error (Elementor's code, message, status and data in
 * error.data.elementor), elementor_v4_required becomes el_v4_unavailable,
 * elementor_editor_unsaved_changes becomes el_locked.
 *
 * Forcing a rung (08 §3 "each rung forced in turn gives the same result"):
 * the filter `wpos_el_v4_access` (default null) may return one of
 * registry | abilities_api | proxy | none. A forced rung is used only when it
 * works on the site; otherwise access() answers none (it never falls back to
 * another rung, so a test that forces a rung really exercises that rung).
 * Any other value is ignored and the ladder runs normally.
 *
 * The catalogue (ids, kind, resource URI, proxy exposure) is read from
 * Elementor's registry whenever it is visible, else from WordPress's ability
 * registry (ids prefixed "elementor/"). The rung decides how a call runs and
 * which ids it reaches; unreachable() = catalogue minus reachable.
 *
 * Everything Elementor-dependent is feature-detected: an Elementor without
 * the MCP module (before 4.3), or one that renames the pieces, answers "not here".
 *
 * @package WPOS\ElementorEngine\Driver\V4
 */

namespace WPOS\ElementorEngine\Driver\V4;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Contract\ErrorCodes;
use WPOS\ElementorEngine\EngineError;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class AbilityLadder
{
    public const RUNG_REGISTRY = 'registry';
    public const RUNG_ABILITIES_API = 'abilities_api';
    public const RUNG_PROXY = 'proxy';
    public const RUNG_NONE = 'none';

    /** Rungs in ladder order (02 §2). */
    public const RUNGS = [self::RUNG_REGISTRY, self::RUNG_ABILITIES_API, self::RUNG_PROXY];

    /** Filter forcing a rung (08 §3 ladder test). Value: a RUNG_* string, or null for the normal ladder. */
    public const FORCE_FILTER = 'wpos_el_v4_access';

    /** Abilities that opt out of the proxy (02 §2, Elementor 4.3.5). */
    public const PROXY_OPT_OUT = [
        'elementor/build-composition',
        'elementor/publish-document',
        'elementor/create-page',
        'elementor/create-preview-link',
        'elementor/update-page-settings',
        'elementor/list-components',
    ];

    /** Elementor 4.3.5 Abstract_Ability::ABILITY_ID_PREFIX (modules/mcp/abilities/abstract-ability.php:17). */
    public const ID_PREFIX = 'elementor/';

    /** Elementor 4.3.5 Mcp_Proxy_REST_API route (modules/mcp/rest-api/mcp-proxy-rest-api.php:16-17, :30). */
    public const PROXY_ROUTE = '/elementor/v1/mcp-proxy';

    /** Elementor 4.3.5 Abstract_Ability::KIND_TOOL / KIND_RESOURCE (abstract-ability.php:15-16). */
    public const KIND_TOOL = 'tool';
    public const KIND_RESOURCE = 'resource';

    /** Elementor 4.3.5 modules/mcp/utils/mcp-v4-gate.php:55. */
    public const CODE_V4_REQUIRED = 'elementor_v4_required';
    /** Elementor 4.3.5 modules/mcp/utils/editor-sync-state.php:62 (HTTP 409). */
    public const CODE_UNSAVED = 'elementor_editor_unsaved_changes';

    /** @var \Closure(): mixed */
    private \Closure $registryLocator;

    /** @var array<string,string> forced value ('' = none forced) => rung */
    private array $access = [];

    /** @var array<string,array{id:string,kind:string,uri:?string,proxy:bool}>|null */
    private ?array $catalogue = null;

    /**
     * @param \Closure|null $registryLocator returns Elementor's Ability_Registry (or a
     *        stand-in with find_by_id()/all()), or null; null here = Elementor's own.
     *        Lets tests drive the ladder without Elementor.
     */
    public function __construct(?\Closure $registryLocator = null)
    {
        $this->registryLocator = $registryLocator ?? static fn () => self::elementorRegistry();
    }

    /**
     * The first rung that works (02 §2), memoised per request.
     *
     * @return string registry | abilities_api | proxy | none
     */
    public function access(): string
    {
        $forced = self::forcedRung(apply_filters(self::FORCE_FILTER, null));
        $key = $forced ?? '';
        if (isset($this->access[$key])) {
            return $this->access[$key];
        }
        if ($forced !== null) {
            $rung = ($forced !== self::RUNG_NONE && $this->rungWorks($forced)) ? $forced : self::RUNG_NONE;
        } else {
            $rung = self::RUNG_NONE;
            foreach (self::RUNGS as $candidate) {
                if ($this->rungWorks($candidate)) {
                    $rung = $candidate;
                    break;
                }
            }
        }

        return $this->access[$key] = $rung;
    }

    /**
     * Ability ids reachable on the current rung (el_status v4.abilities; 02 §1).
     *
     * @return list<string>
     */
    public function abilityIds(): array
    {
        return array_keys($this->reachable());
    }

    /** Ability ids registered but not reachable on the current rung (proxy opt-outs; v4.blockers). @return list<string> */
    public function unreachable(): array
    {
        if ($this->access() === self::RUNG_NONE) {
            return [];
        }
        $out = array_values(array_diff(array_keys($this->catalogue()), $this->abilityIds()));
        sort($out);

        return $out;
    }

    public function has(string $abilityId): bool
    {
        return isset($this->reachable()[$abilityId]);
    }

    /** "tool" or "resource" for a reachable ability, null when absent. */
    public function kindOf(string $abilityId): ?string
    {
        return $this->reachable()[$abilityId]['kind'] ?? null;
    }

    /**
     * Run an ability (tool: execute_guarded; resource: execute) after its
     * permission callback passed with $input. Returns Elementor's result untouched.
     *
     * @param array<string,mixed> $input
     * @return mixed
     * @throws EngineError el_forbidden, el_v4_unavailable, el_locked, el_ability_error
     *
     * @see spec/elementor-engine/02-drivers.md §2
     */
    public function execute(string $abilityId, array $input)
    {
        $rung = $this->access();
        if ($rung === self::RUNG_NONE) {
            throw EngineError::make(ErrorCodes::EL_V4_UNAVAILABLE, [
                'reason' => "Elementor's abilities are not reachable (Elementor 4.3 or later with its MCP module is needed)",
                'ability' => $abilityId,
                'access' => $rung,
            ]);
        }
        $entry = $this->reachable()[$abilityId] ?? null;
        if ($entry === null) {
            $registered = isset($this->catalogue()[$abilityId]);
            throw EngineError::make(ErrorCodes::EL_V4_UNAVAILABLE, [
                'reason' => $registered
                    ? sprintf('the ability %s cannot be run through the "%s" rung', $abilityId, $rung)
                    : sprintf('the ability %s is not registered on this site', $abilityId),
                'ability' => $abilityId,
                'access' => $rung,
            ]);
        }
        $postId = isset($input['post_id']) && is_numeric($input['post_id']) ? (int) $input['post_id'] : null;

        if ($rung === self::RUNG_REGISTRY) {
            $result = $this->runOnRegistry($entry, $input, $postId);
        } elseif ($rung === self::RUNG_ABILITIES_API) {
            $result = $this->runOnAbilitiesApi($entry, $input, $postId);
        } else {
            $result = $this->runOnProxy($entry, $input, $postId);
        }

        $error = self::failure($result, $abilityId, $postId);
        if ($error !== null) {
            throw $error;
        }

        return $result;
    }

    /**
     * Map an Elementor failure (WP_Error, or array with status "error") to the
     * engine error (02 §2). Returns null when $result is not a failure.
     *
     * @param mixed $result
     */
    public function errorFrom($result): ?EngineError
    {
        return self::failure($result, null, null);
    }

    // ------------------------------------------------------------------
    // Pure helpers (unit-tested without WordPress)
    // ------------------------------------------------------------------

    /**
     * The rung a `wpos_el_v4_access` filter value forces, or null for "no force".
     *
     * @param mixed $value
     */
    public static function forcedRung($value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = strtolower(trim($value));

        return in_array($value, [...self::RUNGS, self::RUNG_NONE], true) ? $value : null;
    }

    /**
     * Code, message, status and data of an array result with status "error"
     * (02 §2), or null when the array is not a failure ("ok", "partial_error"
     * and anything else pass). Elementor 4.3.5 failure arrays carry no
     * top-level code: Bulk_Operations_Result::to_array() gives
     * {status: error, results: [{status: error, code, message}]}
     * (modules/mcp/abilities/utils/bulk-operations-result.php:27-60), so the
     * first failed row supplies them. Status 422 is what Elementor's proxy
     * answers for it (rest-api/mcp-proxy-rest-api.php:141-152).
     *
     * @param array<mixed> $result
     * @return array{code:string,message:string,status:int,data:array<mixed>}|null
     */
    public static function arrayFailure(array $result): ?array
    {
        if (($result['status'] ?? null) !== 'error') {
            return null;
        }
        $code = self::stringOf($result['code'] ?? $result['error_code'] ?? null);
        $message = self::stringOf($result['message'] ?? $result['error'] ?? null);
        foreach ((is_array($result['results'] ?? null) ? $result['results'] : []) as $row) {
            if (!is_array($row) || ($row['status'] ?? null) !== 'error') {
                continue;
            }
            $code ??= self::stringOf($row['code'] ?? null);
            $message ??= self::stringOf($row['message'] ?? null);
            break;
        }

        return [
            'code' => $code ?? 'error',
            'message' => $message ?? 'Elementor reported an error.',
            'status' => 422,
            'data' => $result,
        ];
    }

    /**
     * The engine error for one Elementor failure (02 §2):
     * elementor_v4_required → el_v4_unavailable; elementor_editor_unsaved_changes
     * → el_locked (Elementor's own guard, which force cannot override: 04 §7);
     * anything else → el_ability_error. Each carries Elementor's code, message,
     * HTTP status and data in data.elementor.
     *
     * @param mixed $data Elementor's error data
     */
    public static function mapFailure(
        string $code,
        string $message,
        ?int $status,
        $data,
        ?string $abilityId = null,
        ?int $postId = null,
        ?string $who = null
    ): EngineError {
        $elementor = ['code' => $code, 'message' => $message, 'status' => $status, 'data' => $data];
        $extra = $abilityId !== null ? ['ability' => $abilityId] : [];

        if ($code === self::CODE_V4_REQUIRED) {
            return EngineError::make(ErrorCodes::EL_V4_UNAVAILABLE, [
                'reason' => rtrim($message !== '' ? $message : 'the Atomic Editor is off', '.'),
                'elementor' => $elementor,
            ] + $extra);
        }
        if ($code === self::CODE_UNSAVED) {
            if (is_array($data) && isset($data['post_id']) && is_numeric($data['post_id'])) {
                $postId = (int) $data['post_id'];
            }
            return EngineError::make(ErrorCodes::EL_LOCKED, [
                'post_id' => $postId ?? 0,
                'who' => $who ?? 'another user',
                'force_overrides' => false,
                'elementor' => $elementor,
            ] + $extra, 'Document {post_id} is being edited by {who}, who has unsaved changes in the Elementor editor. Elementor refuses V4 changes until they save or close the editor; force does not override this.');
        }

        return EngineError::make(ErrorCodes::EL_ABILITY_ERROR, [
            'elementor_message' => $message !== '' ? $message : $code,
            'elementor' => $elementor,
        ] + $extra);
    }

    /**
     * el_forbidden for an ability whose permission check refused (02 §2).
     *
     * @param mixed $elementor Elementor's error details when the check answered a WP_Error
     */
    public static function forbidden(string $abilityId, ?int $postId, $elementor = null): EngineError
    {
        $data = ['ability' => $abilityId];
        if ($elementor !== null) {
            $data['elementor'] = $elementor;
        }
        if ($postId !== null) {
            return EngineError::make(ErrorCodes::EL_FORBIDDEN, ['post_id' => $postId] + $data);
        }

        return EngineError::make(ErrorCodes::EL_FORBIDDEN, $data, 'The acting user may not run {ability}.');
    }

    // ------------------------------------------------------------------
    // Rungs
    // ------------------------------------------------------------------

    private function rungWorks(string $rung): bool
    {
        if ($rung === self::RUNG_REGISTRY) {
            return $this->registry() !== null;
        }
        if ($rung === self::RUNG_ABILITIES_API) {
            return $this->wpAbilityIds() !== [];
        }
        if ($rung === self::RUNG_PROXY) {
            return $this->proxyRoutePresent();
        }

        return false;
    }

    /**
     * Reachable entries on the current rung, keyed and sorted by id.
     *
     * @return array<string,array{id:string,kind:string,uri:?string,proxy:bool}>
     */
    private function reachable(): array
    {
        $rung = $this->access();
        $catalogue = $this->catalogue();
        $out = [];
        if ($rung === self::RUNG_REGISTRY) {
            $out = $catalogue;
        } elseif ($rung === self::RUNG_ABILITIES_API) {
            foreach ($this->wpAbilityIds() as $id) {
                $out[$id] = $catalogue[$id] ?? self::entryOfWpAbility($id);
            }
        } elseif ($rung === self::RUNG_PROXY) {
            foreach ($catalogue as $id => $entry) {
                // The proxy reaches tools by slug and resources by URI
                // (mcp-proxy-rest-api.php:64-101, registry/ability-registry.php:39-65, Elementor 4.3.5).
                if ($entry['proxy'] && ($entry['kind'] === self::KIND_TOOL || $entry['uri'] !== null)) {
                    $out[$id] = $entry;
                }
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * Every Elementor ability the site knows: from Elementor's registry when it
     * is visible, else from WordPress's ability registry.
     *
     * @return array<string,array{id:string,kind:string,uri:?string,proxy:bool}>
     */
    private function catalogue(): array
    {
        if ($this->catalogue !== null) {
            return $this->catalogue;
        }
        $out = [];
        $registry = $this->registry();
        if ($registry !== null) {
            try {
                // Elementor 4.3.5 Ability_Registry::all() (registry/ability-registry.php:21-23).
                $all = (array) $registry->all();
            } catch (\Throwable $e) {
                $all = [];
            }
            foreach ($all as $ability) {
                $entry = self::entryOfSource($ability);
                if ($entry !== null) {
                    $out[$entry['id']] = $entry;
                }
            }
        } else {
            foreach ($this->wpAbilityIds() as $id) {
                $out[$id] = self::entryOfWpAbility($id);
            }
        }
        ksort($out);

        return $this->catalogue = $out;
    }

    /**
     * @param mixed $ability an Elementor Abstract_Ability
     * @return array{id:string,kind:string,uri:?string,proxy:bool}|null
     */
    private static function entryOfSource($ability): ?array
    {
        // Elementor 4.3.5 Abstract_Ability (modules/mcp/abilities/abstract-ability.php):
        // execute() :25, execute_guarded() :27, get_id() :75, get_kind() :79,
        // get_uri() :83, is_exposed_via_proxy() :128.
        if (!is_object($ability) || !method_exists($ability, 'get_id') || !method_exists($ability, 'execute')) {
            return null;
        }
        try {
            $id = (string) $ability->get_id();
            $kind = method_exists($ability, 'get_kind') && (string) $ability->get_kind() === self::KIND_RESOURCE
                ? self::KIND_RESOURCE
                : self::KIND_TOOL;
            $uri = method_exists($ability, 'get_uri') ? $ability->get_uri() : null;
            $proxy = method_exists($ability, 'is_exposed_via_proxy')
                ? (bool) $ability->is_exposed_via_proxy()
                : !in_array($id, self::PROXY_OPT_OUT, true);
        } catch (\Throwable $e) {
            return null;
        }
        if ($id === '') {
            return null;
        }

        return ['id' => $id, 'kind' => $kind, 'uri' => is_string($uri) && $uri !== '' ? $uri : null, 'proxy' => $proxy];
    }

    /** @return array{id:string,kind:string,uri:?string,proxy:bool} */
    private static function entryOfWpAbility(string $id): array
    {
        $meta = [];
        $ability = function_exists('wp_get_ability') ? wp_get_ability($id) : null;
        if (is_object($ability) && method_exists($ability, 'get_meta')) {
            $meta = (array) $ability->get_meta();
        }
        // Elementor 4.3.5 marks resources with meta.mcp.type = "resource" and
        // meta.mcp.uri (abstract-ability.php:83-85, :136-138).
        $mcp = is_array($meta['mcp'] ?? null) ? $meta['mcp'] : [];
        $uri = $mcp['uri'] ?? null;

        return [
            'id' => $id,
            'kind' => ($mcp['type'] ?? null) === self::KIND_RESOURCE ? self::KIND_RESOURCE : self::KIND_TOOL,
            'uri' => is_string($uri) && $uri !== '' ? $uri : null,
            'proxy' => !in_array($id, self::PROXY_OPT_OUT, true),
        ];
    }

    /** Elementor's registry (or the injected stand-in), or null. */
    private function registry(): ?object
    {
        try {
            $registry = ($this->registryLocator)();
        } catch (\Throwable $e) {
            return null;
        }

        return is_object($registry) && method_exists($registry, 'find_by_id') && method_exists($registry, 'all')
            ? $registry
            : null;
    }

    /** Elementor's own registry: rung 1. */
    private static function elementorRegistry(): ?object
    {
        // Elementor 4.3.5: the module exists where Module::is_active() held
        // (core/modules-manager.php:63, modules/mcp/module.php:124-128); it builds
        // its registry in the constructor before reading elementor_mcp_enabled
        // (module.php:137 vs :152-154) and hands it out through registry() (:157-159).
        // Pro 4.3.2 adds its abilities to that registry (elementor-pro/modules/mcp/module.php:29-33, :52-55).
        if (!class_exists('\Elementor\Plugin') || !isset(\Elementor\Plugin::$instance)
            || !isset(\Elementor\Plugin::$instance->modules_manager)) {
            return null;
        }
        $module = \Elementor\Plugin::$instance->modules_manager->get_modules('mcp');
        if (!is_object($module) || !method_exists($module, 'registry')) {
            return null;
        }
        $registry = $module->registry();

        return is_object($registry) ? $registry : null;
    }

    /** @return list<string> Elementor ability ids in WordPress's ability registry (rung 2). */
    private function wpAbilityIds(): array
    {
        // WordPress 6.9+ Abilities API. Elementor 4.3.5 registers there only with
        // elementor_mcp_enabled on (modules/mcp/module.php:152-154, :172-180).
        if (!function_exists('wp_get_abilities')) {
            return [];
        }
        $ids = [];
        foreach ((array) wp_get_abilities() as $ability) {
            if (!is_object($ability) || !method_exists($ability, 'get_name')) {
                continue;
            }
            $name = (string) $ability->get_name();
            if (str_starts_with($name, self::ID_PREFIX)) {
                $ids[] = $name;
            }
        }
        sort($ids);

        return array_values(array_unique($ids));
    }

    private function proxyRoutePresent(): bool
    {
        // Elementor 4.3.5 registers the route on rest_api_init whatever the MCP
        // setting says (modules/mcp/module.php:139, rest-api/mcp-proxy-rest-api.php:25-58).
        if (!function_exists('rest_get_server') || !function_exists('rest_do_request')) {
            return false;
        }
        try {
            $routes = rest_get_server()->get_routes('elementor/v1');
        } catch (\Throwable $e) {
            return false;
        }

        return isset($routes[self::PROXY_ROUTE]);
    }

    /**
     * Rung 1: find_by_id → permission callback with the input → execute_guarded
     * (tool) or execute (resource) (02 §2).
     *
     * @param array{id:string,kind:string,uri:?string,proxy:bool} $entry
     * @param array<string,mixed> $input
     * @return mixed
     */
    private function runOnRegistry(array $entry, array $input, ?int $postId)
    {
        $source = $this->source($entry['id']);
        if ($source === null) {
            throw EngineError::make(ErrorCodes::EL_V4_UNAVAILABLE, [
                'reason' => sprintf("the ability %s is not in Elementor's registry", $entry['id']),
                'ability' => $entry['id'],
            ]);
        }
        $this->checkPermission($source, $entry['id'], $input, $postId);

        // Elementor 4.3.5: tools through execute_guarded() (V4 gate, pre_execute_guard,
        // editor-sync marker: abstract-ability.php:27-52); resources through execute(),
        // as the proxy and read-resource do (mcp-proxy-rest-api.php:100, read-resource-ability.php:86-90).
        return $entry['kind'] === self::KIND_RESOURCE || !method_exists($source, 'execute_guarded')
            ? $source->execute($input)
            : $source->execute_guarded($input);
    }

    /**
     * Rung 2: wp_get_ability($id)->execute($input). WordPress validates the
     * input, checks the permission with the input and runs execute_guarded
     * (Elementor registers it as execute_callback: abstract-ability.php:60,
     * Elementor 4.3.5). The permission is checked here first so a refusal is
     * el_forbidden, not WordPress's generic ability_invalid_permissions.
     *
     * @param array{id:string,kind:string,uri:?string,proxy:bool} $entry
     * @param array<string,mixed> $input
     * @return mixed
     */
    private function runOnAbilitiesApi(array $entry, array $input, ?int $postId)
    {
        $ability = function_exists('wp_get_ability') ? wp_get_ability($entry['id']) : null;
        if (!is_object($ability) || !method_exists($ability, 'execute')) {
            throw EngineError::make(ErrorCodes::EL_V4_UNAVAILABLE, [
                'reason' => sprintf('the ability %s is not registered with WordPress', $entry['id']),
                'ability' => $entry['id'],
            ]);
        }
        if (method_exists($ability, 'check_permissions')) {
            $allowed = $ability->check_permissions($input);
            if ($allowed !== true) {
                throw self::forbidden($entry['id'], $postId, self::wpErrorDetails($allowed));
            }
        }
        $result = $ability->execute($input);
        if (self::isWpError($result) && $result->get_error_code() === 'ability_invalid_permissions') {
            throw self::forbidden($entry['id'], $postId, self::wpErrorDetails($result));
        }

        return $result;
    }

    /**
     * Rung 3: in-process rest_do_request onto Elementor's proxy. Tools: POST
     * {tool: <slug>, input}; resources: GET {uri}. The proxy wraps a result as
     * {data, meta} (core/utils/api/response-builder.php:37-47) and answers a
     * WP_Error with code, message and status only (mcp-proxy-rest-api.php:127-139,
     * Elementor 4.3.5).
     *
     * @param array{id:string,kind:string,uri:?string,proxy:bool} $entry
     * @param array<string,mixed> $input
     * @return mixed
     */
    private function runOnProxy(array $entry, array $input, ?int $postId)
    {
        // The proxy itself calls check_permission() without the input
        // (mcp-proxy-rest-api.php:74, :96); check the callback with the input
        // first wherever the registry is visible.
        $source = $this->source($entry['id']);
        if ($source !== null) {
            $this->checkPermission($source, $entry['id'], $input, $postId);
        }

        if ($entry['kind'] === self::KIND_RESOURCE) {
            $request = new \WP_REST_Request('GET', self::PROXY_ROUTE);
            $request->set_query_params(['uri' => (string) $entry['uri']]);
        } else {
            // Abstract_Ability::get_proxy_slug(): the id without "elementor/" (abstract-ability.php:105-111).
            $slug = str_starts_with($entry['id'], self::ID_PREFIX) ? substr($entry['id'], strlen(self::ID_PREFIX)) : $entry['id'];
            $request = new \WP_REST_Request('POST', self::PROXY_ROUTE);
            $request->set_body_params(['tool' => $slug, 'input' => $input]);
        }
        $response = rest_do_request($request);
        $status = (int) $response->get_status();
        $body = $response->get_data();

        if (is_array($body) && array_key_exists('data', $body) && array_key_exists('meta', $body) && !isset($body['code'])) {
            // Response_Builder shape: a result, status:error (422) and partial_error (207) included.
            return $body['data'];
        }
        if ($status < 400) {
            return $body;
        }
        $code = is_array($body) && is_string($body['code'] ?? null) ? $body['code'] : 'error';
        $message = is_array($body) && is_string($body['message'] ?? null) ? $body['message'] : '';
        $data = is_array($body) ? ($body['data'] ?? null) : null;
        $details = ['code' => $code, 'message' => $message, 'status' => $status, 'data' => $data];
        if ($code === 'rest_forbidden') {
            // The proxy's own refusal (mcp-proxy-rest-api.php:121-127): cap edit_posts or check_permission().
            throw self::forbidden($entry['id'], $postId, $details);
        }
        if (in_array($code, ['unknown_tool', 'unknown_resource', 'rest_no_route'], true)) {
            throw EngineError::make(ErrorCodes::EL_V4_UNAVAILABLE, [
                'reason' => sprintf("Elementor's proxy does not know %s", $entry['id']),
                'ability' => $entry['id'],
                'elementor' => $details,
            ]);
        }

        throw self::mapFailure($code, $message, $status, $data, $entry['id'], $postId, self::lockHolderOf($code === self::CODE_UNSAVED ? $postId : null));
    }

    /** Elementor's ability object from the registry, or null. */
    private function source(string $id): ?object
    {
        $registry = $this->registry();
        if ($registry === null) {
            return null;
        }
        try {
            // Elementor 4.3.5 Ability_Registry::find_by_id() (registry/ability-registry.php:35-37).
            $ability = $registry->find_by_id($id);
        } catch (\Throwable $e) {
            return null;
        }

        return is_object($ability) && method_exists($ability, 'execute') ? $ability : null;
    }

    /**
     * Call the ability's permission callback WITH the input (02 §2). Elementor's
     * check_permission() passes none (abstract-ability.php:54-56, Elementor 4.3.5),
     * so it is only the fallback when the definition cannot be read.
     *
     * @param array<string,mixed> $input
     * @throws EngineError el_forbidden, el_v4_unavailable
     */
    private function checkPermission(object $source, string $id, array $input, ?int $postId): void
    {
        $callback = self::permissionCallback($source);
        if ($callback !== null) {
            $allowed = call_user_func($callback, $input);
        } elseif (method_exists($source, 'check_permission')) {
            $allowed = $source->check_permission();
        } else {
            throw EngineError::make(ErrorCodes::EL_V4_UNAVAILABLE, [
                'reason' => sprintf('the permission check of %s cannot be reached', $id),
                'ability' => $id,
            ]);
        }
        if (self::isWpError($allowed)) {
            throw self::forbidden($id, $postId, self::wpErrorDetails($allowed));
        }
        // Strict true only, the same rule as WP_Ability::execute (wp-includes/abilities-api,
        // WordPress 6.9) on the abilities_api rung, so every rung gives the same result (02 §2).
        if ($allowed !== true) {
            throw self::forbidden($id, $postId);
        }
    }

    /**
     * The definition's permission_callback. definition() is protected
     * (abstract-ability.php:144-150, Elementor 4.3.5) and nothing public carries
     * the callback, so it is read from inside the object's scope.
     */
    private static function permissionCallback(object $source): ?callable
    {
        if (!method_exists($source, 'definition')) {
            return null;
        }
        try {
            $definition = (function () {
                return $this->definition();
            })->call($source);
        } catch (\Throwable $e) {
            return null;
        }
        // Elementor 4.3.5 Ability_Definition::$permission_callback (abilities/ability-definition.php:16, :33).
        $callback = is_object($definition) && property_exists($definition, 'permission_callback')
            ? $definition->permission_callback
            : null;

        return is_callable($callback) ? $callback : null;
    }

    /** @param mixed $result */
    private static function failure($result, ?string $abilityId, ?int $postId): ?EngineError
    {
        $d = self::wpErrorDetails($result);
        if ($d !== null) {
            $holder = null;
            if ($d['code'] === self::CODE_UNSAVED) {
                $lockedId = is_array($d['data']) && is_numeric($d['data']['post_id'] ?? null) ? (int) $d['data']['post_id'] : $postId;
                $holder = self::lockHolderOf($lockedId);
            }

            return self::mapFailure($d['code'], $d['message'], $d['status'], $d['data'], $abilityId, $postId, $holder);
        }
        if (is_array($result)) {
            $f = self::arrayFailure($result);
            if ($f !== null) {
                return self::mapFailure($f['code'], $f['message'], $f['status'], $f['data'], $abilityId, $postId);
            }
        }

        return null;
    }

    /** @param mixed $value */
    private static function isWpError($value): bool
    {
        return $value instanceof \WP_Error;
    }

    /**
     * @param mixed $error
     * @return array{code:string,message:string,status:?int,data:mixed}|null
     */
    private static function wpErrorDetails($error): ?array
    {
        if (!self::isWpError($error)) {
            return null;
        }
        $data = $error->get_error_data();
        $status = is_array($data) && isset($data['status']) && is_numeric($data['status']) ? (int) $data['status'] : null;

        return [
            'code' => (string) $error->get_error_code(),
            'message' => (string) $error->get_error_message(),
            'status' => $status,
            'data' => $data,
        ];
    }

    /** Display name of the user holding the post lock (the other half of Elementor's guard: editor-sync-state.php:43-69, 4.3.5). */
    private static function lockHolderOf(?int $postId): ?string
    {
        if ($postId === null || $postId <= 0 || !function_exists('get_userdata')) {
            return null;
        }
        if (!function_exists('wp_check_post_lock') && defined('ABSPATH') && is_readable(ABSPATH . 'wp-admin/includes/post.php')) {
            require_once ABSPATH . 'wp-admin/includes/post.php';
        }
        if (!function_exists('wp_check_post_lock')) {
            return null;
        }
        $userId = wp_check_post_lock($postId);
        $user = $userId ? get_userdata((int) $userId) : false;

        return is_object($user) && isset($user->display_name) && $user->display_name !== '' ? (string) $user->display_name : null;
    }

    /** @param mixed $v */
    private static function stringOf($v): ?string
    {
        return is_string($v) && $v !== '' ? $v : null;
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
