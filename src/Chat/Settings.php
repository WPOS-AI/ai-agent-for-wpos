<?php
/**
 * WPOS Settings Class
 *
 * Handles admin settings page and configuration.
 *
 * @package WPOS\Chat
 */

namespace WPOS\Chat;

defined('ABSPATH') || exit;

use WPOS\Core\Edition;

/**
 * Admin settings handler
 */
class Settings {

    /**
     * Settings page slug
     */
    const SETTINGS_PAGE = 'wpos-settings';

    /**
     * Option group
     */
    const OPTION_GROUP = 'wpos_settings';

    /**
     * Initialize admin hooks
     */
    public static function init(): void {
        add_action('admin_init', [self::class, 'registerSettings']);
        add_action('admin_enqueue_scripts', [self::class, 'enqueueAdminAssets']);
        add_filter('plugin_action_links_' . WPOS_BASENAME, [self::class, 'addPluginLinks']);
    }

    /**
     * Register plugin settings
     */
    public static function registerSettings(): void {
        // License key (encrypted) - preserves existing value if empty
        register_setting(self::OPTION_GROUP, 'wpos_license_key', [
            'type' => 'string',
            'sanitize_callback' => Security::createPreservingSanitizeCallback('wpos_license_key'),
            'default' => '',
        ]);

        // MCP API Key - NOT a user-editable setting, managed automatically
        // DO NOT register this as a setting - it gets wiped when form is saved
        // because there's no form field for it. The key is auto-generated
        // in Security::ensureMcpApiKey() and stored directly via update_option().

        // Enable/disable WPOS Chat — preserves value on cross-tab saves
        register_setting(self::OPTION_GROUP, 'wpos_enabled', [
            'type' => 'boolean',
            'sanitize_callback' => Security::createPreservingBooleanCallback('wpos_enabled', true),
            'default' => true,
        ]);

        // API URL (for development/custom backends) — preserves value on cross-tab saves
        register_setting(self::OPTION_GROUP, 'wpos_api_url', [
            'type' => 'string',
            'sanitize_callback' => Security::createPreservingUrlCallback('wpos_api_url'),
            'default' => WPOS_API_URL,
        ]);

        // Figma API Key - preserves existing value if empty
        register_setting(self::OPTION_GROUP, 'wpos_figma_api_key', [
            'type' => 'string',
            'sanitize_callback' => Security::createPreservingSanitizeCallback('wpos_figma_api_key'),
            'default' => '',
        ]);

        // WooCommerce Consumer Key - preserves existing value if empty
        register_setting(self::OPTION_GROUP, 'wpos_woo_consumer_key', [
            'type' => 'string',
            'sanitize_callback' => Security::createPreservingSanitizeCallback('wpos_woo_consumer_key'),
            'default' => '',
        ]);

        // WooCommerce Consumer Secret - preserves existing value if empty
        register_setting(self::OPTION_GROUP, 'wpos_woo_consumer_secret', [
            'type' => 'string',
            'sanitize_callback' => Security::createPreservingSanitizeCallback('wpos_woo_consumer_secret'),
            'default' => '',
        ]);

        // Preferred page builder — controls which tools the AI prioritizes.
        // Plain enum, NOT encrypted: this callback also runs on every
        // update_option() (the React PATCH /settings included), and the old
        // encrypting callback stored ciphertext that every reader then failed
        // to match against 'elementor' — so the choice silently reverted.
        register_setting(self::OPTION_GROUP, 'wpos_preferred_editor', [
            'type' => 'string',
            'sanitize_callback' => function ($value) {
                // Cross-tab save: field absent from POST → preserve existing value
                // Both fallbacks keep the STORED value, '' included: returning
                // getPreferredEditor() here would write the computed default
                // (Elementor when it is active) as if the user had chosen it.
                if ($value === null && !isset($_POST['wpos_preferred_editor'])) {
                    return self::storedPreferredEditor();
                }
                return in_array($value, ['gutenberg', 'elementor'], true) ? $value : self::storedPreferredEditor();
            },
            // '' = never chosen; getPreferredEditor() computes the default.
            'default' => '',
        ]);

        // Analytics opt-in — preserves value on cross-tab saves. A saved value is
        // always kept; an untouched site defaults per edition (see analyticsDefault()).
        register_setting(self::OPTION_GROUP, 'wpos_analytics_enabled', [
            'type' => 'boolean',
            'sanitize_callback' => Security::createPreservingBooleanCallback('wpos_analytics_enabled', self::analyticsDefault()),
            'default' => self::analyticsDefault(),
            'show_in_rest' => true,
        ]);

        // "Remove all WPOS data when the plugin is deleted" (read by uninstall.php). Off = keep data.
        register_setting(self::OPTION_GROUP, 'wpos_remove_data_on_uninstall', [
            'type' => 'boolean',
            'sanitize_callback' => Security::createPreservingBooleanCallback('wpos_remove_data_on_uninstall', false),
            'default' => false,
            'show_in_rest' => false,
        ]);

        // Note: Handoff settings (wpos_handoff_mode, wpos_handoff_password,
        // wpos_handoff_show_widgets, wpos_handoff_show_snippets, wpos_handoff_show_chat,
        // wpos_handoff_agency_name, wpos_handoff_logo_url, wpos_handoff_primary_color)
        // are NOT registered here via register_setting() because they use custom POST handlers
        // in settings-page.php. Registering them in the same option group would cause WordPress
        // to wipe their values when saving other tabs (License, Integrations, Analytics) via options.php.

        // Trigger backend MCP resync when integration keys change via form save
        add_action('update_option_wpos_figma_api_key', [self::class, 'scheduleKeyResync'], 10, 2);
        add_action('update_option_wpos_woo_consumer_key', [self::class, 'scheduleKeyResync'], 10, 2);
        add_action('update_option_wpos_woo_consumer_secret', [self::class, 'scheduleKeyResync'], 10, 2);

        // Settings sections
        add_settings_section(
            'wpos_license_section',
            __('License', 'ai-agent-for-wpos'),
            [self::class, 'renderLicenseSection'],
            self::SETTINGS_PAGE
        );

        add_settings_section(
            'wpos_general_section',
            __('General Settings', 'ai-agent-for-wpos'),
            [self::class, 'renderGeneralSection'],
            self::SETTINGS_PAGE
        );

        add_settings_section(
            'wpos_integrations_section',
            __('Integrations', 'ai-agent-for-wpos'),
            [self::class, 'renderIntegrationsSection'],
            self::SETTINGS_PAGE
        );

        add_settings_section(
            'wpos_analytics_section',
            __('Analytics & Telemetry', 'ai-agent-for-wpos'),
            [self::class, 'renderAnalyticsSection'],
            self::SETTINGS_PAGE
        );

        // Settings fields
        add_settings_field(
            'wpos_license_key',
            __('License Key', 'ai-agent-for-wpos'),
            [self::class, 'renderLicenseKeyField'],
            self::SETTINGS_PAGE,
            'wpos_license_section'
        );

        add_settings_field(
            'wpos_enabled',
            __('Enable WPOS Chat', 'ai-agent-for-wpos'),
            [self::class, 'renderEnabledField'],
            self::SETTINGS_PAGE,
            'wpos_general_section'
        );

        // Only show API URL field in development
        if (defined('WP_DEBUG') && WP_DEBUG) {
            add_settings_field(
                'wpos_api_url',
                __('API URL (Dev)', 'ai-agent-for-wpos'),
                [self::class, 'renderApiUrlField'],
                self::SETTINGS_PAGE,
                'wpos_general_section'
            );
        }

        // Figma API key field
        add_settings_field(
            'wpos_figma_api_key',
            __('Figma API Key', 'ai-agent-for-wpos'),
            [self::class, 'renderFigmaApiKeyField'],
            self::SETTINGS_PAGE,
            'wpos_integrations_section'
        );

        // WooCommerce Consumer Key field
        add_settings_field(
            'wpos_woo_consumer_key',
            __('WooCommerce Consumer Key', 'ai-agent-for-wpos'),
            [self::class, 'renderWooConsumerKeyField'],
            self::SETTINGS_PAGE,
            'wpos_integrations_section'
        );

        // WooCommerce Consumer Secret field
        add_settings_field(
            'wpos_woo_consumer_secret',
            __('WooCommerce Consumer Secret', 'ai-agent-for-wpos'),
            [self::class, 'renderWooConsumerSecretField'],
            self::SETTINGS_PAGE,
            'wpos_integrations_section'
        );

        // Google Workspace field (Connect/Disconnect button, not a text input)
        add_settings_field(
            'wpos_google_workspace',
            __('Google Workspace', 'ai-agent-for-wpos'),
            [self::class, 'renderGoogleWorkspaceField'],
            self::SETTINGS_PAGE,
            'wpos_integrations_section'
        );

        // Preferred page builder field
        add_settings_field(
            'wpos_preferred_editor',
            __('Preferred Page Builder', 'ai-agent-for-wpos'),
            [self::class, 'renderPreferredEditorField'],
            self::SETTINGS_PAGE,
            'wpos_general_section'
        );

        // Analytics enabled field
        add_settings_field(
            'wpos_analytics_enabled',
            __('Share Usage Data', 'ai-agent-for-wpos'),
            [self::class, 'renderAnalyticsEnabledField'],
            self::SETTINGS_PAGE,
            'wpos_analytics_section'
        );

        add_settings_field(
            'wpos_remove_data_on_uninstall',
            __('Data on uninstall', 'ai-agent-for-wpos'),
            [self::class, 'renderRemoveDataField'],
            self::SETTINGS_PAGE,
            'wpos_analytics_section'
        );
    }

