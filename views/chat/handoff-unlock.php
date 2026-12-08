<?php
/**
 * WPOS handoff screen.
 *
 * Phase 10.3 of the React settings sunset. This is the ONLY WPOS surface a
 * client sees while handoff is active, so it doubles as the partner's landing
 * page: their logo, the unlock form, and links to whatever the agency chose to
 * leave switched on (show_chat / show_widgets / show_snippets).
 *
 * Styling mirrors the chat-react dark theme rather than WP admin defaults, and
 * the partner's primary_color drives the accent — this is the screen the client
 * actually looks at, so it is the one that has to feel like theirs.
 *
 * POST handling lives in AdminMenu::renderSettings() (the parent caller),
 * which redirects on success before any output, so by the time this
 * template runs we know either:
 *   - the user just landed here, OR
 *   - they POSTed an incorrect password (no redirect → fall through here).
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

// Re-sanitize on read: the option may predate the validator, or have been
// written directly. '' means "no override" and the stock accent is used.
$accent = SettingsApi::sanitizeHandoffPrimaryColor(
    get_option('wpos_handoff_primary_color', '')
);
if ($accent === '') {
    $accent = '#f2f2f2';
}

/**
 * Surfaces the agency left enabled. Each mirrors the gate in
 * AdminMenu::register(), so this list can never advertise a page the menu
 * did not register — a dead link here is worse than no link.
 */
$surfaces = [];
if (get_option('wpos_handoff_show_chat', false)) {
    // Arm the grant this card's link will spend. Rendering the screen is what
    // entitles the click — see the comment on the url below.
    Security::mintHandoffSurfaceGrant(\WPOS\Admin\AdminMenu::MENU_SLUG);

    $surfaces[] = [
        'label' => __('Chat', 'ai-agent-for-wpos'),
        'desc'  => __('Ask for changes to your site.', 'ai-agent-for-wpos'),
        /* Chat is not reachable by URL alone (AdminMenu::maybeRedirectHandoffHiddenPages),
           so this card is the way in: rendering this screen arms a one-time
           grant, and the click spends it. Reloading chat therefore comes back
           here rather than reopening it — a handed-over site starts at this
           screen every time, which is the whole point of the handover.

           The link itself is a plain admin URL. The grant is held server-side
           precisely because this is the client's browser: a token on the
           address bar of a handed-over site is a credential on display. */
        'url'   => admin_url('admin.php?page=wpos'),
    ];
}
if (get_option('wpos_handoff_show_widgets', true)) {
    $surfaces[] = [
        'label' => __('Widgets', 'ai-agent-for-wpos'),
        'desc'  => __('Browse the widgets built for your site.', 'ai-agent-for-wpos'),
        'url'   => admin_url('admin.php?page=wpos-widgets'),
    ];
}
if (get_option('wpos_handoff_show_snippets', true)) {
    $surfaces[] = [
        'label' => __('Snippets', 'ai-agent-for-wpos'),
        'desc'  => __('View the code snippets running on your site.', 'ai-agent-for-wpos'),
        'url'   => admin_url('admin.php?page=wpos-snippets'),
    ];
}

// Either button POSTs the same field; reaching this template with one of them
// set means AdminMenu did not redirect, i.e. the password was wrong.
$wrong_password = isset($_POST['wpos_handoff_unlock'])
    || isset($_POST['wpos_handoff_disable']);

/**
 * Outcome of a "Forgot password?" request, handed back by
 * AdminMenu::sendHandoffResetLink() as a query flag (it runs pre-header, where
 * echoing anything would break the redirect).
 *
 * The masked address is the whole point of the confirmation: the agency needs
 * to know which inbox to open, and the client — who is standing at this very
 * screen — must not learn the address itself.
 */
$reset_notice = '';
$reset_is_error = false;

if (isset($_GET['handoff_password_updated'])) {
    // Arrived from the reset screen. The password is already changed; what is
    // left is to prove it, which is the point of not handing out a session on
    // the strength of an emailed link alone.
    $reset_notice = __('Password updated. Enter your new handoff password below to open WPOS.', 'ai-agent-for-wpos');
} elseif (isset($_GET['handoff_reset_sent'])) {
    /* The address comes from a one-shot transient set by the sender: on the
       backend path the link went to the WPOS account's inbox, which this site
       deliberately does not store, so there is nothing local to mask. Falls
       back to the local recovery address for the wp_mail path. */
    $sent_to = get_transient('wpos_handoff_reset_to_' . get_current_user_id());
    delete_transient('wpos_handoff_reset_to_' . get_current_user_id());
    if (!is_string($sent_to) || $sent_to === '') {
        $sent_to = Security::maskEmail(Security::handoffRecoveryEmail());
    }

    $reset_notice = $sent_to !== ''
        ? sprintf(
            /* translators: %s: partially masked email address */
            __('Reset link sent to %s. It works once and expires in 1 hour.', 'ai-agent-for-wpos'),
            $sent_to
        )
        : __('Reset link sent. It works once and expires in 1 hour.', 'ai-agent-for-wpos');
} elseif (isset($_GET['handoff_reset_wait'])) {
    $minutes = max(1, (int) $_GET['handoff_reset_wait']);
    $reset_notice = sprintf(
        /* translators: %d: number of minutes */
        _n(
            'A reset link was already sent. Check that inbox, or try again in %d minute.',
            'A reset link was already sent. Check that inbox, or try again in %d minutes.',
            $minutes,
            'ai-agent-for-wpos'
        ),
        $minutes
    );
} elseif (isset($_GET['handoff_reset_invalid'])) {
    $reset_notice   = __('That reset link has expired or has already been used. Request a new one below.', 'ai-agent-for-wpos');
    $reset_is_error = true;
} elseif (isset($_GET['handoff_reset_error'])) {
    $reset_is_error = true;
    $reset_notice = $_GET['handoff_reset_error'] === 'norecipient'
        ? __('No recovery address is on file for this site, so a reset link cannot be sent. Ask your agency to disable handoff from the WPOS dashboard.', 'ai-agent-for-wpos')
        : __('The reset email could not be sent. Check this site can send mail, then try again.', 'ai-agent-for-wpos');
}

