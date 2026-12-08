<?php

declare(strict_types=1);

namespace WPOS\Seo;

defined('ABSPATH') || exit;

/**
 * C2.2 — a plugin-side, subject-keyed store for the SEO SIDE_FIELDS the engine
 * does NOT model (schema_graph, schema_type, og_image_id, scores, focus_entities).
 *
 * The engine's FieldId enum is intentionally closed, so rather than fork the
 * vendored engine we journal these fields here, adjacent to the engine's
 * wp_wpos_seo_* tables (table `wp_wpos_seo_side`). Once the importer + dual-write feed
 * this store and readLegacyShape reads from it, the legacy
 * wp_wpos_seo_metadata table holds no data that isn't journaled — the
 * precondition for retiring it (C2.4).
 *
 * Values are stored as JSON so arrays (schema_graph, focus_entities) round-trip.
 */
final class SeoSideStore
{
    /** The legacy columns this store owns (the SIDE_FIELDS that carry real data). */
    public const FIELDS = [
        'schema_type',
        'schema_graph',
        'og_image_id',
        'focus_entities',
        'seo_score',
        'aeo_score',
        'readability_score',
        'last_analyzed',
    ];

    /**
     * PG-030: the columns an archive row (term, author or post-type archive
     * subject) carries. The engine journal models post subjects only, so once
     * the legacy table is retired these rows live here in full.
     */
    public const ARCHIVE_FIELDS = [
        'meta_title',
        'meta_description',
        'canonical_url',
        'robots_directives',
        'og_title',
        'og_description',
        'og_image',
        'og_image_id',
        'twitter_title',
        'twitter_description',
        'twitter_image',
        'schema_type',
    ];

    private static function table(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'wpos_seo_side';
    }

    /**
     * Per-request memo of tableExists(), keyed by full table name so a prefix
     * swap (multisite switch_to_blog, the lifecycle test sandbox) never reads
     * another prefix's answer.
     *
     * @var array<string, bool>
     */
    private static array $exists = [];

    /**
     * Autoloaded option holding the side table's full name once it is known to
     * exist, so tableExists() costs no query on a front-end page view. Holding the
     * name (not a bare true) means a prefix swap never trusts another prefix's
     * answer. install() rewrites it on every migrate() — activation and every
     * wp-admin load — so a table dropped by hand is noticed on the next admin load.
     * A missing table is never cached: the broken case keeps asking the database.
     */
    private const EXISTS_OPTION = 'wpos_seo_side_table';