    /**
     * Analytics default for a site that never saved the setting: off in the
     * WordPress.org (free) edition, on in the direct (full) edition as before.
     */
    public static function analyticsDefault(): bool {
        return !Edition::isFree();
    }

    /**
     * Whether the admin has opted in to usage analytics (PostHog events and
     * errors, and the activation/deactivation ping in the free edition).
     */
    public static function analyticsEnabled(): bool {
        return (bool) get_option('wpos_analytics_enabled', self::analyticsDefault());
    }

    /**
     * Render the "remove all data on delete" checkbox.
     */
    public static function renderRemoveDataField(): void {
        $enabled = (bool) get_option('wpos_remove_data_on_uninstall', false);
        ?>
        <label for="wpos_remove_data_on_uninstall">
            <input type="hidden" name="wpos_remove_data_on_uninstall" value="0" />
            <input
                type="checkbox"
                id="wpos_remove_data_on_uninstall"
                name="wpos_remove_data_on_uninstall"
                value="1"
                <?php checked($enabled, true); ?>
            />
            <?php esc_html_e('Remove all WPOS data when the plugin is deleted', 'ai-agent-for-wpos'); ?>
        </label>
        <p class="description">
            <?php esc_html_e('Deletes settings, tables, scheduled events, user licence keys, Site Agent leads, WPOS post meta and the WPOS upload folders when you delete the plugin. Off by default: your data is kept.', 'ai-agent-for-wpos'); ?>
        </p>
        <?php
    }

