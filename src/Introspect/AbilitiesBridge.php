<?php
/**
 * Bridge from the wp-introspect endpoints to the WordPress Abilities API.
 *
 * Core serves the abilities registry at /wp-abilities/v1, but only to a
 * logged-in WordPress user — which the backend, holding just the MCP API key,
 * never is. This reads the registry in-process instead, and runs abilities
 * under a deliberately narrow policy:
 *
 *  - By default only abilities annotated `readonly: true` can run
 *    (POLICY_READONLY). wp-introspect is a read-only surface whose tools are
 *    auto-approved for the agent, so a write must never be reachable through
 *    it by accident. A caller that has its own authority to change the site
 *    (the site MCP, whose tokens carry a scope) asks for POLICY_MUTATE
 *    explicitly; the scope check is that caller's job, done before it gets here.
 *  - Only abilities their author exposed for remote use can run:
 *    `show_in_rest`, or the MCP adapter's `mcp.public`. Core registers its own
 *    core/get-user-info with show_in_rest off, so it stays unreachable here.
 *  - They run as a real user — the lowest-ID administrator, overridable with
 *    the `wpos_abilities_run_user_id` filter — so each ability's own
 *    permission_callback still makes the final decision.
 *
 * @package WPOS\Introspect
 */

namespace WPOS\Introspect;

defined('ABSPATH') || exit;

use WPOS\Abilities\RunLog;
use WPOS\Abilities\Settings;

class AbilitiesBridge
{
    /** Mirrors the name check in WP_Abilities_Registry::register(). */
    public const NAME_PATTERN = '/^[a-z0-9-]+\/[a-z0-9-]+$/';

    public const LIST_DEFAULT_LIMIT = 100;
    public const LIST_MAX_LIMIT = 500;

    /** Run only abilities annotated readonly (the wp-introspect default). */
    public const POLICY_READONLY = 'readonly';
    /** Also run mutating abilities; the caller has already authorised the write. */
    public const POLICY_MUTATE = 'mutate';

    private const LIST_DESCRIPTION_MAX_CHARS = 500;

    public function isSupported(): bool
    {
        return function_exists('wp_get_abilities')
            && function_exists('wp_get_ability')
            && function_exists('wp_has_ability');
    }

    /**
     * Registered abilities, filtered, sorted by name and capped.
     *
     * A site below WordPress 6.9 is a normal answer, reported as
     * `supported: false` rather than as an error.
     *
     * @return array<string, mixed>
     */
    public function listAbilities(array $args): array
    {
        $filters = self::normalizeFilters($args);

        if (!$this->isSupported()) {
            return [
                'supported'  => false,
                'wp_version' => $this->wpVersion(),
                'total'      => 0,
                'returned'   => 0,
                'truncated'  => false,
                'categories' => [],
                'abilities'  => [],
            ];
        }

        $rows = [];
        foreach (wp_get_abilities() as $ability) {
            if (!$ability instanceof \WP_Ability) {
                continue;
            }
            $row = $this->summarize($ability, $filters['include_schemas']);
            if (self::matchesFilters($row, $filters)) {
                $rows[] = $row;
            }
        }

        usort($rows, static function (array $a, array $b): int {
            return strcmp($a['name'], $b['name']);
        });

        $total = count($rows);
        $rows = array_slice($rows, 0, $filters['limit']);

        return [
            'supported'  => true,
            'wp_version' => $this->wpVersion(),
            'total'      => $total,
            'returned'   => count($rows),
            'truncated'  => $total > count($rows),
            'categories' => function_exists('wp_get_ability_categories')
                ? array_map('strval', array_keys((array) wp_get_ability_categories()))
                : [],
            'abilities'  => $rows,
        ];
    }

    /**
     * One ability in full: untruncated description plus both schemas.
     *
     * @return array<string, mixed>|\WP_Error
     */
    public function describe(string $name)
    {
        $ability = $this->find($name);
        if (is_wp_error($ability)) {
            return $ability;
        }

        $row = $this->summarize($ability, true);
        $row['description'] = (string) $ability->get_description();

        return $row;
    }