    /**
     * The CREATE TABLE for the side store. ENGINE=InnoDB is pinned on purpose:
     * the primary key (subject_urn VARCHAR(191) + field VARCHAR(64)) is 1,020
     * bytes in utf8mb4, over MyISAM's 1,000-byte key limit, so on a host whose
     * default engine is MyISAM an unpinned CREATE fails with "Specified key was
     * too long" — and dbDelta reports nothing. Same suffix shape as the engine's
     * own tables (Journal\Migrations::prepare): ENGINE=InnoDB + site collation.
     */
    public static function createTableSql(string $table, string $charsetCollate): string
    {
        $suffix = trim('ENGINE=InnoDB ' . $charsetCollate);

        return "CREATE TABLE {$table} (
            subject_urn VARCHAR(191) NOT NULL,
            field VARCHAR(64) NOT NULL,
            value_json LONGTEXT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (subject_urn, field)
        ) {$suffix};";
    }

    /**
     * Create the table. Idempotent (dbDelta); called from SeoEngineProvider::migrate,
     * which runs on activation and on every admin_init, so a failed create is retried
     * on the next wp-admin load.
     *
     * @return bool whether the table exists afterwards
     */
    public static function install(): bool
    {
        global $wpdb;
        $table = self::table();

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        \dbDelta(self::createTableSql($table, (string) $wpdb->get_charset_collate()));

        $exists = self::queryTableExists($table);
        self::$exists[$table] = $exists;
        if ($exists) {
            if (\get_option(self::EXISTS_OPTION) !== $table) {
                \update_option(self::EXISTS_OPTION, $table, true);
            }

            return true;
        }
        \delete_option(self::EXISTS_OPTION);

        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        \error_log('WPOS: could not create the WPOS SEO side table ' . $table . ': ' . $wpdb->last_error);

        return false;
    }

    /**
     * Whether the side table exists. Every read and write goes through this, so a
     * site where the table could not be created serves no database error to
     * visitors — it just has no side fields. Answered from the autoloaded
     * EXISTS_OPTION when it is set (no query), else asked once per request.
     */
    public static function tableExists(): bool
    {
        $table = self::table();

        if (!array_key_exists($table, self::$exists)) {
            if (\get_option(self::EXISTS_OPTION) === $table) {
                self::$exists[$table] = true;
            } else {
                // Not recorded yet (an update that has not had an admin load since):
                // ask once, and record a found table so later requests skip the query.
                self::$exists[$table] = self::queryTableExists($table);
                if (self::$exists[$table]) {
                    \update_option(self::EXISTS_OPTION, $table, true);
                }
            }
        }

        return self::$exists[$table];
    }

    private static function queryTableExists(string $table): bool
    {
        global $wpdb;

        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table;
    }

    /**
     * Forget what is known about the table — the per-request memo and the recorded
     * option — so the next tableExists() asks the database (after DDL elsewhere).
     */
    public static function resetTableCheck(): void
    {
        self::$exists = [];
        \delete_option(self::EXISTS_OPTION);
    }

    /**
     * Upsert the given side fields for a subject. Only keys in self::FIELDS are
     * stored; empty/null values clear that field. Values are JSON-encoded.
     *
     * @param array<string, mixed> $fields legacy column => value
     */
    public function set(string $subjectUrn, array $fields): void
    {
        $this->store($subjectUrn, $fields, self::FIELDS);
    }

    /**
     * Upsert an archive subject's fields (PG-030), same partial-update and
     * empty-clears rules as set().
     *
     * @param array<string, mixed> $fields legacy column => value
     * @return bool false when the table is missing or a write failed
     */
    public function setArchive(string $subjectUrn, array $fields): bool
    {
        return $this->store($subjectUrn, $fields, self::ARCHIVE_FIELDS);
    }

    /**
     * An archive subject's fields as a legacy-shaped row ([] when none).
     *
     * @return array<string, mixed>
     */
    public function getArchive(string $subjectUrn): array
    {
        $row = array_intersect_key($this->get($subjectUrn), array_flip(self::ARCHIVE_FIELDS));
        if (isset($row['og_image_id'])) {
            $row['og_image_id'] = (int) $row['og_image_id'];
        }

        return $row;
    }

    /**
     * IDs of term or user subjects whose stored robots directive is noindex.
     *
     * @param string $kind 'term' or 'user'
     * @return list<int>
     */
    public function noindexIds(string $kind): array
    {
        if (!self::tableExists()) {
            return [];
        }
        global $wpdb;
        $prefix = \WposSeo\Contracts\SubjectUrn::PREFIX . $kind . '/';
        $urns = $wpdb->get_col($wpdb->prepare(
            "SELECT subject_urn FROM %i WHERE field = 'robots_directives' AND value_json LIKE %s AND subject_urn LIKE %s",
            self::table(),
            '%noindex%',
            $wpdb->esc_like($prefix) . '%'
        ));
        $ids = [];
        foreach ((array) $urns as $urn) {
            $id = (int) substr((string) $urn, strlen($prefix));
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * @param array<string, mixed> $fields
     * @param list<string>         $allowed
     * @return bool false when the table is missing or any write failed
     */
    private function store(string $subjectUrn, array $fields, array $allowed): bool
    {
        if (!self::tableExists()) {
            return false;
        }
        $ok = true;
        global $wpdb;
        $table = self::table();

        foreach ($allowed as $field) {
            if (!array_key_exists($field, $fields)) {
                continue; // partial update — untouched fields stay put
            }
            $value = $fields[$field];
            if ($value === null || $value === '') {
                if ($wpdb->delete($table, ['subject_urn' => $subjectUrn, 'field' => $field]) === false) {
                    $ok = false;
                }
                continue;
            }
            // Store as text, matching the legacy columns exactly: scalars as-is,
            // arrays JSON-encoded. schema_graph/focus_entities arrive from the
            // legacy row already JSON-encoded (strings), so they pass through
            // unchanged and read back identically to legacy getMetadata.
            $stored = is_scalar($value) ? (string) $value : (string) wp_json_encode($value);
            if ($wpdb->replace($table, [
                'subject_urn' => $subjectUrn,
                'field' => $field,
                'value_json' => $stored,
            ]) === false) {
                $ok = false;
            }
        }

        return $ok;
    }

    /**
     * Read a subject's side fields as legacy column => value (JSON decoded).
     *
     * @return array<string, mixed>
     */
    public function get(string $subjectUrn): array
    {
        if (!self::tableExists()) {
            return [];
        }
        global $wpdb;
        $table = self::table();
        $rows = $wpdb->get_results(
            $wpdb->prepare("SELECT field, value_json FROM {$table} WHERE subject_urn = %s", $subjectUrn),
            ARRAY_A
        );
        if (!is_array($rows)) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            // Return the raw text, exactly as the legacy column would (arrays stay
            // JSON strings; consumers decode themselves, as they did with legacy).
            $out[$row['field']] = $row['value_json'];
        }

        return $out;
    }

    public function delete(string $subjectUrn): void
    {
        if (!self::tableExists()) {
            return;
        }
        global $wpdb;
        $wpdb->delete(self::table(), ['subject_urn' => $subjectUrn]);
    }

    /**
     * Every subject URN with at least one stored side field. Used by the legacy
     * backfill (un-retire) to enumerate engine-side subjects.
     *
     * @return string[]
     */
    public function subjectUrns(): array
    {
        if (!self::tableExists()) {
            return [];
        }
        global $wpdb;
        $table = self::table();
        $urns = $wpdb->get_col("SELECT DISTINCT subject_urn FROM {$table}");

        return is_array($urns) ? array_map('strval', $urns) : [];
    }
}