    /**
     * Enqueue admin assets
     */
    public static function enqueueAdminAssets(string $hook): void {
        // Settings page assets - check multiple possible parent menu slugs
        // The hook format is: {parent_slug}_page_{page_slug}
        $validHooks = [
            'wpos-ai_page_' . self::SETTINGS_PAGE,
            'wpos_page_' . self::SETTINGS_PAGE,
            'widget-builder_page_' . self::SETTINGS_PAGE,
            'wpos_page_' . self::SETTINGS_PAGE,
            'toplevel_page_' . self::SETTINGS_PAGE,
        ];

        if (!in_array($hook, $validHooks, true)) {
            return;
        }

        wp_enqueue_style(
            'wpos-inter-tight',
            WPOS_URL . 'assets/fonts/fonts.css',
            [],
            WPOS_VERSION
        );

        wp_enqueue_style(
            'wpos-settings',
            WPOS_URL . 'assets/chat/css/admin.css',
            ['wpos-inter-tight'],
            WPOS_VERSION
        );

        wp_enqueue_script(
            'wpos-settings',
            WPOS_URL . 'assets/chat/js/admin.js',
            ['jquery'],
            WPOS_VERSION,
            true
        );

        wp_localize_script('wpos-settings', 'wposAdmin', [
            'nonce' => wp_create_nonce('wp_rest'),
            'restUrl' => rest_url(),
            'restNamespace' => \WPOS\Core\LegacyProtocol::NS_V1,
            'strings' => [
                'validating' => __('Validating...', 'ai-agent-for-wpos'),
                'valid' => __('License is valid!', 'ai-agent-for-wpos'),
                'invalid' => __('Invalid license key.', 'ai-agent-for-wpos'),
                'error' => __('Error validating license.', 'ai-agent-for-wpos'),
            ],
        ]);
    }

