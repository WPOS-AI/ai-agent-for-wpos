<?php
/**
 * Plugin File Revision Repository
 *
 * @package WPOS
 */

namespace WPOS\Database;

defined('ABSPATH') || exit;

/**
 * Repository class for plugin source file revision operations.
 *
 * Mirrors RevisionRepository (widget revisions) but is keyed by file_path
 * instead of a numeric widget id, since there is no "files" table — the
 * editor writes straight to disk and this table is only the undo history.
 */
class FileRevisionRepository {

    /**
     * Snapshot a file's content as a new revision.
     *
     * @param string $filePath Plugin-relative file path
     * @param string $content Full file content at the time of the save
     * @param int|null $createdBy User ID who made the save
     * @return int|false Revision ID on success, false on failure
     */
    public function createRevision(string $filePath, string $content, ?int $createdBy = null) {
        global $wpdb;

        $table = Schema::fileRevisionsTable();

        $result = $wpdb->insert(
            $table,
            [
                'file_path' => $filePath,
                'content' => $content,
                'content_hash' => hash('sha256', $content),
                'created_by' => $createdBy,
                'created_at' => current_time('mysql'),
            ],
            ['%s', '%s', '%s', '%d', '%s']
        );

        if ($result === false) {
            return false;
        }

        return $wpdb->insert_id;
    }

    /**
     * Get all revisions for a file (content omitted — call getRevision() for that).
     *
     * @param string $filePath Plugin-relative file path
     * @param int $limit Maximum number of revisions to return
     * @return array Array of revision metadata
     */
    public function getRevisions(string $filePath, int $limit = 20): array {
        global $wpdb;

        $table = Schema::fileRevisionsTable();
        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, file_path, content_hash, created_by, created_at FROM {$table} WHERE file_path = %s ORDER BY created_at DESC, id DESC LIMIT %d",
                $filePath,
                $limit
            ),
            ARRAY_A
        );

        if (empty($results)) {
            return [];
        }

        $revisions = [];
        foreach ($results as $row) {
            $revisions[] = [
                'id' => (int) $row['id'],
                'file_path' => $row['file_path'],
                'content_hash' => $row['content_hash'],
                'created_by' => isset($row['created_by']) ? (int) $row['created_by'] : null,
                'created_at' => $row['created_at'],
            ];
        }

        return $revisions;
    }

    /**
     * Get a specific revision, including its full content.
     *
     * @param int $revisionId Revision ID
     * @return array|null Revision data or null if not found
     */
    public function getRevision(int $revisionId): ?array {
        global $wpdb;

        $table = Schema::fileRevisionsTable();
        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $revisionId),
            ARRAY_A
        );

        if (empty($row)) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'file_path' => $row['file_path'],
            'content' => $row['content'],
            'content_hash' => $row['content_hash'],
            'created_by' => isset($row['created_by']) ? (int) $row['created_by'] : null,
            'created_at' => $row['created_at'],
        ];
    }

    /**
     * Limit the number of revisions per file (keep only N most recent).
     *
     * @param string $filePath Plugin-relative file path
     * @param int $maxRevisions Maximum number of revisions to keep
     * @return int Number of revisions deleted
     */
    public function limitRevisionsPerFile(string $filePath, int $maxRevisions = 20): int {
        global $wpdb;

        $table = Schema::fileRevisionsTable();

        $cutoffId = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id FROM {$table} WHERE file_path = %s ORDER BY created_at DESC, id DESC LIMIT 1 OFFSET %d",
                $filePath,
                $maxRevisions - 1
            )
        );

        if (!$cutoffId) {
            return 0;
        }

        $deleted = $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$table} WHERE file_path = %s AND id < %d",
                $filePath,
                $cutoffId
            )
        );

        return $deleted !== false ? $deleted : 0;
    }

    /**
     * Delete every revision kept for a file (or a snippet's history key).
     *
     * @param string $filePath Plugin-relative file path or history key
     * @return int Number of revisions deleted
     */
    public function deleteRevisionsForFile(string $filePath): int {
        global $wpdb;

        $table = Schema::fileRevisionsTable();

        $deleted = $wpdb->delete($table, ['file_path' => $filePath], ['%s']);

        return $deleted !== false ? (int) $deleted : 0;
    }

    /**
     * Cleanup old revisions (older than specified days).
     *
     * @param int $days Number of days to keep
     * @return int Number of revisions deleted
     */
    public function cleanup(int $days = 30): int {
        global $wpdb;

        $table = Schema::fileRevisionsTable();
        $cutoffDate = gmdate('Y-m-d H:i:s', strtotime("-{$days} days"));

        $deleted = $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$table} WHERE created_at < %s",
                $cutoffDate
            )
        );

        return $deleted !== false ? $deleted : 0;
    }
}
