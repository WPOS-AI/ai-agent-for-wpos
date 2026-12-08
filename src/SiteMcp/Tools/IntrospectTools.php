<?php
/**
 * Host introspection: diagnostics, filesystem, database schema, logs.
 * SQL queries (wp_db_query) are in IntrospectSqlTools, full edition only.
 * Everything but diagnostics needs the "admin" scope.
 *
 * @package WPOS\SiteMcp\Tools
 */

namespace WPOS\SiteMcp\Tools;

defined('ABSPATH') || exit;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Schema\ToolAnnotations;
use WPOS\SiteMcp\RestBridge;

final class IntrospectTools
{
    private const V1 = '/' . \WPOS\Core\LegacyProtocol::NS_V1 . '/introspect';

    #[McpTool(
        name: 'wp_diagnostics',
        description: 'Health snapshot of the site: WordPress/PHP/DB versions, memory and limits, active plugins and theme, cron, debug settings, disk and cache backends.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function diagnostics()
    {
        return RestBridge::post(self::V1 . '/diagnostics', []);
    }

    /**
     * @param string $path Path relative to the WordPress root, e.g. "wp-content/themes" or "wp-content/plugins/my-plugin".
     * @param int $depth How many levels to descend.
     * @param bool $include_hidden Include dotfiles.
     * @param int $offset Skip this many entries (for large directories).
     */
    #[McpTool(name: 'wp_fs_list', description: 'List files and directories under the WordPress root. Needs admin scope.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function fsList(string $path = '', int $depth = 1, bool $include_hidden = false, int $offset = 0)
    {
        return RestBridge::post(self::V1 . '/fs-list', compact('path', 'depth', 'include_hidden', 'offset'));
    }

    /**
     * @param string $path File path relative to the WordPress root, e.g. "wp-content/themes/my-theme/functions.php".
     * @param int $offset Byte offset to start from.
     * @param int $length Maximum bytes to return.
     */
    #[McpTool(name: 'wp_fs_read', description: 'Read a file under the WordPress root (wp-config and backups are refused). Needs admin scope.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function fsRead(string $path, int $offset = 0, int $length = 65536)
    {
        return RestBridge::post(self::V1 . '/fs-read', compact('path', 'offset', 'length'));
    }

    /**
     * @param string|null $table One table name to describe; omit for every table.
     */
    #[McpTool(name: 'wp_db_schema', description: 'Describe the database: tables, columns, indexes and row counts. Needs admin scope.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function dbSchema(?string $table = null)
    {
        return RestBridge::post(self::V1 . '/db-schema', ['table' => $table]);
    }

    // wp_db_query lives in IntrospectSqlTools (full edition only, introspect_sql).

    /**
     * @param string $source "debug" for wp-content/debug.log, "php" for the PHP error log, or "wpos" for the plugin log.
     * @param int $lines Number of trailing lines.
     * @param string|null $grep Only lines containing this text.
     */
    #[McpTool(name: 'wp_log_tail', description: 'Tail the WordPress debug log, the PHP error log or the WPOS log. Needs admin scope.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function logTail(string $source = 'debug', int $lines = 100, ?string $grep = null)
    {
        return RestBridge::post(self::V1 . '/log-tail', compact('source', 'lines', 'grep'));
    }
}