    /**
     * Add plugin action links
     */
    public static function addPluginLinks(array $links): array {
        $settingsLink = sprintf(
            '<a href="%s">%s</a>',
            admin_url('admin.php?page=' . self::SETTINGS_PAGE),
            __('Settings', 'ai-agent-for-wpos')
        );

        array_unshift($links, $settingsLink);
        return $links;
    }

    /**
     * Mark MCP sync as needing refresh when integration keys change.
     * The next chat page load will trigger forceMcpResync() via needsMcpResync().
     *
     * @param mixed $old_value Previous option value
     * @param mixed $new_value New option value
     */
    public static function scheduleKeyResync($old_value, $new_value): void {
        if ($old_value !== $new_value) {
            update_option('wpos_mcp_sync_status', 'needs_resync');
        }
    }

    /**
     * Render settings page
     */
    public static function renderSettingsPage(): void {
        if (!Security::currentUserCanManage()) {
            wp_die(esc_html__('You do not have permission to access this page.', 'ai-agent-for-wpos'));
        }

        include WPOS_PATH . 'views/chat/settings-page.php';
    }

    /**
     * Render license section description
     */
    public static function renderLicenseSection(): void {
        echo '<p>' . esc_html__('Enter your WPOS license key to activate WPOS Chat.', 'ai-agent-for-wpos') . '</p>';
    }

    /**
     * Render general section description
     */
    public static function renderGeneralSection(): void {
        echo '<p>' . esc_html__('Configure WPOS Chat settings.', 'ai-agent-for-wpos') . '</p>';
    }

    /**
     * Render integrations section description
     */
    public static function renderIntegrationsSection(): void {
        echo '<p>' . esc_html__('Connect external services to enhance WPOS capabilities.', 'ai-agent-for-wpos') . '</p>';
    }

    /**
     * Render analytics section description
     */
    public static function renderAnalyticsSection(): void {
        echo '<p>' . esc_html__('Optional. Nothing is shared unless you switch this on.', 'ai-agent-for-wpos') . '</p>';
    }

