<?php
/**
 * Snippet hook list and shared snippet constants.
 *
 * Lives outside SnippetExecutor because both editions need it: the free
 * edition ships no PHP snippet runtime (SnippetExecutor is full-only), but its
 * snippet REST routes, admin editor and repository still use the hook list and
 * the key-changed message.
 *
 * @package WPOS\Snippet
 */

namespace WPOS\Snippet;

defined('ABSPATH') || exit;

final class SnippetHooks {

    /**
     * last_error for a PHP snippet whose code can't be decrypted (PG-001).
     * Starts with the machine-readable code so the agent can match on it.
     */
    const KEY_CHANGED_ERROR = 'encryption_key_changed: the site\'s encryption key changed (WordPress AUTH_KEY or the '
        . 'WPOS fallback key), so this snippet\'s code can\'t be read. It is still active but is not running, and '
        . 'has not been disabled. Restore the previous key, or re-save the snippet\'s code.';

    /**
     * Get list of available WordPress hooks for global execution
     *
     * @return array Categorized list of hooks
     */
    public static function getAvailableHooks(): array {
        return [
            'Frontend' => [
                'wp_head'            => 'Head (wp_head)',
                'wp_footer'          => 'Footer (wp_footer)',
                'wp_enqueue_scripts' => 'Enqueue Scripts',
                'wp_body_open'       => 'Body Open',
                'wp_print_styles'    => 'Print Styles',
                'wp_print_scripts'   => 'Print Scripts',
                'get_header'         => 'Get Header',
                'get_footer'         => 'Get Footer',
            ],
            'Admin'    => [
                'admin_init'            => 'Admin Init',
                'admin_head'            => 'Admin Head',
                'admin_footer'          => 'Admin Footer',
                'admin_enqueue_scripts' => 'Admin Enqueue Scripts',
                'admin_notices'         => 'Admin Notices',
                'admin_menu'            => 'Admin Menu',
            ],
            'Core'     => [
                'init'              => 'Init',
                'wp_loaded'         => 'WordPress Loaded',
                'template_redirect' => 'Template Redirect',
                'shutdown'          => 'Shutdown',
                'wp'                => 'WP (main query)',
                'parse_request'     => 'Parse Request',
            ],
            'Content'  => [
                'loop_start'   => 'Loop Start',
                'loop_end'     => 'Loop End',
                'the_post'     => 'The Post',
                'save_post'    => 'Save Post',
                'delete_post'  => 'Delete Post',
                'publish_post' => 'Publish Post',
            ],
            'User'     => [
                'wp_login'         => 'User Login',
                'wp_logout'        => 'User Logout',
                'user_register'    => 'User Register',
                'profile_update'   => 'Profile Update',
                'delete_user'      => 'Delete User',
                'set_current_user' => 'Set Current User',
            ],
            'Login'    => [
                'login_head'       => 'Login Head',
                'login_footer'     => 'Login Footer',
                'login_init'       => 'Login Init',
                'login_form'       => 'Login Form',
                'login_enqueue_scripts' => 'Login Enqueue Scripts',
            ],
            'REST API' => [
                'rest_api_init' => 'REST API Init',
            ],
            'Comments' => [
                'comment_post'          => 'Comment Post',
                'wp_insert_comment'     => 'Insert Comment',
                'transition_comment_status' => 'Transition Comment Status',
            ],
        ];
    }

    /**
     * Get flat list of hook names
     *
     * @return array Simple array of hook names
     */
    public static function getAvailableHookNames(): array {
        $hooks     = self::getAvailableHooks();
        $hookNames = [];

        foreach ($hooks as $category => $categoryHooks) {
            foreach ($categoryHooks as $name => $label) {
                $hookNames[] = $name;
            }
        }

        return $hookNames;
    }
}
