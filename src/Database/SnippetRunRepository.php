<?php
/**
 * Snippet Run Repository
 *
 * Persists the snippet execution audit log. Rows here are deliberately
 * independent of the snippets table — they survive the deletion of the snippet
 * they describe, which is the entire point of the log.
 *
 * @package WPOS
 */

namespace WPOS\Database;

defined('ABSPATH') || exit;

use WPOS\Chat\Security;

/**
 * Repository for snippet execution audit records
 */
class SnippetRunRepository {

    /**
     * Valid run kinds
     */
    const VALID_KINDS = ['one_shot', 'global', 'shortcode'];

    /**
     * Valid run statuses
     */
    const VALID_STATUSES = ['running', 'success', 'failed', 'abandoned'];

    /**
     * Option holding the retention window in days
     */
    const OPTION_RETENTION_DAYS = 'wpos_snippet_run_retention_days';

    /**
     * Option holding the maximum number of retained rows
     */
    const OPTION_RETENTION_ROWS = 'wpos_snippet_run_retention_rows';

    /**
     * Default retention window (days)
     */
    const DEFAULT_RETENTION_DAYS = 90;

    /**
     * Default retention cap (rows)
     */
    const DEFAULT_RETENTION_ROWS = 1000;

    /**
     * Largest value we store in any single LONGTEXT payload column.
     * Keeps a runaway snippet from writing a megabyte of output per run.
     */
    const MAX_PAYLOAD_BYTES = 262144;

    /**
     * A run still in 'running' state after this many seconds is presumed dead
     * (fatal error or host-enforced timeout killed the request before the
     * finally block could close the row).
     */
    const ABANDONED_AFTER_SECONDS = 300;

