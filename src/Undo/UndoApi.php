<?php
/**
 * Wiring for the undo ledger: capture hooks for agent requests, REST routes,
 * the wpos/undo-* abilities and the retention cron.
 *
 * REST (namespace wpcursor-ewb/v1; needs a logged-in user, so the chat UI calls
 * it with its nonce and the site MCP reaches it as the run-as administrator):
 *
 *   GET  /undo/runs                         recent runs (what the agent changed, per turn)
 *   GET  /undo/runs/{run}                   every object run X changed, and whether it still matches
 *   POST /undo/runs/{run}/restore           body: object{kind,id,key}?, force?, skip_conflicts?, dry_run?
 *   POST /undo/revert-turn                  body: run_id? (default: newest run), same options: "revert this turn"
 *
 * Capture is keyed by the run id the caller sends in X-WPOS-Run-Id (one chat
 * turn); see UndoRecorder::resolveRun() for the fallbacks.
 *
 * @package WPOS\Undo
 */

declare(strict_types=1);

namespace WPOS\Undo;

defined('ABSPATH') || exit;

use WPOS\Abilities\McpExposure;

final class UndoApi
{
    public const NAMESPACE = \WPOS\Core\LegacyProtocol::NS_EWB_V1;
    public const CATEGORY = 'wpos-undo';
    public const CRON = 'wpos_undo_cleanup';

    public static function init(): void
    {
        add_filter('rest_pre_dispatch', [self::class, 'onPreDispatch'], 0, 3);
        add_filter('rest_post_dispatch', [self::class, 'onPostDispatch'], 999, 3);
        add_action('rest_api_init', [self::class, 'registerRoutes']);
        add_action('wp_abilities_api_categories_init', [self::class, 'registerCategory']);
        add_action('wp_abilities_api_init', [self::class, 'registerAbilities']);
        add_action('init', [self::class, 'scheduleCleanup']);
        add_action(self::CRON, [self::class, 'cleanup']);
    }

    // ------------------------------------------------------- capture hooks

    /** @var array<int,true> request object ids whose session this class opened */
    private static array $opened = [];

    /**
     * @param mixed $result
     * @return mixed
     */
    public static function onPreDispatch($result, $server = null, $request = null)
    {
        try {
            if ($result !== null || !$request instanceof \WP_REST_Request || UndoRecorder::active()) {
                return $result;
            }
            $header = static fn (string $n): string => (string) $request->get_header($n);
            if (!UndoRecorder::isAgentRequest($request->get_method(), $request->get_route(), $header)) {
                return $result;
            }
            if (!UndoRecorder::enabled()) {
                return $result;
            }
            $actor = $header('X-MCP-API-Key') !== '' ? 'mcp_key' : ($header(\WPOS\Core\LegacyProtocol::HEADER_REQUEST_TOKEN) !== '' ? 'signed_token' : 'site_mcp');
            [$run, $chat] = UndoRecorder::resolveRun($header, $actor);
            UndoRecorder::begin($run, ['chat_id' => $chat, 'actor' => $actor, 'route' => $request->get_method() . ' ' . $request->get_route()]);
            self::$opened[spl_object_id($request)] = true;
        } catch (\Throwable $e) {
            \error_log('[wpos] undo pre-dispatch failed: ' . $e->getMessage());
        }
        return $result;
    }

    /**
     * @param mixed $response
     * @return mixed
     */
    public static function onPostDispatch($response, $server = null, $request = null)
    {
        if ($request instanceof \WP_REST_Request && isset(self::$opened[spl_object_id($request)])) {
            unset(self::$opened[spl_object_id($request)]);
            UndoRecorder::end();
        }
        return $response;
    }

    // ------------------------------------------------------- permissions

    public static function canList(): bool
    {
        return current_user_can((string) apply_filters('wpos_undo_list_capability', 'edit_posts'));
    }

    /** Should the chat show "Revert this turn"? Capture on, option not '0', and the person may restore. */
    public static function revertUiEnabled(): bool
    {
        $on = UndoRecorder::enabled() && get_option('wpos_undo_revert_ui', '1') !== '0' && self::canRestore();
        return (bool) apply_filters('wpos_undo_revert_ui', $on);
    }

