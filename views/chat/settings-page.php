<?php
/**
 * Merged Tabbed Settings Page Template
 *
 * Tabs: License | Integrations | Widget Builder | Analytics
 *
 * @package WPOS\Chat
 */

defined('ABSPATH') || exit;

use WPOS\Chat\Settings;
use WPOS\Chat\Security;
use WPOS\Elementor\PageHelper;

$handoff_mode = Security::isHandoffMode();

// Handoff POST handling (success cases redirect from AdminMenu::renderSettings before output).
// Only error cases reach here since they don't redirect.

// Wrong password on unlock/disable attempt
if (
    $handoff_mode
    && (isset($_POST['wpos_handoff_unlock']) || isset($_POST['wpos_handoff_disable']))
    && wp_verify_nonce($_POST['_wpnonce'] ?? '', 'wpos_handoff_unlock')
) {
    echo '<div class="notice notice-error"><p>' . esc_html__('Incorrect password. Handoff mode remains active.', 'ai-agent-for-wpos') . '</p></div>';
}

// Missing password or agency name on enable attempt. Both are required —
// AdminMenu::renderSettings refuses the POST without them, so a single message
// covering whichever is absent is what the operator needs to see.
if (!$handoff_mode && isset($_POST['wpos_handoff_enable']) && wp_verify_nonce($_POST['_wpnonce'] ?? '', 'wpos_handoff_settings')) {
    $missing_password = empty($_POST['wpos_handoff_new_password']);
    $missing_agency   = trim((string) ($_POST['wpos_handoff_agency_name'] ?? '')) === '';

    if ($missing_password || $missing_agency) {
        if ($missing_password && $missing_agency) {
            $handoff_enable_error = __('An agency name and a password are required to enable handoff mode.', 'ai-agent-for-wpos');
        } elseif ($missing_password) {
            $handoff_enable_error = __('A password is required to enable handoff mode.', 'ai-agent-for-wpos');
        } else {
            $handoff_enable_error = __('An agency name is required to enable handoff mode. It is what the client sees on the lock screen.', 'ai-agent-for-wpos');
        }
        echo '<div class="notice notice-error"><p>' . esc_html($handoff_enable_error) . '</p></div>';
    }
}

// Success notices after redirect
if (isset($_GET['handoff_unlocked'])) {
    echo '<div class="notice notice-success"><p>' . esc_html__('Unlocked for this visit. Reloading or reopening WPOS will ask for the password again. Handoff mode is still on for everyone else.', 'ai-agent-for-wpos') . '</p></div>';
}
if (isset($_GET['handoff_disabled'])) {
    echo '<div class="notice notice-success"><p>' . esc_html__('Handoff mode has been disabled. Full access restored.', 'ai-agent-for-wpos') . '</p></div>';
}
if (isset($_GET['handoff_enabled'])) {
    echo '<div class="notice notice-success"><p>' . esc_html__('Handoff mode is now active. AI features are hidden from clients.', 'ai-agent-for-wpos') . '</p></div>';
}

// When handoff mode is ON, show only the unlock form
if ($handoff_mode):
    $agency_name = get_option('wpos_handoff_agency_name', '');
?>
<div class="wrap wpos-settings">
    <h1>
        <span class="wpos-icon"><svg width="28" height="28" viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M7.5 2.917V1.667M4.217 4.217L3.333 3.333M4.217 10.833L3.333 11.717M10.833 4.217L11.717 3.333M2.917 7.5H1.667M13.22 13.491L11.143 17.347C10.906 17.788 10.788 18.008 10.645 18.064C10.521 18.112 10.381 18.099 10.269 18.027C10.14 17.945 10.067 17.706 9.919 17.228L7.037 7.871C6.917 7.48 6.857 7.285 6.905 7.153C6.947 7.038 7.038 6.948 7.153 6.905C7.284 6.857 7.48 6.917 7.87 7.038L17.227 9.92C17.705 10.067 17.944 10.141 18.027 10.27C18.098 10.382 18.112 10.521 18.063 10.645C18.008 10.788 17.787 10.907 17.347 11.144L13.491 13.22C13.425 13.256 13.393 13.273 13.364 13.296C13.338 13.316 13.315 13.339 13.295 13.364C13.273 13.393 13.255 13.426 13.22 13.491Z" stroke="currentColor" stroke-width="1.67" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
        <?php esc_html_e('WPOS Settings', 'ai-agent-for-wpos'); ?>
    </h1>

    <div class="wpos-settings-container">
        <div class="wpos-settings-main">
            <div class="wpos-handoff-lock">
                <div class="wpos-lock-icon">
                    <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                </div>
                <h2><?php esc_html_e('Handoff Mode Active', 'ai-agent-for-wpos'); ?></h2>
                <?php if ($agency_name): ?>
                    <p>
                        <?php printf(
                            /* translators: %s: agency name */
                            esc_html__('This site is managed by %s. AI features are currently locked.', 'ai-agent-for-wpos'),
                            '<strong>' . esc_html($agency_name) . '</strong>'
                        ); ?>
                    </p>
                <?php else: ?>
                    <p>
                        <?php esc_html_e('AI features are currently locked. Enter the handoff password to restore full access.', 'ai-agent-for-wpos'); ?>
                    </p>
                <?php endif; ?>

                <form method="post">
                    <?php wp_nonce_field('wpos_handoff_unlock'); ?>
                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row"><?php esc_html_e('Password', 'ai-agent-for-wpos'); ?></th>
                            <td>
                                <input type="password" name="wpos_handoff_unlock_password" class="regular-text" required autocomplete="off" />
                            </td>
                        </tr>
                    </table>
                    <p class="submit">
                        <?php // Mirrors views/chat/handoff-unlock.php: unlock for this admin, or lift the handover entirely. ?>
                        <?php submit_button(__('Go', 'ai-agent-for-wpos'), 'primary', 'wpos_handoff_unlock', false); ?>
                        &nbsp;
                        <?php submit_button(__('Disable Handoff Mode', 'ai-agent-for-wpos'), 'secondary', 'wpos_handoff_disable', false); ?>
                    </p>
                </form>
            </div>
        </div>
    </div>