    /**
     * Render license key field
     */
    public static function renderLicenseKeyField(): void {
        $licenseKey = Security::getLicenseKey();
        $masked = $licenseKey ? Security::maskLicenseKey($licenseKey) : '';
        $status = get_transient('wpos_license_status');
        ?>
        <div class="wpos-license-field">
            <input
                type="password"
                id="wpos_license_key"
                name="wpos_license_key"
                value=""
                placeholder="<?php echo esc_attr($masked ?: __('Enter license key...', 'ai-agent-for-wpos')); ?>"
                class="regular-text"
                autocomplete="off"
            />
            <button type="button" id="wpos-validate-license" class="button button-secondary">
                <?php esc_html_e('Validate', 'ai-agent-for-wpos'); ?>
            </button>
            <span id="wpos-license-status" class="wpos-status <?php echo esc_attr($status === 'valid' ? 'valid' : ''); ?>">
                <?php if ($status === 'valid'): ?>
                    <span class="wpos-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg></span>
                    <?php esc_html_e('Active', 'ai-agent-for-wpos'); ?>
                <?php endif; ?>
            </span>
        </div>
        <p class="description">
            <?php
            printf(
                /* translators: %s: WPOS website URL */
                esc_html__('Get your license key from %s', 'ai-agent-for-wpos'),
                '<a href="https://app.wpos.ai" target="_blank" rel="noopener">app.wpos.ai</a>'
            );
            ?>
        </p>
        <?php
    }

    /**
     * Render enabled field
     */
    public static function renderEnabledField(): void {
        $enabled = get_option('wpos_enabled', true);
        ?>
        <label for="wpos_enabled">
            <input
                type="checkbox"
                id="wpos_enabled"
                name="wpos_enabled"
                value="1"
                <?php checked($enabled, true); ?>
            />
            <?php esc_html_e('Enable WPOS Chat in WordPress admin', 'ai-agent-for-wpos'); ?>
        </label>
        <?php
    }

    /**
     * The saved preferred page builder: 'gutenberg' | 'elementor'.
     *
     * Read path for every consumer (React config, /settings, health, MCP site
     * profile, header/footer starters). An explicit saved choice always wins.
     * Unset (never chosen) reads as Elementor while Elementor is active and as
     * Gutenberg otherwise, so a new site with Elementor installed builds in
     * Elementor without a trip to Settings. The default is computed, never
     * written. Callers that need to tell "unset" apart use
     * storedPreferredEditor().
     */
    public static function getPreferredEditor(): string {
        $stored = self::storedPreferredEditor();
        if ($stored !== '') {
            return $stored;
        }
        return self::isElementorActive() ? 'elementor' : 'gutenberg';
    }

    public static function isElementorActive(): bool {
        return defined('ELEMENTOR_VERSION') || did_action('elementor/loaded') > 0;
    }

    /**
     * The builder the agent is told to prefer: the saved choice, except that
     * Elementor falls back to Gutenberg while Elementor isn't active. The
     * saved value is kept, so it applies again once Elementor is installed.
     * QA ST-04: the agent was told to prefer Elementor on a site without it.
     */
    public static function effectivePreferredEditor(): string {
        $editor = self::getPreferredEditor();
        return ($editor === 'elementor' && !self::isElementorActive()) ? 'gutenberg' : $editor;
    }

    /**
     * The saved builder, or '' when none is saved.
     *
     * Older builds stored the value ENCRYPTED (the preserving sanitize callback
     * encrypted every wp-admin save, Gutenberg included), so a raw get_option()
     * returns ciphertext. The first read that meets one rewrites it as the
     * plain enum, so every reader — including any direct get_option() — is
     * correct from then on. Undecryptable values are dropped: unreadable means
     * unset, which keeps the site-profile "detect from installed builder"
     * fallback working.
     */
    public static function storedPreferredEditor(): string {
        $raw = get_option('wpos_preferred_editor', '');
        $raw = is_string($raw) ? $raw : '';
        if ($raw === '' || in_array($raw, ['gutenberg', 'elementor'], true)) {
            return $raw;
        }
        $decrypted = Security::decrypt($raw);
        if (in_array($decrypted, ['gutenberg', 'elementor'], true)) {
            update_option('wpos_preferred_editor', $decrypted);
            return $decrypted;
        }
        delete_option('wpos_preferred_editor');
        return '';
    }