    /**
     * Execute one ability under the policy described on this class.
     *
     * @param mixed $input Decoded JSON input. Null, '' and an empty array all
     *                     mean "no input".
     * @param string $policy POLICY_READONLY (default) or POLICY_MUTATE.
     * @param int|null $runAsUserId Run as this WordPress user instead of the
     *                     default administrator: the person behind a WPOS
     *                     chat session, so the ability's own permission
     *                     callback decides what their role may do.
     * @return array<string, mixed>|\WP_Error
     */
    public function run(string $name, $input, string $policy = self::POLICY_READONLY, ?int $runAsUserId = null)
    {
        $ability = $this->find($name);
        if (is_wp_error($ability)) {
            return $ability;
        }

        $refusal = self::runRefusal((array) $ability->get_meta(), $policy);
        if ($refusal !== null) {
            return new \WP_Error(
                \WPOS\Core\LegacyProtocol::ERR_ABILITY_NOT_RUNNABLE,
                $refusal['message'],
                ['status' => 403, 'reason' => $refusal['reason']]
            );
        }

        // The owner's switch, checked here so every door obeys it.
        if (!Settings::isAbilityEnabled($name)) {
            return new \WP_Error(
                'wpos_ability_disabled',
                sprintf(
                    /* translators: %s: ability name. */
                    __('The ability "%s" is switched off for agents on this site. The owner can enable it under WPOS → Abilities.', 'ai-agent-for-wpos'),
                    $name
                ),
                ['status' => 403, 'reason' => 'disabled']
            );
        }

        $userId = ($runAsUserId !== null && $runAsUserId > 0 && get_userdata($runAsUserId))
            ? $runAsUserId
            : $this->resolveRunUserId();
        if ($userId === 0) {
            return new \WP_Error(
                'wpos_ability_no_run_user',
                __('No user is available to run abilities as: the site has no administrator, or wpos_abilities_run_user_id returned 0.', 'ai-agent-for-wpos'),
                ['status' => 409, 'reason' => 'no_run_user']
            );
        }

        // "No input" is null for an ability without a schema (Core refuses
        // anything else) and an empty object for one with a schema (Core
        // validates null against it and fails).
        $normalized = self::normalizeInput($input);
        $schema = $ability->get_input_schema();
        if ($normalized === null && is_array($schema) && $schema !== []) {
            $normalized = [];
        }

        $caller = RunLog::caller();
        $start = microtime(true);
        $previousUserId = get_current_user_id();
        wp_set_current_user($userId);
        try {
            $result = $ability->execute($normalized);
        } catch (\Throwable $e) {
            // An ability that throws must not take the request down with it:
            // report it like any other failure, with the class as the code.
            $result = new \WP_Error(
                'ability_threw',
                sprintf('%s: %s', get_class($e), $e->getMessage()),
                ['status' => 500]
            );
        } finally {
            wp_set_current_user($previousUserId);
        }
        $tookMs = (int) round((microtime(true) - $start) * 1000);

        if (is_wp_error($result)) {
            $mapped = self::mapExecutionError($result);
            RunLog::record($name, $caller, false, $tookMs, (string) $mapped->get_error_code(), $mapped->get_error_message());

            return $mapped;
        }

        // Abilities that report failure in-band ({status: "error"}) count as failures too.
        $inBandError = is_array($result) && (($result['status'] ?? '') === 'error' || isset($result['errors']));
        RunLog::record($name, $caller, !$inBandError, $tookMs, $inBandError ? 'ability_reported_error' : null, $inBandError ? (string) wp_json_encode($result['errors'] ?? $result['message'] ?? '') : null);

        return [
            'name'           => $ability->get_name(),
            'ran_as_user_id' => $userId,
            'took_ms'        => $tookMs,
            'result'         => $result,
        ];
    }

    // ---------------------------------------------------------------------
    // Pure helpers
    // ---------------------------------------------------------------------

    public static function isValidName(string $name): bool
    {
        return (bool) preg_match(self::NAME_PATTERN, $name);
    }

    /**
     * The three behavioral annotations, each true/false, or null when the
     * ability's author did not say.
     *
     * @return array{readonly: ?bool, destructive: ?bool, idempotent: ?bool}
     */
    public static function annotations(array $meta): array
    {
        $raw = isset($meta['annotations']) && is_array($meta['annotations']) ? $meta['annotations'] : [];

        $out = [];
        foreach (['readonly', 'destructive', 'idempotent'] as $key) {
            $out[$key] = isset($raw[$key]) ? (bool) $raw[$key] : null;
        }

        return $out;
    }

    public static function isExposed(array $meta): bool
    {
        return !empty($meta['show_in_rest'])
            || (isset($meta['mcp']) && is_array($meta['mcp']) && !empty($meta['mcp']['public']));
    }

