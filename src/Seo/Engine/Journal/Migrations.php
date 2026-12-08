<?php

declare(strict_types=1);

namespace WposSeo\Journal;

defined('ABSPATH') || exit;

use WposSeo\Contracts\Schema;

/**
 * Creates / upgrades the four WPOS SEO tables via WordPress `dbDelta()`
 * (CONTRACT §2). The DDL strings are frozen by the kernel (Contracts\Schema);
 * this runner only substitutes the table prefix and feeds dbDelta — it never
 * redefines the schema.
 *
 * dbDelta is idempotent: it diffs the desired DDL against the live table and
 * issues only the needed CREATE/ALTER, so install() is safe to run on every
 * activation. The installed schema version is recorded in an option so callers
 * can detect when a migration is required.
 */
final class Migrations
{
    public const VERSION_OPTION = 'wpos_seo_schema_version';

    public function __construct(private readonly object $wpdb)
    {
    }

    /**
     * Run dbDelta for all four tables. Returns the per-table dbDelta result
     * messages (keyed by base table name) for diagnostics.
     *
     * @return array<string, array<int|string, string>>
     */
    public function install(): array
    {
        $this->requireDbDelta();

        $results = [];
        foreach (Schema::all() as $table => $ddl) {
            $results[$table] = dbDelta($this->prepare($ddl));
        }

        update_option(self::VERSION_OPTION, Schema::SCHEMA_VERSION);

        return $results;
    }

    /**
     * True when the recorded schema version is behind the kernel's, i.e. a
     * migration (install()) should be run.
     */
    public function needsUpgrade(): bool
    {
        return $this->installedVersion() < Schema::SCHEMA_VERSION;
    }

    /**
     * The schema version currently recorded as installed (0 if never run).
     */
    public function installedVersion(): int
    {
        $value = get_option(self::VERSION_OPTION, 0);

        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * The fully-qualified table name (prefix + base) for a kernel table base.
     */
    public function tableName(string $baseTable): string
    {
        return $this->wpdb->prefix . $baseTable;
    }

    /**
     * Substitute the `{prefix}` placeholder in a kernel DDL string with the live
     * `$wpdb->prefix` and apply the collation suffix dbDelta expects.
     */
    private function prepare(string $ddl): string
    {
        $sql = str_replace('{prefix}', $this->wpdb->prefix, $ddl);

        // dbDelta is line-sensitive and wants the charset/collation appended via
        // get_charset_collate(); the kernel DDL already pins utf8mb4 but we let
        // WP override with the site collation when available.
        $collate = method_exists($this->wpdb, 'get_charset_collate')
            ? (string) $this->wpdb->get_charset_collate()
            // non-WP fallback (real $wpdb defines get_charset_collate)
            : ''; // @codeCoverageIgnore

        if ($collate !== '') {
            $sql = preg_replace(
                '/ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;?$/m',
                'ENGINE=InnoDB ' . $collate . ';',
                $sql,
            ) ?? $sql;
        }

        return $sql;
    }

    private function requireDbDelta(): void
    {
        if (!function_exists('dbDelta')) {
            // WP test bootstrap already loads dbDelta
            require_once ABSPATH . 'wp-admin/includes/upgrade.php'; // @codeCoverageIgnore
        }
    }
}
