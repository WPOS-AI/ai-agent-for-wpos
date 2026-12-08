<?php
/**
 * Handoff "claim this site" screen — the third full-screen handoff surface,
 * alongside the unlock and reset screens.
 *
 * It exists because a handover pushed FROM the dashboard sets no local
 * password. It cannot: the hash lives on the site and nowhere else, so the
 * dashboard has none to send. That left such a site in a state with no way
 * out at all —
 *
 *   - the lock screen asked for a password that had never been set, so no
 *     input could ever be correct;
 *   - "Disable Handoff Mode" verified that same missing hash and failed
 *     identically;
 *   - "Forgot the handoff password?" mailed a link to reset something that
 *     did not exist.
 *
 * So the first password submitted here CLAIMS the site: it becomes the handoff
 * password, and whoever set it becomes the recovery address, because they are
 * the party who was standing at the WordPress admin when the handover landed.
 *
 * There is no authentication beyond `manage_options`, and that is deliberate
 * rather than an oversight. A site in this state has no secret to check
 * against — demanding one would be demanding the very thing that is missing.
 * The window is small (it closes the moment a password exists) and the only
 * people who can reach it are administrators of a site the agency has just
 * handed over.
 *
 * Until a password exists, NOTHING in the plugin opens — not even the
 * read-only Widgets and Snippets pages a handover normally leaves the client.
 * A handed-over site that cannot be locked is not handed over.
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

use WPOS\Chat\SettingsApi;

$agency_name = get_option('wpos_handoff_agency_name', '');
$logo_url    = get_option('wpos_handoff_logo_url', '');

$accent = SettingsApi::sanitizeHandoffPrimaryColor(
    get_option('wpos_handoff_primary_color', '')
);
if ($accent === '') {
    $accent = '#f2f2f2';
}

/**
 * Rejection reason for a submitted form. AdminMenu redirects on success, so any
 * POST that lands here failed one of these checks — repeated verbatim so the
 * message shown matches the rule that actually rejected it.
 */
$error = '';
if (isset($_POST['wpos_handoff_claim_save'])) {
    $new     = (string) ($_POST['wpos_handoff_claim_password'] ?? '');
    $confirm = (string) ($_POST['wpos_handoff_claim_confirm'] ?? '');

    if (strlen($new) < 6) {
        $error = __('Password must be at least 6 characters.', 'ai-agent-for-wpos');
    } elseif (strlen($new) > 200) {
        $error = __('Password must be 200 characters or fewer.', 'ai-agent-for-wpos');
    } elseif ($new !== $confirm) {
        $error = __('Passwords do not match.', 'ai-agent-for-wpos');
    } else {
        // Unreachable in practice: AdminMenu would have redirected.
        $error = __('Could not set that password. Please try again.', 'ai-agent-for-wpos');
    }
}

/* Shared full-screen chrome (CSS + admin-bar sync), the same partial the lock
   and reset screens use — three views of one flow, not three products. */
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

        <h1><?php esc_html_e('Set a handoff password', 'ai-agent-for-wpos'); ?></h1>

        <p class="wpc-sub">
            <?php if ($agency_name): ?>
                <?php printf(
                    /* translators: %s: agency name */
                    esc_html__('%s has switched this site to handoff mode, but no handoff password has been set yet. Choose one now. It is what unlocks WPOS here, and what lifts the handover later.', 'ai-agent-for-wpos'),
                    '<strong>' . esc_html($agency_name) . '</strong>'
                ); ?>
            <?php else: ?>
                <?php esc_html_e('This site is in handoff mode, but no handoff password has been set yet. Choose one now. It is what unlocks WPOS here, and what lifts the handover later.', 'ai-agent-for-wpos'); ?>
            <?php endif; ?>
        </p>

        <?php if ($error !== ''): ?>
            <div class="wpc-error"><?php echo esc_html($error); ?></div>
        <?php endif; ?>

        <form method="post" autocomplete="off">
            <?php wp_nonce_field('wpos_handoff_claim'); ?>

            <label for="wpos_handoff_claim_password">
                <?php esc_html_e('Handoff password', 'ai-agent-for-wpos'); ?>
            </label>
            <?php
            wpos_handoff_password_field([
                'id'           => 'wpos_handoff_claim_password',
                'name'         => 'wpos_handoff_claim_password',
                'placeholder'  => __('At least 6 characters', 'ai-agent-for-wpos'),
                'required'     => true,
                'autofocus'    => true,
                'autocomplete' => 'new-password',
            ]);
            ?>

            <label for="wpos_handoff_claim_confirm" style="margin-top:14px;">
                <?php esc_html_e('Confirm password', 'ai-agent-for-wpos'); ?>
            </label>
            <?php
            wpos_handoff_password_field([
                'id'           => 'wpos_handoff_claim_confirm',
                'name'         => 'wpos_handoff_claim_confirm',
                'placeholder'  => __('Re-enter password', 'ai-agent-for-wpos'),
                'required'     => true,
                'autocomplete' => 'new-password',
            ]);
            ?>

            <button
                type="submit"
                class="wpc-btn wpc-btn-block"
                name="wpos_handoff_claim_save"
                value="1"
                style="margin-top:16px;"
            >
                <?php esc_html_e('Set password', 'ai-agent-for-wpos'); ?>
            </button>

            <p class="wpc-hint">
                <?php esc_html_e('Keep it somewhere you can find it. Resets are mailed to the address that sets it here.', 'ai-agent-for-wpos'); ?>
            </p>
        </form>
    </div>
</div>