    /**
     * Open a run row before the code executes.
     *
     * Written up-front and on purpose: if the request dies mid-eval, the row
     * survives as evidence rather than the run vanishing silently.
     *
     * @param array $data Run data
     * @return string|false The run UUID on success, false on failure
     */
    public function start(array $data) {
        global $wpdb;

        $kind = $data['kind'] ?? 'one_shot';
        if (!in_array($kind, self::VALID_KINDS, true)) {
            return false;
        }

        $runUuid = $this->generateUuid();
        $code    = (string) ($data['code'] ?? '');

        // Match the snippets table: PHP source is encrypted at rest. Storing
        // the audited copy in plaintext would be a downgrade of the existing
        // security posture.
        $storedCode  = $code;
        $isEncrypted = 0;
        if ($code !== '') {
            $encrypted = Security::encrypt($code);
            if ($encrypted !== '') {
                $storedCode  = $encrypted;
                $isEncrypted = 1;
            }
        }

        $result = $wpdb->insert(
            Schema::snippetRunsTable(),
            [
                'run_uuid'       => $runUuid,
                'snippet_id'     => isset($data['snippet_id']) ? (int) $data['snippet_id'] : null,
                'snippet_name'   => isset($data['snippet_name']) ? substr((string) $data['snippet_name'], 0, 128) : null,
                'kind'           => $kind,
                'language'       => $data['language'] ?? 'php',
                'code'           => $storedCode,
                'code_hash'      => hash('sha256', $code),
                'is_encrypted'   => $isEncrypted,
                'description'    => isset($data['description']) ? (string) $data['description'] : null,
                'trigger_source' => substr((string) ($data['trigger_source'] ?? 'agent'), 0, 32),
                'trigger_actor'  => isset($data['trigger_actor']) ? substr((string) $data['trigger_actor'], 0, 255) : null,
                'trigger_hook'   => isset($data['trigger_hook']) ? substr((string) $data['trigger_hook'], 0, 128) : null,
                'request_uri'    => $this->currentRequestUri(),
                'status'         => 'running',
                'started_at'     => current_time('mysql'),
            ],
            ['%s', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s']
        );

        if ($result === false) {
            return false;
        }

        return $runUuid;
    }

    /**
     * Close a run row with its outcome.
     *
     * @param string $runUuid Run UUID returned by start()
     * @param array  $data    Outcome data
     * @return bool
     */
    public function finish(string $runUuid, array $data): bool {
        global $wpdb;

        $status = $data['status'] ?? 'success';
        if (!in_array($status, self::VALID_STATUSES, true)) {
            $status = 'failed';
        }

        $changesJson      = null;
        $changesTruncated = 0;
        if (isset($data['changes'])) {
            $encoded = wp_json_encode($data['changes']);
            if (is_string($encoded)) {
                if (strlen($encoded) > self::MAX_PAYLOAD_BYTES) {
                    // Keep the row rather than dropping the ledger entirely, but
                    // never claim completeness we don't have.
                    $encoded          = substr($encoded, 0, self::MAX_PAYLOAD_BYTES);
                    $changesTruncated = 1;
                }
                $changesJson = $encoded;
                if ($changesJson !== '') {
                    $encrypted = Security::encrypt($changesJson);
                    if ($encrypted !== '') {
                        $changesJson = $encrypted;
                    }
                }
            }
        }

        $updateData = [
            'status'            => $status,
            'return_value'      => $this->clamp($data['return_value'] ?? null),
            'output'            => $this->clamp($data['output'] ?? null),
            'php_errors'        => $this->clamp($data['php_errors'] ?? null),
            'changes'           => $changesJson,
            'changes_truncated' => $changesTruncated,
            'rows_affected'     => (int) ($data['rows_affected'] ?? 0),
            'duration_ms'       => isset($data['duration_ms']) ? (int) $data['duration_ms'] : null,
            'finished_at'       => current_time('mysql'),
        ];

        $result = $wpdb->update(
            Schema::snippetRunsTable(),
            $updateData,
            ['run_uuid' => $runUuid],
            ['%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s'],
            ['%s']
        );

        return $result !== false;
    }

    /**
     * Get a single run by UUID
     *
     * @param string $runUuid Run UUID
     * @return array|null
     */
    public function getByUuid(string $runUuid): ?array {
        global $wpdb;

        $table = Schema::snippetRunsTable();
        $row   = $wpdb->get_row(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from Schema constant
            $wpdb->prepare("SELECT * FROM {$table} WHERE run_uuid = %s", $runUuid),
            ARRAY_A
        );

        if (empty($row)) {
            return null;
        }

        return $this->hydrateRow($row);
    }

    /**
     * List runs, newest first.
     *
     * @param array $args Optional filters: status, kind, snippet_id, limit, offset
     * @return array
     */
    public function getAll(array $args = []): array {
        global $wpdb;

        $table  = Schema::snippetRunsTable();
        $where  = [];
        $params = [];

        if (!empty($args['status']) && in_array($args['status'], self::VALID_STATUSES, true)) {
            $where[]  = 'status = %s';
            $params[] = $args['status'];
        }

        if (!empty($args['kind']) && in_array($args['kind'], self::VALID_KINDS, true)) {
            $where[]  = 'kind = %s';
            $params[] = $args['kind'];
        }

        if (!empty($args['snippet_id'])) {
            $where[]  = 'snippet_id = %d';
            $params[] = (int) $args['snippet_id'];
        }

        $limit  = isset($args['limit']) ? max(1, min(200, (int) $args['limit'])) : 50;
        $offset = isset($args['offset']) ? max(0, (int) $args['offset']) : 0;

        $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
        $params[] = $limit;
        $params[] = $offset;

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from Schema constant, WHERE built from a fixed whitelist
        $sql = "SELECT * FROM {$table} {$whereSql} ORDER BY started_at DESC, id DESC LIMIT %d OFFSET %d";

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $results = $wpdb->get_results($wpdb->prepare($sql, $params), ARRAY_A);

        if (empty($results)) {
            return [];
        }

        $runs = [];
        foreach ($results as $row) {
            $runs[] = $this->hydrateRow($row);
        }

        return $runs;
    }

    /**
     * Count runs matching optional filters
     *
     * @param array $args Optional filters: status, kind
     * @return int
     */
    public function count(array $args = []): int {
        global $wpdb;

        $table  = Schema::snippetRunsTable();
        $where  = [];
        $params = [];

        if (!empty($args['status']) && in_array($args['status'], self::VALID_STATUSES, true)) {
            $where[]  = 'status = %s';
            $params[] = $args['status'];
        }

        if (!empty($args['kind']) && in_array($args['kind'], self::VALID_KINDS, true)) {
            $where[]  = 'kind = %s';
            $params[] = $args['kind'];
        }

        $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from Schema constant
        $sql = "SELECT COUNT(*) FROM {$table} {$whereSql}";

        if ($params) {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            return (int) $wpdb->get_var($wpdb->prepare($sql, $params));
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        return (int) $wpdb->get_var($sql);
    }

    /**
     * Mark long-dead 'running' rows as abandoned.
     *
     * A row is only ever left in 'running' state when the request died before
     * the executor's finally block could run — a PHP fatal, or a host-enforced
     * timeout on a host where set_time_limit() is disabled.
     *
     * @return int Number of rows marked
     */
    public function markAbandoned(): int {
        global $wpdb;

        $table = Schema::snippetRunsTable();

        // Compare against site-local time, matching how started_at is written.
        $cutoffLocal = gmdate('Y-m-d H:i:s', strtotime(current_time('mysql')) - self::ABANDONED_AFTER_SECONDS);

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from Schema constant
        $result = $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$table} SET status = 'abandoned', finished_at = %s
                 WHERE status = 'running' AND started_at < %s",
                current_time('mysql'),
                $cutoffLocal
            )
        );

