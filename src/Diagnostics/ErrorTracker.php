<?php
/**
 * Error Tracker
 *
 * Tracks widget errors across all phases (validation, rendering, datasource)
 * for debugging and health monitoring.
 *
 * @package WPOS\Diagnostics
 */

namespace WPOS\Diagnostics;

defined('ABSPATH') || exit;

/**
 * Error tracking service for widget diagnostics
 */
class ErrorTracker
{
    /**
     * Database table name
     */
    private string $tableName;

    /**
     * Constructor
     */
    public function __construct()
    {
        global $wpdb;
        $this->tableName = $wpdb->prefix . 'wpos_errors';
    }

    /**
     * Log an error for a widget
     *
     * @param int $widgetId Widget ID
     * @param string $phase Error phase (validation|rendering|datasource)
     * @param string $message Error message
     * @param string $context Additional context (JSON, stack trace, etc.)
     * @return bool Success
     */
    public function logError(int $widgetId, string $phase, string $message, string $context = ''): bool
    {
        global $wpdb;

        // Ensure table exists
        if (!$this->tableExists()) {
            $this->createTable();
        }

        $inserted = $wpdb->insert(
            $this->tableName,
            [
                'widget_id' => $widgetId,
                'phase' => $phase,
                'message' => $message,
                'context' => $context,
                'user_id' => get_current_user_id(),
                'ip_address' => $this->getClientIp(),
                'user_agent' => $this->getUserAgent(),
                'created_at' => current_time('mysql'),
            ],
            ['%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s']
        );

        // Also log to PHP error log for immediate visibility
        \error_log("EWB Widget Error [{$phase}] Widget #{$widgetId}: {$message}");

        return $inserted !== false;
    }