    /**
     * Render preferred editor dropdown
     */
    public static function renderPreferredEditorField(): void {
        $editor = self::getPreferredEditor();
        ?>
        <select id="wpos_preferred_editor" name="wpos_preferred_editor">
            <option value="gutenberg" <?php selected($editor, 'gutenberg'); ?>>
                <?php esc_html_e('Gutenberg (WordPress Native)', 'ai-agent-for-wpos'); ?>
            </option>
            <option value="elementor" <?php selected($editor, 'elementor'); ?>>
                <?php esc_html_e('Elementor', 'ai-agent-for-wpos'); ?>
            </option>
        </select>
        <p class="description">
            <?php esc_html_e('The AI will prioritize this page builder when creating and editing content.', 'ai-agent-for-wpos'); ?>
        </p>
        <?php
    }

    /**
     * Render API URL field (development only)
     */
    public static function renderApiUrlField(): void {
        $apiUrl = get_option('wpos_api_url', WPOS_API_URL);
        ?>
        <input
            type="url"
            id="wpos_api_url"
            name="wpos_api_url"
            value="<?php echo esc_attr($apiUrl); ?>"
            class="regular-text"
        />
        <p class="description">
            <?php esc_html_e('Custom API URL for development. Leave default for production.', 'ai-agent-for-wpos'); ?>
        </p>
        <?php
    }

    /**
     * Render Figma API key field
     */
    public static function renderFigmaApiKeyField(): void {
        $figmaKey = Security::getFigmaApiKey();
        $masked = $figmaKey ? Security::maskLicenseKey($figmaKey) : '';
        ?>
        <input
            type="password"
            id="wpos_figma_api_key"
            name="wpos_figma_api_key"
            value=""
            placeholder="<?php echo esc_attr($masked ?: __('Enter Figma API key...', 'ai-agent-for-wpos')); ?>"
            class="regular-text"
            autocomplete="off"
        />
        <?php if ($figmaKey): ?>
            <span class="wpos-status valid">
                <span class="wpos-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg></span>
                <?php esc_html_e('Configured', 'ai-agent-for-wpos'); ?>
            </span>
        <?php endif; ?>
        <p class="description">
            <?php esc_html_e('Connect Figma to let the AI reference your designs when building widgets.', 'ai-agent-for-wpos'); ?>
        </p>
        <div class="wpos-integration-steps">
            <p class="wpos-steps-heading"><?php esc_html_e('How to get your token:', 'ai-agent-for-wpos'); ?></p>
            <ol>
                <li><?php printf(
                    /* translators: %s: Figma settings URL */
                    esc_html__('Go to %s in your browser', 'ai-agent-for-wpos'),
                    '<a href="https://www.figma.com/settings" target="_blank" rel="noopener">figma.com/settings</a>'
                ); ?></li>
                <li><?php esc_html_e('Scroll down to "Personal access tokens"', 'ai-agent-for-wpos'); ?></li>
                <li><?php esc_html_e('Click "Generate new token"', 'ai-agent-for-wpos'); ?></li>
                <li><?php esc_html_e('Give it a name (e.g. "WPOS") and click "Generate token"', 'ai-agent-for-wpos'); ?></li>
                <li><?php esc_html_e('Copy the token and paste it above, then save', 'ai-agent-for-wpos'); ?></li>
            </ol>
            <p class="description">
                <?php esc_html_e('Use the "Test" button in the sidebar to verify your connection after saving.', 'ai-agent-for-wpos'); ?>
            </p>
        </div>
        <?php
    }