    public static function canRestore(): bool
    {
        return current_user_can((string) apply_filters('wpos_undo_restore_capability', 'manage_options'));
    }

    // -------------------------------------------------------------- REST

    public static function registerRoutes(): void
    {
        $run = '(?P<run>[A-Za-z0-9_.:-]{1,64})';
        register_rest_route(self::NAMESPACE, '/undo/runs', [
            'methods'             => 'GET',
            'callback'            => static fn (\WP_REST_Request $r) => rest_ensure_response(['runs' => UndoService::runs((int) ($r->get_param('limit') ?: 20))]),
            'permission_callback' => [self::class, 'canList'],
        ]);
        register_rest_route(self::NAMESPACE, '/undo/runs/' . $run, [
            'methods'             => 'GET',
            'callback'            => static fn (\WP_REST_Request $r) => rest_ensure_response(UndoService::describeRun((string) $r['run'])),
            'permission_callback' => [self::class, 'canList'],
        ]);
        register_rest_route(self::NAMESPACE, '/undo/runs/' . $run . '/restore', [
            'methods'             => 'POST',
            'callback'            => static fn (\WP_REST_Request $r) => self::restoreResponse((string) $r['run'], $r),
            'permission_callback' => [self::class, 'canRestore'],
        ]);
        register_rest_route(self::NAMESPACE, '/undo/revert-turn', [
            'methods'             => 'POST',
            'callback'            => static function (\WP_REST_Request $r) {
                $run = UndoRecorder::sanitizeRunId((string) $r->get_param('run_id'));
                if ($run === '') {
                    $run = UndoService::latestRunId();
                }
                if ($run === '') {
                    return new \WP_Error('wpos_undo_nothing', 'There is no recorded agent change to revert.', ['status' => 404]);
                }
                return self::restoreResponse($run, $r);
            },
            'permission_callback' => [self::class, 'canRestore'],
        ]);
    }

    private static function restoreResponse(string $run, \WP_REST_Request $r): \WP_REST_Response
    {
        $result = UndoService::restore($run, self::optionsFrom(static fn (string $k) => $r->get_param($k)));
        $status = $result['status'] ?? '';
        return new \WP_REST_Response($result, $status === 'conflict' ? 409 : ($status === 'nothing' ? 404 : 200));
    }

    /** @param callable(string):mixed $get @return array<string,mixed> */
    public static function optionsFrom(callable $get): array
    {
        $o = $get('object');
        return [
            'object'         => is_array($o) ? $o : null,
            'force'          => filter_var($get('force'), FILTER_VALIDATE_BOOLEAN),
            'skip_conflicts' => filter_var($get('skip_conflicts'), FILTER_VALIDATE_BOOLEAN),
            'dry_run'        => filter_var($get('dry_run'), FILTER_VALIDATE_BOOLEAN),
        ];
    }

    // --------------------------------------------------------- abilities

    public static function registerCategory(): void
    {
        if (function_exists('wp_register_ability_category')) {
            wp_register_ability_category(self::CATEGORY, [
                'label'       => 'WPOS Undo',
                'description' => 'See what an AI agent run changed on this site (pages, content, Elementor data, options, SEO fields) and put it back, run by run.',
            ]);
        }
    }

