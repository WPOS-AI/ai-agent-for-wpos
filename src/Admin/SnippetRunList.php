<?php
/**
 * Snippet Activity (execution audit log) admin page
 *
 * The human-readable half of the audit trail. A run listed here may well
 * describe code that no longer exists on the site — one-shot runs never had a
 * snippet row, and deleted snippets keep their history.
 *
 * @package WPOS
 */

namespace WPOS\Admin;

defined('ABSPATH') || exit;

use WPOS\Core\Plugin;
use WPOS\Database\SnippetRunRepository;

/**
 * Renders the snippet execution audit log
 */
class SnippetRunList {

    /**
     * Run repository
     */
    private SnippetRunRepository $repository;

    /**
     * Rows per page
     */
    const PER_PAGE = 25;

    /**
     * Constructor
     */
    public function __construct() {
        $this->repository = Plugin::instance()->get(SnippetRunRepository::class);
    }

    /**
     * Render the page — list, or detail when ?run= is present
     */
    public function render(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view filters
        $runUuid = isset($_GET['run']) ? sanitize_text_field(wp_unslash($_GET['run'])) : '';

        if ($runUuid !== '') {
            $this->renderDetail($runUuid);
            return;
        }

        $this->renderList();
    }

    /**
     * Render the runs list
     */
    private function renderList(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view filters
        $status = isset($_GET['status']) ? sanitize_key(wp_unslash($_GET['status'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view filters
        $kind = isset($_GET['kind']) ? sanitize_key(wp_unslash($_GET['kind'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view filters
        $paged = isset($_GET['paged']) ? max(1, (int) $_GET['paged']) : 1;

        // Close out runs whose request died before recording an outcome, so the
        // list never shows a run stuck at "running" forever.
        $this->repository->markAbandoned();

        $runs = $this->repository->getAll([
            'status' => $status,
            'kind'   => $kind,
            'limit'  => self::PER_PAGE,
            'offset' => ($paged - 1) * self::PER_PAGE,
        ]);

        $total      = $this->repository->count(['status' => $status, 'kind' => $kind]);
        $totalPages = (int) ceil($total / self::PER_PAGE);
        $baseUrl    = admin_url('admin.php?page=wpos-snippet-runs');
        ?>
        <div class="wrap ewb-admin-wrap">
            <h1 class="wp-heading-inline"><?php esc_html_e('Snippet Activity', 'ai-agent-for-wpos'); ?></h1>
            <a href="<?php echo esc_url(admin_url('admin.php?page=wpos-snippets')); ?>" class="page-title-action">
                <?php esc_html_e('Back to Snippets', 'ai-agent-for-wpos'); ?>
            </a>
            <hr class="wp-header-end">

            <p class="description" style="margin:12px 0 16px;">
                <?php esc_html_e('Every one-time operation, and every failure of a resident snippet, is recorded here. Records are kept after the code that made them is deleted.', 'ai-agent-for-wpos'); ?>
            </p>

            <ul class="subsubsub">
                <?php
                $filters = [
                    ''          => __('All', 'ai-agent-for-wpos'),
                    'one_shot'  => __('One-shot', 'ai-agent-for-wpos'),
                    'global'    => __('Hook', 'ai-agent-for-wpos'),
                    'shortcode' => __('Shortcode', 'ai-agent-for-wpos'),
                ];
                $last = array_key_last($filters);
                foreach ($filters as $value => $label):
                    $url = $value === '' ? $baseUrl : add_query_arg('kind', $value, $baseUrl);
                    ?>
                    <li>
                        <a href="<?php echo esc_url($url); ?>" <?php echo $kind === $value ? 'class="current"' : ''; ?>>
                            <?php echo esc_html($label); ?>
                        </a>
                        <?php echo $value === $last ? '' : ' |'; ?>
                    </li>
                <?php endforeach; ?>
            </ul>

            <?php if (empty($runs)): ?>
                <div style="text-align:center;padding:40px;background:#fff;border:1px solid #ccd0d4;margin-top:20px;">
                    <p style="font-size:16px;color:#666;">
                        <?php esc_html_e('No snippet executions recorded yet.', 'ai-agent-for-wpos'); ?>
                    </p>
                </div>
            <?php else: ?>
                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <th style="width:16%;"><?php esc_html_e('When', 'ai-agent-for-wpos'); ?></th>
                            <th style="width:10%;"><?php esc_html_e('Status', 'ai-agent-for-wpos'); ?></th>
                            <th style="width:10%;"><?php esc_html_e('Kind', 'ai-agent-for-wpos'); ?></th>
                            <th style="width:28%;"><?php esc_html_e('What ran', 'ai-agent-for-wpos'); ?></th>
                            <th style="width:16%;"><?php esc_html_e('Triggered by', 'ai-agent-for-wpos'); ?></th>
                            <th style="width:10%;"><?php esc_html_e('Duration', 'ai-agent-for-wpos'); ?></th>
                            <th style="width:10%;"><?php esc_html_e('Actions', 'ai-agent-for-wpos'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($runs as $run): ?>
                            <tr>
                                <td><?php echo esc_html($run['started_at']); ?></td>
                                <td><?php echo wp_kses_post($this->renderStatusBadge($run['status'])); ?></td>
                                <td><?php echo esc_html($this->kindLabel($run['kind'])); ?></td>
                                <td>
                                    <strong><?php echo esc_html($this->describeRun($run)); ?></strong>
                                    <?php if (!empty($run['php_errors'])): ?>
                                        <div style="color:#dc3232;font-size:11px;margin-top:3px;">
                                            <?php echo esc_html($this->firstLine($run['php_errors'])); ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php echo esc_html($run['trigger_source']); ?>
                                    <?php if (!empty($run['trigger_hook'])): ?>
                                        <code style="font-size:11px;"><?php echo esc_html($run['trigger_hook']); ?></code>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo $run['duration_ms'] === null ? '—' : esc_html($run['duration_ms'] . ' ms'); ?></td>
                                <td>
                                    <a class="button button-small"
                                       href="<?php echo esc_url(add_query_arg('run', $run['run_uuid'], $baseUrl)); ?>">
                                        <?php esc_html_e('Details', 'ai-agent-for-wpos'); ?>
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>

                <?php if ($totalPages > 1): ?>
                    <div class="tablenav bottom">
                        <div class="tablenav-pages">
                            <?php
                            echo wp_kses_post(
                                paginate_links([
                                    'base'      => add_query_arg('paged', '%#%', $baseUrl),
                                    'format'    => '',
                                    'current'   => $paged,
                                    'total'     => $totalPages,
                                    'prev_text' => '&laquo;',
                                    'next_text' => '&raquo;',
                                ])
                            );
                            ?>
                        </div>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Render one run in full
     *
     * @param string $runUuid Run UUID
     */
    private function renderDetail(string $runUuid): void {
        $run     = $this->repository->getByUuid($runUuid);
        $baseUrl = admin_url('admin.php?page=wpos-snippet-runs');

        if (!$run) {
            ?>
            <div class="wrap ewb-admin-wrap">
                <h1><?php esc_html_e('Snippet Activity', 'ai-agent-for-wpos'); ?></h1>
                <div class="notice notice-error"><p><?php esc_html_e('Run not found.', 'ai-agent-for-wpos'); ?></p></div>
                <a href="<?php echo esc_url($baseUrl); ?>" class="button"><?php esc_html_e('Back', 'ai-agent-for-wpos'); ?></a>
            </div>
            <?php
            return;
        }

        $entries = $run['changes']['entries'] ?? [];
        ?>
        <div class="wrap ewb-admin-wrap">
            <h1 class="wp-heading-inline"><?php esc_html_e('Run Details', 'ai-agent-for-wpos'); ?></h1>
            <a href="<?php echo esc_url($baseUrl); ?>" class="page-title-action"><?php esc_html_e('Back to Activity', 'ai-agent-for-wpos'); ?></a>
            <hr class="wp-header-end">

            <table class="widefat" style="margin-top:16px;">
                <tbody>
                    <tr><th style="width:180px;"><?php esc_html_e('Status', 'ai-agent-for-wpos'); ?></th>
                        <td><?php echo wp_kses_post($this->renderStatusBadge($run['status'])); ?></td></tr>
                    <tr><th><?php esc_html_e('Description', 'ai-agent-for-wpos'); ?></th>
                        <td><?php echo esc_html($run['description'] ?: '—'); ?></td></tr>
                    <tr><th><?php esc_html_e('Kind', 'ai-agent-for-wpos'); ?></th>
                        <td><?php echo esc_html($this->kindLabel($run['kind'])); ?></td></tr>
                    <tr><th><?php esc_html_e('Snippet', 'ai-agent-for-wpos'); ?></th>
                        <td>
                            <?php if ($run['snippet_name']): ?>
                                <code><?php echo esc_html($run['snippet_name']); ?></code>
                                <?php if ($run['snippet_id']): ?>
                                    <span style="color:#666;">(id <?php echo esc_html((string) $run['snippet_id']); ?>)</span>
                                <?php endif; ?>
                            <?php else: ?>
                                <em><?php esc_html_e('One-shot — this code was never saved to the site.', 'ai-agent-for-wpos'); ?></em>
                            <?php endif; ?>
                        </td></tr>
                    <tr><th><?php esc_html_e('Triggered by', 'ai-agent-for-wpos'); ?></th>
                        <td>
                            <?php echo esc_html($run['trigger_source']); ?>
                            <?php if ($run['trigger_actor']): ?>
                                — <code><?php echo esc_html($run['trigger_actor']); ?></code>
                            <?php endif; ?>
                            <?php if ($run['trigger_hook']): ?>
                                — <?php esc_html_e('hook', 'ai-agent-for-wpos'); ?> <code><?php echo esc_html($run['trigger_hook']); ?></code>
                            <?php endif; ?>
                        </td></tr>
                    <tr><th><?php esc_html_e('Started', 'ai-agent-for-wpos'); ?></th>
                        <td><?php echo esc_html($run['started_at']); ?>
                            <?php if ($run['duration_ms'] !== null): ?>
                                (<?php echo esc_html($run['duration_ms'] . ' ms'); ?>)
                            <?php endif; ?></td></tr>
                    <tr><th><?php esc_html_e('Rows affected', 'ai-agent-for-wpos'); ?></th>
                        <td><?php echo esc_html((string) $run['rows_affected']); ?></td></tr>
                    <tr><th><?php esc_html_e('Return value', 'ai-agent-for-wpos'); ?></th>
                        <td><code><?php echo esc_html($run['return_value'] ?? '—'); ?></code></td></tr>
                </tbody>
            </table>

            <?php if (!empty($run['php_errors'])): ?>
                <h2><?php esc_html_e('Errors', 'ai-agent-for-wpos'); ?></h2>
                <pre style="background:#fff3f3;border:1px solid #dc3232;padding:12px;overflow:auto;max-height:260px;"><?php
                    echo esc_html($run['php_errors']);
                ?></pre>
            <?php endif; ?>

            <h2><?php esc_html_e('What it changed', 'ai-agent-for-wpos'); ?></h2>
            <?php if (empty($entries)): ?>
                <p><em><?php esc_html_e('No data-layer changes were recorded for this run.', 'ai-agent-for-wpos'); ?></em></p>
            <?php else: ?>
                <?php if (!empty($run['changes_truncated'])): ?>
                    <div class="notice notice-warning inline" style="margin:8px 0;">
                        <p><?php esc_html_e('This ledger was truncated because it exceeded the storage limit — it is not a complete record of the run.', 'ai-agent-for-wpos'); ?></p>
                    </div>
                <?php endif; ?>
                <?php if (!empty($run['changes']['dropped_count'])): ?>
                    <div class="notice notice-warning inline" style="margin:8px 0;">
                        <p><?php
                            /* translators: %d: number of change entries not recorded */
                            printf(esc_html__('%d further changes were made but not recorded (per-run entry limit reached).', 'ai-agent-for-wpos'), (int) $run['changes']['dropped_count']);
                        ?></p>
                    </div>
                <?php endif; ?>
                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <th style="width:16%;"><?php esc_html_e('Type', 'ai-agent-for-wpos'); ?></th>
                            <th style="width:18%;"><?php esc_html_e('Target', 'ai-agent-for-wpos'); ?></th>
                            <th style="width:28%;"><?php esc_html_e('Before', 'ai-agent-for-wpos'); ?></th>
                            <th style="width:28%;"><?php esc_html_e('After', 'ai-agent-for-wpos'); ?></th>
                            <th style="width:10%;"><?php esc_html_e('Reversible', 'ai-agent-for-wpos'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($entries as $entry): ?>
                            <tr>
                                <td><code><?php echo esc_html($entry['type'] ?? ''); ?></code></td>
                                <td>
                                    <?php echo esc_html($entry['target'] ?? ''); ?>
                                    <?php if (!empty($entry['key'])): ?>
                                        <div style="color:#666;font-size:11px;"><?php echo esc_html($entry['key']); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo wp_kses_post($this->renderValue($entry['old'] ?? null)); ?></td>
                                <td><?php echo wp_kses_post($this->renderValue($entry['new'] ?? null)); ?></td>
                                <td>
                                    <?php if (!empty($entry['reversible'])): ?>
                                        <span style="color:#46b450;"><?php esc_html_e('Yes', 'ai-agent-for-wpos'); ?></span>
                                    <?php else: ?>
                                        <span style="color:#dc3232;" title="<?php esc_attr_e('No prior value was recoverable for this change.', 'ai-agent-for-wpos'); ?>">
                                            <?php esc_html_e('No', 'ai-agent-for-wpos'); ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>

            <?php $sql = $run['changes']['sql_statements'] ?? []; ?>
            <?php if (!empty($sql)): ?>
                <details style="margin-top:16px;">
                    <summary style="cursor:pointer;font-weight:600;">
                        <?php
                        /* translators: %d: number of SQL statements */
                        printf(esc_html__('SQL statements seen during this run (%d)', 'ai-agent-for-wpos'), count($sql));
                        ?>
                    </summary>
                    <p class="description" style="margin:8px 0;">
                        <?php esc_html_e('This includes the statements WordPress itself issued to perform the changes above, plus its own housekeeping — it is not a list of what the code changed, and none of it is reversible.', 'ai-agent-for-wpos'); ?>
                    </p>
                    <?php if (!empty($run['changes']['sql_dropped_count'])): ?>
                        <p class="description" style="color:#996800;">
                            <?php
                            /* translators: %d: number of SQL statements not retained */
                            printf(esc_html__('%d further statements were not retained (per-run limit reached).', 'ai-agent-for-wpos'), (int) $run['changes']['sql_dropped_count']);
                            ?>
                        </p>
                    <?php endif; ?>
                    <pre style="background:#f6f7f7;border:1px solid #ccd0d4;padding:12px;overflow:auto;max-height:320px;font-size:11px;"><?php
                        foreach ($sql as $statement) {
                            echo esc_html($statement) . "\n";
                        }
                    ?></pre>
                </details>
            <?php endif; ?>

            <?php if (!empty($run['changes']['capture_note'])): ?>
                <p class="description" style="margin-top:12px;"><?php echo esc_html($run['changes']['capture_note']); ?></p>
            <?php endif; ?>

            <?php if ($run['output'] !== null && $run['output'] !== ''): ?>
                <h2><?php esc_html_e('Output', 'ai-agent-for-wpos'); ?></h2>
                <pre style="background:#f6f7f7;border:1px solid #ccd0d4;padding:12px;overflow:auto;max-height:260px;"><?php
                    echo esc_html($run['output']);
                ?></pre>
            <?php endif; ?>

            <h2><?php esc_html_e('Code that ran', 'ai-agent-for-wpos'); ?></h2>
            <pre style="background:#f6f7f7;border:1px solid #ccd0d4;padding:12px;overflow:auto;max-height:420px;"><?php
                echo esc_html($run['code']);
            ?></pre>
        </div>
        <?php
    }

    /**
     * Render a ledger value cell
     *
     * @param mixed $value Value
     * @return string HTML
     */
    private function renderValue($value): string {
        if ($value === null) {
            return '<em style="color:#666;">' . esc_html__('(none)', 'ai-agent-for-wpos') . '</em>';
        }

        if (is_bool($value)) {
            return '<code>' . ($value ? 'true' : 'false') . '</code>';
        }

        if (is_array($value)) {
            $encoded = wp_json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            return '<code style="font-size:11px;white-space:pre-wrap;">' . esc_html((string) $encoded) . '</code>';
        }

        return '<code style="font-size:11px;white-space:pre-wrap;">' . esc_html((string) $value) . '</code>';
    }

    /**
     * Status badge markup
     *
     * @param string $status Run status
     * @return string HTML
     */
    private function renderStatusBadge(string $status): string {
        $styles = [
            'success'   => ['bg' => '#46b450', 'label' => __('Success', 'ai-agent-for-wpos')],
            'failed'    => ['bg' => '#dc3232', 'label' => __('Failed', 'ai-agent-for-wpos')],
            'running'   => ['bg' => '#f0b849', 'label' => __('Running', 'ai-agent-for-wpos')],
            'abandoned' => ['bg' => '#8c8f94', 'label' => __('Abandoned', 'ai-agent-for-wpos')],
        ];

        $style = $styles[$status] ?? ['bg' => '#8c8f94', 'label' => $status];

        return sprintf(
            '<span style="background:%s;color:#fff;padding:3px 8px;border-radius:3px;font-size:11px;">%s</span>',
            esc_attr($style['bg']),
            esc_html($style['label'])
        );
    }

    /**
     * Human label for a run kind
     *
     * @param string $kind Run kind
     * @return string
     */
    private function kindLabel(string $kind): string {
        switch ($kind) {
            case 'one_shot':
                return __('One-shot', 'ai-agent-for-wpos');
            case 'global':
                return __('Hook', 'ai-agent-for-wpos');
            case 'shortcode':
                return __('Shortcode', 'ai-agent-for-wpos');
            default:
                return $kind;
        }
    }

    /**
     * Best available human description of a run
     *
     * @param array $run Run data
     * @return string
     */
    private function describeRun(array $run): string {
        if (!empty($run['description'])) {
            return $run['description'];
        }

        if (!empty($run['snippet_name'])) {
            return $run['snippet_name'];
        }

        return __('(no description)', 'ai-agent-for-wpos');
    }

    /**
     * First line of a multi-line string
     *
     * @param string $text Text
     * @return string
     */
    private function firstLine(string $text): string {
        $lines = explode("\n", $text);
        $first = trim($lines[0]);

        return strlen($first) > 120 ? substr($first, 0, 120) . '…' : $first;
    }
}