    /**
     * Render WooCommerce Consumer Key field
     */
    public static function renderWooConsumerKeyField(): void {
        $consumerKey = Security::getWooConsumerKey();
        $masked = $consumerKey ? Security::maskLicenseKey($consumerKey) : '';
        ?>
        <input
            type="password"
            id="wpos_woo_consumer_key"
            name="wpos_woo_consumer_key"
            value=""
            placeholder="<?php echo esc_attr($masked ?: __('ck_xxxxxxxxxxxxxxxx', 'ai-agent-for-wpos')); ?>"
            class="regular-text"
            autocomplete="off"
        />
        <?php if ($consumerKey): ?>
            <span class="wpos-status valid">
                <span class="wpos-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg></span>
                <?php esc_html_e('Configured', 'ai-agent-for-wpos'); ?>
            </span>
        <?php endif; ?>
        <p class="description">
            <?php esc_html_e('Lets the AI manage products, orders, and store settings via chat.', 'ai-agent-for-wpos'); ?>
        </p>
        <div class="wpos-integration-steps">
            <p class="wpos-steps-heading"><?php esc_html_e('How to generate WooCommerce API keys:', 'ai-agent-for-wpos'); ?></p>
            <ol>
                <li><?php esc_html_e('Go to WooCommerce → Settings → Advanced → REST API', 'ai-agent-for-wpos'); ?></li>
                <li><?php esc_html_e('Click "Add key"', 'ai-agent-for-wpos'); ?></li>
                <li><?php esc_html_e('Set Description to "WPOS", Permissions to "Read/Write"', 'ai-agent-for-wpos'); ?></li>
                <li><?php esc_html_e('Click "Generate API key"', 'ai-agent-for-wpos'); ?></li>
                <li><?php esc_html_e('Copy the Consumer Key (ck_...) and Consumer Secret (cs_...) into the fields here', 'ai-agent-for-wpos'); ?></li>
            </ol>
        </div>
        <?php
    }

    /**
     * Render WooCommerce Consumer Secret field
     */
    public static function renderWooConsumerSecretField(): void {
        $consumerSecret = Security::getWooConsumerSecret();
        $masked = $consumerSecret ? Security::maskLicenseKey($consumerSecret) : '';
        ?>
        <input
            type="password"
            id="wpos_woo_consumer_secret"
            name="wpos_woo_consumer_secret"
            value=""
            placeholder="<?php echo esc_attr($masked ?: __('cs_xxxxxxxxxxxxxxxx', 'ai-agent-for-wpos')); ?>"
            class="regular-text"
            autocomplete="off"
        />
        <?php if ($consumerSecret): ?>
            <span class="wpos-status valid">
                <span class="wpos-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg></span>
                <?php esc_html_e('Configured', 'ai-agent-for-wpos'); ?>
            </span>
        <?php endif; ?>
        <p class="description">
            <?php esc_html_e('Paired with the Consumer Key above. Both are shown once when generated.', 'ai-agent-for-wpos'); ?>
        </p>
        <?php
    }

    /**
     * Render Google Workspace Connect/Disconnect field
     */
    public static function renderGoogleWorkspaceField(): void {
        ?>
        <div id="wpos-google-workspace-field">
            <span id="wpos-google-status">
                <span class="spinner is-active" style="float:none;"></span>
                <?php esc_html_e('Checking...', 'ai-agent-for-wpos'); ?>
            </span>
        </div>
        <p class="description">
            <?php esc_html_e('Lets the AI access Gmail, Drive, Docs, Sheets, and Calendar via chat.', 'ai-agent-for-wpos'); ?>
        </p>
        <div class="wpos-integration-steps">
            <p class="wpos-steps-heading"><?php esc_html_e('How to connect:', 'ai-agent-for-wpos'); ?></p>
            <ol>
                <li><?php esc_html_e('Click "Connect Google Workspace" above', 'ai-agent-for-wpos'); ?></li>
                <li><?php esc_html_e('Sign in with your Google account in the popup', 'ai-agent-for-wpos'); ?></li>
                <li><?php esc_html_e('Grant WPOS access to the requested services', 'ai-agent-for-wpos'); ?></li>
                <li><?php esc_html_e('The popup closes automatically — you\'re connected', 'ai-agent-for-wpos'); ?></li>
            </ol>
            <p class="description">
                <?php esc_html_e('You can disconnect at any time. No data is stored — only a secure access token.', 'ai-agent-for-wpos'); ?>
            </p>
        </div>
        <?php
    }


