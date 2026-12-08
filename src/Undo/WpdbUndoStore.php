<?php
/**
 * The undo ledger on a real site: one table, created lazily with dbDelta.
 *
 * @package WPOS\Undo
 */

declare(strict_types=1);

namespace WPOS\Undo;

defined('ABSPATH') || exit;

final class WpdbUndoStore implements UndoStore
{
    private const SCHEMA_OPTION = 'wpos_undo_schema';
    private const SCHEMA_VERSION = '2';

    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'wpos_undo_log';
    }

    /** Create the table once. Cheap after the first call (one autoloaded option). */
    public static function ensureTable(): void
    {
        if (get_option(self::SCHEMA_OPTION) === self::SCHEMA_VERSION) {
            return;
        }
        global $wpdb;
        $table = self::table();
        $charset = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            run_id VARCHAR(64) NOT NULL,
            chat_id VARCHAR(64) NOT NULL DEFAULT '',
            ukey CHAR(40) NOT NULL,
            kind VARCHAR(20) NOT NULL,
            object_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            okey VARCHAR(191) NOT NULL DEFAULT '',
            label VARCHAR(255) NOT NULL DEFAULT '',
            had_prior TINYINT(1) NOT NULL DEFAULT 1,
            restorable TINYINT(1) NOT NULL DEFAULT 1,
            note VARCHAR(120) NOT NULL DEFAULT '',
            prior LONGTEXT NULL,
            bytes INT UNSIGNED NOT NULL DEFAULT 0,
            after_hash CHAR(40) NULL,
            links TEXT NULL,
            actor VARCHAR(64) NOT NULL DEFAULT '',
            route VARCHAR(120) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL,
            restored_at DATETIME NULL,
            restored_run VARCHAR(64) NOT NULL DEFAULT '',
            PRIMARY KEY  (id),
            UNIQUE KEY uq_run_obj (run_id, ukey),
            KEY idx_created (created_at),
            KEY idx_chat (chat_id)
        ) {$charset};";
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
        update_option(self::SCHEMA_OPTION, self::SCHEMA_VERSION, true);
    }

    public function insertIfAbsent(array $e): bool
    {
        global $wpdb;
        self::ensureTable();
        $t = self::table();
        $res = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$t} (run_id, chat_id, ukey, kind, object_id, okey, label, had_prior, restorable, note, prior, bytes, actor, route, created_at)
             VALUES (%s, %s, %s, %s, %d, %s, %s, %d, %d, %s, %s, %d, %s, %s, %s)",
            $e['run_id'], $e['chat_id'] ?? '', $e['ukey'], $e['kind'], (int) $e['object_id'], (string) $e['okey'],
            (string) $e['label'], (int) $e['had_prior'], (int) $e['restorable'], (string) ($e['note'] ?? ''),
            $e['prior'], (int) ($e['bytes'] ?? 0), (string) ($e['actor'] ?? ''), (string) ($e['route'] ?? ''),
            gmdate('Y-m-d H:i:s')
        ));
        return $res === 1;
    }

    public function setAfterHash(string $runId, string $ukey, string $hash): void
    {
        global $wpdb;
        $wpdb->update(self::table(), ['after_hash' => $hash], ['run_id' => $runId, 'ukey' => $ukey]);
    }

    public function addLink(string $runId, string $ukey, string $link): void
    {
        global $wpdb;
        self::ensureTable();
        $t = self::table();
        $cur = (string) $wpdb->get_var($wpdb->prepare("SELECT links FROM {$t} WHERE run_id = %s AND ukey = %s", $runId, $ukey));
        $all = array_values(array_filter(explode(',', $cur), 'strlen'));
        if (!in_array($link, $all, true)) {
            $all[] = $link;
            $wpdb->update($t, ['links' => implode(',', $all)], ['run_id' => $runId, 'ukey' => $ukey]);
        }
    }

    public function forRun(string $runId): array
    {
        global $wpdb;
        self::ensureTable();
        $t = self::table();
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$t} WHERE run_id = %s ORDER BY id ASC", $runId), ARRAY_A);
        return is_array($rows) ? $rows : [];
    }

    public function runs(int $limit): array
    {
        global $wpdb;
        self::ensureTable();
        $t = self::table();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT run_id, MAX(chat_id) AS chat_id, COUNT(*) AS entries, MIN(created_at) AS first_at, MAX(created_at) AS last_at,
                    SUM(restored_at IS NOT NULL) AS restored, MAX(id) AS last_id
             FROM {$t} GROUP BY run_id ORDER BY last_id DESC LIMIT %d",
            max(1, $limit)
        ), ARRAY_A);
        return is_array($rows) ? $rows : [];
    }

    public function markRestored(int $entryId, string $byRun): void
    {
        global $wpdb;
        $wpdb->update(self::table(), ['restored_at' => gmdate('Y-m-d H:i:s'), 'restored_run' => $byRun], ['id' => $entryId]);
    }

    public function countRun(string $runId): int
    {
        global $wpdb;
        self::ensureTable();
        $t = self::table();
        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$t} WHERE run_id = %s", $runId));
    }

    public function purge(int $olderThan, int $maxRows, int $maxBytes, array $logicalPrefixes = [], int $logicalMaxRows = 50000, int $logicalMaxBytes = 268435456): int
    {
        global $wpdb;
        self::ensureTable();
        $t = self::table();

        // Age: a run expires when its LAST entry is old, so a long run is never cut part-way.
        $deleted = (int) $wpdb->query($wpdb->prepare(
            "DELETE t FROM {$t} t INNER JOIN (SELECT run_id FROM {$t} GROUP BY run_id HAVING MAX(created_at) < %s) old ON old.run_id = t.run_id",
            gmdate('Y-m-d H:i:s', $olderThan)
        ));

        // Size: two classes, each evicted as whole runs, oldest activity first.
        $likes = [];
        foreach ($logicalPrefixes as $prefix) {
            $likes[] = $wpdb->prepare('run_id LIKE %s', $wpdb->esc_like((string) $prefix) . '%');
        }
        $logical = $likes ? '(' . implode(' OR ', $likes) . ')' : '1=0';
        $deleted += $this->evictWholeRuns("NOT {$logical}", $maxRows, $maxBytes);
        if ($likes) {
            $deleted += $this->evictWholeRuns($logical, $logicalMaxRows, $logicalMaxBytes);
        }

        return $deleted;
    }

    /** Delete whole runs of one class, least recently written first, until it fits; the newest run stays. */
    private function evictWholeRuns(string $where, int $maxRows, int $maxBytes): int
    {
        global $wpdb;
        $t = self::table();
        $runs = $wpdb->get_results(
            "SELECT run_id, COUNT(*) AS n, COALESCE(SUM(bytes), 0) AS b FROM {$t} WHERE {$where} GROUP BY run_id ORDER BY MAX(id) ASC",
            ARRAY_A
        );
        if (!is_array($runs)) {
            return 0;
        }
        $rows = array_sum(array_map(static fn ($r) => (int) $r['n'], $runs));
        $bytes = array_sum(array_map(static fn ($r) => (int) $r['b'], $runs));
        $deleted = 0;
        while (count($runs) > 1 && ($rows > $maxRows || $bytes > $maxBytes)) {
            $r = array_shift($runs);
            $deleted += (int) $wpdb->query($wpdb->prepare("DELETE FROM {$t} WHERE run_id = %s", $r['run_id']));
            $rows -= (int) $r['n'];
            $bytes -= (int) $r['b'];
        }

        return $deleted;
    }
}
