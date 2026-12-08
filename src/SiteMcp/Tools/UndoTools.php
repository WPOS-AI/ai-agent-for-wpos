<?php
/**
 * Undo: see what an agent run changed and put it back.
 *
 * Capture is automatic (see WPOS\Undo\UndoRecorder); these two tools
 * are the read and restore ends. They call the service in-process, as the
 * run-as administrator, so the token scope is the only gate: reading needs
 * "read", restoring pages and content needs "write", and restoring an option
 * additionally needs "admin" (options routes do), so a write token restores
 * everything but options and says so.
 *
 * @package WPOS\SiteMcp\Tools
 */

namespace WPOS\SiteMcp\Tools;

defined('ABSPATH') || exit;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use WPOS\SiteMcp\AccessTokens;
use WPOS\SiteMcp\RequestContext;
use WPOS\SiteMcp\RestBridge;
use WPOS\Undo\UndoRecorder;
use WPOS\Undo\UndoService;

final class UndoTools
{
    /**
     * @param string|null $run_id A run id from the list. Omit to list the recent runs.
     * @param int $limit How many runs to list.
     */
    #[McpTool(
        name: 'wpos_undo_list',
        description: 'List what agent runs changed on this site, and put it back with wpos_undo_restore. Without run_id: recent runs (one per chat turn) with a change count. With run_id: every object that run changed (page fields, post meta such as Elementor data, options, terms, SEO rows), whether it still matches what the run left, and whether it was already restored.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function undoList(?string $run_id = null, int $limit = 20)
    {
        RequestContext::requireScope(AccessTokens::SCOPE_READ, 'wpos_undo_list');
        $run = UndoRecorder::sanitizeRunId((string) $run_id);

        return $run === '' ? ['runs' => UndoService::runs($limit)] : UndoService::describeRun($run);
    }

    /**
     * @param string|null $run_id Run to restore. Omit for the newest run.
     * @param string|null $object_kind Restore only one object: post, post_created, post_deleted, meta, option, terms, term or row (from the list).
     * @param int|null $object_id The object id from the list.
     * @param string|null $object_key The key from the list (meta key, option name, taxonomy).
     * @param bool $dry_run Preview what would be restored and what conflicts.
     * @param bool $skip_conflicts Restore the objects that did not change since, skip the ones that did.
     * @param bool $force Overwrite objects that changed since the run (their newer changes are lost; the restore is itself undoable).
     */
    #[McpTool(
        name: 'wpos_undo_restore',
        description: 'Restore what an agent run overwrote, deleted or created: the whole run, or one object. Refuses and returns a diff when an object changed after the run wrote it (a person edited it, or a later run). Then retry with skip_conflicts, a single object, or force. Use dry_run first on anything large. The restore is recorded as its own run, so it can be undone too.'
    )]
    public function undoRestore(?string $run_id = null, ?string $object_kind = null, ?int $object_id = null, ?string $object_key = null, bool $dry_run = false, bool $skip_conflicts = false, bool $force = false)
    {
        RequestContext::requireScope(AccessTokens::SCOPE_WRITE, 'wpos_undo_restore');
        $run = UndoRecorder::sanitizeRunId((string) $run_id);
        if ($run === '') {
            $run = UndoService::latestRunId();
        }
        if ($run === '') {
            throw new ToolCallException('There is no recorded agent change to restore.');
        }
        $allow = AccessTokens::scopeAllows(RequestContext::scope(), AccessTokens::SCOPE_ADMIN)
            ? null
            : ['post', 'post_created', 'post_deleted', 'meta', 'terms', 'term', 'row'];

        // Run as the site-MCP run-as administrator, like the el_* tools
        // (ElementorEngineTools::call), so the restore's audit entry and the
        // drafts it refreshes belong to a real user instead of user 0.
        $previous = get_current_user_id();
        $runAs = RestBridge::runUserId();
        if ($runAs > 0 && $runAs !== $previous) {
            wp_set_current_user($runAs);
        }
        try {
            return UndoService::restore($run, [
                'object'         => ($object_kind || $object_id || $object_key) ? ['kind' => (string) $object_kind, 'id' => (int) $object_id, 'key' => (string) $object_key] : null,
                'dry_run'        => $dry_run,
                'skip_conflicts' => $skip_conflicts,
                'force'          => $force,
                'allow_kinds'    => $allow,
            ]);
        } finally {
            if ($runAs > 0 && $runAs !== $previous) {
                wp_set_current_user($previous);
            }
        }
    }
}