    /**
     * Render analytics enabled field
     */
    public static function renderAnalyticsEnabledField(): void {
        $enabled = self::analyticsEnabled();
        ?>
        <label for="wpos_analytics_enabled">
            <input type="hidden" name="wpos_analytics_enabled" value="0" />
            <input
                type="checkbox"
                id="wpos_analytics_enabled"
                name="wpos_analytics_enabled"
                value="1"
                <?php checked($enabled, true); ?>
            />
            <?php esc_html_e('Share usage data with WPOS to help improve the plugin', 'ai-agent-for-wpos'); ?>
        </label>
        <div class="wpos-analytics-info">
            <p><?php esc_html_e('When switched on, the plugin sends to WPOS (via PostHog, us.i.posthog.com):', 'ai-agent-for-wpos'); ?></p>
            <ul>
                <li><?php esc_html_e('Your WPOS account email and this site\'s URL', 'ai-agent-for-wpos'); ?></li>
                <li><?php esc_html_e('Interface events (for example: conversation created, tab opened, settings changed)', 'ai-agent-for-wpos'); ?></li>
                <li><?php esc_html_e('Error messages, with credentials and email addresses removed', 'ai-agent-for-wpos'); ?></li>
                <li><?php esc_html_e('The plugin version', 'ai-agent-for-wpos'); ?></li>
            </ul>
            <p style="margin-top: 12px;"><?php esc_html_e('The screen is never recorded, and page or post content is not sent. You can switch this off at any time.', 'ai-agent-for-wpos'); ?></p>
        </div>
        <?php
    }

    /**
     * Get API base URL
     *
     * @return string
     */
    public static function getApiUrl(): string {
        $url = get_option('wpos_api_url', '');

        // Use constant if option is empty
        if (empty($url) && defined('WPOS_API_URL')) {
            $url = WPOS_API_URL;
        }

        // Final fallback
        if (empty($url)) {
            $url = \WPOS\Core\LegacyProtocol::API_HOST;
        }

        return $url;
    }


    /**
     * Get WebSocket URL
     *
     * @return string
     */
    public static function getWsUrl(): string {
        $apiUrl = self::getApiUrl();

        if (empty($apiUrl)) {
            return '';
        }

        // Convert http:// to ws:// and https:// to wss://
        $wsUrl = preg_replace('/^http:\/\//', 'ws://', $apiUrl);
        $wsUrl = preg_replace('/^https:\/\//', 'wss://', $wsUrl);

        // Ensure preg_replace didn't return null
        if ($wsUrl === null) {
            return '';
        }

        return $wsUrl . '/ws';
    }

    /**
     * Browser-reachable API base URL.
     *
     * getApiUrl() returns the URL that PHP (running inside the Docker WP
     * container) uses to reach the Node backend — in local dev that is
     * http://host.docker.internal:3000. The chat UI runs in the browser on
     * the host, where `host.docker.internal` does not resolve, so any URL
     * injected into the page for fetch()/WebSocket must use `localhost`
     * instead. No-op in production (the production API has no docker host).
     *
     * @return string
     */
    public static function getBrowserApiUrl(): string {
        return self::toBrowserHost(self::getApiUrl());
    }

    /**
     * Browser-reachable WebSocket URL. See getBrowserApiUrl().
     *
     * @return string
     */
    public static function getBrowserWsUrl(): string {
        return self::toBrowserHost(self::getWsUrl());
    }

    /**
     * Rewrite a container-internal host to one the browser can reach.
     *
     * @param string $url
     * @return string
     */
    private static function toBrowserHost(string $url): string {
        return str_replace('host.docker.internal', 'localhost', $url);
    }
}