/* Shared full-screen chrome (CSS + admin-bar sync) — see
   views/chat/handoff-screen-chrome.php. The reset screen includes the same
   partial, so the two surfaces cannot drift apart visually. */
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

        <h1>
            <?php
            if ($agency_name) {
                echo esc_html(sprintf(
                    /* translators: %s: agency name */
                    __('%s: site managed', 'ai-agent-for-wpos'),
                    $agency_name
                ));
            } else {
                esc_html_e('WPOS is locked', 'ai-agent-for-wpos');
            }
            ?>
        </h1>
        <p class="wpc-sub">
            <?php esc_html_e('Handoff mode is active. Enter the password to open WPOS as an administrator. The site stays handed over to the client.', 'ai-agent-for-wpos'); ?>
        </p>

        <?php if ($wrong_password): ?>
            <div class="wpc-error">
                <?php esc_html_e('Incorrect password. Please try again.', 'ai-agent-for-wpos'); ?>
            </div>
        <?php endif; ?>

        <?php if ($reset_notice !== ''): ?>
            <div class="<?php echo $reset_is_error ? 'wpc-error' : 'wpc-notice'; ?>">
                <?php echo esc_html($reset_notice); ?>
            </div>
        <?php endif; ?>

        <form method="post" autocomplete="off">
            <?php wp_nonce_field('wpos_handoff_unlock'); ?>
            <label for="wpos_handoff_unlock_password">
                <?php esc_html_e('Handoff password', 'ai-agent-for-wpos'); ?>
            </label>
            <?php
            /* Two actions, one password. Go sits inline with the field because
               it is the default path — enter the password, get in — and is the
               submit button Enter fires. Disabling handoff is the heavier,
               rarer decision, so it drops to its own full-width row below
               instead of competing for the same line. It is offered here at
               all because this screen is the only WPOS surface reachable
               while locked. */
            ?>
            <div class="wpc-field-row">
                <?php
                wpos_handoff_password_field([
                    'id'           => 'wpos_handoff_unlock_password',
                    'name'         => 'wpos_handoff_unlock_password',
                    'required'     => true,
                    'autofocus'    => true,
                    'autocomplete' => 'off',
                ]);
                ?>
                <button type="submit" class="wpc-btn" name="wpos_handoff_unlock" value="1">
                    <?php esc_html_e('Go', 'ai-agent-for-wpos'); ?>
                </button>
            </div>
            <button type="submit" class="wpc-btn wpc-btn-ghost wpc-btn-block" name="wpos_handoff_disable" value="1">
                <?php esc_html_e('Disable Handoff Mode', 'ai-agent-for-wpos'); ?>
            </button>
            <p class="wpc-hint">
                <?php esc_html_e('Go opens the full dashboard for this visit and leaves handoff mode on for everyone else. Reopening or reloading WPOS asks for the password again. Disable switches handoff off for the whole site.', 'ai-agent-for-wpos'); ?>
            </p>

            <?php
            /* formnovalidate is load-bearing: the password field above is
               `required`, so without it the browser refuses to submit — the
               one path that by definition has no password to give. */
            ?>
            <button
                type="submit"
                class="wpc-link-btn"
                name="wpos_handoff_forgot"
                value="1"
                formnovalidate
            >
                <?php esc_html_e('Forgot the handoff password?', 'ai-agent-for-wpos'); ?>
            </button>
        </form>

        <?php if (!empty($surfaces)): ?>
            <div class="wpc-surfaces">
                <h2><?php esc_html_e('Available to you', 'ai-agent-for-wpos'); ?></h2>
                <?php foreach ($surfaces as $surface): ?>
                    <a class="wpc-card" href="<?php echo esc_url($surface['url']); ?>">
                        <strong><?php echo esc_html($surface['label']); ?></strong>
                        <span><?php echo esc_html($surface['desc']); ?></span>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <p class="wpc-note">
            <?php esc_html_e('Note: handoff state can also be controlled from the WPOS dashboard. Dashboard-driven changes do not require this password.', 'ai-agent-for-wpos'); ?>
        </p>
    </div>
</div>
