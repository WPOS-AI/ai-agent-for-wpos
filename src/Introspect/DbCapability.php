<?php
/**
 * Read-only database introspection capability.
 *
 * `wp_db_query` / `wp_db_schema` run every statement inside
 * `START TRANSACTION READ ONLY` ... `ROLLBACK`; that transaction is the real
 * write barrier (see IntrospectApi::handleDbQuery). Both routes therefore
 * refuse with `host_unsupported` unless the database host can actually do it.
 *
 * The answer is kept in option `wpos_introspect_db_supported`. It used to
 * be written only by migration 004, which MigrationManager runs from
 * `admin_init`. A site that is installed and connected without a wp-admin page
 * load (every container/CLI/agent-provisioned site) therefore never got the
 * option and answered `host_unsupported` forever. This class makes the
 * decision on demand:
 *
 *  - option missing        -> probe now, store the answer
 *  - option stored false   -> re-probe at most once per RECHECK_AFTER, so a
 *                             host that was upgraded (or a transient probe
 *                             failure) recovers without anyone touching it
 *  - option stored true    -> trusted, no probe
 *
 * The probe changes nothing: it opens a READ ONLY transaction, attempts a
 * no-op write (`WHERE 1 = 0`) that the server must refuse with its read-only
 * transaction error, and rolls back. The safety properties of db-query are unchanged: this only
 * decides whether the READ ONLY transaction exists on this host.
 *
 * @package WPOS\Introspect
 */

namespace WPOS\Introspect;

defined('ABSPATH') || exit;

final class DbCapability
{
    public const OPTION = 'wpos_introspect_db_supported';
    public const PROBED_AT_OPTION = 'wpos_introspect_db_probed_at';
    public const RECHECK_AFTER = 86400;

    /** @var (callable():bool)|null Test seam: replaces the live probe. */
    private static $probeOverride = null;

    /**
     * @internal for tests only.
     * @param (callable():bool)|null $probe
     */
    public static function overrideProbe(?callable $probe): void
    {
        self::$probeOverride = $probe;
    }

    public static function isSupported(): bool
    {
        $stored = get_option(self::OPTION, null);

        if ($stored === null || $stored === '') {
            return self::probeAndStore();
        }
        if ((int) $stored === 1 || $stored === true) {
            return true;
        }

        $probedAt = (int) get_option(self::PROBED_AT_OPTION, 0);
        if ($probedAt === 0 || (time() - $probedAt) >= self::RECHECK_AFTER) {
            return self::probeAndStore();
        }
        return false;
    }

    public static function probeAndStore(): bool
    {
        $supported = self::$probeOverride !== null
            ? (bool) (self::$probeOverride)()
            : self::probe();
        update_option(self::OPTION, $supported ? 1 : 0, false);
        update_option(self::PROBED_AT_OPTION, time(), false);
        return $supported;
    }

    /**
     * Prove the host honours READ ONLY transactions. No statement here can
     * change data: the only write is a zero-row no-op inside a transaction
     * that is rolled back.
     */
    public static function probe(): bool
    {
        global $wpdb;
        if (!isset($wpdb) || !is_object($wpdb)) {
            return false;
        }

        $prevShow = $wpdb->show_errors;
        $wpdb->show_errors = false;
        $wpdb->suppress_errors(true);
        $supported = false;
        $opened = false;
        try {
            $opened = $wpdb->query('START TRANSACTION READ ONLY') !== false;
            if ($opened) {
                // @@transaction_read_only is the session DEFAULT for the next
                // transaction, not the state of this one, so it cannot prove
                // anything. The proof is behavioural: a no-op write
                // (`WHERE 1 = 0` can never touch a row) must be REFUSED with
                // the server's read-only-transaction error. If the host
                // ignored READ ONLY the statement would still change nothing.
                $wpdb->last_error = '';
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $wpdb->query("UPDATE {$wpdb->options} SET option_value = option_value WHERE 1 = 0");
                $err = (string) $wpdb->last_error;
                if (self::isReadOnlyTransactionError($err)) {
                    $supported = true;
                } elseif ($err === '') {
                    $supported = false; // accepted a write: READ ONLY not enforced
                } else {
                    // Inconclusive (e.g. no UPDATE privilege): fall back to the version gate.
                    $supported = self::versionSupports(
                        method_exists($wpdb, 'db_version') ? (string) $wpdb->db_version() : '',
                        (string) $wpdb->get_var('SELECT VERSION()')
                    );
                }
            }
        } catch (\Throwable $e) {
            $supported = false;
        } finally {
            if ($opened) {
                $wpdb->query('ROLLBACK');
            }
            $wpdb->suppress_errors(false);
            $wpdb->show_errors = $prevShow;
        }
        return $supported;
    }

    /**
     * Is this the server's "write refused inside a READ ONLY transaction"
     * error? MySQL and MariaDB say "Cannot execute statement in a READ ONLY
     * transaction" (space, upper case); other wordings use "read-only", so
     * accept both spellings, case-insensitively. Pure.
     */
    public static function isReadOnlyTransactionError(string $error): bool
    {
        return preg_match('/read[\s-]only/i', $error) === 1;
    }

    /**
     * Version gate (MySQL >= 5.6.5, MariaDB >= 10.0.0). Pure; used as the
     * fallback when the session flag cannot be read, and by migration 004.
     */
    public static function versionSupports(string $dbVersion, string $versionString): bool
    {
        if (stripos($versionString, 'mariadb') !== false) {
            if (preg_match('/(\d+\.\d+\.\d+)[-\w]*MariaDB/i', $versionString, $m)) {
                $real = $m[1];
            } elseif (preg_match('/^\d+\.\d+\.\d+/', $versionString, $m)) {
                $real = $m[0];
            } else {
                $real = $dbVersion;
            }
            return version_compare($real, '10.0.0', '>=');
        }
        return version_compare($dbVersion, '5.6.5', '>=');
    }
}
