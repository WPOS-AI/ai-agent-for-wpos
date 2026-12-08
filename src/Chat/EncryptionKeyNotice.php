<?php
/**
 * Saying so when the site's encryption key changed (PG-001 / PG-002).
 *
 * PHP snippet code, the MCP key, the licence key and connector keys are all
 * encrypted with a key derived from AUTH_KEY (or the fallback option). When
 * that key changes, all of it reads back as nothing. The detection lives in
 * Security::encryptionKeyState(); this is the administrator's half of
 * surfacing it (the agent's half is `encryption_key` in
 * `GET /wpcursor-ewb/v1/health/detailed` and in `wpos_site_profile`).
 *
 * Accepting the new key is an explicit admin action, never automatic: it
 * gives up on the old key, so it is only right once restoring it is ruled out.
 *
 * @package WPOS\Chat
 */

namespace WPOS\Chat;

defined('ABSPATH') || exit;

final class EncryptionKeyNotice {

    const ACTION = 'wpos_accept_encryption_key';

    /** Hook up: wp-admin only, administrators only see it. */
    public static function register(): void {
        add_action('admin_notices', [self::class, 'render']);
        add_action('admin_post_' . self::ACTION, [self::class, 'handleAccept']);
    }

    public static function render(): void {
        if (!current_user_can('manage_options')) {
            return;
        }

        echo self::html(Security::encryptionKeyState()); // phpcs:ignore WordPress.Security.EscapeOutput -- built by html(), which escapes.
    }

    /**
     * The notice for an encryptionKeyState() result; empty when there is
     * nothing to say.
     *
     * @param array{changed?: bool, message?: ?string, unreadable_options?: string[], unreadable_snippets?: string[]} $state
     */
    public static function html(array $state): string {
        if (empty($state['changed'])) {
            return '';
        }

        $acceptUrl = wp_nonce_url(admin_url('admin-post.php?action=' . self::ACTION), self::ACTION);
        $unreadable = $state['unreadable_options'] ?? [];
        $snippets = $state['unreadable_snippets'] ?? [];

        $steps = '';
        foreach (Security::reconnectSteps() as $step) {
            $steps .= '<li>' . esc_html($step) . '</li>';
        }

        return '<div class="notice notice-error"><p><strong>'
            . esc_html__('WPOS: this site\'s encryption key changed.', 'ai-agent-for-wpos') . '</strong> '
            . esc_html((string) ($state['message'] ?? '')) . '</p>'
            . ($unreadable
                ? '<p>' . esc_html(sprintf(
                    /* translators: %s: comma-separated option names */
                    __('Unreadable settings: %s.', 'ai-agent-for-wpos'),
                    implode(', ', $unreadable)
                )) . '</p>'
                : '')
            . ($snippets
                ? '<p>' . esc_html(sprintf(
                    /* translators: %s: comma-separated snippet names */
                    __('Unreadable PHP snippets: %s.', 'ai-agent-for-wpos'),
                    implode(', ', $snippets)
                )) . '</p>'
                : '')
            . '<p>' . esc_html__('Chat and agent tools will not reconnect by themselves. To get them working again:', 'ai-agent-for-wpos') . '</p>'
            . '<ol>' . $steps . '</ol>'
            . '<p><a class="button button-primary" href="' . esc_url($acceptUrl) . '">'
            . esc_html__('Accept the new key and reconnect', 'ai-agent-for-wpos') . '</a></p></div>';
    }

    /** admin-post handler for the button above. */
    public static function handleAccept(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to do this.', 'ai-agent-for-wpos'), '', ['response' => 403]);
        }
        check_admin_referer(self::ACTION);

        Security::acceptCurrentEncryptionKey();
        // Mints a fresh MCP key (the dead one is gone) and hands it to the
        // backend; logs and skips if there is no readable licence yet.
        Api::forceMcpResync();

        wp_safe_redirect(wp_get_referer() ?: admin_url());
        exit;
    }
}