</div>
<?php
    return; // Stop rendering - no tabs, no sidebar
endif;

// Normal mode - show full settings with tabs
$current_tab = isset($_GET['tab']) ? sanitize_key($_GET['tab']) : 'license';
$tabs = [
    'license'        => __('License', 'ai-agent-for-wpos'),
    'integrations'   => __('Integrations', 'ai-agent-for-wpos'),
    'widget-builder' => __('Widget Builder', 'ai-agent-for-wpos'),
    'analytics'      => __('Analytics', 'ai-agent-for-wpos'),
    'handoff'        => __('Handoff', 'ai-agent-for-wpos'),
];
?>

<div class="wrap wpos-settings">
    <h1>
        <span class="wpos-icon"><svg width="28" height="28" viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M7.5 2.917V1.667M4.217 4.217L3.333 3.333M4.217 10.833L3.333 11.717M10.833 4.217L11.717 3.333M2.917 7.5H1.667M13.22 13.491L11.143 17.347C10.906 17.788 10.788 18.008 10.645 18.064C10.521 18.112 10.381 18.099 10.269 18.027C10.14 17.945 10.067 17.706 9.919 17.228L7.037 7.871C6.917 7.48 6.857 7.285 6.905 7.153C6.947 7.038 7.038 6.948 7.153 6.905C7.284 6.857 7.48 6.917 7.87 7.038L17.227 9.92C17.705 10.067 17.944 10.141 18.027 10.27C18.098 10.382 18.112 10.521 18.063 10.645C18.008 10.788 17.787 10.907 17.347 11.144L13.491 13.22C13.425 13.256 13.393 13.273 13.364 13.296C13.338 13.316 13.315 13.339 13.295 13.364C13.273 13.393 13.255 13.426 13.22 13.491Z" stroke="currentColor" stroke-width="1.67" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
        <?php esc_html_e('WPOS Settings', 'ai-agent-for-wpos'); ?>
    </h1>

    <?php settings_errors('wpos_settings'); ?>

    <!-- Tab Navigation -->
    <nav class="nav-tab-wrapper">
        <?php foreach ($tabs as $tab_key => $tab_label): ?>
            <a href="<?php echo esc_url(admin_url('admin.php?page=wpos-settings&tab=' . $tab_key)); ?>"
               class="nav-tab <?php echo $current_tab === $tab_key ? 'nav-tab-active' : ''; ?>">
                <?php echo esc_html($tab_label); ?>
            </a>
        <?php endforeach; ?>
    </nav>

    <div class="wpos-settings-container">
        <div class="wpos-settings-main">

            <?php if ($current_tab === 'license'): ?>
                <!-- LICENSE TAB -->
                <form method="post" action="options.php">
                    <?php settings_fields(Settings::OPTION_GROUP); ?>

                    <h2><?php esc_html_e('License', 'ai-agent-for-wpos'); ?></h2>
                    <p><?php esc_html_e('Enter your WPOS license key to activate WPOS Chat.', 'ai-agent-for-wpos'); ?></p>
                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row"><?php esc_html_e('License Key', 'ai-agent-for-wpos'); ?></th>
                            <td><?php Settings::renderLicenseKeyField(); ?></td>
                        </tr>
                    </table>

                    <h2><?php esc_html_e('General Settings', 'ai-agent-for-wpos'); ?></h2>
                    <p><?php esc_html_e('Configure WPOS Chat settings.', 'ai-agent-for-wpos'); ?></p>
                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row"><?php esc_html_e('Enable WPOS Chat', 'ai-agent-for-wpos'); ?></th>
                            <td><?php Settings::renderEnabledField(); ?></td>
                        </tr>
                        <?php if (defined('WP_DEBUG') && WP_DEBUG): ?>
                        <tr>
                            <th scope="row"><?php esc_html_e('API URL (Dev)', 'ai-agent-for-wpos'); ?></th>
                            <td><?php Settings::renderApiUrlField(); ?></td>
                        </tr>
                        <?php endif; ?>
                    </table>

                    <?php submit_button(__('Save Settings', 'ai-agent-for-wpos')); ?>
                </form>

            <?php elseif ($current_tab === 'integrations'): ?>
                <!-- INTEGRATIONS TAB -->
                <form method="post" action="options.php">
                    <?php settings_fields(Settings::OPTION_GROUP); ?>

                    <h2><?php esc_html_e('Integrations', 'ai-agent-for-wpos'); ?></h2>
                    <p><?php esc_html_e('Connect external services to enhance WPOS capabilities.', 'ai-agent-for-wpos'); ?></p>
                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row"><?php esc_html_e('Figma API Key', 'ai-agent-for-wpos'); ?></th>
                            <td><?php Settings::renderFigmaApiKeyField(); ?></td>
                        </tr>
                        <tr>
                            <th scope="row"><?php esc_html_e('WooCommerce Consumer Key', 'ai-agent-for-wpos'); ?></th>
                            <td><?php Settings::renderWooConsumerKeyField(); ?></td>
                        </tr>
                        <tr>
                            <th scope="row"><?php esc_html_e('WooCommerce Consumer Secret', 'ai-agent-for-wpos'); ?></th>
                            <td><?php Settings::renderWooConsumerSecretField(); ?></td>
                        </tr>
                        <tr>
                            <th scope="row"><?php esc_html_e('Google Workspace', 'ai-agent-for-wpos'); ?></th>
                            <td><?php Settings::renderGoogleWorkspaceField(); ?></td>
                        </tr>
                    </table>

                    <?php submit_button(__('Save Settings', 'ai-agent-for-wpos')); ?>
                </form>

            <?php elseif ($current_tab === 'widget-builder'): ?>
                <!-- WIDGET BUILDER TAB -->
                <?php
                $preview_page_id = PageHelper::getPreviewPageId();
                $elementor_pages = PageHelper::getElementorPages();
                ?>
                <h2><?php esc_html_e('Widget Preview Page', 'ai-agent-for-wpos'); ?></h2>
                <p><?php esc_html_e('When set, new widgets will be automatically added to this Elementor page in a full-width container with zero margins and padding.', 'ai-agent-for-wpos'); ?></p>

                <form method="post">
                    <?php wp_nonce_field('ewb_preview_settings'); ?>

                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row"><?php esc_html_e('Preview Page', 'ai-agent-for-wpos'); ?></th>
                            <td>
                                <?php if (!empty($elementor_pages)): ?>
                                    <select name="ewb_preview_page_id">
                                        <option value=""><?php esc_html_e('-- Select a page --', 'ai-agent-for-wpos'); ?></option>
                                        <?php foreach ($elementor_pages as $id => $title): ?>
                                            <option value="<?php echo esc_attr($id); ?>" <?php selected($preview_page_id, $id); ?>>
                                                <?php echo esc_html($title); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                <?php else: ?>
                                    <p class="description"><?php esc_html_e('No Elementor pages found. Create a page with Elementor first.', 'ai-agent-for-wpos'); ?></p>
                                    <label><?php esc_html_e('Or enter a Page ID manually:', 'ai-agent-for-wpos'); ?></label><br>
                                    <input type="number" name="ewb_preview_page_id" value="<?php echo esc_attr($preview_page_id ?: ''); ?>"
                                           placeholder="<?php esc_attr_e('Page ID', 'ai-agent-for-wpos'); ?>">
                                <?php endif; ?>
                            </td>
                        </tr>
                    </table>

                    <p>
                        <button type="submit" name="ewb_save_preview_page" class="button button-primary">
                            <?php esc_html_e('Save Preview Page', 'ai-agent-for-wpos'); ?>
                        </button>
                        <?php if ($preview_page_id): ?>
                            <button type="submit" name="ewb_clear_preview_page" class="button" style="margin-left:10px;">
                                <?php esc_html_e('Clear', 'ai-agent-for-wpos'); ?>
                            </button>
                        <?php endif; ?>
                    </p>
                </form>

                <?php if ($preview_page_id): ?>
                    <div class="wpos-preview-active">
                        <strong><?php esc_html_e('Active Preview Page:', 'ai-agent-for-wpos'); ?></strong>
                        <p>
                            <?php
                            $page_title = get_the_title($preview_page_id);
                            $edit_url = admin_url('post.php?post=' . $preview_page_id . '&action=elementor');
                            $view_url = get_permalink($preview_page_id);
                            ?>
                            <a href="<?php echo esc_url($edit_url); ?>" target="_blank">
                                <?php echo esc_html($page_title); ?> (#<?php echo esc_html($preview_page_id); ?>)
                            </a>
                            |
                            <a href="<?php echo esc_url($view_url); ?>" target="_blank"><?php esc_html_e('View Page', 'ai-agent-for-wpos'); ?></a>
                        </p>
                    </div>
                <?php endif; ?>

                <div class="wpos-how-it-works">
                    <h3><?php esc_html_e('How It Works', 'ai-agent-for-wpos'); ?></h3>
                    <ul>
                        <li><?php esc_html_e('When you create a new widget (via MCP/AI), it gets added to this page automatically.', 'ai-agent-for-wpos'); ?></li>
                        <li><?php esc_html_e('Each widget is placed in its own full-width container with 0 margin/padding.', 'ai-agent-for-wpos'); ?></li>
                        <li><?php esc_html_e('You can view the page to see your widgets render in real-time.', 'ai-agent-for-wpos'); ?></li>
                        <li><?php esc_html_e('Widgets are added sequentially at the bottom of the page.', 'ai-agent-for-wpos'); ?></li>
                    </ul>
                </div>

            <?php elseif ($current_tab === 'analytics'): ?>
                <!-- ANALYTICS TAB -->
                <form method="post" action="options.php">
                    <?php settings_fields(Settings::OPTION_GROUP); ?>

                    <h2><?php esc_html_e('Analytics & Telemetry', 'ai-agent-for-wpos'); ?></h2>
                    <p><?php esc_html_e('Optional. Nothing is shared unless you switch this on.', 'ai-agent-for-wpos'); ?></p>
                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row"><?php esc_html_e('Share Usage Data', 'ai-agent-for-wpos'); ?></th>
                            <td><?php Settings::renderAnalyticsEnabledField(); ?></td>
                        </tr>
                        <tr>
                            <th scope="row"><?php esc_html_e('Data on uninstall', 'ai-agent-for-wpos'); ?></th>
                            <td><?php Settings::renderRemoveDataField(); ?></td>
                        </tr>
                    </table>

                    <?php submit_button(__('Save Settings', 'ai-agent-for-wpos')); ?>
                </form>

            <?php elseif ($current_tab === 'handoff'): ?>
                <!-- HANDOFF TAB -->
                <h2><?php esc_html_e('Handoff Mode', 'ai-agent-for-wpos'); ?></h2>
                <p><?php esc_html_e('Hide AI features when handing off a site to clients. The client will see WPOS as a widget/snippet manager without access to the AI chat system.', 'ai-agent-for-wpos'); ?></p>

                <div class="wpos-info-box">
                    <strong><?php esc_html_e('What happens when handoff mode is enabled:', 'ai-agent-for-wpos'); ?></strong>
                    <ul>
                        <li><?php esc_html_e('AI Chat menu and page are hidden', 'ai-agent-for-wpos'); ?></li>
                        <li><?php esc_html_e('"Add New" widget creation is disabled', 'ai-agent-for-wpos'); ?></li>
                        <li><?php esc_html_e('Settings page shows only a password unlock form', 'ai-agent-for-wpos'); ?></li>
                        <li><?php esc_html_e('Menu label changes from "WPOS AI" to "WPOS"', 'ai-agent-for-wpos'); ?></li>
                        <li><?php esc_html_e('Chat REST API endpoints return 403', 'ai-agent-for-wpos'); ?></li>
                        <li><?php esc_html_e('Frontend widget/snippet rendering is completely unaffected', 'ai-agent-for-wpos'); ?></li>
                        <li><?php esc_html_e('All existing settings, license data, and content are preserved', 'ai-agent-for-wpos'); ?></li>
                    </ul>
                </div>

                <form method="post">
                    <?php wp_nonce_field('wpos_handoff_settings'); ?>

                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row"><?php esc_html_e('Handoff Password', 'ai-agent-for-wpos'); ?></th>
                            <td>
                                <input type="password" name="wpos_handoff_new_password" class="regular-text" autocomplete="new-password" required
                                    placeholder="<?php esc_attr_e('Set a password to unlock later...', 'ai-agent-for-wpos'); ?>" />
                                <p class="description"><?php esc_html_e('Required. You will need this password to disable handoff mode and restore AI features.', 'ai-agent-for-wpos'); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php esc_html_e('Show Widgets', 'ai-agent-for-wpos'); ?></th>
                            <td>
                                <label>
                                    <input type="checkbox" name="wpos_handoff_show_widgets" value="1"
                                        <?php checked(get_option('wpos_handoff_show_widgets', true)); ?> />
                                    <?php esc_html_e('Show Widgets submenu in handoff mode', 'ai-agent-for-wpos'); ?>
                                </label>
                                <p class="description"><?php esc_html_e('Allow clients to view existing widgets (read-only, no AI creation).', 'ai-agent-for-wpos'); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php esc_html_e('Show Snippets', 'ai-agent-for-wpos'); ?></th>
                            <td>
                                <label>
                                    <input type="checkbox" name="wpos_handoff_show_snippets" value="1"
                                        <?php checked(get_option('wpos_handoff_show_snippets', true)); ?> />
                                    <?php esc_html_e('Show Snippets submenu in handoff mode', 'ai-agent-for-wpos'); ?>
                                </label>
                                <p class="description"><?php esc_html_e('Allow clients to view and manage code snippets.', 'ai-agent-for-wpos'); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php esc_html_e('Show Chat', 'ai-agent-for-wpos'); ?></th>
                            <td>
                                <label>
                                    <input type="checkbox" name="wpos_handoff_show_chat" value="1"
                                        <?php checked(get_option('wpos_handoff_show_chat', false)); ?> />
                                    <?php esc_html_e('Show Chat submenu in handoff mode', 'ai-agent-for-wpos'); ?>
                                </label>
                                <p class="description"><?php esc_html_e('Off by default. Leaves the AI chat available to clients. Only enable it if they are meant to have it.', 'ai-agent-for-wpos'); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php esc_html_e('Agency Name', 'ai-agent-for-wpos'); ?></th>
                            <td>
                                <input type="text" name="wpos_handoff_agency_name" class="regular-text" required
                                    value="<?php echo esc_attr(get_option('wpos_handoff_agency_name', '')); ?>"
                                    placeholder="<?php esc_attr_e('e.g. Acme Web Agency', 'ai-agent-for-wpos'); ?>" />
                                <p class="description"><?php esc_html_e('Required. Shown on the unlock screen so clients know who manages the site.', 'ai-agent-for-wpos'); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php esc_html_e('Logo URL', 'ai-agent-for-wpos'); ?></th>
                            <td>
                                <input type="url" name="wpos_handoff_logo_url" class="regular-text"
                                    value="<?php echo esc_attr(get_option('wpos_handoff_logo_url', '')); ?>"
                                    placeholder="https://example.com/logo.svg" />
                                <p class="description"><?php esc_html_e('Optional. Replaces the WPOS mark in the admin sidebar and on the unlock screen. Must be an http(s) URL.', 'ai-agent-for-wpos'); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php esc_html_e('Primary Color', 'ai-agent-for-wpos'); ?></th>
                            <td>
                                <input type="text" name="wpos_handoff_primary_color" class="regular-text"
                                    value="<?php echo esc_attr(get_option('wpos_handoff_primary_color', '')); ?>"
                                    pattern="^#([A-Fa-f0-9]{3}|[A-Fa-f0-9]{6})$"
                                    placeholder="#2271b1" />
                                <p class="description"><?php esc_html_e('Optional. Hex only (e.g. #2271b1). Themes the chat accent colour. Anything else is ignored.', 'ai-agent-for-wpos'); ?></p>
                            </td>
                        </tr>
                    </table>

                    <?php submit_button(__('Enable Handoff Mode', 'ai-agent-for-wpos'), 'primary', 'wpos_handoff_enable'); ?>
                </form>

            <?php endif; ?>

        </div>

        <div class="wpos-settings-sidebar">
            <!-- Integration Status Card -->
            <div class="wpos-card wpos-card-integrations">
                <h3>
                    <span>
                        <span class="wpos-icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg></span>
                        <?php esc_html_e('Integration Status', 'ai-agent-for-wpos'); ?>
                    </span>
                    <button type="button" id="wpos-refresh-status" class="button-link" title="<?php esc_attr_e('Refresh', 'ai-agent-for-wpos'); ?>">
                        <span class="wpos-icon" id="wpos-refresh-icon"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="23 4 23 10 17 10"/><polyline points="1 20 1 14 7 14"/><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"/></svg></span>
                    </button>
                </h3>
                <div id="wpos-integration-status">
                    <table class="wpos-status-table">
                        <tr>
                            <td><?php esc_html_e('License', 'ai-agent-for-wpos'); ?></td>
                            <td id="status-license">
                                <span class="wpos-status-loading">
                                    <span class="spinner is-active"></span>
                                </span>
                            </td>
                        </tr>
                        <tr>
                            <td><?php esc_html_e('Plan', 'ai-agent-for-wpos'); ?></td>
                            <td id="status-plan">
                                <span class="wpos-status-loading">&mdash;</span>
                            </td>
                        </tr>
                        <tr>
                            <td><?php esc_html_e('Credits', 'ai-agent-for-wpos'); ?></td>
                            <td id="status-credits">
                                <span class="wpos-status-loading">&mdash;</span>
                            </td>
                        </tr>
                        <tr>
                            <td><?php esc_html_e('Backend API', 'ai-agent-for-wpos'); ?></td>
                            <td id="status-backend">
                                <span class="wpos-status-loading">
                                    <span class="spinner is-active"></span>
                                </span>
                            </td>
                        </tr>
                        <tr>
                            <td><?php esc_html_e('MCP Servers', 'ai-agent-for-wpos'); ?></td>
                            <td id="status-mcp">
                                <?php
                                $mcpKey = Security::getMcpApiKey();
                                $siteId = get_option('wpos_site_id', '');
                                if (!empty($mcpKey) && !empty($siteId)):
                                ?>
                                    <span class="wpos-status-ok">
                                        <span class="wpos-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg></span>
                                        <?php esc_html_e('Configured', 'ai-agent-for-wpos'); ?>
                                    </span>
                                <?php else: ?>
                                    <span class="wpos-status-warning">
                                        <span class="wpos-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg></span>
                                        <?php esc_html_e('Not configured', 'ai-agent-for-wpos'); ?>
                                    </span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <tr>
                            <td><?php esc_html_e('Figma', 'ai-agent-for-wpos'); ?></td>
                            <td id="status-figma">
                                <?php
                                $figmaKey = Security::getFigmaApiKey();
                                if (!empty($figmaKey)):
                                ?>
                                    <span class="wpos-status-ok">
                                        <span class="wpos-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg></span>
                                        <?php esc_html_e('Configured', 'ai-agent-for-wpos'); ?>
                                    </span>
                                    <button type="button" id="wpos-test-figma" class="button-link" title="<?php esc_attr_e('Test Connection', 'ai-agent-for-wpos'); ?>">
                                        <?php esc_html_e('Test', 'ai-agent-for-wpos'); ?>
                                    </button>
                                <?php else: ?>
                                    <span class="wpos-status-inactive">
                                        <span class="wpos-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="8" y1="12" x2="16" y2="12"/></svg></span>
                                        <?php esc_html_e('Not configured', 'ai-agent-for-wpos'); ?>
                                    </span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <tr>
                            <td><?php esc_html_e('WooCommerce', 'ai-agent-for-wpos'); ?></td>
                            <td id="status-woocommerce">
                                <?php
                                $wooKey = Security::getWooConsumerKey();
                                $wooSecret = Security::getWooConsumerSecret();
                                if (!empty($wooKey) && !empty($wooSecret)):
                                ?>
                                    <span class="wpos-status-ok">
                                        <span class="wpos-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg></span>
                                        <?php esc_html_e('Configured', 'ai-agent-for-wpos'); ?>
                                    </span>
                                    <button type="button" id="wpos-test-woo" class="button-link" title="<?php esc_attr_e('Test Connection', 'ai-agent-for-wpos'); ?>">
                                        <?php esc_html_e('Test', 'ai-agent-for-wpos'); ?>
                                    </button>
                                <?php else: ?>
                                    <span class="wpos-status-inactive">
                                        <span class="wpos-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="8" y1="12" x2="16" y2="12"/></svg></span>
                                        <?php esc_html_e('Not configured', 'ai-agent-for-wpos'); ?>
                                    </span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <tr>
                            <td><?php esc_html_e('Google Workspace', 'ai-agent-for-wpos'); ?></td>
                            <td id="status-google-workspace">
                                <span class="spinner is-active" style="float:none;margin:0;"></span>
                            </td>
                        </tr>
                    </table>
                </div>
            </div>

            <div class="wpos-card wpos-card-status">
                <h3>
                    <span class="wpos-icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="4" width="16" height="16" rx="2" ry="2"/><rect x="9" y="9" width="6" height="6"/><line x1="9" y1="1" x2="9" y2="4"/><line x1="15" y1="1" x2="15" y2="4"/><line x1="9" y1="20" x2="9" y2="23"/><line x1="15" y1="20" x2="15" y2="23"/><line x1="20" y1="9" x2="23" y2="9"/><line x1="20" y1="14" x2="23" y2="14"/><line x1="1" y1="9" x2="4" y2="9"/><line x1="1" y1="14" x2="4" y2="14"/></svg></span>
                    <?php esc_html_e('Plugin Status', 'ai-agent-for-wpos'); ?>
                </h3>
                <table class="wpos-status-table">
                    <tr>
                        <td><?php esc_html_e('Version', 'ai-agent-for-wpos'); ?></td>
                        <td><code><?php echo esc_html(WPOS_VERSION); ?></code></td>
                    </tr>
                    <tr>
                        <td><?php esc_html_e('PHP Version', 'ai-agent-for-wpos'); ?></td>
                        <td><code><?php echo esc_html(PHP_VERSION); ?></code></td>
                    </tr>
                    <tr>
                        <td><?php esc_html_e('WordPress Version', 'ai-agent-for-wpos'); ?></td>
                        <td><code><?php echo esc_html(get_bloginfo('version')); ?></code></td>
                    </tr>
                    <tr>
                        <td><?php esc_html_e('SSL', 'ai-agent-for-wpos'); ?></td>
                        <td>
                            <?php if (is_ssl()): ?>
                                <span class="wpos-status-ok">
                                    <span class="wpos-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg></span>
                                    <?php esc_html_e('Enabled', 'ai-agent-for-wpos'); ?>
                                </span>
                            <?php else: ?>
                                <span class="wpos-status-warning">
                                    <span class="wpos-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg></span>
                                    <?php esc_html_e('Not enabled', 'ai-agent-for-wpos'); ?>
                                </span>
                            <?php endif; ?>
                        </td>
                    </tr>
                </table>
            </div>

            <div class="wpos-card">
                <h3>
                    <span class="wpos-icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg></span>
                    <?php esc_html_e('Getting Started', 'ai-agent-for-wpos'); ?>
                </h3>
                <ol>
                    <li><?php esc_html_e('Enter your license key', 'ai-agent-for-wpos'); ?></li>
                    <li><?php esc_html_e('Click "Validate" to verify your license', 'ai-agent-for-wpos'); ?></li>
                    <li><?php esc_html_e('Save settings', 'ai-agent-for-wpos'); ?></li>
                    <li><?php esc_html_e('Go to Chat to start using WPOS AI', 'ai-agent-for-wpos'); ?></li>
                </ol>
            </div>

            <div class="wpos-card">
                <h3>
                    <span class="wpos-icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><circle cx="12" cy="12" r="4"/><line x1="4.93" y1="4.93" x2="9.17" y2="9.17"/><line x1="14.83" y1="14.83" x2="19.07" y2="19.07"/><line x1="14.83" y1="9.17" x2="19.07" y2="4.93"/><line x1="14.83" y1="9.17" x2="18.36" y2="5.64"/><line x1="4.93" y1="19.07" x2="9.17" y2="14.83"/></svg></span>
                    <?php esc_html_e('Need Help?', 'ai-agent-for-wpos'); ?>
                </h3>
                <p><?php esc_html_e('Visit our documentation or contact support:', 'ai-agent-for-wpos'); ?></p>
                <ul>
                    <li>
                        <a href="https://docs.wpos.ai" target="_blank" rel="noopener">
                            <span class="wpos-icon"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/></svg></span>
                            <?php esc_html_e('Documentation', 'ai-agent-for-wpos'); ?>
                        </a>
                    </li>
                    <li>
                        <a href="https://app.wpos.ai/dashboard/support" target="_blank" rel="noopener">
                            <span class="wpos-icon"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg></span>
                            <?php esc_html_e('Contact Support', 'ai-agent-for-wpos'); ?>
                        </a>
                    </li>
                </ul>
            </div>
        </div>
    </div>
</div>

<script>
(function($) {
    'use strict';

    // SVG icon templates for dynamic JS insertion
    var icons = {
        checkCircle: '<span class="wpos-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg></span>',
        alertTriangle: '<span class="wpos-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg></span>',
        minusCircle: '<span class="wpos-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="8" y1="12" x2="16" y2="12"/></svg></span>',
        xCircle: '<span class="wpos-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg></span>',
        google: '<svg width="18" height="18" viewBox="0 0 18 18"><path fill="#4285F4" d="M16.51 8H8.98v3h4.3c-.18 1-.74 1.48-1.6 2.04v2.01h2.6a7.8 7.8 0 0 0 2.38-5.88c0-.57-.05-.66-.15-1.18z"/><path fill="#34A853" d="M8.98 17c2.16 0 3.97-.72 5.3-1.94l-2.6-2.01c-.72.47-1.63.77-2.7.77-2.08 0-3.84-1.4-4.47-3.29H1.83v2.07A8 8 0 0 0 8.98 17z"/><path fill="#FBBC05" d="M4.51 10.53a4.8 4.8 0 0 1 0-3.07V5.39H1.83a8 8 0 0 0 0 7.22l2.68-2.08z"/><path fill="#EA4335" d="M8.98 3.58c1.16 0 2.2.4 3.02 1.19l2.27-2.27A8 8 0 0 0 1.83 5.39L4.5 7.46c.64-1.9 2.4-3.88 4.48-3.88z"/></svg>'
    };

    $(document).ready(function() {
        // Fetch integration status on page load
        fetchIntegrationStatus();

        // Refresh button
        $('#wpos-refresh-status').on('click', function() {
            var $icon = $('#wpos-refresh-icon');
            $icon.addClass('spinning');
            fetchIntegrationStatus().always(function() {
                $icon.removeClass('spinning');
            });
        });

        // Test Figma button
        $('#wpos-test-figma').on('click', function() {
            var $cell = $('#status-figma');

            $cell.html('<span class="spinner is-active"></span> Testing...');

            var figmaKey = $('#wpos_figma_api_key').val();
            if (!figmaKey) {
                figmaKey = '__stored__';
            }

            $.ajax({
                url: wposAdmin.restUrl + '<?php echo esc_js(\WPOS\Core\LegacyProtocol::NS_V1); ?>/validate-figma-key',
                method: 'POST',
                headers: {
                    'X-WP-Nonce': wposAdmin.nonce
                },
                data: JSON.stringify({ api_key: figmaKey }),
                contentType: 'application/json'
            }).done(function(response) {
                if (response.valid) {
                    var $status = $('<span class="wpos-status-ok">').html(icons.checkCircle + ' Connected');
                    var $result = $status;
                    if (response.user && response.user.email) {
                        var $email = $('<small>').text(' (' + response.user.email + ')');
                        $result = $('<span>').append($status).append($email);
                    }
                    $cell.empty().append($result);
                } else {
                    var $err = $('<span class="wpos-status-error">').html(icons.xCircle + ' ');
                    $err.append($('<span>').text(response.message || 'Invalid'));
                    $cell.empty().append($err);
                }
            }).fail(function() {
                var $err = $('<span class="wpos-status-error">').html(icons.xCircle + ' Test failed');
                $cell.empty().append($err);
            });
        });

        // Google Workspace: Check status and render Connect/Disconnect
        function checkGoogleStatus() {
            $.ajax({
                url: wposAdmin.restUrl + '<?php echo esc_js(\WPOS\Core\LegacyProtocol::NS_V1); ?>/google-status',
                method: 'GET',
                headers: { 'X-WP-Nonce': wposAdmin.nonce }
            }).done(function(response) {
                var $field = $('#wpos-google-status');
                var $sidebar = $('#status-google-workspace');

                if (response.connected) {
                    $field.html(
                        '<span class="wpos-status valid">' +
                        icons.checkCircle + ' ' +
                        '<?php echo esc_js(__('Connected', 'ai-agent-for-wpos')); ?>' +
                        '</span> ' +
                        '<button type="button" id="wpos-google-disconnect" class="button button-link-delete">' +
                        '<?php echo esc_js(__('Disconnect', 'ai-agent-for-wpos')); ?>' +
                        '</button>'
                    );
                    $sidebar.html(
                        '<span class="wpos-status-ok">' +
                        icons.checkCircle + ' ' +
                        '<?php echo esc_js(__('Connected', 'ai-agent-for-wpos')); ?>' +
                        '</span>'
                    );
                } else {
                    $field.html(
                        '<button type="button" id="wpos-google-connect" class="wpos-google-btn">' +
                        icons.google + ' ' +
                        '<?php echo esc_js(__('Connect Google Workspace', 'ai-agent-for-wpos')); ?>' +
                        '</button>'
                    );
                    $sidebar.html(
                        '<span class="wpos-status-inactive">' +
                        icons.minusCircle + ' ' +
                        '<?php echo esc_js(__('Not connected', 'ai-agent-for-wpos')); ?>' +
                        '</span>'
                    );
                }
            }).fail(function() {
                $('#wpos-google-status').html(
                    '<button type="button" id="wpos-google-connect" class="wpos-google-btn">' +
                    icons.google + ' ' +
                    '<?php echo esc_js(__('Connect Google Workspace', 'ai-agent-for-wpos')); ?>' +
                    '</button>'
                );
                $('#status-google-workspace').html(
                    '<span class="wpos-status-inactive">' +
                    icons.minusCircle + ' ' +
                    '<?php echo esc_js(__('Not connected', 'ai-agent-for-wpos')); ?>' +
                    '</span>'
                );
            });
        }

        checkGoogleStatus();

        // Google Connect button (delegated since dynamically inserted)
        $(document).on('click', '#wpos-google-connect', function() {
            var $btn = $(this);
            $btn.prop('disabled', true).text('<?php echo esc_js(__('Opening...', 'ai-agent-for-wpos')); ?>');

            $.ajax({
                url: wposAdmin.restUrl + '<?php echo esc_js(\WPOS\Core\LegacyProtocol::NS_V1); ?>/google-auth-url',
                method: 'GET',
                headers: { 'X-WP-Nonce': wposAdmin.nonce }
            }).done(function(response) {
                if (response.authUrl) {
                    var popup = window.open(response.authUrl, 'google-oauth', 'width=600,height=700,scrollbars=yes');

                    // Listen for success message from popup
                    window.addEventListener('message', function onMessage(event) {
                        try {
                            var data = typeof event.data === 'string' ? JSON.parse(event.data) : event.data;
                            if (data.type === 'google-oauth-success') {
                                window.removeEventListener('message', onMessage);
                                checkGoogleStatus();
                            } else if (data.type === 'google-oauth-error') {
                                window.removeEventListener('message', onMessage);
                                $btn.prop('disabled', false).text('<?php echo esc_js(__('Connect Google Workspace', 'ai-agent-for-wpos')); ?>');
                                alert(data.error || '<?php echo esc_js(__('Google authorization failed.', 'ai-agent-for-wpos')); ?>');
                            }
                        } catch (e) {}
                    });

                    // Also check if popup was closed without completing
                    var pollTimer = setInterval(function() {
                        if (popup && popup.closed) {
                            clearInterval(pollTimer);
                            setTimeout(function() { checkGoogleStatus(); }, 1000);
                        }
                    }, 1000);
                } else {
                    $btn.prop('disabled', false).text('<?php echo esc_js(__('Connect Google Workspace', 'ai-agent-for-wpos')); ?>');
                    alert(response.error || '<?php echo esc_js(__('Failed to get authorization URL.', 'ai-agent-for-wpos')); ?>');
                }
            }).fail(function() {
                $btn.prop('disabled', false).text('<?php echo esc_js(__('Connect Google Workspace', 'ai-agent-for-wpos')); ?>');
                alert('<?php echo esc_js(__('Failed to connect to server.', 'ai-agent-for-wpos')); ?>');
            });
        });

        // Google Disconnect button (delegated since dynamically inserted)
        $(document).on('click', '#wpos-google-disconnect', function() {
            if (!confirm('<?php echo esc_js(__('Disconnect Google Workspace? You will need to reconnect to use Google services in chat.', 'ai-agent-for-wpos')); ?>')) {
                return;
            }

            var $btn = $(this);
            $btn.prop('disabled', true).text('<?php echo esc_js(__('Disconnecting...', 'ai-agent-for-wpos')); ?>');

            $.ajax({
                url: wposAdmin.restUrl + '<?php echo esc_js(\WPOS\Core\LegacyProtocol::NS_V1); ?>/google-disconnect',
                method: 'POST',
                headers: { 'X-WP-Nonce': wposAdmin.nonce },
                contentType: 'application/json'
            }).done(function() {
                checkGoogleStatus();
            }).fail(function() {
                $btn.prop('disabled', false).text('<?php echo esc_js(__('Disconnect', 'ai-agent-for-wpos')); ?>');
                alert('<?php echo esc_js(__('Failed to disconnect.', 'ai-agent-for-wpos')); ?>');
            });
        });

        // Test WooCommerce button
        $('#wpos-test-woo').on('click', function() {
            var $cell = $('#status-woocommerce');

            $cell.html('<span class="spinner is-active"></span> Testing...');

            $.ajax({
                url: wposAdmin.restUrl + '<?php echo esc_js(\WPOS\Core\LegacyProtocol::NS_V1); ?>/validate-woo-keys',
                method: 'POST',
                headers: {
                    'X-WP-Nonce': wposAdmin.nonce
                },
                contentType: 'application/json'
            }).done(function(response) {
                if (response.valid) {
                    var $status = $('<span class="wpos-status-ok">').html(icons.checkCircle + ' Connected');
                    var $result = $status;
                    if (response.store) {
                        var $store = $('<small>').text(' (' + response.store + ')');
                        $result = $('<span>').append($status).append($store);
                    }
                    $cell.empty().append($result);
                } else {
                    var $err = $('<span class="wpos-status-error">').html(icons.xCircle + ' ');
                    $err.append($('<span>').text(response.message || 'Invalid'));
                    if (response.details) {
                        var $details = $('<small style="color:#7f878c;">').text(response.details);
                        $cell.empty().append($err).append($('<br>')).append($details);
                    } else {
                        $cell.empty().append($err);
                    }
                    if (response.debug) {
                        console.log('WooCommerce validation debug:', response.debug);
                    }
                }
            }).fail(function(xhr) {
                var errorMsg = 'Test failed';
                try {
                    var response = JSON.parse(xhr.responseText);
                    if (response.message) {
                        errorMsg = response.message;
                    }
                    if (response.debug) {
                        console.log('WooCommerce validation debug:', response.debug);
                    }
                } catch (e) {}
                var $err = $('<span class="wpos-status-error">').html(icons.xCircle + ' ');
                $err.append($('<span>').text(errorMsg));
                $cell.empty().append($err);
            });
        });
    });

    function fetchIntegrationStatus() {
        return $.when(
            fetchLicenseInfo(),
            fetchBackendStatus()
        );
    }

    function fetchLicenseInfo() {
        return $.ajax({
            url: wposAdmin.restUrl + '<?php echo esc_js(\WPOS\Core\LegacyProtocol::NS_V1); ?>/license-info',
            method: 'GET',
            headers: {
                'X-WP-Nonce': wposAdmin.nonce
            }
        }).done(function(response) {
            if (response.valid) {
                $('#status-license').html(
                    '<span class="wpos-status-ok">' +
                    icons.checkCircle + ' Active' +
                    '</span>'
                );
            } else {
                var $warn = $('<span class="wpos-status-warning">').html(icons.alertTriangle + ' ');
                $warn.append($('<span>').text(response.message || 'Not validated'));
                $('#status-license').empty().append($warn);
            }

            if (response.plan || response.planName) {
                var planName = response.planName || response.plan || 'Free';
                var safePlan = (response.plan || 'free').toLowerCase().replace(/[^a-z0-9_-]/g, '');
                var planClass = 'wpos-plan-' + safePlan;
                var $badge = $('<span>').addClass('wpos-plan-badge').addClass(planClass).text(planName);
                $('#status-plan').empty().append($badge);
            } else {
                $('#status-plan').html('&mdash;');
            }

            if (response.credits) {
                var balance = response.credits.balance || 0;
                var statusClass = balance > 5 ? 'ok' : (balance > 0 ? 'warning' : 'error');
                $('#status-credits').html(
                    '<span class="wpos-status-' + statusClass + '">' +
                    balance + ' remaining' +
                    '</span>'
                );
            } else {
                $('#status-credits').html('&mdash;');
            }
        }).fail(function() {
            $('#status-license').html(
                '<span class="wpos-status-inactive">' +
                icons.minusCircle + ' Unknown' +
                '</span>'
            );
            $('#status-plan').html('&mdash;');
            $('#status-credits').html('&mdash;');
        });
    }

    function fetchBackendStatus() {
        return $.ajax({
            url: wposAdmin.restUrl + '<?php echo esc_js(\WPOS\Core\LegacyProtocol::NS_V1); ?>/backend-health',
            method: 'GET',
            headers: {
                'X-WP-Nonce': wposAdmin.nonce
            },
            timeout: 15000
        }).done(function(response) {
            if (response.healthy) {
                var latencyText = response.latency ? ' (' + response.latency + 'ms)' : '';
                $('#status-backend').html(
                    '<span class="wpos-status-ok">' +
                    icons.checkCircle + ' Connected' + latencyText +
                    '</span>'
                );
            } else {
                var errorMsg = response.message || response.status || 'Error';
                $('#status-backend').html(
                    '<span class="wpos-status-error">' +
                    icons.xCircle + ' ' + errorMsg +
                    '</span>'
                );
            }
        }).fail(function() {
            $('#status-backend').html(
                '<span class="wpos-status-error">' +
                icons.xCircle + ' Unreachable' +
                '</span>'
            );
        });
    }
})(jQuery);
</script>
