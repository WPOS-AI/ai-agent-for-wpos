<?php
/**
 * Snippet List Admin Page
 *
 * @package WPOS
 */

namespace WPOS\Admin;

defined('ABSPATH') || exit;

use WPOS\Core\Plugin;
use WPOS\Database\SnippetRepository;

/**
 * Renders the snippet list admin page
 */
class SnippetList {

    /**
     * Snippet repository
     */
    private SnippetRepository $repository;

    /**
     * Constructor
     */
    public function __construct() {
        $this->repository = Plugin::instance()->get(SnippetRepository::class);
    }

    /**
     * Render the snippet list page
     */
    public function render(): void {
        $snippets = $this->repository->getAll();
        ?>
        <div class="wrap ewb-admin-wrap">
            <h1 class="wp-heading-inline"><?php esc_html_e('Code Snippets', 'ai-agent-for-wpos'); ?></h1>
            <a href="<?php echo esc_url(AdminMenu::getSnippetNewUrl()); ?>" class="page-title-action">
                <?php esc_html_e('Add New', 'ai-agent-for-wpos'); ?>
            </a>
            <a href="<?php echo esc_url(AdminMenu::getSnippetRunsUrl()); ?>" class="page-title-action">
                <?php esc_html_e('Activity Log', 'ai-agent-for-wpos'); ?>
            </a>
            <?php if (\WPOS\Core\Edition::allows('file_editor')) : ?>
            <a href="<?php echo esc_url(AdminMenu::getFileEditorUrl()); ?>" class="page-title-action">
                <?php esc_html_e('File Editor', 'ai-agent-for-wpos'); ?>
            </a>
            <?php endif; ?>
            <hr class="wp-header-end">

            <?php $this->renderNotices(); ?>
            <?php echo self::unreadableNotice($snippets); // phpcs:ignore WordPress.Security.EscapeOutput -- built by unreadableNotice(), which escapes. ?>

            <div class="ewb-snippets-list">
                <?php if (empty($snippets)): ?>
                    <div class="ewb-no-snippets" style="text-align:center;padding:40px;background:#fff;border:1px solid #ccd0d4;margin-top:20px;">
                        <p style="font-size:16px;color:#666;"><?php esc_html_e('No snippets found. Create your first snippet!', 'ai-agent-for-wpos'); ?></p>
                        <p style="margin-top: 20px;">
                            <a href="<?php echo esc_url(AdminMenu::getSnippetNewUrl()); ?>" class="button button-primary button-hero">
                                <?php esc_html_e('Create Snippet', 'ai-agent-for-wpos'); ?>
                            </a>
                        </p>
                    </div>
                <?php else: ?>
                    <table class="wp-list-table widefat fixed striped ewb-snippets-table">
                        <thead>
                            <tr>
                                <th class="column-title" style="width:25%;"><?php esc_html_e('Title', 'ai-agent-for-wpos'); ?></th>
                                <th class="column-language" style="width:10%;"><?php esc_html_e('Language', 'ai-agent-for-wpos'); ?></th>
                                <th class="column-execution" style="width:15%;"><?php esc_html_e('Execution', 'ai-agent-for-wpos'); ?></th>
                                <th class="column-status" style="width:10%;"><?php esc_html_e('Status', 'ai-agent-for-wpos'); ?></th>
                                <th class="column-errors" style="width:10%;"><?php esc_html_e('Errors', 'ai-agent-for-wpos'); ?></th>
                                <th class="column-actions" style="width:30%;"><?php esc_html_e('Actions', 'ai-agent-for-wpos'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($snippets as $snippet): ?>
                                <tr data-snippet-id="<?php echo esc_attr($snippet['id']); ?>">
                                    <td class="column-title">
                                        <strong>
                                            <a href="<?php echo esc_url(AdminMenu::getSnippetEditUrl($snippet['id'])); ?>">
                                                <?php echo esc_html($snippet['title']); ?>
                                            </a>
                                        </strong>
                                        <div class="row-actions">
                                            <span class="snippet-name">
                                                <code style="font-size:11px;color:#666;"><?php echo esc_html($snippet['name']); ?></code>
                                            </span>
                                        </div>
                                    </td>
                                    <td class="column-language">
                                        <?php echo wp_kses_post($this->renderLanguageBadge($snippet['language'])); ?>
                                    </td>
                                    <td class="column-execution">
                                        <?php echo wp_kses_post($this->renderExecutionInfo($snippet)); ?>
                                    </td>
                                    <td class="column-status">
                                        <?php if ($snippet['is_active']): ?>
                                            <span class="ewb-status ewb-status-active" style="background:#46b450;color:#fff;padding:3px 8px;border-radius:3px;font-size:11px;"><?php esc_html_e('Active', 'ai-agent-for-wpos'); ?></span>
                                        <?php else: ?>
                                            <span class="ewb-status ewb-status-inactive" style="background:#ccc;color:#666;padding:3px 8px;border-radius:3px;font-size:11px;"><?php esc_html_e('Inactive', 'ai-agent-for-wpos'); ?></span>
                                        <?php endif; ?>
                                        <?php if (!empty($snippet['decrypt_failed'])): ?>
                                            <br><span class="ewb-status ewb-status-unreadable" style="display:inline-block;margin-top:4px;background:#dc3232;color:#fff;padding:3px 8px;border-radius:3px;font-size:11px;" title="<?php echo esc_attr((string) $snippet['decrypt_message']); ?>"><?php esc_html_e('Unreadable', 'ai-agent-for-wpos'); ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="column-errors">
                                        <?php if ($snippet['error_count'] > 0): ?>
                                            <span style="color:#dc3232;" title="<?php echo esc_attr($snippet['last_error']); ?>">
                                                <?php echo esc_html($snippet['error_count']); ?> <?php esc_html_e('errors', 'ai-agent-for-wpos'); ?>
                                            </span>
                                        <?php else: ?>
                                            <span style="color:#46b450;">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="column-actions">
                                        <a href="<?php echo esc_url(AdminMenu::getSnippetEditUrl($snippet['id'])); ?>" class="button button-small">
                                            <?php esc_html_e('Edit', 'ai-agent-for-wpos'); ?>
                                        </a>
                                        <button type="button" class="button button-small ewb-duplicate-snippet" data-id="<?php echo esc_attr($snippet['id']); ?>">
                                            <?php esc_html_e('Duplicate', 'ai-agent-for-wpos'); ?>
                                        </button>
                                        <button type="button" class="button button-small ewb-toggle-snippet" data-id="<?php echo esc_attr($snippet['id']); ?>" data-active="<?php echo $snippet['is_active'] ? '1' : '0'; ?>">
                                            <?php echo $snippet['is_active'] ? esc_html__('Deactivate', 'ai-agent-for-wpos') : esc_html__('Activate', 'ai-agent-for-wpos'); ?>
                                        </button>
                                        <button type="button" class="button button-small button-link-delete ewb-delete-snippet" data-id="<?php echo esc_attr($snippet['id']); ?>">
                                            <?php esc_html_e('Delete', 'ai-agent-for-wpos'); ?>
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>

            <script>
            // REST API settings for list page actions
            window.ewbSnippetData = {
                restUrl: <?php echo wp_json_encode(rest_url(\WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/snippets')); ?>,
                restNonce: <?php echo wp_json_encode(wp_create_nonce('wp_rest')); ?>
            };
            </script>

            <div class="ewb-snippets-info" style="margin-top:30px;background:#fff;border:1px solid #ccd0d4;padding:20px;border-radius:4px;">
                <h3 style="margin-top:0;"><?php esc_html_e('About Code Snippets', 'ai-agent-for-wpos'); ?></h3>
                <?php if (\WPOS\Core\Edition::allows('php_exec')) : ?>
                <p><?php esc_html_e('Code snippets allow you to add custom PHP, JavaScript, or CSS to your WordPress site without editing theme files.', 'ai-agent-for-wpos'); ?></p>
                <?php else : ?>
                <p><?php esc_html_e('Code snippets allow you to add custom JavaScript or CSS to your WordPress site without editing theme files.', 'ai-agent-for-wpos'); ?></p>
                <?php endif; ?>

                <h4><?php esc_html_e('Execution Types', 'ai-agent-for-wpos'); ?></h4>
                <ul style="list-style:disc;margin-inline-start:20px;">
                    <li><strong><?php esc_html_e('Global', 'ai-agent-for-wpos'); ?>:</strong> <?php esc_html_e('Runs on a specific WordPress hook (wp_head, wp_footer, init, etc.)', 'ai-agent-for-wpos'); ?></li>
                    <li><strong><?php esc_html_e('Shortcode', 'ai-agent-for-wpos'); ?>:</strong> <?php esc_html_e('Use [wpos_snippet id="X"] or [wpos_snippet name="snippet_name"] to output', 'ai-agent-for-wpos'); ?></li>
                    <li><strong><?php esc_html_e('Manual', 'ai-agent-for-wpos'); ?>:</strong> <?php esc_html_e('Only executed via API or programmatic calls', 'ai-agent-for-wpos'); ?></li>
                </ul>

                <?php if (\WPOS\Core\Edition::allows('php_exec')) : ?>
                <h4><?php esc_html_e('One-time operations', 'ai-agent-for-wpos'); ?></h4>
                <p><?php esc_html_e('A one-time fix does not need a snippet. One-shot operations run once and are discarded immediately — they are never saved here and never run again. Only their audit record is kept.', 'ai-agent-for-wpos'); ?></p>
                <p>
                    <a href="<?php echo esc_url(AdminMenu::getSnippetRunsUrl()); ?>">
                        <?php esc_html_e('View the activity log →', 'ai-agent-for-wpos'); ?>
                    </a>
                </p>

                <h4><?php esc_html_e('Security', 'ai-agent-for-wpos'); ?></h4>
                <p><?php esc_html_e('PHP snippets are validated for dangerous functions (code evaluation, shell commands, etc.) before saving. Snippets that throw errors 3 times are automatically deactivated.', 'ai-agent-for-wpos'); ?></p>
                <p><?php esc_html_e('Every one-time operation, and every failure of a saved snippet, is recorded in the activity log with the code that ran and what it changed. Those records are kept even after the snippet is deleted.', 'ai-agent-for-wpos'); ?></p>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }

    /**
     * PG-100: a notice listing snippets whose code the current encryption key
     * can't read, split by state (active ones are not running; switched-off
     * ones can't be switched back on), with a bulk delete for the switched-off
     * ones. Empty when there are none.
     *
     * @param array $snippets Hydrated snippets
     * @return string HTML
     */
    public static function unreadableNotice(array $snippets): string {
        $active   = [];
        $inactive = [];
        foreach ($snippets as $snippet) {
            if (empty($snippet['decrypt_failed'])) {
                continue;
            }
            if (!empty($snippet['is_active'])) {
                $active[] = $snippet;
            } else {
                $inactive[] = $snippet;
            }
        }
        if ($active === [] && $inactive === []) {
            return '';
        }

        $html = '<div class="notice notice-error ewb-unreadable-snippets"><p><strong>'
            . esc_html__('Some snippets can\'t be read because the site\'s encryption key changed.', 'ai-agent-for-wpos')
            . '</strong></p><ul style="list-style:disc;margin-inline-start:20px;">';
        if ($active !== []) {
            $html .= '<li>' . esc_html(sprintf(
                /* translators: %d: number of snippets */
                _n('%d active snippet is not running and has not been disabled.', '%d active snippets are not running and have not been disabled.', count($active), 'ai-agent-for-wpos'),
                count($active)
            )) . '</li>';
        }
        if ($inactive !== []) {
            $html .= '<li>' . esc_html(sprintf(
                /* translators: %d: number of snippets */
                _n('%d switched-off snippet can\'t be switched back on until its code is readable.', '%d switched-off snippets can\'t be switched back on until their code is readable.', count($inactive), 'ai-agent-for-wpos'),
                count($inactive)
            )) . '</li>';
        }
        $html .= '</ul><p>' . esc_html__(
            'Restore the previous key (or add it to wp-config.php as WPOS_PREVIOUS_KEYS) to recover all of them, or re-save a snippet with exactly the code it had: a save whose SHA-256 matches the stored code_hash restores it under the current key.',
            'ai-agent-for-wpos'
        ) . '</p>';
        if ($inactive !== []) {
            $html .= '<p><button type="button" class="button ewb-delete-unreadable-snippets" data-count="' . esc_attr((string) count($inactive)) . '">'
                . esc_html(sprintf(
                    /* translators: %d: number of snippets */
                    _n('Delete the %d unreadable switched-off snippet', 'Delete the %d unreadable switched-off snippets', count($inactive), 'ai-agent-for-wpos'),
                    count($inactive)
                ))
                . '</button></p>';
        }
        return $html . '</div>';
    }

    /**
     * Render language badge
     *
     * @param string $language Language
     * @return string HTML
     */
    private function renderLanguageBadge(string $language): string {
        $badges = [
            'php'        => ['bg' => '#777bb3', 'label' => 'PHP'],
            'javascript' => ['bg' => '#f7df1e', 'color' => '#000', 'label' => 'JS'],
            'css'        => ['bg' => '#264de4', 'label' => 'CSS'],
        ];

        $badge = $badges[$language] ?? ['bg' => '#666', 'label' => strtoupper($language)];
        $color = $badge['color'] ?? '#fff';

        return sprintf(
            '<span style="background:%s;color:%s;padding:3px 8px;border-radius:3px;font-size:11px;font-weight:600;">%s</span>',
            esc_attr($badge['bg']),
            esc_attr($color),
            esc_html($badge['label'])
        );
    }

    /**
     * Render execution info
     *
     * @param array $snippet Snippet data
     * @return string HTML
     */
    private function renderExecutionInfo(array $snippet): string {
        $type = $snippet['execution_type'];

        switch ($type) {
            case 'global':
                $hook = $snippet['hook_name'] ?: 'N/A';
                return sprintf(
                    '<span title="%s">%s</span><br><code style="font-size:10px;">%s</code>',
                    esc_attr__('Executes on WordPress hook', 'ai-agent-for-wpos'),
                    esc_html__('Global', 'ai-agent-for-wpos'),
                    esc_html($hook)
                );

            case 'shortcode':
                return sprintf(
                    '<span title="%s">%s</span><br><code style="font-size:10px;">[wpos_snippet id="%d"]</code>',
                    esc_attr__('Use shortcode to output', 'ai-agent-for-wpos'),
                    esc_html__('Shortcode', 'ai-agent-for-wpos'),
                    esc_attr($snippet['id'])
                );

            case 'manual':
                return sprintf(
                    '<span title="%s">%s</span>',
                    esc_attr__('Execute via API only', 'ai-agent-for-wpos'),
                    esc_html__('Manual', 'ai-agent-for-wpos')
                );

            default:
                return esc_html($type);
        }
    }

    /**
     * Render admin notices
     */
    private function renderNotices(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only notices
        $deleted = isset($_GET['deleted']) ? sanitize_text_field(wp_unslash($_GET['deleted'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only notices
        $duplicated = isset($_GET['duplicated']) ? sanitize_text_field(wp_unslash($_GET['duplicated'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only notices
        $saved = isset($_GET['saved']) ? sanitize_text_field(wp_unslash($_GET['saved'])) : '';

        if ($deleted === '1') {
            ?>
            <div class="notice notice-success is-dismissible">
                <p><?php esc_html_e('Snippet deleted successfully.', 'ai-agent-for-wpos'); ?></p>
            </div>
            <?php
        }

        if ($duplicated === '1') {
            ?>
            <div class="notice notice-success is-dismissible">
                <p><?php esc_html_e('Snippet duplicated successfully.', 'ai-agent-for-wpos'); ?></p>
            </div>
            <?php
        }

        if ($saved === '1') {
            ?>
            <div class="notice notice-success is-dismissible">
                <p><?php esc_html_e('Snippet saved successfully.', 'ai-agent-for-wpos'); ?></p>
            </div>
            <?php
        }
    }
}