    /**
     * Why an ability may not run under a policy, or null when it may.
     *
     * @return array{reason: string, message: string}|null
     */
    public static function runRefusal(array $meta, string $policy = self::POLICY_READONLY): ?array
    {
        if ($policy !== self::POLICY_MUTATE && self::annotations($meta)['readonly'] !== true) {
            return [
                'reason'  => 'not_readonly',
                'message' => __('Only abilities annotated readonly can run through wp-introspect.', 'ai-agent-for-wpos'),
            ];
        }

        if (!self::isExposed($meta)) {
            return [
                'reason'  => 'not_exposed',
                'message' => __('This ability is not exposed for remote use: its author left both show_in_rest and mcp.public off.', 'ai-agent-for-wpos'),
            ];
        }

        return null;
    }

    /**
     * @return array{category: string, namespace: string, search: string, runnable_only: bool, include_schemas: bool, limit: int}
     */
    public static function normalizeFilters(array $args): array
    {
        $text = static function ($value): string {
            return is_scalar($value) ? trim(sanitize_text_field((string) $value)) : '';
        };
        $flag = static function ($value): bool {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN);
        };

        $limit = isset($args['limit']) && is_numeric($args['limit'])
            ? (int) $args['limit']
            : self::LIST_DEFAULT_LIMIT;