    /**
     * Get errors for a specific widget
     *
     * @param int $widgetId Widget ID
     * @param int $limit Max number of errors
     * @return array Errors
     */
    public function getWidgetErrors(int $widgetId, int $limit = 50): array
    {
        global $wpdb;

        if (!$this->tableExists()) {
            return [];
        }

        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$this->tableName}
                WHERE widget_id = %d
                ORDER BY created_at DESC
                LIMIT %d",
                $widgetId,
                $limit
            ),
            ARRAY_A
        );

        return $results ?: [];
    }

    /**
     * Get recent errors across all widgets
     *
     * @param int $hours Hours to look back
     * @param int $limit Max number of errors
     * @return array Errors
     */
    public function getRecentErrors(int $hours = 24, int $limit = 100): array
    {
        global $wpdb;

        if (!$this->tableExists()) {
            return [];
        }

        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$this->tableName}
                WHERE created_at > DATE_SUB(NOW(), INTERVAL %d HOUR)
                ORDER BY created_at DESC
                LIMIT %d",
                $hours,
                $limit
            ),
            ARRAY_A
        );

        return $results ?: [];
    }

    /**
     * Get common errors (aggregated by message and phase)
     *
     * @param int $limit Max number of error types
     * @param int $hours Hours to look back
     * @return array Common errors with counts
     */
    public function getCommonErrors(int $limit = 10, int $hours = 24): array
    {
        global $wpdb;

        if (!$this->tableExists()) {
            return [];
        }

        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT phase, message, COUNT(*) as count,
                        MAX(created_at) as last_occurrence,
                        MIN(widget_id) as example_widget_id
                FROM {$this->tableName}
                WHERE created_at > DATE_SUB(NOW(), INTERVAL %d HOUR)
                GROUP BY phase, message
                ORDER BY count DESC
                LIMIT %d",
                $hours,
                $limit
            ),
            ARRAY_A
        );

        return $results ?: [];
    }

    /**
     * Get error count by phase
     *
     * @param int $hours Hours to look back
     * @return array Error counts by phase
     */
    public function getErrorCountByPhase(int $hours = 24): array
    {
        global $wpdb;

        if (!$this->tableExists()) {
            return [];
        }

        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT phase, COUNT(*) as count
                FROM {$this->tableName}
                WHERE created_at > DATE_SUB(NOW(), INTERVAL %d HOUR)
                GROUP BY phase
                ORDER BY count DESC",
                $hours
            ),
            ARRAY_A
        );

        return $results ?: [];
    }

    /**
     * Get total error count for time period
     *
     * @param int $hours Hours to look back
     * @return int Error count
     */
    public function getErrorCount(int $hours = 24): int
    {
        global $wpdb;

        if (!$this->tableExists()) {
            return 0;
        }

        $count = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$this->tableName}
                WHERE created_at > DATE_SUB(NOW(), INTERVAL %d HOUR)",
                $hours
            )
        );

        return (int) $count;
    }

    /**
     * Get widgets with most errors
     *
     * @param int $limit Max number of widgets
     * @param int $hours Hours to look back
     * @return array Widgets with error counts
     */
    public function getProblematicWidgets(int $limit = 10, int $hours = 24): array
    {
        global $wpdb;

        if (!$this->tableExists()) {
            return [];
        }

        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT widget_id, COUNT(*) as error_count,
                        MAX(created_at) as last_error
                FROM {$this->tableName}
                WHERE created_at > DATE_SUB(NOW(), INTERVAL %d HOUR)
                GROUP BY widget_id
                ORDER BY error_count DESC
                LIMIT %d",
                $hours,
                $limit
            ),
            ARRAY_A
        );

        return $results ?: [];
    }

    /**
     * Clear old errors (cleanup)
     *
     * @param int $days Days to keep
     * @return int Number of deleted rows
     */
    public function clearOldErrors(int $days = 30): int
    {
        global $wpdb;

        if (!$this->tableExists()) {
            return 0;
        }

        $deleted = $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$this->tableName}
                WHERE created_at < DATE_SUB(NOW(), INTERVAL %d DAY)",
                $days
            )
        );

        return (int) $deleted;
    }

    /**
     * Delete all errors for a widget (when widget is deleted)
     *
     * @param int $widgetId Widget ID
     * @return bool Success
     */
    public function deleteWidgetErrors(int $widgetId): bool
    {
        global $wpdb;

        if (!$this->tableExists()) {
            return true;
        }

        $deleted = $wpdb->delete(
            $this->tableName,
            ['widget_id' => $widgetId],
            ['%d']
        );

        return $deleted !== false;
    }

    /**
     * Check if errors table exists
     *
     * @return bool Table exists
     */
    private function tableExists(): bool
    {
        global $wpdb;
        $table = $wpdb->get_var("SHOW TABLES LIKE '{$this->tableName}'");
        return $table === $this->tableName;
    }

    /**
     * Create errors table
     *
     * @return bool Success
     */
    private function createTable(): bool
    {
        global $wpdb;

        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE IF NOT EXISTS {$this->tableName} (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            widget_id BIGINT NOT NULL,
            phase VARCHAR(50) NOT NULL,
            message TEXT NOT NULL,
            context TEXT,
            user_id BIGINT,
            ip_address VARCHAR(45),
            user_agent VARCHAR(255),
            created_at DATETIME NOT NULL,
            INDEX idx_widget_id (widget_id),
            INDEX idx_created_at (created_at),
            INDEX idx_phase (phase)
        ) $charset_collate;";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);

        return $this->tableExists();
    }

    /**
     * Get client IP address
     *
     * @return string IP address
     */
    private function getClientIp(): string
    {
        $ip = '';

        if (!empty($_SERVER['HTTP_CLIENT_IP'])) {
            $ip = $_SERVER['HTTP_CLIENT_IP'];
        } elseif (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $ip = $_SERVER['HTTP_X_FORWARDED_FOR'];
        } elseif (!empty($_SERVER['REMOTE_ADDR'])) {
            $ip = $_SERVER['REMOTE_ADDR'];
        }

        return substr(sanitize_text_field($ip), 0, 45);
    }

    /**
     * Get user agent
     *
     * @return string User agent
     */
    private function getUserAgent(): string
    {
        return substr(sanitize_text_field($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
    }
}
