<?php
/**
 * Widget Revision Repository
 *
 * @package WPOS
 */

namespace WPOS\Database;

defined('ABSPATH') || exit;

/**
 * Repository class for widget revision operations
 */
class RevisionRepository {

    /**
     * Create a new revision for a widget
     *
     * @param int $widgetId Widget ID
     * @param array $data Widget data to save as revision
     * @param int|null $createdBy User ID who created the revision
     * @return int|false Revision ID on success, false on failure
     */
    public function createRevision(int $widgetId, array $data, ?int $createdBy = null) {
        global $wpdb;

        $table = Schema::revisionsTable();

        // Prepare revision data as JSON
        $revisionData = wp_json_encode($data);

        $result = $wpdb->insert(
            $table,
            [
                'widget_id' => $widgetId,
                'revision_data' => $revisionData,
                'created_by' => $createdBy,
                'created_at' => current_time('mysql'),
            ],
            ['%d', '%s', '%d', '%s']
        );

        if ($result === false) {
            return false;
        }

        return $wpdb->insert_id;
    }

    /**
     * Get all revisions for a widget
     *
     * @param int $widgetId Widget ID
     * @param int $limit Maximum number of revisions to return
     * @return array Array of revision objects
     */
    public function getRevisions(int $widgetId, int $limit = 10): array {
        global $wpdb;

        $table = Schema::revisionsTable();
        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE widget_id = %d ORDER BY created_at DESC, id DESC LIMIT %d",
                $widgetId,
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
                'widget_id' => (int) $row['widget_id'],
                'revision_data' => json_decode($row['revision_data'], true),
                'created_by' => isset($row['created_by']) ? (int) $row['created_by'] : null,
                'created_at' => $row['created_at'],
            ];
        }

        return $revisions;
    }

    /**
     * Get a specific revision
     *
     * @param int $revisionId Revision ID
     * @return array|null Revision data or null if not found
     */
    public function getRevision(int $revisionId): ?array {
        global $wpdb;

        $table = Schema::revisionsTable();
        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $revisionId),
            ARRAY_A
        );

        if (empty($row)) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'widget_id' => (int) $row['widget_id'],
            'revision_data' => json_decode($row['revision_data'], true),
            'created_by' => isset($row['created_by']) ? (int) $row['created_by'] : null,
            'created_at' => $row['created_at'],
        ];
    }

    /**
     * Limit the number of revisions per widget (keep only N most recent)
     *
     * @param int $widgetId Widget ID
     * @param int $maxRevisions Maximum number of revisions to keep
     * @return int Number of revisions deleted
     */
    public function limitRevisionsPerWidget(int $widgetId, int $maxRevisions = 10): int {
        global $wpdb;

        $table = Schema::revisionsTable();

        // Get the ID of the Nth revision (starting from most recent)
        $cutoffId = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id FROM {$table} WHERE widget_id = %d ORDER BY created_at DESC, id DESC LIMIT 1 OFFSET %d",
                $widgetId,
                $maxRevisions - 1
            )
        );

        if (!$cutoffId) {
            // Not enough revisions to trim
            return 0;
        }

        // Delete all revisions older than the cutoff
        $deleted = $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$table} WHERE widget_id = %d AND id < %d",
                $widgetId,
                $cutoffId
            )
        );

        return $deleted !== false ? $deleted : 0;
    }

    /**
     * Delete all revisions for a widget
     *
     * @param int $widgetId Widget ID
     * @return int Number of revisions deleted
     */
    public function deleteByWidgetId(int $widgetId): int {
        global $wpdb;

        $table = Schema::revisionsTable();
        $deleted = $wpdb->delete(
            $table,
            ['widget_id' => $widgetId],
            ['%d']
        );

        return $deleted !== false ? $deleted : 0;
    }

    /**
     * Cleanup old revisions (older than specified days)
     *
     * @param int $days Number of days to keep
     * @return int Number of revisions deleted
     */
    public function cleanup(int $days = 30): int {
        global $wpdb;

        $table = Schema::revisionsTable();
        $cutoffDate = gmdate('Y-m-d H:i:s', strtotime("-{$days} days"));

        $deleted = $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$table} WHERE created_at < %s",
                $cutoffDate
            )
        );

        return $deleted !== false ? $deleted : 0;
    }

    /**
     * Get revision count for a widget
     *
     * @param int $widgetId Widget ID
     * @return int Number of revisions
     */
    public function getRevisionCount(int $widgetId): int {
        global $wpdb;

        $table = Schema::revisionsTable();
        return (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$table} WHERE widget_id = %d",
                $widgetId
            )
        );
    }
}