        return [
            'category'        => $text($args['category'] ?? ''),
            'namespace'       => $text($args['namespace'] ?? ''),
            'search'          => $text($args['search'] ?? ''),
            'runnable_only'   => $flag($args['runnable_only'] ?? false),
            'include_schemas' => $flag($args['include_schemas'] ?? false),
            'limit'           => max(1, min(self::LIST_MAX_LIMIT, $limit)),
        ];
    }

    /**
     * @param array<string, mixed> $row     A summarize() row.
     * @param array<string, mixed> $filters A normalizeFilters() result.
     */
    public static function matchesFilters(array $row, array $filters): bool
    {
        if ($filters['category'] !== '' && $row['category'] !== $filters['category']) {
            return false;
        }
        if ($filters['namespace'] !== '' && $row['namespace'] !== $filters['namespace']) {
            return false;
        }
        if ($filters['runnable_only'] && !$row['runnable']) {
            return false;
        }
        if ($filters['search'] !== '') {
            $haystack = strtolower($row['name'] . ' ' . $row['label'] . ' ' . $row['description']);
            if (strpos($haystack, strtolower($filters['search'])) === false) {
                return false;
            }
        }

        return true;
    }

    /**
     * An empty JSON object arrives as []. Handed to an ability with no input
     * schema, Core rejects it (ability_missing_input_schema), so it must
     * become null.
     *
     * @param mixed $input
     * @return mixed
     */
    public static function normalizeInput($input)
    {
        // In-process callers hand over PHP values, not JSON: WP_REST_Request's
        // set_param() stores an object as an object, so an empty {} or a nested
        // map arrives as stdClass. Abilities are written for decoded JSON
        // (arrays), and one typed `array $input` is a fatal otherwise.
        if (is_object($input) || is_array($input)) {
            $decoded = json_decode((string) wp_json_encode($input), true);
            $input = is_array($decoded) ? $decoded : null;
        }

        return ($input === null || $input === '' || $input === []) ? null : $input;
    }

    /**
     * Re-code Core's execution errors into this plugin's namespace, keeping
     * Core's code as the reason.
     */
    public static function mapExecutionError(\WP_Error $error): \WP_Error
    {
        $coreCode = (string) $error->get_error_code();

        $data = (array) $error->get_error_data();

        switch ($coreCode) {
            case 'ability_invalid_permissions':
                $code = 'wpos_ability_permission_denied';
                $status = 403;
                break;
            case 'ability_invalid_input':
            case 'ability_missing_input_schema':
                $code = 'wpos_ability_invalid_input';
                $status = 400;
                break;
            case 'ability_threw':
            case 'ability_callback_exception':
                // Core catches a throwing callback and reports it; so do we, as
                // the server error it is rather than a validation refusal.
                $code = 'wpos_ability_failed';
                $status = 500;
                break;
            default:
                $code = 'wpos_ability_failed';
                // Keep the ability's own HTTP status when it gave one (Elementor
                // answers 409 for editor conflicts, 403 for a missing feature).
                $status = isset($data['status']) && is_int($data['status']) && $data['status'] >= 400 ? $data['status'] : 422;
        }

        // Any structured detail the ability attached rides along, minus what we set.
        $detail = array_diff_key($data, ['status' => true]);

        return new \WP_Error($code, $error->get_error_message(), ['status' => $status, 'reason' => $coreCode] + $detail);
    }

    // ---------------------------------------------------------------------
    // WordPress-backed internals
    // ---------------------------------------------------------------------

    /**
     * @return \WP_Ability|\WP_Error
     */
    private function find(string $name)
    {
        if (!$this->isSupported()) {
            return new \WP_Error(
                'wpos_abilities_unsupported',
                sprintf(
                    /* translators: %s: WordPress version. */
                    __('The Abilities API needs WordPress 6.9 or newer; this site runs %s.', 'ai-agent-for-wpos'),
                    $this->wpVersion()
                ),
                ['status' => 501, 'reason' => 'wp_too_old']
            );
        }

        if (!self::isValidName($name)) {
            return new \WP_Error(
                'wpos_ability_invalid_name',
                sprintf(
                    /* translators: %s: ability name as received. */
                    __('"%s" is not a valid ability name. Expected "namespace/ability-name": lowercase letters, digits and dashes.', 'ai-agent-for-wpos'),
                    $name
                ),
                ['status' => 400, 'reason' => 'invalid_name']
            );
        }

        // Elementor's abilities come from its own registry first, so they run
        // whether or not its MCP setting registered them with WordPress
        // (ElementorRegistry explains why). Anything else, and Elementor when
        // its registry cannot be reached, is WordPress's registry.
        $elementor = ElementorRegistry::ability($name);
        if ($elementor !== null) {
            return $elementor;
        }

        if (!wp_has_ability($name)) {
            return new \WP_Error(
                \WPOS\Core\LegacyProtocol::ERR_ABILITY_NOT_FOUND,
                sprintf(
                    /* translators: %s: ability name. */
                    __('No ability named "%s" is registered on this site. List the abilities to see what is.', 'ai-agent-for-wpos'),
                    $name
                ),
                ['status' => 404, 'reason' => 'not_found']
            );
        }

        return wp_get_ability($name);
    }

    /**
     * @return array<string, mixed>
     */
    private function summarize(\WP_Ability $ability, bool $withSchemas): array
    {
        $name = (string) $ability->get_name();
        $meta = (array) $ability->get_meta();

        $row = [
            'name'        => $name,
            'namespace'   => (string) strstr($name, '/', true),
            'label'       => (string) $ability->get_label(),
            'description' => self::truncate((string) $ability->get_description(), self::LIST_DESCRIPTION_MAX_CHARS),
            'category'    => (string) $ability->get_category(),
            'annotations' => self::annotations($meta),
            'exposed'     => self::isExposed($meta),
            'runnable'    => self::runRefusal($meta) === null,
            'mutating'    => self::annotations($meta)['readonly'] !== true,
            'enabled'     => Settings::isAbilityEnabled($name),
        ];

        if ($withSchemas) {
            $row['input_schema'] = self::schemaOrNull($ability->get_input_schema());
            $row['output_schema'] = self::schemaOrNull($ability->get_output_schema());
        }

        return $row;
    }

    private function resolveRunUserId(): int
    {
        $admins = get_users([
            'role'    => 'administrator',
            'orderby' => 'ID',
            'order'   => 'ASC',
            'number'  => 1,
            'fields'  => 'ID',
        ]);
        $default = !empty($admins) ? (int) $admins[0] : 0;

        /**
         * Filters the user abilities run as when invoked through wp-introspect.
         *
         * Each ability's permission_callback is evaluated for this user.
         * Return 0 to disable running abilities entirely.
         *
         * @param int $user_id Lowest-ID administrator by default.
         */
        $userId = (int) apply_filters('wpos_abilities_run_user_id', $default);

        return ($userId > 0 && get_userdata($userId)) ? $userId : 0;
    }

    private function wpVersion(): string
    {
        return isset($GLOBALS['wp_version']) ? (string) $GLOBALS['wp_version'] : '';
    }

    /**
     * @param mixed $schema
     * @return array<string, mixed>|null
     */
    private static function schemaOrNull($schema): ?array
    {
        return (is_array($schema) && $schema !== []) ? $schema : null;
    }

    private static function truncate(string $text, int $max): string
    {
        $length = function_exists('mb_strlen') ? mb_strlen($text) : strlen($text);
        if ($length <= $max) {
            return $text;
        }

        $cut = function_exists('mb_substr') ? mb_substr($text, 0, $max) : substr($text, 0, $max);

        return rtrim($cut) . '…';
    }
}
