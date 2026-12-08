<?php
/**
 * Elementor Ultra, retired (spec/elementor-engine/09-migration.md §3).
 *
 * The Elementor Ultra stack (the stdio `@algorismus/elementor-ultra-mcp`
 * server, the `exjsx` CLI and their companion plugin) reached this site over
 * HTTP Basic with a WordPress Application Password that this class minted for
 * an administrator through POST /wpcursor-ewb/v1/elementor-ultra/provision,
 * after GET /elementor-ultra/status said the site was ready. The Elementor
 * Engine replaces it: its writer lives on in the V3 driver, agents reach it
 * through the gateway's `elementor` server, the site MCP `el_*` tools and
 * `wpos el`, and no WordPress access bypasses the gateway any more (00 §2,
 * "no Application Passwords").
 *
 * So both routes are gone (an older backend reads the 404 of /status as "not
 * capable" and never starts the Ultra server: backend
 * src/services/elementorUltraService.js getStatus()), and what is left is the
 * clean-up of what they issued: every Application Password this plugin
 * provisioned is revoked, once, on the first REST request after the upgrade.
 *
 * What counts as ours: the credential recorded in the tracking option
 * (user id + uuid; the plugin never kept the password itself) and any other
 * Application Password carrying the name the plugin gave them, on any user,
 * which covers credentials whose tracking was lost (an option deleted by a
 * restore, a rotation that failed half-way). A password the site owner made
 * for anything else is never touched.
 *
 * @package WPOS
 */

namespace WPOS\Rest;

defined('ABSPATH') || exit;

use WP_Application_Passwords;

/**
 * Retires the Elementor Ultra integration: no routes, a one-time revocation.
 */
final class ElementorUltraEndpoints {

    /**
     * Option the retired provisioning kept for the password it issued.
     * Shape: ['user_id' => int, 'uuid' => string, 'created' => int]
     */
    public const LEGACY_OPTION = 'wpos_elementor_ultra_app_password';

    /**
     * Name the retired provisioning gave every Application Password it minted
     * (shown in wp-admin, Profile, Application Passwords).
     */
    public const APP_PASSWORD_NAME = 'WPOS Elementor Ultra';

    /** Name of passwords issued before the WPOS rename; still retired as ours (old-name alias). */
    public const LEGACY_APP_PASSWORD_NAME = 'WPCursor Elementor Ultra';

    /**
     * Marker that the revocation has run. Autoloaded, so checking it on every
     * REST request costs no query; its value names the sweep, so a later
     * sweep with a different value would run again.
     */
    public const RETIRED_OPTION = 'wpos_elementor_ultra_retired';

    /** The sweep this release runs. */
    public const RETIRED_SWEEP = '1';

    /**
     * Called on rest_api_init by Plugin, where the routes used to be
     * registered. Registers nothing; revokes the provisioned credentials once.
     */
    public function register(): void {
        self::maybeRetire();
    }

    /**
     * Run the revocation unless this release's sweep already ran.
     *
     * @return array{revoked: list<array{user_id:int, uuid:string}>, failed: list<array{user_id:int, uuid:string, error:string}>}|null
     *         The sweep's report, or null when it had already run.
     */
    public static function maybeRetire(): ?array {
        if (get_option(self::RETIRED_OPTION) === self::RETIRED_SWEEP) {
            return null;
        }

        return self::retire();
    }

    /**
     * Revoke every Application Password the retired provisioning issued and
     * drop its tracking option. Safe to run again: it finds nothing.
     *
     * The marker is stamped unless a revocation failed for a reason other
     * than the password already being gone, so a database error is retried
     * on a later request instead of leaving a live administrator credential.
     *
     * @return array{revoked: list<array{user_id:int, uuid:string}>, failed: list<array{user_id:int, uuid:string, error:string}>}
     */
    public static function retire(): array {
        $report = ['revoked' => [], 'failed' => []];

        if (!class_exists(WP_Application_Passwords::class)) {
            // WordPress older than 5.6 has no Application Passwords: nothing was ever issued.
            delete_option(self::LEGACY_OPTION);
            update_option(self::RETIRED_OPTION, self::RETIRED_SWEEP, true);

            return $report;
        }

        foreach (self::issuedPasswords() as [$userId, $uuid]) {
            $result = WP_Application_Passwords::delete_application_password($userId, $uuid);
            if ($result === true) {
                $report['revoked'][] = ['user_id' => $userId, 'uuid' => $uuid];
            } elseif (is_wp_error($result) && $result->get_error_code() !== 'application_password_not_found') {
                $report['failed'][] = ['user_id' => $userId, 'uuid' => $uuid, 'error' => $result->get_error_message()];
            }
        }

        delete_option(self::LEGACY_OPTION);
        if ($report['failed'] === []) {
            update_option(self::RETIRED_OPTION, self::RETIRED_SWEEP, true);
        }

        return $report;
    }

    /**
     * The Application Passwords to revoke: the tracked one and every one
     * carrying APP_PASSWORD_NAME, without duplicates.
     *
     * @return list<array{0:int, 1:string}> [user id, uuid]
     */
    private static function issuedPasswords(): array {
        $found = [];

        $stored = get_option(self::LEGACY_OPTION, null);
        $trackedUser = is_array($stored) ? (int) ($stored['user_id'] ?? 0) : 0;
        $trackedUuid = is_array($stored) && is_string($stored['uuid'] ?? null) ? $stored['uuid'] : '';

        $userIds = self::usersWithApplicationPasswords();
        if ($trackedUser > 0) {
            $userIds[] = $trackedUser;
        }

        foreach (array_unique($userIds) as $userId) {
            foreach (WP_Application_Passwords::get_user_application_passwords($userId) as $password) {
                $uuid = is_string($password['uuid'] ?? null) ? $password['uuid'] : '';
                if ($uuid === '') {
                    continue;
                }
                $tracked = $userId === $trackedUser && $trackedUuid !== '' && hash_equals($trackedUuid, $uuid);
                $named = in_array($password['name'] ?? null, [self::APP_PASSWORD_NAME, self::LEGACY_APP_PASSWORD_NAME], true);
                if ($tracked || $named) {
                    $found[$userId . ':' . $uuid] = [$userId, $uuid];
                }
            }
        }

        return array_values($found);
    }

    /**
     * Every user holding at least one Application Password, across the whole
     * network on multisite (the user meta key is not blog-prefixed).
     *
     * @return list<int>
     */
    private static function usersWithApplicationPasswords(): array {
        $ids = get_users([
            'blog_id' => 0,
            'meta_key' => WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
            'meta_compare' => 'EXISTS',
            'fields' => 'ID',
            'number' => -1,
        ]);

        return array_map('intval', is_array($ids) ? $ids : []);
    }
}