        return (int) $result;
    }

    /**
     * Prune the log according to the configured retention policy.
     *
     * Runs are pruned by age first, then by row cap. Nothing here consults the
     * snippets table — a deleted snippet's history is retained for the full
     * window like any other run.
     *
     * @return int Number of rows deleted
     */
    public function prune(): int {
        global $wpdb;

        $table   = Schema::snippetRunsTable();
        $days    = max(1, (int) get_option(self::OPTION_RETENTION_DAYS, self::DEFAULT_RETENTION_DAYS));
        $maxRows = max(10, (int) get_option(self::OPTION_RETENTION_ROWS, self::DEFAULT_RETENTION_ROWS));
        $deleted = 0;

        $cutoff = gmdate('Y-m-d H:i:s', strtotime(current_time('mysql')) - ($days * DAY_IN_SECONDS));

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from Schema constant
        $deleted += (int) $wpdb->query(
            $wpdb->prepare("DELETE FROM {$table} WHERE started_at < %s", $cutoff)
        );

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from Schema constant
        $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");

        if ($total > $maxRows) {
            $excess = $total - $maxRows;

            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from Schema constant
            $ids = $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT id FROM {$table} ORDER BY started_at ASC, id ASC LIMIT %d",
                    $excess
                )
            );

            if (!empty($ids)) {
                $placeholders = implode(',', array_fill(0, count($ids), '%d'));
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
                $deleted += (int) $wpdb->query(
                    $wpdb->prepare("DELETE FROM {$table} WHERE id IN ({$placeholders})", $ids)
                );
            }
        }

        return $deleted;
    }

    /**
     * Truncate an oversized payload, marking it so nobody reads it as complete.
     *
     * @param mixed $value Raw value
     * @return string|null
     */
    private function clamp($value): ?string {
        if ($value === null) {
            return null;
        }

        $string = is_scalar($value) ? (string) $value : wp_json_encode($value);
        if (!is_string($string)) {
            return null;
        }

        if (strlen($string) > self::MAX_PAYLOAD_BYTES) {
            $omitted = strlen($string) - self::MAX_PAYLOAD_BYTES;
            $string  = substr($string, 0, self::MAX_PAYLOAD_BYTES)
                . "\n…[truncated, {$omitted} more bytes]";
        }

        return $string;
    }

    /**
     * Current request URI, best effort
     *
     * @return string|null
     */
    private function currentRequestUri(): ?string {
        if (empty($_SERVER['REQUEST_URI'])) {
            return null;
        }

        return substr(
            esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])),
            0,
            2048
        );
    }

    /**
     * Generate a RFC 4122 v4 UUID
     *
     * @return string
     */
    private function generateUuid(): string {
        $bytes = function_exists('random_bytes')
            ? random_bytes(16)
            : openssl_random_pseudo_bytes(16);

        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * Hydrate a database row, decrypting the stored payloads
     *
     * @param array $row Database row
     * @return array
     */
    private function hydrateRow(array $row): array {
        $code = (string) ($row['code'] ?? '');
        if ((int) ($row['is_encrypted'] ?? 0) === 1 && $code !== '') {
            $code = Security::decrypt($code);
        }

        $changes = [];
        if (!empty($row['changes'])) {
            $raw = (string) $row['changes'];
            // Ledgers are encrypted the same way as code; a legacy/plain row
            // still parses because decrypt() returns '' on failure.
            $decrypted = Security::decrypt($raw);
            $candidate = $decrypted !== '' ? $decrypted : $raw;
            $decoded   = json_decode($candidate, true);
            if (is_array($decoded)) {
                $changes = $decoded;
            }
        }

        return [
            'id'                => (int) $row['id'],
            'run_uuid'          => $row['run_uuid'],
            'snippet_id'        => isset($row['snippet_id']) ? (int) $row['snippet_id'] : null,
            'snippet_name'      => $row['snippet_name'],
            'kind'              => $row['kind'],
            'language'          => $row['language'],
            'code'              => $code,
            'code_hash'         => $row['code_hash'],
            'description'       => $row['description'],
            'trigger_source'    => $row['trigger_source'],
            'trigger_actor'     => $row['trigger_actor'],
            'trigger_hook'      => $row['trigger_hook'],
            'request_uri'       => $row['request_uri'],
            'status'            => $row['status'],
            'return_value'      => $row['return_value'],
            'output'            => $row['output'],
            'php_errors'        => $row['php_errors'],
            'changes'           => $changes,
            'changes_truncated' => (bool) ($row['changes_truncated'] ?? false),
            'rows_affected'     => (int) $row['rows_affected'],
            'duration_ms'       => isset($row['duration_ms']) ? (int) $row['duration_ms'] : null,
            'started_at'        => $row['started_at'],
            'finished_at'       => $row['finished_at'],
        ];
    }
}
