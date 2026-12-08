<?php
/**
 * Handoff password reset — "choose a new one" screen.
 *
 * Reached by opening the link from the reset email, and the WP-side twin of the
 * dashboard's /set-new-password page: the token is validated on arrival, the
 * form takes a new password plus a confirmation, and the POST is what actually
 * consumes the token.
 *
 * Deliberately NOT a straight unlock, and it does not grant one on submit
 * either. The email link could have been forwarded or be sitting in an inbox
 * someone else reads, so it proves only that someone reached that inbox —
 * enough to set a new password, not enough to be handed admin
 * access. Saving returns to the lock screen to enter the password just set,
 * the same shape as the dashboard's reset, which returns you to sign-in.
 *
 * POST handling lives in AdminMenu::maybeRedirectSettingsToReact() (pre-header,
 * so the success redirect can fire), which means reaching this template with a
 * POST present says the submission was rejected — see $error below.
 *
 * @package WPOS
 */

if (!defined('ABSPATH')) {
    exit;
}

use WPOS\Chat\Security;
use WPOS\Chat\SettingsApi;

$agency_name = get_option('wpos_handoff_agency_name', '');
$logo_url    = get_option('wpos_handoff_logo_url', '');

$accent = SettingsApi::sanitizeHandoffPrimaryColor(
    get_option('wpos_handoff_primary_color', '')
);
if ($accent === '') {
    $accent = '#f2f2f2';
}

// The token travels in the URL on arrival and in the form on submit, so a
// failed attempt (mismatch, too short) can re-render without sending the agency
// back to their inbox.
$token = isset($_POST['wpos_handoff_reset_token'])
    ? sanitize_text_field(wp_unslash((string) $_POST['wpos_handoff_reset_token']))
    : (isset($_GET['handoff_reset'])
        ? sanitize_text_field(wp_unslash((string) $_GET['handoff_reset']))
        : '');

/**
 * Rejection reason for a submitted form. AdminMenu redirects on success, so any
 * POST that lands here failed one of these checks — repeated verbatim so the
 * message shown matches the rule that actually rejected it.
 */
$error = '';
if (isset($_POST['wpos_handoff_reset_save'])) {
    $new     = (string) ($_POST['wpos_handoff_reset_password'] ?? '');
    $confirm = (string) ($_POST['wpos_handoff_reset_confirm'] ?? '');

    if (!Security::verifyHandoffResetToken($token)) {
        $error = __('That reset link has expired or has already been used. Request a new one from the lock screen.', 'ai-agent-for-wpos');
    } elseif (strlen($new) < 6) {
        $error = __('Password must be at least 6 characters.', 'ai-agent-for-wpos');
    } elseif ($new !== $confirm) {
        $error = __('Passwords do not match.', 'ai-agent-for-wpos');
    } else {
        // Unreachable in practice: AdminMenu would have redirected.
        $error = __('Could not set that password. Please try again.', 'ai-agent-for-wpos');
    }
}

/* Shared full-screen chrome (CSS + admin-bar sync), the same partial the lock
   screen uses — this is the second half of one flow, not a separate product. */
include WPOS_PATH . 'views/chat/handoff-screen-chrome.php';
?>

<div id="wpos-handoff-stage">
    <div id="wpos-handoff-screen">
        <?php if ($logo_url): ?>
            <img
                class="wpc-logo"
                src="<?php echo esc_url($logo_url); ?>"
                alt="<?php echo esc_attr($agency_name ?: __('Site manager', 'ai-agent-for-wpos')); ?>"
            />
        <?php endif; ?>

        <h1><?php esc_html_e('Set a new handoff password', 'ai-agent-for-wpos'); ?></h1>
        <p class="wpc-sub">
            <?php esc_html_e('Your reset link checked out. Choose a new password. It replaces the old one immediately, and handoff mode stays on for the client.', 'ai-agent-for-wpos'); ?>
        </p>

        <?php if ($error !== ''): ?>
            <div class="wpc-error"><?php echo esc_html($error); ?></div>
        <?php endif; ?>

        <form method="post" autocomplete="off">
            <?php wp_nonce_field('wpos_handoff_reset'); ?>
            <input
                type="hidden"
                name="wpos_handoff_reset_token"
                value="<?php echo esc_attr($token); ?>"
            />

            <label for="wpos_handoff_reset_password">
                <?php esc_html_e('New password', 'ai-agent-for-wpos'); ?>
            </label>
            <?php
            wpos_handoff_password_field([
                'id'           => 'wpos_handoff_reset_password',
                'name'         => 'wpos_handoff_reset_password',
                'placeholder'  => __('At least 6 characters', 'ai-agent-for-wpos'),
                'required'     => true,
                'autofocus'    => true,
                'autocomplete' => 'new-password',
            ]);
            ?>

            <label for="wpos_handoff_reset_confirm" style="margin-top:14px;">
                <?php esc_html_e('Confirm password', 'ai-agent-for-wpos'); ?>
            </label>
            <?php
            wpos_handoff_password_field([
                'id'           => 'wpos_handoff_reset_confirm',
                'name'         => 'wpos_handoff_reset_confirm',
                'placeholder'  => __('Re-enter password', 'ai-agent-for-wpos'),
                'required'     => true,
                'autocomplete' => 'new-password',
            ]);
            ?>

            <button
                type="submit"
                class="wpc-btn wpc-btn-block"
                name="wpos_handoff_reset_save"
                value="1"
                style="margin-top:16px;"
            >
                <?php esc_html_e('Save password', 'ai-agent-for-wpos'); ?>
            </button>
            <p class="wpc-hint">
                <?php esc_html_e('You will be asked to enter the new password to open WPOS. This link proves you reached the inbox, not that you are at the keyboard.', 'ai-agent-for-wpos'); ?>
            </p>
        </form>

        <p class="wpc-note">
            <?php esc_html_e('Changed your mind? Close this page. The link stays valid until it expires, and nothing has changed yet.', 'ai-agent-for-wpos'); ?>
        </p>
    </div>
</div>