    public static function registerAbilities(): void
    {
        if (!function_exists('wp_register_ability')) {
            return;
        }
        $objectSchema = ['type' => 'object', 'properties' => [
            'kind' => ['type' => 'string'], 'id' => ['type' => 'integer'], 'key' => ['type' => 'string'],
        ]];
        wp_register_ability('wpos/undo-list', [
            'label'               => 'List what an agent run changed',
            'description'         => 'Without run_id: the recent agent runs (one per chat turn) with how many objects each changed. With run_id: every object that run changed (page, post meta such as Elementor data, option, terms, SEO row), whether it still matches what the run left, and whether it was already restored. A run that changed more than the ledger could record carries partial:true and skipped_unrecorded (how many changes cannot be reverted).',
            'category'            => self::CATEGORY,
            'input_schema'        => ['type' => 'object', 'additionalProperties' => false, 'default' => [], 'properties' => [
                'run_id' => ['type' => 'string'], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
            ]],
            'permission_callback' => [self::class, 'canList'],
            'execute_callback'    => static function ($in = null) {
                $in = is_array($in) ? $in : [];
                $run = UndoRecorder::sanitizeRunId((string) ($in['run_id'] ?? ''));
                return $run === '' ? ['runs' => UndoService::runs((int) ($in['limit'] ?? 20))] : UndoService::describeRun($run);
            },
            'meta'                => ['show_in_rest' => true, 'mcp' => ['public' => McpExposure::isPublic()], 'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);
        wp_register_ability('wpos/undo-restore', [
            'label'               => 'Restore what an agent run changed',
            'description'         => 'Put back the values an agent run overwrote, deleted or created (whole run, or one object). Refuses with a diff when an object changed after the run wrote it; then retry with skip_conflicts, a single object, or force. dry_run previews. The restore is itself a run and can be undone. If the run is partial the response says so (partial, skipped_unrecorded, warning). Needs administrator capability.',
            'category'            => self::CATEGORY,
            'input_schema'        => ['type' => 'object', 'additionalProperties' => false, 'default' => [], 'properties' => [
                'run_id' => ['type' => 'string', 'description' => 'Omit to use the newest run.'],
                'object' => $objectSchema,
                'force' => ['type' => 'boolean'], 'skip_conflicts' => ['type' => 'boolean'], 'dry_run' => ['type' => 'boolean'],
            ]],
            'permission_callback' => [self::class, 'canRestore'],
            'execute_callback'    => static function ($in = null) {
                $in = is_array($in) ? $in : [];
                $run = UndoRecorder::sanitizeRunId((string) ($in['run_id'] ?? ''));
                if ($run === '') {
                    $run = UndoService::latestRunId();
                }
                return UndoService::restore($run, self::optionsFrom(static fn (string $k) => $in[$k] ?? null));
            },
            'meta'                => ['show_in_rest' => true, 'mcp' => ['public' => McpExposure::isPublic()], 'annotations' => ['readonly' => false, 'destructive' => true, 'idempotent' => false]],
        ]);
    }

    // ----------------------------------------------------------- cleanup

    public static function scheduleCleanup(): void
    {
        if (function_exists('wp_next_scheduled') && !wp_next_scheduled(self::CRON)) {
            wp_schedule_event(time() + 3600, 'daily', self::CRON);
        }
    }

    /**
     * Retention: age (default 14 days), row count (default 3000), bytes (default 64 MB); all filterable.
     *
     * Only whole runs are deleted (never part of one), the newest run is always kept, and the
     * SEO backfill run is counted separately against its own ceiling (wpos_undo_backfill_max_rows,
     * default 50,000 entries, also its per-run recording limit), so neither evicts the other.
     * Age is measured from a run's last write.
     */
    public static function cleanup(): int
    {
        $days = max(1, (int) apply_filters('wpos_undo_retention_days', 14));
        $rows = max(100, (int) apply_filters('wpos_undo_max_rows', 3000));
        $bytes = max(1048576, (int) apply_filters('wpos_undo_max_bytes', 64 * 1048576));
        $logicalRows = max(1, (int) apply_filters('wpos_undo_backfill_max_rows', UndoRecorder::MAX_LOGICAL_RUN_ENTRIES));
        $logicalBytes = max(1048576, (int) apply_filters('wpos_undo_backfill_max_bytes', 256 * 1048576));
        $deleted = UndoRecorder::store()->purge(
            time() - $days * DAY_IN_SECONDS,
            $rows,
            $bytes,
            UndoRecorder::LOGICAL_RUN_PREFIXES,
            $logicalRows,
            $logicalBytes
        );
        UndoRecorder::pruneTruncated();

        return $deleted;
    }
}
