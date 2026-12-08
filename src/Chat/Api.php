<?php
/**
 * WPOS API Class
 *
 * Handles REST API endpoints for license validation and token generation.
 *
 * @package WPOS\Chat
 */

namespace WPOS\Chat;

defined('ABSPATH') || exit;

/**
 * REST API handler for licensing and chat
 */
class Api {

    /**
     * REST namespace
     */
    const REST_NAMESPACE = \WPOS\Core\LegacyProtocol::NS_V1;

    /**
     * Token cache duration in seconds (14 minutes, token expires at 15)
     */
    const TOKEN_CACHE_DURATION = 840;

    /**
     * Throttle for the site-id self-heal in ensureSiteId(): a site the backend
     * cannot identify re-validates at most once every 5 minutes instead of once
     * per request.
     */
    private const SITE_ID_HEAL_LOCK = 'wpos_site_id_heal_attempted';

    /**
     * Initialize REST API
     */
    public static function init(): void {
        add_action('rest_api_init', [self::class, 'registerRoutes']);

        // Register handler for background license re-validation (when token expires)
        add_action('wpos_revalidate_license', [self::class, 'revalidateLicense']);

        // Sync handoff state from dashboard (runs on every admin page load, cached 5 min)
        add_action('admin_init', [self::class, 'syncRemoteHandoffState']);
    }

    /**
     * Register REST API routes
     */
    public static function registerRoutes(): void {
        // Always register these routes (needed for settings page sidebar)
        // Validate license key
        // @deprecated Phase 10.4 of the React settings sunset (v2.1.x).
        //   Replaced by PUT /wpcursor/v1/settings/secrets/license (with validate=true)
        //   and POST /wpcursor/v1/settings/validate/license.
        //   Kept active because the legacy settings-page.php (rollback path) still
        //   calls it via assets/chat/js/admin.js. Remove with Phase 10.2.
        register_rest_route(self::REST_NAMESPACE, '/validate-license', [
            'methods' => \WP_REST_Server::CREATABLE,
            'callback' => [self::class, 'validateLicense'],
            /* The connect gate, not the settings gate. A manager or operator
               assigned this site signs in with the WordPress login WPOS gave
               them — an Author, not an admin — and pastes the member key minted
               for them. On restPermissionCallback that paste was refused, which
               made the per-member key model unreachable from the product. The
               backend still decides whether the key may act on this site. */
            'permission_callback' => [Security::class, 'restConnectPermissionCallback'],
            'args' => [
                'license_key' => [
                    'required' => true,
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_text_field',
                    /* Validated on the form the handler will actually use.
                       REST runs this on the RAW value, before the handler, so
                       checking the pasted string here refused a key with a
                       space in it as "Invalid parameter(s): license_key" —
                       the whitespace the handler strips never got that far. */
                    'validate_callback' => function($value) {
                        return Security::validateLicenseFormat(Security::normalizePastedKey((string) $value));
                    },
                ],
                /* Which tab the key was pasted under, and load-bearing: the
                   takeover guard turns on it. Constrained to the three values
                   that mean something, so a fourth is refused here rather than
                   matching no branch downstream and taking the unguarded path.
                   Deliberately no `default`: an absent key_mode is handled by
                   the guard itself, which now protects every account key
                   instead of only one that says 'reconnect'. A default of
                   'reconnect' would make the guard safe and quietly retarget a
                   migration key sent by an older bundle, which falls back to
                   'copy' precisely because it did not say. */
                'key_mode' => [
                    'required' => false,
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_text_field',
                    'validate_callback' => function($value) {
                        return in_array((string) $value, ['reconnect', 'move', 'copy', 'migrate'], true);
                    },
                ],
                /* The pasting person's OWN licence key, sent alongside a
                   migration key so the site can be keyed to them rather than to
                   the account owner. Optional — an owner leaves it blank. An
                   empty string is allowed through so the field can be cleared;
                   anything non-empty must still look like a licence key. */
                'member_key' => [
                    'required' => false,
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_text_field',
                    'validate_callback' => function($value) {
                        if ($value === '' || $value === null) {
                            return true;
                        }
                        $value = Security::normalizePastedKey((string) $value);
                        return $value === '' || Security::validateLicenseFormat($value);
                    },
                ],
                /* "Yes, replace what is on this install." Only a migration key
                   reads it, and only Migration\Guard acts on it: without it an
                   occupied destination is refused, which is the behaviour every
                   caller that does not send it keeps. Declared here rather than
                   read blind so the one parameter that authorises destroying a
                   site is visible in the route. */
                'confirm_replace' => [
                    'required' => false,
                    'type' => 'boolean',
                    'default' => false,
                ],
            ],
        ]);

        // Get license and credit info
        // @deprecated Phase 10.4. React reads this data via
        //   GET /wpcursor/v1/settings (license.{plan,credits_*}) and
        //   GET /wpcursor/v1/integration-status. Kept for the legacy
        //   sidebar (admin.js fetchLicenseInfo) until Phase 10.2.
        register_rest_route(self::REST_NAMESPACE, '/license-info', [
            'methods' => \WP_REST_Server::READABLE,
            'callback' => [self::class, 'getLicenseInfo'],
            'permission_callback' => [Security::class, 'restPermissionCallback'],
            'args' => [
                /* Costs a backend round-trip, so the client rate-limits itself
                   rather than sending it on every poll. See getLicenseInfo. */
                'fresh' => [
                    'type' => 'boolean',
                    'required' => false,
                    'default' => false,
                ],
            ],
        ]);

        // Backend health check
        // @deprecated Phase 10.4. React uses GET /wpcursor/v1/integration-status
        //   which embeds backend.{healthy,latency_ms,uptime}. Kept for the legacy
        //   sidebar until Phase 10.2.
        /* GET /member-permissions — what THIS person may do, for the UI.
         *
         * The panel seeds its flags from wp_localize_script at page render, and
         * a page render is the only thing that refreshed them: an owner who
         * switched "View connectors" off watched the operator keep the tab
         * until they happened to reload. This is what the app polls so a
         * withdrawn permission disappears while the person is looking at it.
         *
         * PRESENTATION ONLY, and the read is of YOURSELF. Nothing here decides
         * anything - every route behind every control calls
         * Security::memberGrantState on its own authority - so this is not a
         * gate and does not need to be one. It is also why the capability is
         * the chat one rather than manage_options: the assigned member whose
         * panel this drives is an Editor, and refusing them a read of their own
         * permissions is the same mistake that made the grants unreachable in
         * the first place.
         *
         * Resolved live like every other permission read. No cache, no
         * transient, and the per-request memo means a page that also renders
         * config pays for one lookup, not two. */
        register_rest_route(self::REST_NAMESPACE, '/member-permissions', [
            'methods' => \WP_REST_Server::READABLE,
            'callback' => [self::class, 'getMemberPermissions'],
            'permission_callback' => [Security::class, 'restConnectPermissionCallback'],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/backend-health', [
            'methods' => \WP_REST_Server::READABLE,
            'callback' => [self::class, 'getBackendHealth'],
            'permission_callback' => [Security::class, 'restPermissionCallback'],
        ]);

        // Get available plans
        register_rest_route(self::REST_NAMESPACE, '/plans', [
            'methods' => \WP_REST_Server::READABLE,
            'callback' => [self::class, 'getPlans'],
            'permission_callback' => '__return_true', // Public endpoint
        ]);

        /* Handoff state, for the browser to watch.
         *
         * The lock screen is where a client waits while an agency lifts a
         * handover from the dashboard, and it had no way to notice: the webhook
         * cannot reach a site behind a firewall, and the poll only runs when a
         * page loads — so the page already on screen sat there showing a
         * password prompt for a handover that had ended. This is what lets it
         * find out.
         *
         * Public on purpose: the caller is by definition someone who has NOT
         * passed the password, so no grant can be required. That is also why
         * the answer is one boolean and nothing else — no agency name, no panel
         * list, no whether-a-password-exists. Those are already public on the
         * lock screen itself or are the agency's business, and an endpoint that
         * returns them is a way to enumerate a handover from outside without
         * ever loading the page.
         *
         * Reads the RAW flag, not isHandoffMode(): the question is "has this
         * site been handed over", which is the same answer for every caller.
         * Routing it through the unlock-aware gate would answer "no" for the
         * one admin holding a grant and make their page reload in a loop. */
        register_rest_route(self::REST_NAMESPACE, '/handoff-state', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => static function () {
                return new \WP_REST_Response(['mode' => Security::isHandoffModeRaw()]);
            },
            'permission_callback' => '__return_true',
        ]);

        // Remote handoff toggle — called by backend webhook relay, authenticated by MCP key
        register_rest_route(self::REST_NAMESPACE, '/remote-handoff', [
            'methods' => \WP_REST_Server::CREATABLE,
            'callback' => [self::class, 'remoteHandoff'],
            'permission_callback' => '__return_true', // Auth handled inside callback via MCP key
        ]);

        // Remote licence clear — the dashboard reassigned this site and wants a
        // different key entered. Same relay, same MCP-key auth as above.
        register_rest_route(self::REST_NAMESPACE, '/remote-license-clear', [
            'methods' => \WP_REST_Server::CREATABLE,
            'callback' => [self::class, 'remoteLicenseClear'],
            'permission_callback' => '__return_true', // Auth handled inside callback via MCP key
        ]);

        // Skip chat-specific routes when the chat surface is hidden. Not a plain
        // handoff check any more — a partner can re-expose chat via show_chat,
        // and the menu entry is worthless without these routes behind it.
        if (Security::isChatSuppressed()) {
            return;
        }

        // Get connection token
        register_rest_route(self::REST_NAMESPACE, '/token', [
            'methods' => \WP_REST_Server::CREATABLE,
            'callback' => [self::class, 'getConnectionToken'],
            'permission_callback' => [Security::class, 'restPermissionCallback'],
        ]);

        // Check connection status
        register_rest_route(self::REST_NAMESPACE, '/status', [
            'methods' => \WP_REST_Server::READABLE,
            'callback' => [self::class, 'getStatus'],
            'permission_callback' => [Security::class, 'restPermissionCallback'],
        ]);

        // Upload files (proxy to backend)
        register_rest_route(self::REST_NAMESPACE, '/upload', [
            'methods' => \WP_REST_Server::CREATABLE,
            'callback' => [self::class, 'uploadFiles'],
            'permission_callback' => [Security::class, 'restPermissionCallback'],
        ]);

        // List workspace files (proxy to backend)
        register_rest_route(self::REST_NAMESPACE, '/workspace-files', [
            'methods' => \WP_REST_Server::READABLE,
            'callback' => [self::class, 'listWorkspaceFiles'],
            'permission_callback' => [Security::class, 'restPermissionCallback'],
        ]);

        // Bulk-delete WP Media Library attachments in ONE request. Core's
        // generic /wp-json/batch/v1 endpoint can't be used for this — the
        // `/wp/v2/media/:id` route doesn't opt into `allow_batch`, so a
        // batch request against it 400s with rest_batch_not_allowed for
        // every sub-request. This route does the same loop server-side.
        register_rest_route(self::REST_NAMESPACE, '/media/bulk-delete', [
            'methods' => \WP_REST_Server::CREATABLE,
            'callback' => [self::class, 'bulkDeleteMedia'],
            'permission_callback' => [Security::class, 'restPermissionCallback'],
            'args' => [
                'ids' => [
                    'required' => true,
                    'type' => 'array',
                    'items' => ['type' => 'integer'],
                ],
            ],
        ]);

        // Check which of the given filenames already exist in the WP Media
        // Library, so the chat composer can reject a re-upload of a file
        // that's already present ("already exists"). Client-side we only
        // cache the 100 most-recent media items, so this server-side lookup
        // is the reliable check regardless of library size.
        register_rest_route(self::REST_NAMESPACE, '/media/exists', [
            'methods' => \WP_REST_Server::CREATABLE,
            'callback' => [self::class, 'mediaExists'],
            'permission_callback' => [Security::class, 'restPermissionCallback'],
            'args' => [
                'filenames' => [
                    'required' => true,
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                ],
            ],
        ]);

        // Validate Figma API key
        // @deprecated Phase 10.4. Replaced by PUT /wpcursor/v1/settings/secrets/figma
        //   (with validate=true) and POST /wpcursor/v1/settings/validate/figma.
        //   Kept until Phase 10.2.
        register_rest_route(self::REST_NAMESPACE, '/validate-figma-key', [
            'methods' => \WP_REST_Server::CREATABLE,
            'callback' => [self::class, 'validateFigmaKey'],
            'permission_callback' => [Security::class, 'restConnectorConnectPermissionCallback'],
            'args' => [
                'api_key' => [
                    'required' => true,
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_text_field',
                ],
            ],
        ]);

        // Validate WooCommerce API keys
        // @deprecated Phase 10.4. Replaced by PUT /wpcursor/v1/settings/secrets/woo_*
        //   (with validate=true) and POST /wpcursor/v1/settings/validate/woo.
        //   Kept until Phase 10.2.
        register_rest_route(self::REST_NAMESPACE, '/validate-woo-keys', [
            'methods' => \WP_REST_Server::CREATABLE,
            'callback' => [self::class, 'validateWooKeys'],
            'permission_callback' => [Security::class, 'restConnectorConnectPermissionCallback'],
        ]);

        // Google Workspace OAuth - get auth URL
        register_rest_route(self::REST_NAMESPACE, '/google-auth-url', [
            'methods' => \WP_REST_Server::READABLE,
            'callback' => [self::class, 'getGoogleAuthUrl'],
            'permission_callback' => [Security::class, 'restConnectorConnectPermissionCallback'],
        ]);

        // Google Workspace OAuth - check connection status
        register_rest_route(self::REST_NAMESPACE, '/google-status', [
            'methods' => \WP_REST_Server::READABLE,
            'callback' => [self::class, 'getGoogleStatus'],
            'permission_callback' => [Security::class, 'restConnectorViewPermissionCallback'],
        ]);

        // Google Workspace OAuth - disconnect
        register_rest_route(self::REST_NAMESPACE, '/google-disconnect', [
            'methods' => \WP_REST_Server::CREATABLE,
            'callback' => [self::class, 'disconnectGoogle'],
            'permission_callback' => [Security::class, 'restConnectorDisconnectPermissionCallback'],
        ]);

        // Jotform OAuth - get auth URL.
        // Query: scopes=readOnly,full (user picks both/either in the Connect modal).
        register_rest_route(self::REST_NAMESPACE, '/jotform-auth-url', [
            'methods' => \WP_REST_Server::READABLE,
            'callback' => [self::class, 'getJotformAuthUrl'],
            'permission_callback' => [Security::class, 'restConnectorConnectPermissionCallback'],
        ]);

        // Jotform OAuth - check connection status
        register_rest_route(self::REST_NAMESPACE, '/jotform-status', [
            'methods' => \WP_REST_Server::READABLE,
            'callback' => [self::class, 'getJotformStatus'],
            'permission_callback' => [Security::class, 'restConnectorViewPermissionCallback'],
        ]);

        // Jotform OAuth - disconnect
        register_rest_route(self::REST_NAMESPACE, '/jotform-disconnect', [
            'methods' => \WP_REST_Server::CREATABLE,
            'callback' => [self::class, 'disconnectJotform'],
            'permission_callback' => [Security::class, 'restConnectorDisconnectPermissionCallback'],
        ]);

        // Connector token management (for SettingsPanel Connectors tab)
        // @deprecated Phase 10.4. Whole connector-token API replaced by:
        //   - PUT/DELETE /wpcursor/v1/settings/secrets/{key} (figma, woo_key, woo_secret)
        //   - GET /wpcursor/v1/settings (returns figma.configured / woo.*_configured)
        //   The legacy POST handler can't actually save WooCommerce (audit B3) and
        //   leaves stale backend creds on revoke (audit B4). Kept registered only
        //   so the soft-fallback in chat-react/.../SettingsPanel.tsx keeps working
        //   when settingsApi.get() fails. Remove with Phase 10.2.
        register_rest_route(self::REST_NAMESPACE, '/connector-token', [
            'methods' => \WP_REST_Server::CREATABLE,
            'callback' => [self::class, 'saveConnectorToken'],
            'permission_callback' => [Security::class, 'restConnectorConnectPermissionCallback'],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/connector-token', [
            'methods' => \WP_REST_Server::READABLE,
            'callback' => [self::class, 'getConnectorStatus'],
            'permission_callback' => [Security::class, 'restConnectorViewPermissionCallback'],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/connector-token', [
            'methods' => \WP_REST_Server::DELETABLE,
            'callback' => [self::class, 'revokeConnectorToken'],
            'permission_callback' => [Security::class, 'restConnectorDisconnectPermissionCallback'],
        ]);

        // Register widget (consumes credit for new widgets)
        register_rest_route(self::REST_NAMESPACE, '/widgets/register', [
            'methods' => \WP_REST_Server::CREATABLE,
            'callback' => [self::class, 'registerWidget'],
            'permission_callback' => [Security::class, 'restPermissionCallback'],
            'args' => [
                'widget_id' => [
                    'required' => true,
                    'type' => 'integer',
                    'sanitize_callback' => 'absint',
                ],
                'widget_name' => [
                    'required' => true,
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_text_field',
                ],
                'widget_type' => [
                    'type' => 'string',
                    'default' => 'custom',
                    'sanitize_callback' => 'sanitize_text_field',
                ],
            ],
        ]);

        // MCP Debug endpoint (SECURED - requires admin + license + domain)
        register_rest_route(self::REST_NAMESPACE, '/mcp-debug', [
            'methods' => \WP_REST_Server::READABLE,
            'callback' => [self::class, 'getMcpDebug'],
            'permission_callback' => [self::class, 'debugPermissionCallback'],
        ]);
    }

    /**
     * Debug endpoint permission callback
     *
     * SECURITY: Debug endpoint exposes sensitive MCP credentials
     * Requires: Admin user + valid license + domain lock
     *
     * @param \WP_REST_Request $request
     * @return bool
     */
    public static function debugPermissionCallback(\WP_REST_Request $request) {
        // Must be admin user
        if (!current_user_can('manage_options')) {
            return false;
        }

        // Must have valid license
        if (!Security::hasValidLicense()) {
            return false;
        }

        // Must pass domain lock
        $domainCheck = \WPOS\Security\DomainLock::verifyDomain();
        if (!$domainCheck['valid']) {
            Security::logEvent('domain_lock_blocked_debug', [
                'code' => $domainCheck['code'],
                'ip' => Security::getClientIp(),
                'user_id' => get_current_user_id(),
            ]);
            return false;
        }

        return true;
    }

    /**
     * Get MCP debug information
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response
     */
    public static function getMcpDebug(\WP_REST_Request $request): \WP_REST_Response {
        $mcpKey = Security::getMcpApiKey();
        $hasValidLicense = Security::hasValidLicense();
        $licenseStatus = get_transient('wpos_license_status');
        $licenseToken = get_option('wpos_license_token', '');
        $siteId = get_option('wpos_site_id', '');
        $encryptedMcpKey = get_option('wpos_mcp_api_key', '');

        // Check what the incoming key is
        $incomingKey = $request->get_header('X-MCP-API-Key');

        // Force re-sync if requested.
        //
        // No `!empty($mcpKey)` guard: this is the diagnostic route someone hits
        // deliberately when the agent is 401ing, and a missing key is the very
        // fault they are chasing. Refusing here — as this did — turned the one
        // manual repair into another dead end, the same way forceMcpResync()
        // itself used to bail. forceMcpResync() mints when there is nothing to
        // read, so it is safe to call in exactly that state.
        $resync = $request->get_param('resync');
        $resyncResult = null;
        if ($resync === '1' || $resync === 'true') {
            $mintedKey = empty($mcpKey);
            $success = self::forceMcpResync();
            $resyncResult = [
                'success' => $success,
                'httpCode' => $success ? 200 : 500,
                'mintedMissingKey' => $mintedKey,
            ];
            // The response below reports on $mcpKey, read before the resync.
            // Re-read it so a caller that just minted one does not get told the
            // site still has none.
            $mcpKey = Security::getMcpApiKey();
            $encryptedMcpKey = get_option('wpos_mcp_api_key', '');
        }

        return new \WP_REST_Response([
            'hasValidLicense' => $hasValidLicense,
            'licenseStatusTransient' => $licenseStatus,
            'hasLicenseToken' => !empty($licenseToken),
            'siteId' => $siteId,
            'hasMcpKey' => !empty($mcpKey),
            'mcpKeyLength' => strlen($mcpKey),
            'mcpKeyFirst4' => substr($mcpKey, 0, 4),
            'mcpKeyLast4' => substr($mcpKey, -4),
            'encryptedMcpKeyLength' => strlen($encryptedMcpKey),
            'incomingKeyProvided' => !empty($incomingKey),
            'incomingKeyFirst4' => $incomingKey ? substr($incomingKey, 0, 4) : null,
            'incomingKeyLast4' => $incomingKey ? substr($incomingKey, -4) : null,
            'keysMatch' => !empty($mcpKey) && !empty($incomingKey) && hash_equals($mcpKey, $incomingKey),
            'syncStatus' => get_option('wpos_mcp_sync_status', 'never'),
            'syncTime' => get_option('wpos_mcp_sync_time', 0),
            'needsResync' => self::needsMcpResync(),
            'resyncResult' => $resyncResult,
        ]);
    }

    /**
     * Validate license key with backend
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public static function validateLicense(\WP_REST_Request $request) {
        /* Verify request security — nonce and rate limit unchanged, but the
         * capability is the CONNECT one, matching this route's
         * permission_callback. A manager or operator assigned this site signs
         * in as the WordPress account WPOS gave them (an Author, not an admin)
         * and pastes the member key minted for them; demanding manage_options
         * here refused them after the callback had already let them through. */
        $verified = Security::verifyRestRequest($request, \WPOS\Admin\AdminMenu::chatCapability());
        if (is_wp_error($verified)) {
            return $verified;
        }

        // Self-heal stale rewrite rules (#1171): reaching this handler via the
        // ?rest_route= fallback on a pretty-permalink site means the pretty
        // /wp-json/ form just 404'd for the onboarding screen (stale rules on
        // a fresh or migrated install). Everything that registers rewrite
        // rules has run by now, so flush once — every later call routes
        // pretty again. Self-limiting: once healed, the frontend's first
        // attempt succeeds and this fallback path stops being hit.
        if (isset($_GET['rest_route']) && get_option('permalink_structure')) {
            flush_rewrite_rules();
            Security::logEvent('rewrite_rules_self_healed', ['source' => 'validate_license_fallback']);
        }

        /* Keys are minted uppercase, but a key arrives however it was pasted:
         * with the newline a copy button dragged along, a space from an
         * email, or lowercased by a phone keyboard. Every one of those used to
         * come back "Invalid license key" for an account that exists. Strip
         * the whitespace for every key kind; uppercase only the account /
         * member shape (WPC-…), since that is the one the backend mints
         * uppercase and matches exactly. */
        $licenseKey = Security::normalizePastedKey((string) $request->get_param('license_key'));

        /* WHO is doing this, when the thing being pasted is a migration key.
         *
         * A migration key names a SITE and never a person — there is one per
         * site and the owner, the agency manager and the operator all copy the
         * same string from their dashboards. So the key cannot say whose
         * credits the site should run on, and the backend can only fall back to
         * the account owner's. That is why a site moved with a key copied from
         * an operator's dashboard still spent the agency's pool and showed the
         * agency's balance.
         *
         * The licence screen asks for the person's own key alongside, which is
         * the one credential that does identify them. Optional: an owner may
         * leave it blank and get the account key as before, and a build that
         * does not send it behaves exactly as it used to. */
        $memberKey = Security::normalizePastedKey((string) $request->get_param('member_key'));

        /* The same field takes either key. A migration key moves an existing
           site onto this URL — same site record, so its chat history,
           connectors and settings arrive with it — where a license key
           registers this URL as a new, empty site. Different endpoints,
           identical handling of the answer below, because the backend returns
           the same shape from both. */
        $isMigration = Security::isMigrationKey((string) $licenseKey);
        // Filled in below, only for a site licence key, only once the licence
        // itself has landed. Null in the response means "no transfer was due".
        $transfer = null;
        $pending  = null;

        /* The tab the user chose says what they MEANT to do, and the key's own
           prefix says what they actually pasted. When those disagree the answer
           is the mismatch, not the action: both keys are valid, both would
           "work", and the one that runs is not the one that was asked for.
           Checked here rather than in the licence screen because this is the
           only side that knows which key is stored and whether it works. */
        $keyMode = (string) $request->get_param('key_mode');

        /* THE MIGRATION GRANT, CHECKED WHERE THE MIGRATION IS ASKED FOR.
         *
         * This route's permission callback is deliberately the widest in the
         * plugin — restConnectPermissionCallback accepts the Author account
         * WPOS hands an assigned member, because the whole point of the
         * per-member key model is that they can paste their own key. That is
         * right for connecting and wrong for migrating: a migration drops every
         * table on this install and replaces the files, and `sites.migrate` /
         * `sandbox.migrate` are what the owner uses to say who may do it.
         *
         * So the door stays open for a licence key and closes for a migration
         * key. Checked here rather than only in Migration\Api::authorizeAdmin
         * because this is the OTHER way in — the licence screen's Migrate tab
         * posts here, and gating one route and not the other is how a
         * permission ends up meaning nothing.
         *
         * Refused before the "already connected" guard below, so somebody who
         * may not migrate at all is told THAT rather than being asked to
         * confirm replacing an install they were never going to be allowed to
         * replace. */
        if ($isMigration) {
            $sitesState = Security::memberGrantState('canMigrateSites');
            $sandboxState = Security::memberGrantState('canMigrateSandbox');
            $mayMigrate = $sitesState === Security::GRANT_ALLOWED
                || $sandboxState === Security::GRANT_ALLOWED;

            if (!$mayMigrate) {
                /* Unreachable is refused too - fail closed - but it is said as
                   what it is. A person told to go and ask their owner during an
                   outage asks for a permission they already hold. */
                $unreachable = $sitesState === Security::GRANT_UNREACHABLE
                    || $sandboxState === Security::GRANT_UNREACHABLE;

                return new \WP_REST_Response([
                    'valid'   => false,
                    'message' => $unreachable
                        ? __('WPOS could not be reached to check your permissions, so nothing was migrated. Try again in a moment.', 'ai-agent-for-wpos')
                        : __('Your workspace owner has not given you permission to migrate sites. Ask them to turn on “Migrate sites” for you.', 'ai-agent-for-wpos'),
                ], $unreachable ? 503 : 403);
            }
        }

        if (!$isMigration && ($keyMode === 'copy' || $keyMode === 'move')) {
            return new \WP_REST_Response([
                'valid'   => false,
                'message' => __('That is your account license key. Migrating needs the other site\'s key (WPOS-MIG-…) — WPOS dashboard → its ⋯ menu → Migration key.', 'ai-agent-for-wpos'),
            ], 400);
        }

        /* "Already connected" is what THIS INSTALL believes, and its belief goes
           stale: a site removed from the dashboard keeps a valid-looking
           licence here until the next scheduled revalidation is refused. So the
           guard stands for the accidental paste and stands down for a
           deliberate one — force_connect is set only after the licence screen
           has shown this refusal and the user has clicked past it. Without the
           bypass, the moment someone most needs to connect this install again —
           just after removing it — was the moment this said no, and the only
           way through was to wait for a cron. The server still decides: the
           key is validated, the site limit still applies, and a key that is not
           valid is refused there. */
        $forceConnect = filter_var($request->get_param('force_connect'), FILTER_VALIDATE_BOOLEAN);

        /* THE ANSWER TO "this install already has a site on it".
         *
         * A full migration drops every table here and deletes the files the
         * source does not have, so Migration\Guard refuses an occupied
         * destination unless somebody says yes. This screen used to have no way
         * to say it — it sent `confirm: false` unconditionally and pointed the
         * user at Settings, which has no confirmation step either. The result
         * was the dead end this flag exists to end: the licence half of the
         * migration ran (the key is spent, this install is disconnected) and
         * the clone was refused, leaving "confirm the replacement to go ahead"
         * on a screen holding nothing to confirm it with.
         *
         * Set only by the licence screen's replace checkbox, which is shown
         * with the count of what is about to be destroyed, read from
         * /migrate/inspect. Absent — an older bundle, a scripted call — it is
         * false and the guard still refuses, so nothing that used to be
         * protected stops being. */
        $confirmReplace = filter_var($request->get_param('confirm_replace'), FILTER_VALIDATE_BOOLEAN);

        /* Every account key that is not an explicit migration reaches this
           guard, not only one that says 'reconnect'. The two mismatch branches
           above have already returned for 'copy' and 'move', so what is left is
           a reconnect or a request that did not say — and a request that did
           not say must not be the one that skips the check. It used to be: an
           absent key_mode arrived as '', matched no branch at all, and went
           straight to /validate with the pasted key, which is precisely the
           takeover this exists to stop. The schema refuses a value that is not
           one of the three, so the only way in here is with no mode at all —
           and that way in is now guarded rather than exempt. */
        if (!$isMigration && Security::hasValidLicense()) {
            /* THE ACCOUNT THAT OWNS THE KEY IS ASKED, not this install's cache.
               hasValidLicense() is a stored verdict: it stays TRUE after the
               site is removed from the dashboard, until a scheduled validation
               is refused. That is why force_connect existed — a blind bypass so
               the removed site was not locked out while its cache went stale.
               Blind was the whole problem. It also let a site that was still
               perfectly connected be "connected as a new site" on one extra
               click, which does nothing but re-register the row it already had.
               One GET settles it, and the question is asked with the licence
               this install ALREADY HOLDS, not the one being pasted. "Was this
               site removed?" is a question about the account it belongs to now.
               Asked with the pasted key it means something else entirely — a
               key from a SECOND account answers "no site of mine at that
               address" for an install that is perfectly connected to the
               first, and the refusal that should have said "clear the licence
               first" waves the takeover through. */
            /* THE INSTALL'S key, not the caller's.
             *
             * siteIsLiveOnAccount() is documented to take "the one this install
             * already holds" — asked with anything else it answers a different
             * question. Once keys became per-person, getLicenseKey() here meant
             * the guard judged the install by whoever was logged in.
             *
             * The bypass that opens: a manager who once connected this install
             * under their own workspace Y still has Y-key in their meta, and a
             * clear cannot reach another user's meta. The site is later
             * reconnected by the owner under workspace X. The manager signs in
             * and pastes any Y key — $liveOnAccount is read from THEIR key, so
             * Y has no site at this URL and it answers false instead of the
             * true it would have given for X. Neither refusal fires and the
             * request falls through to /validate with intent 'connect', which
             * is precisely the cross-account takeover this block exists to
             * stop. Only the pasted-key question below wants a person's key. */
            $liveOnAccount = self::siteIsLiveOnAccount(Security::getSiteLicenseKey());

            /* SAME WORKSPACE IS NOT A TAKEOVER.
             *
             * Asked a second time with the key being PASTED rather than the one
             * stored, which answers a different and narrower question: does the
             * account behind THIS key already hold a live site at this address?
             *
             *   - A manager or operator assigned this site: yes. Their key
             *     belongs to the same workspace the site already sits in, so
             *     connecting with it re-points the install at a colleague's
             *     credential. Nothing is taken from anybody, and refusing it was
             *     what stopped an assigned member from ever using their own key.
             *   - A DIFFERENT account's key: no. Their workspace has no site at
             *     this URL, so this stays refused and the takeover the block
             *     above exists to stop is still stopped.
             *   - The key already stored: yes, and re-pasting it is harmless.
             *
             * Entitlement is still the backend's call, not this one. A member of
             * the right workspace who was never assigned THIS site gets through
             * here and is refused there — "You have not been assigned to this
             * site" — which is the layer that can actually see assignments. */
            /* Asked in BOTH cases, not only when the account confirmed the site.
             *
             * It used to be computed only for `$liveOnAccount === true`, which
             * left the assigned member refused by the OTHER branch: a manager
             * who had been given the site and its WordPress login pasted their
             * key, the backend could not verify the STORED key for a moment, and
             * they were told "this site looks already connected, so there is
             * nothing to reconnect" — about a site that is theirs to work on.
             *
             * The question this answers does not depend on which way the first
             * one went, so neither should asking it. Costs one extra call on the
             * unverified path, which already carries an 8s budget. */
            $pastedKeyOwnsThisSite = self::siteIsLiveOnAccount($licenseKey);

            if ($pastedKeyOwnsThisSite === true) {
                /* Same workspace, and the site is already on it. This is a
                   colleague connecting with their own credential, not a
                   takeover — fall through and let the backend decide whether
                   THIS member was assigned THIS site. */
                Security::logEvent('license_connect_same_workspace', [
                    'liveOnAccount' => $liveOnAccount === null ? 'unverified' : ($liveOnAccount ? 'live' : 'removed'),
                ]);
            } elseif ($liveOnAccount === true) {
                /* Still a live site on the account it belongs to, and the pasted
                   key is not of that workspace: nothing was removed, so there is
                   nothing to connect and no way past. Switching accounts goes
                   through Clear license, which is what the message says and the
                   only route that lets the current account see the site leave. */
                /* No `code`: this verdict came FROM the account, so there is
                   nothing for the screen to overrule and no escape link to
                   offer. Only the unverified branch below is escapable. */
                return new \WP_REST_Response([
                    'valid'   => false,
                    'message' => __('This site is already connected — nothing to do. To bring a different site here, use "Migrate a site". To switch accounts, clear the license first.', 'ai-agent-for-wpos'),
                ], 400);
            }

            /* The backend could not answer — offline, unreachable, a key it does
               not recognise. Falling back to the cached verdict keeps the old
               behaviour exactly: refuse, and let a deliberate second click
               through, because a site that cannot reach its backend must not be
               locked out of pasting a key by a check that never completed. */
            if ($pastedKeyOwnsThisSite !== true && $liveOnAccount === null && !$forceConnect) {
                /* The one refusal on this route that the user may overrule, and
                   the code says so. The licence screen no longer decides for
                   itself when to offer "connect this site anyway" — it offers it
                   for this answer and no other, because this is the only one
                   read off a local belief that goes stale the moment a site is
                   removed from the dashboard. */
                /* Worded as the uncertainty it is. It used to state that the
                   site "looks already connected" — an assertion, from a check
                   that had just failed to complete, and the one message the
                   user got when the licence really had been removed. Now that
                   a definite "your stored key is dead" answers false above,
                   this branch is only ever reached when WPOS could not be
                   reached at all, and it says so. */
                return new \WP_REST_Response([
                    'valid'   => false,
                    'code'    => 'already_connected_unverified',
                    'message' => __('We could not reach WPOS to check whether this site is still connected, so nothing was changed. Check the connection and try again — or, if you know this site was removed from your account, connect it anyway.', 'ai-agent-for-wpos'),
                ], 400);
            }

            /* $liveOnAccount === false: the account has no live site at this
               address. Whatever this install still believes, it was removed —
               this is the case the escape was written for, and it no longer
               needs an escape. */
        }

        if ($isMigration) {
            /* Which of the two things the key does, chosen on the onboarding
               screen. 'copy' ADDS this site carrying a copy of the source's
               chats, connectors and settings, leaving the source connected —
               what someone handed a key almost always means. 'move' relocates
               the site itself, for a re-domaining. Sent explicitly so the
               backend never has to guess; it falls back to 'move' only for
               plugins too old to say. */
            /* 'migrate' is the default because it is the one that does only
               what the screen says. It brings the source's work here — pages,
               builder content, plugin files, chats, connectors — and connects
               nothing: no licence is written, no site is switched on, and the
               source keeps its licence and its place in the dashboard.
               Connecting is the account key, pasted afterwards on the Connect
               tab, which is a second deliberate act rather than a consequence.
               'copy' still connects on the spot and 'move' still relocates the
               licence and tombstones the source; both are asked for by name. */
            $requested = (string) $request->get_param('key_mode');
            $mode = in_array($requested, ['move', 'reconnect', 'copy'], true) ? $requested : 'migrate';

            /* Read the source's WordPress content BEFORE the licence moves.
               A move relocates the source row onto THIS url, so afterwards the
               key resolves to a site sitting here with this install's own MCP
               key — the export then read this site back to itself and the pages
               never arrived. Fetched first, the row is still at its own address.
               Read-only, so paying for it before knowing the migration succeeds
               costs nothing but a few seconds.

               A RECONNECT is the one case with nothing to read. The key names
               THIS install, and its pages never went anywhere — they are in the
               MySQL this code is running against. Asking anyway made the backend
               export a site whose licence had just been cleared, which is the
               one state it cannot export from (no MCP credentials →
               source_unreachable), and the reconnect then reported "the site's
               pages could not be transferred" over the top of having actually
               worked. The user's way past it was to paste the key a second time,
               which only looked like a fix because the first paste had already
               connected them. */
            /* READ NOW, OR LET THE WORKER READ IT LATER.
             *
             * The transfer no longer happens inside this request — it is queued
             * and run without a browser attached, because a migration takes
             * minutes and every proxy in front of PHP cuts the browser off long
             * before that with an HTML 504 the screen could only report as "a
             * security plugin is blocking the REST API" (see Transfer\Job).
             *
             * Which leaves one thing that still has to happen HERE. A licence
             * 'move' RELOCATES the source row onto this url, so a worker
             * reading the source ten seconds from now would resolve the key to
             * a site sitting here with this install's own MCP key and export
             * this site to itself. For that one mode the source is read while
             * the row is still at its own address, and the page is spooled to
             * disk for the worker.
             *
             * 'migrate' and 'copy' move no row, so the worker reads the source
             * itself and this request stays a few hundred milliseconds long —
             * which matters, because the export call alone allows itself 90
             * seconds and would have been enough to trip the timeout on its
             * own. */
            $pending = $mode === 'move'
                ? Migration\Bridge::prefetch((string) $licenseKey)
                : null;

            /* The key this site already holds, sent so the backend knows WHO is
               moving the site.

               A migration key names a site, never a person — there is one per
               site and the owner, the agency manager and the operator all copy
               the same string. Without this the backend could only answer with
               the account's key, so every migrated site activated on the
               OWNER's licence: an operator moved a site and from then on their
               chat spent the agency's pool while the plugin showed the agency's
               balance instead of their own allowance.

               Empty on a site that has never been connected, which is exactly
               the case the onboarding screen's licence field now covers. */
            $response = self::callBackend('/api/license/migrate', [
                'migrationKey'  => $licenseKey,
                'siteUrl'       => home_url(),
                'siteTitle'     => get_bloginfo('name'),
                'wpVersion'     => get_bloginfo('version'),
                'pluginVersion' => WPOS_VERSION,
                'edition'       => \WPOS\Core\Edition::current(),
                'features'      => \WPOS\Core\Edition::features(),
                'mode'          => $mode,
                /* The person's own key if the screen collected one, otherwise
                   whatever this site is already connected with. The typed one
                   wins: a site handed from the owner to an operator holds the
                   OWNER's key, so preferring the stored one would answer
                   "owner" for every operator who ever migrates onto it — which
                   is the bug this field exists to close. */
                'licenseKey'    => $memberKey !== '' ? $memberKey : Security::getLicenseKey(),
                /* THIS INSTALL'S OWN MCP KEY, and it is what lets a migration
                   land on a site that is already live here.
                   `siteUrl` above is a field in this request body, and the
                   migration key is what authenticates the call — so the backend
                   cannot know the caller is standing where it says it is. Held
                   only by that claim, one leaked WPOS-MIG- string could name any
                   other site on the account and have its row vacated while that
                   WordPress kept running, silently cut off.
                   The install's own credential settles it: only the WordPress at
                   that URL has this value, so sending it proves "I am the site
                   you are about to replace" — which is exactly true, because
                   this code is running on it. Empty on an install that has never
                   connected, which needs no proof: there is no occupant row to
                   displace. */
                'destinationKey' => Security::getMcpApiKey(),
                'installId' => Security::getInstallId(),
            ]);
        } else {
            // Call backend to validate
            $response = self::callBackend('/api/license/validate', [
                'licenseKey' => $licenseKey,
                'siteUrl' => home_url(),
                'siteTitle' => get_bloginfo('name'),
                'wpVersion' => get_bloginfo('version'),
                'pluginVersion' => WPOS_VERSION,
                'edition' => \WPOS\Core\Edition::current(),
                'features' => \WPOS\Core\Edition::features(),
                /* WHO IS AT THE KEYBOARD, so the affordances that come back
                   are theirs and not the owner's.

                   A site holds ONE licence key, and assigning a site to a
                   member deliberately does not clear it — so on the ordinary
                   site, connected with the owner's ACCOUNT key, the backend can
                   resolve no member from the key alone and answers the owner's
                   view: every panel allowed. /license-info has sent this for a
                   while and validate had not, and the plugin caches whichever
                   of the two answered LAST — so a Reconnect flipped the cached
                   member back to the owner and the Handoff tab reappeared for
                   somebody who may not hand sites over.

                   The backend ignores it unless the WordPress user is actually
                   assigned this site (resolveMemberByWpUserId + canAccessSite):
                   being sat in front of a site is not the same as having been
                   given it. */
                'wpUserId' => get_current_user_id(),
                /* A key arrived in the request, so a person is connecting this
                   site right now. That is the one thing allowed to bring back a
                   site removed from the dashboard — see registerSite's `intent`. */
                'intent' => 'connect',
                // One site, one workspace: identifies this install across URL changes.
                'installId' => Security::getInstallId(),
            ]);
        }

        if (is_wp_error($response)) {
            Security::logEvent('license_validation_error', [
                'error' => $response->get_error_message(),
            ]);

            return new \WP_REST_Response([
                'valid' => false,
                'message' => $response->get_error_message(),
            ], 400);
        }

        $valid = !empty($response['valid']);

        /* What this site is keyed on from here.
         *
         * A migration key authenticates the move and nothing after it: the
         * token endpoint, MCP registration and every scheduled re-validation
         * speak license keys. The backend hands the account's real one back in
         * the migrate response, and storing anything else would leave the site
         * connected but holding a credential nothing else recognises — chat
         * would fail at the first token request, long after the success
         * message. A migration that somehow answers without one is therefore
         * refused rather than half-applied. */
        /* A MIGRATION THAT CONNECTS NOTHING.
         *
         * The backend answers `connected: false` for key_mode 'migrate', and
         * that answer deliberately carries no licence key — there is nothing
         * here to activate with, by design rather than by failure. So this
         * returns before every line below that writes licence state: no key
         * stored, no token, no domain lock, no MCP registration, no
         * markLicenseValidated. The site is exactly as connected as it was a
         * moment ago, which for a fresh install is not at all.
         *
         * What DOES happen is the transfer, which is the whole request: the
         * pages, the builder content, the plugin files and the settings all
         * land, and the licence screen then sends the user to the Connect tab
         * to finish with their account key.
         *
         * Ordered before the `licenseKey === ''` refusal below on purpose. That
         * refusal exists because a CONNECTING migration without a key leaves a
         * site that believes it is set up and cannot authenticate anything;
         * here the absence is the contract, and running the refusal first would
         * reject every migration this branch was written for. */
        if ($valid && $isMigration && ($response['connected'] ?? true) === false) {
            /* And the licence this install used to hold goes.
             *
             * Not writing a NEW key was never enough on its own. An install
             * that was already connected kept its old key, token and site id
             * while its content was replaced by another site's — a
             * registration still describing a site that no longer exists here,
             * which goes on validating, goes on spending against whoever owns
             * it, and hands the next person a working credential for the wrong
             * site. Migrating ends disconnected, always, whatever the install
             * was before; the account key on the Connect tab is what makes it a
             * site again.
             *
             * Before the transfer now, where it used to be after it. The
             * transfer is no longer part of this request — it is queued below
             * and run by a worker minutes from here — and a clear that waited
             * for the worker would never happen at all on a site whose worker
             * could not be started. Nothing the worker does needs the licence:
             * it authenticates with the pasted migration key, relays its files
             * through the backend with the same key, and reports its widget map
             * with it. */
            SettingsApi::clearLicenseStateForMigration();

            /* THE MIGRATION ITSELF, HANDED OFF.
             *
             * This used to run right here, inline, and the browser held the
             * connection open for every minute of it: a dozen plugin
             * directories and a theme pulled across the network, a media
             * library unpacked, thousands of posts written. No proxy allows
             * that. Nginx cuts a request off at 60 seconds, Cloudflare at 100,
             * most managed hosts sooner — and what the browser gets back is the
             * proxy's own HTML error page, which this screen could only report
             * as "Site returned HTTP 504, not JSON — a security plugin or
             * server error is blocking the REST API." Nothing was blocking
             * anything; the migration was running underneath that sentence and
             * usually finished. The user's next move, pasting the key again,
             * then started a SECOND run over a half-cleared site.
             *
             * So the work goes to a request of its own with nothing waiting on
             * it, and the screen follows it on /transfer/status — which it was
             * already polling for the progress bar. */
            /* A source that was read HERE and could not be read is already
               decided — there is nothing to queue, and queueing anyway would
               send the worker to read it a second time from an address the
               licence may since have moved off. */
            /* A 'move' whose source could not be described before the licence
               relocated is already decided: there is nothing to queue, and
               queueing anyway would send the worker to read the key from an
               address it has since moved onto — this one. */
            $queued = ($mode === 'move' && $pending === null)
                ? ['queued' => false, 'message' => __('The site being copied could not be reached, so its content was not brought across. Its licence has moved; run the migration again from Settings to bring the content.', 'ai-agent-for-wpos')]
                : Migration\Bridge::queue((string) $licenseKey, [
                    'mode'     => $mode,
                    'manifest' => $pending,
                    /* The onboarding screen NOW HAS the replace-confirmation
                       step, and this is it arriving. It used to be a hard
                       false, on the reasoning that this screen is reached on an
                       install that has just been set up — but "just set up" was
                       an assumption nothing checked, and the sites that broke
                       it are exactly the ones people migrate onto: a host's
                       one-click WordPress with its demo content, a staging copy
                       being refreshed, an install somebody has been using.
                       Those were refused with a sentence asking for a
                       confirmation no screen could give, after the licence had
                       already been spent — a dead end, not a guard.

                       Still false unless the user ticked the box, so an
                       accidental paste on a real site is refused exactly as
                       before. See Migration\Guard. */
                    'confirm'  => $confirmReplace,
                ]);

            $transfer = !empty($queued['queued'])
                ? [
                    /* Not true and not false: the answer does not exist yet.
                       The screen reads `queued` and keeps watching rather than
                       announcing an outcome it has not been told. */
                    'ran'     => null,
                    'queued'  => true,
                    'message' => '',
                    'summary' => [],
                    /* WHICH ENGINE TOOK IT, and what that engine cannot carry.
                       Sent with the QUEUEING rather than only with the ending,
                       because the choice is already made here and the screen is
                       about to watch a bar for several minutes: a user who will
                       be told afterwards that users and comments did not cross
                       is better told while there is still a decision to make.
                       Empty for the full clone. See Migration\Bridge. */
                    'engine'  => (string) ($queued['engine'] ?? ''),
                    'note'    => (string) ($queued['note'] ?? ''),
                    'limits'  => (array) ($queued['limits'] ?? []),
                ]
                : [
                    'ran'     => false,
                    'queued'  => false,
                    'message' => (string) ($queued['message'] ?: ($pending['message'] ?? '')),
                    'summary' => [],
                    'engine'  => (string) ($queued['engine'] ?? ''),
                    'note'    => (string) ($queued['note'] ?? ''),
                    'limits'  => (array) ($queued['limits'] ?? []),
                    /* WHY it did not run, as a code rather than a sentence.
                       One value is actionable — 'destination_not_empty' means
                       "ask, then send confirm_replace" — and the screen cannot
                       tell that apart from an unreachable source by reading
                       prose. Everything else the screen treats as it always
                       did. */
                    'reason'  => (string) ($queued['reason'] ?? ''),
                ];

            Security::logEvent('site_migrated_pending_license', [
                'siteId'  => $response['siteId'] ?? null,
                'queued'  => !empty($queued['queued']),
            ]);

            return new \WP_REST_Response([
                'valid'     => true,
                /* False, and it is the field the screen turns on. `valid` says
                   the key was good and the work arrived; `connected` says this
                   install is still not a site, which is the next thing the user
                   has to do and the thing they would otherwise assume was
                   already done. */
                'connected' => false,
                'migrated'  => true,
                'message'   => (string) ($response['message'] ?? ''),
                'content'   => $transfer,
            ]);
        }

        $effectiveKey = $isMigration
            ? (string) ($response['licenseKey'] ?? '')
            : (string) $licenseKey;

        if ($valid && $isMigration && $effectiveKey === '') {
            Security::recordLicenseAudit('migration_missing_license_key', [
                'source' => 'interactive_validation',
            ]);
            return new \WP_REST_Response([
                'valid'   => false,
                'message' => __('The migration completed but the server did not return a license key. Please try again.', 'ai-agent-for-wpos'),
            ], 502);
        }

        if ($valid) {
            /* Everything a successful connect stores lives in applyConnection(),
               so the email + code sign-in (EmailLoginApi) stores exactly the same. */
            if (!self::applyConnection((string) $effectiveKey, $response)) {
                // PG-001: no usable encryption key; nothing was stored.
                return Security::encryptionUnavailableError();
            }

            /* The site's own WordPress work — pages, snippets, components,
               templates — which the key alone cannot carry: it lives in the
               SOURCE site's MySQL, not in WPOS. Pulled here, now, because the
               MCP key above has just been registered and the pasted key is
               still in hand to authenticate the read.
               Deliberately after everything else and never fatal: the licence
               is applied and the site is connected by this point, so a source
               that is offline costs a line in the response, not the activation. */
            /* `$pending === null` is a reconnect — nothing was read because
               there was nothing to read. `reconnected` is the backend saying
               the same thing about a key pasted back into its own site through
               one of the other tabs: the row was revived where it already was,
               so whatever was fetched describes this install and applying it
               here would be a site copying itself. Both leave `content` null,
               which the licence screen reads as "no transfer was due" and
               carries straight on into WPOS. */
            /* A COPY or a MOVE, and both are queued for the same reason a plain
               migration is: the work is minutes long and this request is not
               allowed to be. The difference between them is only WHERE page one
               of the source came from — a move read it above, before the row
               relocated, and hands it to the worker on disk; a copy leaves the
               worker to read it. See Transfer\Job. */
            /* `$mode` exists only on the migration path, which is why it is
               read after `$isMigration` and never on its own. */
            $due = $isMigration && $mode !== 'reconnect' && empty($response['reconnected']);

            if ($due && $mode === 'move' && $pending === null) {
                /* The one case that is already decided: the source had to be
                   described before its licence relocated, and it could not be.
                   Nothing to queue — see Migration\Bridge. */
                $transfer = [
                    'ran'     => false,
                    'message' => __('The site being copied could not be reached, so its content was not brought across.', 'ai-agent-for-wpos'),
                    'summary' => [],
                ];
            } elseif ($due) {
                $queued = Migration\Bridge::queue((string) $licenseKey, [
                    'mode'     => $mode,
                    'manifest' => $pending,
                    /* Same answer, same screen. A 'copy' or a 'move' replaces
                       this install exactly as a plain migration does, so a
                       destination holding content is refused here for the same
                       reason and has to be confirmed in the same way. */
                    'confirm'  => $confirmReplace,
                ]);
                /* The same three fields as the branch above, for the same
                   reason — see its note. */
                $engineFields = [
                    'engine' => (string) ($queued['engine'] ?? ''),
                    'note'   => (string) ($queued['note'] ?? ''),
                    'limits' => (array) ($queued['limits'] ?? []),
                ];
                $transfer = !empty($queued['queued'])
                    ? ['ran' => null, 'queued' => true, 'message' => '', 'summary' => []] + $engineFields
                    : ['ran' => false, 'queued' => false, 'message' => (string) $queued['message'], 'summary' => [], 'reason' => (string) ($queued['reason'] ?? '')] + $engineFields;
            }
        } elseif (array_key_exists('valid', $response)) {
            // The backend explicitly answered "not valid" — a genuine
            // rejection of this key, safe to clear local state. (#1172)
            delete_transient('wpos_license_status');
            delete_option('wpos_license_token');

            Security::recordLicenseAudit('license_state_cleared', [
                'source' => 'interactive_validation_invalid',
                'reason' => $response['message'] ?? 'Unknown',
            ]);
        } else {
            // 2xx response WITHOUT the contract's `valid` key (proxy page,
            // API drift): truth unknown — report failure to the caller but do
            // NOT clear the stored token. (#1172)
            Security::recordLicenseAudit('license_validation_anomalous_response', [
                'source' => 'interactive_validation',
            ]);
        }

        return new \WP_REST_Response([
            'valid' => $valid,
            /* Every path that reaches here either connected the site or failed
               to; the one that deliberately does neither returned above. Stated
               anyway so the screen never has to infer it from `valid`. */
            'connected' => $valid,
            'message' => $response['message'] ?? '',
            'features' => $response['features'] ?? [],
            'plan' => $response['plan'] ?? null,
            'credits' => $response['credits'] ?? null,
            'limits' => $response['limits'] ?? null,
            /* So the onboarding screen can say what actually happened. Arriving
               with another site's chat history is a surprising enough outcome
               that it should be stated, not left for the user to discover. */
            'migrated' => $valid && $isMigration,
            'movedFrom' => $isMigration ? ($response['movedFrom'] ?? null) : null,
            'copied' => $valid && $isMigration && !empty($response['copied']),
            /* What of the source's WordPress actually landed here — pages,
               snippets, components — and, when it didn't, why. The licence part
               of a transfer can succeed while this part cannot (an offline
               source), and the difference is the whole thing the user is
               looking for on screen. */
            'content' => $transfer ?? null,
        ] + self::refusalDetails($valid, $response));
    }

    /**
     * Why a connect was refused, when the backend said: `code` (its reason,
     * e.g. site_owned_by_another_workspace) and where to get help. Lets the
     * licence screen offer "Contact support" instead of a generic error.
     *
     * @param bool  $valid
     * @param array $response backend body
     * @return array
     */
    /**
     * Store a connection the backend has just accepted: the licence key (encrypted,
     * per user), the signed licence token, the site id, the MCP key registration,
     * the domain lock and the caches. The success branch of validateLicense(),
     * moved here unchanged so EmailLoginApi stores exactly what a pasted key does.
     *
     * @param string $effectiveKey The account / member licence key to store.
     * @param array  $response     The decoded /api/license/validate body (valid = true).
     * @return bool False when no encryption key is usable (nothing was stored).
     */
    public static function applyConnection(string $effectiveKey, array $response): bool {
        // Ensure license key is stored in options immediately after successful validation.
        // This fixes a race condition where the user clicks "Validate" (which sends
        // the raw key via AJAX) before the WordPress settings form is saved, causing
        // Security::getLicenseKey() to return empty when the chat page tries to
        // generate a WebSocket connection token.
        if (!empty($effectiveKey)) {
            /* Unconditional, because there are two places this has to land
             * and comparing only one of them left the other empty.
             *
             * $storedKey is now the CALLER'S key, so it can match while the
             * site slot holds nothing: admin A connects (meta and option
             * both K), admin B clears the licence — which drops the option
             * and B's meta but cannot touch A's — and A re-pastes K. The
             * comparison matched, nothing was written, and the option
             * stayed absent: A's own session worked while revalidation
             * logged no_license_key, UpdateChecker stopped seeing a key so
             * plugin updates died, and every backend-authenticated request
             * (user 0) read "License not configured".
             *
             * setLicenseKeyForCurrentUser() is idempotent — two writes of
             * the same value — so the guard bought nothing worth that. */
            if (!Security::setLicenseKeyForCurrentUser($effectiveKey)) {
                // PG-001: no usable encryption key; nothing was stored.
                return false;
            }
        }

        // SECURITY: Store the signed license token from backend
        // This prevents users from manipulating a simple transient
        if (!empty($response['licenseToken'])) {
            update_option('wpos_license_token', $response['licenseToken']);
        }

        /* The balance cached against whatever key was here before. Same
           reason as the Settings path: the badge reads this for five
           minutes, and connecting as a different person left it reporting
           the previous person's credits long after the key, the token and
           the site claim had all changed hands. */
        self::clearLicenseInfoCache();

        // Remember the WPOS account address that owns this licence. It is
        // the default destination for handoff password resets — see
        // Security::handoffRecoveryEmail() for why admin_email won't do.
        Security::rememberAccountEmail($response);

        // Fast-path status cache + durable last-known-good stamp (#1172)
        Security::markLicenseValidated('interactive_validation');
        // License re-activated → clear any prior connection-rejected flag so
        // the app leaves LicenseOnboarding immediately on the next load.
        delete_transient('wpos_connection_rejected');

        // Drop any previously cached chat session token (it may have been
        // minted before this license/site was valid, e.g. an empty or
        // rejected token from before the key was added) so the next
        // getConnectionToken() call fetches a fresh one against the
        // now-valid license instead of serving a stale token for up to
        // 14 more minutes and causing spurious 401s on /api/conversations.
        $userId = get_current_user_id();
        delete_transient('wpos_connection_token_' . $userId);
        delete_transient('wpos_account_email_' . $userId);

        // Mark that this site has activated at least once. Persistent + never
        // cleared on key removal (only on uninstall) — drives the onboarding
        // screen's "Welcome back" (reconnect) vs "Welcome" (brand-new) copy.
        update_option('wpos_activated_before', '1', false);

        // Seed the license-info cache from this validation response so the
        // immediate post-onboarding reload (LicenseOnboarding reloads the page
        // on success) can inject the credits balance into the React config
        // (`creditsBalance` in ReactChatPage reads $info['credits']['balance']).
        // Without this, a freshly-added site whose account is out of credits
        // shows NO credits-exhausted modal: creditsBalance is empty, and the
        // WS refuses to connect a zero-credit account so credits_info /
        // credits_exhausted never arrive either — credits stays null forever.
        if (isset($response['credits']['balance']) && is_numeric($response['credits']['balance'])) {
            self::writeLicenseInfoCache($response);
        }

        // SECURITY: Register domain lock - ties license to this domain
        \WPOS\Security\DomainLock::registerDomain();

        // Auto-generate MCP API key if not already set
        $mcpApiKey = Security::ensureMcpApiKey();

        // Store site ID if provided
        if (!empty($response['siteId'])) {
            update_option('wpos_site_id', $response['siteId']);

            // SECURITY: Register MCP credentials with backend
            // This allows the backend to securely store and use our MCP API key
            // instead of exposing it in browser JavaScript
            self::registerMcpWithBackend(
                $effectiveKey,
                $response['siteId'],
                $mcpApiKey,
                Security::getFigmaApiKey(),
                Security::getWooConsumerKey(),
                Security::getWooConsumerSecret(),
                Security::getStitchApiKey(),
                Security::getFigmaOfficialApiKey(),
                Security::getMondayApiKey(),
                Security::getShutterstockApiKey()
            );
        }

        Security::logEvent('license_validated', [
            'features' => $response['features'] ?? [],
            'siteId' => $response['siteId'] ?? null,
        ]);

        return true;
    }

    public static function refusalDetails(bool $valid, $response): array {
        if ($valid || !is_array($response) || empty($response['reason']) || !is_string($response['reason'])) {
            return [];
        }
        $out = ['code' => sanitize_key($response['reason'])];
        $support = isset($response['supportUrl']) ? esc_url_raw((string) $response['supportUrl'], ['https']) : '';
        if ($support !== '') {
            $out['supportUrl'] = $support;
        }
        return $out;
    }

    /**
     * Background re-validation of license when token expires.
     * Called by wp-cron via the 'wpos_revalidate_license' action.
     *
     * Failure semantics (#1172): only an EXPLICIT `valid: false` answer from
     * the backend clears local license state. Network errors, 5xx and
     * malformed responses reschedule a retry with backoff and leave the
     * last-known-good state in place — the outage grace window in
     * Security::hasValidLicense() keeps the site working meanwhile.
     */
    public static function revalidateLicense(): void {
        $licenseKey = Security::getLicenseKey();
        if (empty($licenseKey)) {
            Security::logEvent('revalidation_skipped', ['reason' => 'no_license_key']);
            return;
        }

        $response = self::registerSiteWithBackend();

        if (is_wp_error($response)) {
            Security::logEvent('revalidation_failed', [
                'error' => $response->get_error_message(),
            ]);
            self::scheduleRevalidationRetry('backend_unreachable');
            return;
        }

        if (!empty($response['valid'])) {
            Security::logEvent('revalidation_success');
            delete_option('wpos_revalidation_retry_count');
            return;
        }

        if (!array_key_exists('valid', $response)) {
            // 2xx body without the contract's `valid` key — anomalous, not
            // proof of revocation. Retry instead of detaching. (#1172)
            Security::recordLicenseAudit('revalidation_anomalous_response', [
                'source' => 'cron_revalidation',
            ]);
            self::scheduleRevalidationRetry('anomalous_response');
            return;
        }

        // Backend explicitly said the license is no longer valid — the one
        // non-manual path that may clear stored state. (#1172)
        delete_transient('wpos_license_status');
        delete_option('wpos_license_token');
        delete_option('wpos_revalidation_retry_count');

        Security::recordLicenseAudit('license_state_cleared', [
            'source' => 'cron_revalidation_invalid',
            'reason' => $response['message'] ?? 'Unknown',
        ]);
    }

    /**
     * Schedule the next background revalidation attempt with exponential
     * backoff: 5 min, 15 min, 45 min, 2¼ h, then capped at 6 h. Keeps a
     * detached-backend outage retrying often enough to recover promptly but
     * never hammers a struggling API. Counter resets on success. (#1172)
     */
    private static function scheduleRevalidationRetry(string $reason): void {
        $attempt = (int) get_option('wpos_revalidation_retry_count', 0) + 1;
        update_option('wpos_revalidation_retry_count', $attempt, false);

        $delay = (int) min(5 * MINUTE_IN_SECONDS * pow(3, $attempt - 1), 6 * HOUR_IN_SECONDS);

        if (!wp_next_scheduled('wpos_revalidate_license')) {
            wp_schedule_single_event(time() + $delay, 'wpos_revalidate_license');
        }

        Security::logEvent('revalidation_retry_scheduled', [
            'reason'  => $reason,
            'attempt' => $attempt,
            'delay'   => $delay,
        ]);
    }

    /**
     * Register (or refresh) this site with the backend via the license
     * validate endpoint.
     *
     * The backend only knows a site once it has been registered through
     * /api/license/validate, which keys the registration on the current
     * home_url() and returns a fresh signed license token. The token endpoint,
     * by contrast, never registers — it only looks the site up. So whenever the
     * site URL drifts from the last-validated value (domain migration,
     * http→https, www toggle, or an ephemeral dev tunnel that gets a new
     * hostname on each restart) the token endpoint starts returning
     * "Site not registered for this license".
     *
     * This helper re-runs validation so the current URL is (re)registered, and
     * persists the returned license token / status transient on success. It is
     * used by the scheduled re-validation and as a self-heal on the token path.
     *
     * @return array|\WP_Error The backend validate response, or WP_Error on failure.
     */
    private static function registerSiteWithBackend(?int $timeout = null) {
        $licenseKey = Security::getLicenseKey();
        if (empty($licenseKey)) {
            return new \WP_Error(
                'wpos_no_license',
                __('No license key configured.', 'ai-agent-for-wpos')
            );
        }

        $response = self::callBackend('/api/license/validate', [
            'licenseKey' => $licenseKey,
            'siteUrl' => home_url(),
            'siteTitle' => get_bloginfo('name'),
            'wpVersion' => get_bloginfo('version'),
            'pluginVersion' => WPOS_VERSION,
            'edition' => \WPOS\Core\Edition::current(),
            'features' => \WPOS\Core\Edition::features(),
            /* Same reason as the connect call above: the affordances in this
               response are cached and read by the Settings panel, so they have
               to describe the person at the keyboard. */
            'wpUserId' => get_current_user_id(),
            /* Re-validating the key we already hold — nobody asked for this,
               so it must not resurrect a site the user removed. */
            'intent' => 'heartbeat',
            'installId' => Security::getInstallId(),
        ], 'POST', [], $timeout);

        if (is_wp_error($response)) {
            return $response;
        }

        if (!empty($response['valid'])) {
            // Refresh the signed license token
            if (!empty($response['licenseToken'])) {
                update_option('wpos_license_token', $response['licenseToken']);
            }

            // Keep the handoff reset destination current on every re-validation,
            // not just interactive activation.
            Security::rememberAccountEmail($response);

            // Refresh the status cache + durable last-known-good stamp (#1172)
            Security::markLicenseValidated('register_site_with_backend');

            // Reconcile the stored site identity with the site the backend
            // registered for the CURRENT url. The backend keys a site record on
            // its url, so when the url changes it mints a NEW site id. If we
            // don't follow it here, wpos_site_id stays pinned to the old id
            // while the connection token (and therefore the authenticated WS
            // session) is bound to the new one — the setup_mcp_for_site
            // handshake then sends a mismatched siteId and the backend rejects
            // it with "Site ID does not match authenticated session". The
            // interactive validate handler already does this; mirror it here so
            // the self-heal and the scheduled re-validation keep the id in sync.
            if (!empty($response['siteId'])) {
                $previousSiteId = get_option('wpos_site_id', '');
                update_option('wpos_site_id', $response['siteId']);

                if ($previousSiteId !== $response['siteId']) {
                    // The site id changed. Drop the cached connection token (it
                    // was minted for the previous identity) so the next request
                    // fetches one bound to the new site, and re-register the MCP
                    // credentials against the new site id.
                    delete_transient('wpos_connection_token_' . get_current_user_id());

                    $mcpApiKey = Security::ensureMcpApiKey();
                    if (!empty($mcpApiKey)) {
                        self::registerMcpWithBackend(
                            $licenseKey,
                            $response['siteId'],
                            $mcpApiKey,
                            Security::getFigmaApiKey(),
                            Security::getWooConsumerKey(),
                            Security::getWooConsumerSecret(),
                            Security::getStitchApiKey(),
                            Security::getFigmaOfficialApiKey(),
                            Security::getMondayApiKey(),
                            Security::getShutterstockApiKey()
                        );
                    }
                }
            }
        }

        return $response;
    }

    /**
     * Return the backend's id for this site, re-registering once when it is
     * missing.
     *
     * `wpos_site_id` is normally written by the interactive activation
     * (validateLicense), but a site can hold a perfectly good license key and
     * still have no site id: dashboard sandboxes are provisioned by writing the
     * key and the signed token straight into the options table, and any partial
     * restore that drops a single option leaves the same hole. Nothing on the
     * chat page notices — hasValidLicense() runs off the token, and the WS token
     * endpoint looks the site up by URL, so the session connects normally. Only
     * the routes that forward `siteId` to the backend break: every Composio /
     * Google / Jotform call answers 400 "License not configured.", which the
     * Connectors panel surfaces as a red banner over the composer the moment the
     * chat opens.
     *
     * Re-running validation is exactly what fills the gap — it re-registers the
     * current URL and persists both a fresh token and the site id. Throttled to
     * one attempt per 5 minutes so a site the backend genuinely can't identify
     * makes one call, not one per request, and never attempted without a key.
     */
    public static function ensureSiteId(): string {
        $siteId = (string) get_option('wpos_site_id', '');
        if ($siteId !== '') {
            return $siteId;
        }

        if (empty(Security::getLicenseKey()) || get_transient(self::SITE_ID_HEAL_LOCK)) {
            return '';
        }
        set_transient(self::SITE_ID_HEAL_LOCK, 1, 5 * MINUTE_IN_SECONDS);

        // 10s, not the default 30: the caller is the chat screen's own render
        // (ReactChatPage::getConfig), so an unreachable backend must cost the
        // admin one short pause, not half a minute of white page.
        $response = self::registerSiteWithBackend(10);
        if (is_wp_error($response)) {
            Security::logEvent('site_id_heal_failed', [
                'error' => $response->get_error_message(),
            ]);
            return '';
        }

        // registerSiteWithBackend() stores the id itself (and re-registers the
        // MCP credentials when it changed) — read back what it persisted.
        $healed = (string) get_option('wpos_site_id', '');
        Security::logEvent('site_id_heal_attempted', ['recovered' => $healed !== '']);

        return $healed;
    }

    /**
     * Request a fresh WebSocket connection token from the backend for the
     * current user and site URL.
     *
     * @param string $licenseKey
     * @return array|\WP_Error
     */
    private static function requestConnectionToken(string $licenseKey) {
        $currentUser = wp_get_current_user();
        return self::callBackend('/api/license/token', [
            'licenseKey' => $licenseKey,
            'siteUrl' => home_url(),
            'userId' => get_current_user_id(),
            'userEmail' => $currentUser->user_email,
            'userName' => $currentUser->display_name,
        ]);
    }

    /**
     * Whether a backend error means "this site is not registered for the
     * license" (HTTP 403 from the token endpoint). Such an error is
     * recoverable by re-registering the site via validation.
     *
     * @param mixed $error
     * @return bool
     */
    private static function isSiteNotRegisteredError($error): bool {
        if (!is_wp_error($error)) {
            return false;
        }

        $data = $error->get_error_data();
        $status = is_array($data) && isset($data['status']) ? (int) $data['status'] : 0;
        if ($status !== 403) {
            return false;
        }

        return stripos($error->get_error_message(), 'not registered') !== false;
    }

    /**
     * Get connection token for WebSocket
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public static function getConnectionToken(\WP_REST_Request $request) {
        // Verify request security
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        // Check if we have a valid license
        $licenseKey = Security::getLicenseKey();
        if (empty($licenseKey)) {
            return new \WP_Error(
                'wpos_no_license',
                __('No license key configured. Please add your license in Settings.', 'ai-agent-for-wpos'),
                ['status' => 403]
            );
        }

        // Ensure MCP API key exists for this connection
        Security::ensureMcpApiKey();

        // Auto-resync MCP credentials if needed (e.g., after settings save wiped the key)
        if (self::needsMcpResync()) {
            self::forceMcpResync();
        }

        // Check cached token.
        //
        // `force` skips it. The client sends that only when the token it was
        // holding was REJECTED by the backend (WS auth_error) rather than
        // merely aged out — in which case the cached copy is very often that
        // same dead token (backend re-issued its signing key, the site was
        // re-registered, the cache outlived the session it belonged to), and
        // handing it back would guarantee a second rejection and drop a
        // perfectly licensed site onto the "Time to reconnect" screen.
        $force = (bool) $request->get_param('force');
        $cachedToken = get_transient('wpos_connection_token_' . get_current_user_id());
        if ($cachedToken && !$force) {
            return new \WP_REST_Response([
                'token' => $cachedToken,
                'cached' => true,
            ]);
        }

        // Request new token from backend
        $response = self::requestConnectionToken($licenseKey);

        // Self-heal: the token endpoint only looks the site up, it never
        // registers. If the site URL has drifted since the last validation the
        // backend returns "Site not registered for this license" (403). Re-run
        // validation to (re)register the current URL, then retry the token
        // request once.
        if (self::isSiteNotRegisteredError($response)) {
            Security::logEvent('token_site_not_registered_reregistering', [
                'site_url' => home_url(),
            ]);

            $revalidate = self::registerSiteWithBackend();
            if (!is_wp_error($revalidate) && !empty($revalidate['valid'])) {
                $response = self::requestConnectionToken($licenseKey);
            }
        }

        if (is_wp_error($response)) {
            Security::logEvent('token_request_error', [
                'error' => $response->get_error_message(),
            ]);

            return $response;
        }

        if (empty($response['token'])) {
            return new \WP_Error(
                'wpos_token_error',
                __('Failed to obtain connection token.', 'ai-agent-for-wpos'),
                ['status' => 500]
            );
        }

        // Cache token
        set_transient(
            'wpos_connection_token_' . get_current_user_id(),
            $response['token'],
            self::TOKEN_CACHE_DURATION
        );

        // The backend just issued a token for this site, so whatever made an
        // earlier mint fail is over. Clear the day-long rejection flag (set in
        // ReactChatPage::getConnectionToken on 401/403) so the next page load
        // computes needsLicense="0" instead of stranding a working site on the
        // "Time to reconnect" screen.
        delete_transient('wpos_connection_rejected');

        Security::logEvent('token_obtained');

        return new \WP_REST_Response([
            'token' => $response['token'],
            'cached' => false,
        ]);
    }

    /**
     * Get plugin status
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public static function getStatus(\WP_REST_Request $request) {
        // Verify request security
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        $licenseStatus = get_transient('wpos_license_status');
        $hasLicense = !empty(Security::getLicenseKey());
        $enabled = get_option('wpos_enabled', true);

        return new \WP_REST_Response([
            'configured' => Security::isConfigured(),
            'hasLicense' => $hasLicense,
            'licenseValid' => $licenseStatus === 'valid',
            'enabled' => $enabled,
            'wsUrl' => Settings::getBrowserWsUrl(),
        ]);
    }

    /**
     * Get license and credit information
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public static function getLicenseInfo(\WP_REST_Request $request) {
        // Verify request security
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        $licenseKey = Security::getLicenseKey();
        if (empty($licenseKey)) {
            return new \WP_REST_Response([
                'valid' => false,
                'message' => __('No license key configured.', 'ai-agent-for-wpos'),
            ]);
        }

        /* Display figures may come from cache; PERMISSIONS NEVER DO.
         *
         * This route is what the Settings panel refreshes from, so it is also
         * the obvious place for a stale grant to re-enter the UI. It cannot:
         * the transient no longer holds a `member` block at all (see
         * writeLicenseInfoCache), and the one attached here is resolved live on
         * this request.
         *
         * The flags it carries stay PRESENTATION ONLY either way — they decide
         * whether a control is drawn, and every route behind those controls
         * asks Security::memberGrantState for itself. */
        /* `?fresh=1` skips it. The panel asks for that when the tab regains
           focus, and there a cached figure is worse than no answer at all: it
           predates the turn the user just watched spend credits, so painting it
           puts the spent credits back on screen. Nothing else passes the param,
           so every other reader still gets the cache — and the live path below
           rewrites it, which leaves the NEXT read correct too (a page reload,
           the Settings panel) rather than only this one. */
        $cachedInfo = $request->get_param('fresh') ? false : self::readLicenseInfoCache();
        if ($cachedInfo) {
            return new \WP_REST_Response(self::withLiveMember($cachedInfo));
        }

        /* wpUserId travels with it, or the credits here disagree with the
         * credits in the session.
         *
         * This response is where the panel gets the FIRST number it paints
         * ($info['credits']['balance'] -> creditsBalance), and the WebSocket
         * sends the session's own figure a moment later. Without the user, the
         * backend can only resolve a member from the KEY — and on a site
         * holding the owner's account key that resolves to nobody, so this
         * answered the owner's whole pool while the session answered the
         * manager's allowance. The balance visibly jumped from one to the other
         * as the socket connected. Sending the user lets both answer the same
         * question. */
        $response = self::callBackend('/api/license/status/' . urlencode($licenseKey), null, 'GET', [
            'siteUrl'  => home_url(),
            'wpUserId' => get_current_user_id(),
        ]);

        if (is_wp_error($response)) {
            return new \WP_REST_Response([
                'valid' => false,
                'message' => $response->get_error_message(),
            ]);
        }

        /* Site is no longer registered — somebody removed it from the
           dashboard. This used to drop two transients and nothing else, which
           closed the "Active" badge but left the key, the token, the site id,
           the domain lock and — the one that actually hurt — handoff mode
           behind. A site removed while handed over then greeted its owner with
           the handoff lock screen, and only told them the licence was gone
           once they had found the password and got past it.

           The full teardown instead, which lifts handoff first (see
           liftHandoffForLicenseClear), so the very next page load lands on the
           reconnect screen rather than behind a password protecting a site
           nobody is managing. */
        if (isset($response['siteRegistered']) && $response['siteRegistered'] === false) {
            Security::recordLicenseAudit('license_gate_closed', [
                'source' => 'backend_site_not_registered',
            ]);
            SettingsApi::clearLicenseStateForRemovedSite();
            return new \WP_REST_Response([
                'valid'       => false,
                'siteRemoved' => true,
                'message'     => __('Site removed. Please revalidate your license to reconnect.', 'ai-agent-for-wpos'),
            ]);
        }

        // Cache for 5 minutes
        self::writeLicenseInfoCache($response);

        return new \WP_REST_Response($response);
    }

    /**
     * Get available plans
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response
     */
    public static function getPlans(\WP_REST_Request $request): \WP_REST_Response {
        // Check cache first
        $cachedPlans = get_transient('wpos_plans');
        if ($cachedPlans) {
            return new \WP_REST_Response($cachedPlans);
        }

        // Call backend for plans
        $response = self::callBackend('/api/license/plans', null, 'GET');

        if (is_wp_error($response)) {
            // SECURITY: Return generic error instead of exposing pricing/plan details
            return new \WP_REST_Response([
                'plans' => [],
                'error' => 'Unable to fetch plans. Please try again later.',
            ], 503);
        }

        // Cache for 1 hour
        set_transient('wpos_plans', $response, HOUR_IN_SECONDS);

        return new \WP_REST_Response($response);
    }

    /**
     * Upload files to backend
     *
     * Proxies multipart file uploads to the backend API.
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public static function uploadFiles(\WP_REST_Request $request) {
        // Verify request security
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        // Check if we have a valid license
        $licenseKey = Security::getLicenseKey();
        if (empty($licenseKey)) {
            return new \WP_Error(
                'wpos_no_license',
                __('No license key configured.', 'ai-agent-for-wpos'),
                ['status' => 403]
            );
        }

        // Check for uploaded files
        $files = $request->get_file_params();
        if (empty($files) || empty($files['files'])) {
            return new \WP_Error(
                'wpos_no_files',
                __('No files uploaded.', 'ai-agent-for-wpos'),
                ['status' => 400]
            );
        }

        // Get connection token for auth
        $token = get_transient('wpos_connection_token_' . get_current_user_id());
        if (empty($token)) {
            // Request a new token
            $currentUser = wp_get_current_user();
            $tokenResponse = self::callBackend('/api/license/token', [
                'licenseKey' => $licenseKey,
                'siteUrl' => home_url(),
                'userId' => get_current_user_id(),
                'userEmail' => $currentUser->user_email,
                'userName' => $currentUser->display_name,
            ]);

            if (is_wp_error($tokenResponse) || empty($tokenResponse['token'])) {
                return new \WP_Error(
                    'wpos_token_error',
                    __('Failed to authenticate for upload.', 'ai-agent-for-wpos'),
                    ['status' => 401]
                );
            }

            $token = $tokenResponse['token'];
            set_transient(
                'wpos_connection_token_' . get_current_user_id(),
                $token,
                self::TOKEN_CACHE_DURATION
            );
        }

        // Build the backend URL
        $apiUrl = Settings::getApiUrl();
        if (empty($apiUrl)) {
            $apiUrl = \WPOS\Core\LegacyProtocol::API_HOST;
        }
        $uploadUrl = rtrim($apiUrl, '/') . '/api/upload';

        // Prepare files for upload
        $uploadedFiles = $files['files'];

        // Handle both single and multiple file uploads
        if (!is_array($uploadedFiles['name'])) {
            // Single file - normalize to array format
            $uploadedFiles = [
                'name' => [$uploadedFiles['name']],
                'type' => [$uploadedFiles['type']],
                'tmp_name' => [$uploadedFiles['tmp_name']],
                'error' => [$uploadedFiles['error']],
                'size' => [$uploadedFiles['size']],
            ];
        }

        // Build multipart body
        $boundary = wp_generate_uuid4();
        $body = '';

        for ($i = 0; $i < count($uploadedFiles['name']); $i++) {
            if ($uploadedFiles['error'][$i] !== UPLOAD_ERR_OK) {
                continue;
            }

            $fileName = $uploadedFiles['name'][$i];
            $fileType = $uploadedFiles['type'][$i];
            $filePath = $uploadedFiles['tmp_name'][$i];

            if (!file_exists($filePath)) {
                continue;
            }

            $fileContent = file_get_contents($filePath);

            $body .= "--{$boundary}\r\n";
            $body .= "Content-Disposition: form-data; name=\"files\"; filename=\"" . $fileName . "\"\r\n";
            $body .= "Content-Type: {$fileType}\r\n\r\n";
            $body .= $fileContent . "\r\n";
        }

        $body .= "--{$boundary}--\r\n";

        // Make the request
        $response = wp_remote_post($uploadUrl, [
            'timeout' => 60,
            'headers' => [
                'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
                'Authorization' => 'Bearer ' . $token,
                \WPOS\Core\LegacyProtocol::HEADER_SITE => home_url(),
                \WPOS\Core\LegacyProtocol::HEADER_VERSION => WPOS_VERSION,
            ],
            'body' => $body,
            'sslverify' => true,
        ]);

        if (is_wp_error($response)) {
            Security::logEvent('upload_error', [
                'error' => $response->get_error_message(),
            ]);

            return new \WP_Error(
                'wpos_upload_error',
                $response->get_error_message(),
                ['status' => 500]
            );
        }

        $code = wp_remote_retrieve_response_code($response);
        $responseBody = wp_remote_retrieve_body($response);
        $decoded = json_decode($responseBody, true);

        if ($code < 200 || $code >= 300) {
            $errorMessage = $decoded['error'] ?? $decoded['message'] ?? __('Upload failed.', 'ai-agent-for-wpos');
            return new \WP_Error(
                'wpos_upload_error',
                $errorMessage,
                ['status' => $code]
            );
        }

        Security::logEvent('files_uploaded', [
            'count' => count($decoded['files'] ?? []),
        ]);

        return new \WP_REST_Response($decoded);
    }

    /**
     * List workspace files from backend
     *
     * Proxies to the backend workspace-files endpoint.
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public static function listWorkspaceFiles(\WP_REST_Request $request) {
        // Verify request security
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        $response = self::callBackendAuthenticated('/api/upload/workspace-files', null, 'GET');

        if (is_wp_error($response)) {
            // Not a server fault: no licence yet (402) or the service failed (502).
            return new \WP_REST_Response([
                'success' => false,
                'message' => $response->get_error_message(),
            ], $response->get_error_code() === 'wpos_no_license' ? 402 : 502);
        }

        return new \WP_REST_Response($response);
    }

    /**
     * Permanently delete several WP Media Library attachments in one
     * request. Each id is individually permission-checked and skipped
     * (not fatal) if it isn't a real attachment or the user can't delete
     * it — the response reports exactly which ids succeeded/failed so the
     * caller doesn't assume a partial batch fully succeeded.
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public static function bulkDeleteMedia(\WP_REST_Request $request) {
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        $ids = $request->get_param('ids');
        if (!is_array($ids) || empty($ids)) {
            return new \WP_REST_Response([
                'success' => false,
                'message' => 'ids must be a non-empty array',
            ], 400);
        }

        $deleted = [];
        $failed = [];
        foreach ($ids as $rawId) {
            $id = absint($rawId);
            if (!$id || get_post_type($id) !== 'attachment' || !current_user_can('delete_post', $id)) {
                $failed[] = $rawId;
                continue;
            }
            // true = force-delete, skip trash (matches the single-item
            // DELETE /wp/v2/media/:id?force=true behavior this replaces).
            if (wp_delete_attachment($id, true)) {
                $deleted[] = $id;
            } else {
                $failed[] = $rawId;
            }
        }

        return new \WP_REST_Response([
            'success' => true,
            'deleted' => $deleted,
            'failed' => $failed,
        ]);
    }

    /**
     * Check which of the supplied filenames already exist in the WP Media
     * Library. Used by the chat composer to block a re-upload of a file
     * that's already present.
     *
     * Each incoming name is normalised with sanitize_file_name() — the same
     * transform WP applies on upload — then matched against the basename of
     * every attachment's `_wp_attached_file` meta (which is stored as
     * `2024/06/name.ext` for subfoldered uploads or just `name.ext` at the
     * root). Matching is by name only: WP's collision suffixes (`-1`, `-2`)
     * make a genuinely different attachment, so those are correctly NOT
     * treated as the same file.
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public static function mediaExists(\WP_REST_Request $request) {
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        $filenames = $request->get_param('filenames');
        if (!is_array($filenames) || empty($filenames)) {
            return new \WP_REST_Response([
                'success' => false,
                'message' => 'filenames must be a non-empty array',
            ], 400);
        }

        global $wpdb;

        // Preserve the caller's ORIGINAL strings as the response keys so the
        // client can map results back to the exact File it picked, while
        // de-duplicating the DB work by sanitized name. `matches` also carries
        // enough detail (id/url/mime/size) for the composer to ATTACH the
        // existing copy from its hosted URL instead of only reporting it —
        // the chat then references the Media Library asset with no re-upload.
        $existing = [];
        $matches = [];
        $checked = []; // sanitized name => attachment ID (int) or false
        foreach ($filenames as $raw) {
            $raw = (string) $raw;
            $name = sanitize_file_name($raw);
            if ($name === '') {
                continue;
            }

            if (!array_key_exists($name, $checked)) {
                $found = $wpdb->get_var($wpdb->prepare(
                    "SELECT pm.post_id FROM {$wpdb->postmeta} pm
                     INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type = 'attachment'
                     WHERE pm.meta_key = '_wp_attached_file'
                       AND (pm.meta_value = %s OR pm.meta_value LIKE %s)
                     LIMIT 1",
                    $name,
                    '%/' . $wpdb->esc_like($name)
                ));
                $checked[$name] = !empty($found) ? (int) $found : false;
            }

            $postId = $checked[$name];
            if ($postId) {
                $existing[] = $raw;
                $url  = wp_get_attachment_url($postId);
                $path = get_attached_file($postId);
                $matches[] = [
                    'name' => $raw,
                    'id'   => $postId,
                    'url'  => $url ?: '',
                    'mime' => get_post_mime_type($postId) ?: '',
                    'size' => ($path && file_exists($path)) ? (int) filesize($path) : 0,
                ];
            }
        }

        return new \WP_REST_Response([
            'success'  => true,
            'existing' => array_values(array_unique($existing)),
            'matches'  => $matches,
        ]);
    }

    /**
     * Register widget with backend (consumes credit for new widgets)
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public static function registerWidget(\WP_REST_Request $request) {
        // Verify request security
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        $widgetId = $request->get_param('widget_id');
        $widgetName = $request->get_param('widget_name');
        $widgetType = $request->get_param('widget_type');

        // Call backend with authentication
        $response = self::callBackendAuthenticated('/api/license/widgets/register', [
            'widgetExternalId' => (string) $widgetId,
            'widgetName' => $widgetName,
            'widgetType' => $widgetType,
            'siteUrl' => home_url(),
        ]);

        if (is_wp_error($response)) {
            Security::logEvent('widget_register_error', [
                'widget_id' => $widgetId,
                'error' => $response->get_error_message(),
            ]);

            return new \WP_REST_Response([
                'success' => false,
                'message' => $response->get_error_message(),
            ], 400);
        }

        if (empty($response['success'])) {
            return new \WP_REST_Response([
                'success' => false,
                'message' => $response['error'] ?? __('Failed to register widget.', 'ai-agent-for-wpos'),
            ], 400);
        }

        // Clear license info cache to refresh credit balance
        self::clearLicenseInfoCache();

        Security::logEvent('widget_registered', [
            'widget_id' => $widgetId,
            'credit_consumed' => $response['creditConsumed'] ?? false,
            'new_balance' => $response['newBalance'] ?? null,
        ]);

        return new \WP_REST_Response([
            'success' => true,
            'widget' => $response['widget'] ?? null,
            'creditConsumed' => $response['creditConsumed'] ?? false,
            'newBalance' => $response['newBalance'] ?? null,
        ]);
    }

    /**
     * Is there a LIVE site at this install's address, on the account the given
     * licence key names?
     *
     * The read-only counterpart to /validate: GET /api/license/status answers
     * `siteRegistered` from an is_active row at this exact URL and writes
     * nothing, so it can be asked before deciding whether a registration is
     * wanted at all. Used by validateLicense() in place of the plugin's own
     * cached "I have a valid licence", which survives the site being removed
     * from the dashboard and is therefore no evidence of anything.
     *
     * @param string $licenseKey  The account key to ask ABOUT — the one this
     *   install already holds, so the answer means "is my site still there".
     *   Passing the key being pasted asks a different question and answers a
     *   takeover with "sure".
     * @return bool|null  true = still a live site here; false = not on the
     *   account; null = no answer (backend unreachable, no key stored, or a key
     *   it does not recognise — /validate reports that properly a moment later).
     */
    public static function siteIsLiveOnAccount(string $licenseKey): ?bool
    {
        // No stored key, nothing to ask about — and nothing to protect either.
        if ($licenseKey === '') {
            return null;
        }

        $response = self::callBackend(
            '/api/license/status/' . rawurlencode($licenseKey),
            null,
            'GET',
            ['siteUrl' => home_url()],
            // Someone is watching a spinner on the licence screen, so this gets
            // a short budget rather than callBackend's 30s cron default. A slow
            // answer is treated as no answer, which falls back to the old
            // escapable refusal — never a lockout.
            8
        );

        /* No answer at all: unreachable, timed out, a non-2xx (callBackend
           turns every one of those into a WP_Error), or a body that is not
           JSON. Nothing was learned, so the caller keeps its cached belief. */
        if (is_wp_error($response) || !is_array($response) || !array_key_exists('valid', $response)) {
            return null;
        }

        /* A 200 saying the key is not valid IS an answer, and it used to be
           read as silence.
         *
         * /license/status answers { valid: false } for a key the account layer
         * does not know — a licence that was deleted, or a site removed along
         * with the key it was issued. That is the exact state this screen
         * exists for: the install still caches "valid" (hasValidLicense() is a
         * stored verdict), so the caller asks, is told the stored key resolves
         * to nothing, and used to conclude "could not check" and refuse the
         * paste with "this site looks already connected" — over the top of a
         * licence the backend had just declared dead. The user pasted a good
         * key and was told to go away.
         *
         * There is nothing to protect in this state: the stored key belongs to
         * no account, so no site can be taken over by replacing it. Answer
         * false — the same answer as "the account has no live site here" — and
         * the paste goes through.
         *
         * The takeover guard is unaffected: it fires on true, which only a
         * successful lookup that also found this URL can produce. */
        if (empty($response['valid'])) {
            return false;
        }

        return !empty($response['siteRegistered']);
    }

    /**
     * Call backend API
     *
     * @param string $endpoint
     * @param array|null $data
     * @param string $method HTTP method (POST or GET)
     * @param array $queryParams Query parameters for GET requests
     * @return array|\WP_Error
     */
    private static function callBackend(string $endpoint, ?array $data = null, string $method = 'POST', array $queryParams = [], ?int $timeout = null) {
        $apiUrl = Settings::getApiUrl();

        // Fallback to default if empty
        if (empty($apiUrl)) {
            $apiUrl = \WPOS\Core\LegacyProtocol::API_HOST;
        }

        $apiUrl = rtrim($apiUrl, '/');
        $url = $apiUrl . '/' . ltrim($endpoint, '/');

        // Add query params for GET requests
        if ($method === 'GET' && !empty($queryParams)) {
            $url = add_query_arg($queryParams, $url);
        }

        $args = [
            // 30s suits the background/cron callers. Anything that runs while a
            // page is rendering passes its own shorter budget — see ensureSiteId().
            'timeout' => $timeout ?? 30,
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                \WPOS\Core\LegacyProtocol::HEADER_SITE => home_url(),
                \WPOS\Core\LegacyProtocol::HEADER_VERSION => WPOS_VERSION,
            ],
            'sslverify' => true,
        ];

        if ($method === 'POST' && $data !== null) {
            $args['body'] = wp_json_encode($data);
            $response = wp_remote_post($url, $args);
        } else {
            $response = wp_remote_get($url, $args);
        }

        if (is_wp_error($response)) {
            return $response;
        }

        $code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);

        if ($code < 200 || $code >= 300) {
            $errorData = json_decode($body, true);
            return new \WP_Error(
                'wpos_api_error',
                $errorData['message'] ?? $errorData['error'] ?? __('API request failed.', 'ai-agent-for-wpos'),
                ['status' => $code]
            );
        }

        $decoded = json_decode($body, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return new \WP_Error(
                'wpos_json_error',
                __('Invalid response from server.', 'ai-agent-for-wpos')
            );
        }

        return $decoded;
    }

    /**
     * Call backend API with JWT authentication
     *
     * @param string $endpoint
     * @param array|null $data
     * @param string $method HTTP method (POST or GET)
     * @return array|\WP_Error
     */
    private static function callBackendAuthenticated(string $endpoint, ?array $data = null, string $method = 'POST') {
        // Get cached token or request new one
        $token = get_transient('wpos_connection_token_' . get_current_user_id());

        if (!$token) {
            // Request a new token
            $licenseKey = Security::getLicenseKey();
            if (empty($licenseKey)) {
                return new \WP_Error(
                    'wpos_no_license',
                    __('No license key configured.', 'ai-agent-for-wpos')
                );
            }

            $tokenResponse = self::requestConnectionToken($licenseKey);

            // Self-heal a drifted/unregistered site URL (see getConnectionToken).
            if (self::isSiteNotRegisteredError($tokenResponse)) {
                $revalidate = self::registerSiteWithBackend();
                if (!is_wp_error($revalidate) && !empty($revalidate['valid'])) {
                    $tokenResponse = self::requestConnectionToken($licenseKey);
                }
            }

            if (is_wp_error($tokenResponse)) {
                return $tokenResponse;
            }

            if (empty($tokenResponse['token'])) {
                return new \WP_Error(
                    'wpos_token_error',
                    __('Failed to obtain authentication token.', 'ai-agent-for-wpos')
                );
            }

            $token = $tokenResponse['token'];
            set_transient(
                'wpos_connection_token_' . get_current_user_id(),
                $token,
                self::TOKEN_CACHE_DURATION
            );
        }

        // Make authenticated request
        $apiUrl = Settings::getApiUrl();
        if (empty($apiUrl)) {
            $apiUrl = \WPOS\Core\LegacyProtocol::API_HOST;
        }

        $apiUrl = rtrim($apiUrl, '/');
        $url = $apiUrl . '/' . ltrim($endpoint, '/');

        $args = [
            'timeout' => 30,
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'Authorization' => 'Bearer ' . $token,
                \WPOS\Core\LegacyProtocol::HEADER_SITE => home_url(),
                \WPOS\Core\LegacyProtocol::HEADER_VERSION => WPOS_VERSION,
            ],
            'sslverify' => true,
        ];

        if ($method === 'POST' && $data !== null) {
            $args['body'] = wp_json_encode($data);
            $response = wp_remote_post($url, $args);
        } else {
            $response = wp_remote_get($url, $args);
        }

        if (is_wp_error($response)) {
            return $response;
        }

        $code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);

        // Handle 401 - token expired, clear cache and retry once
        if ($code === 401) {
            delete_transient('wpos_connection_token_' . get_current_user_id());
            // Don't retry to avoid infinite loop - let caller handle it
            return new \WP_Error(
                'wpos_auth_expired',
                __('Authentication expired. Please try again.', 'ai-agent-for-wpos'),
                ['status' => 401]
            );
        }

        if ($code < 200 || $code >= 300) {
            $errorData = json_decode($body, true);
            return new \WP_Error(
                'wpos_api_error',
                $errorData['message'] ?? $errorData['error'] ?? __('API request failed.', 'ai-agent-for-wpos'),
                ['status' => $code]
            );
        }

        $decoded = json_decode($body, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return new \WP_Error(
                'wpos_json_error',
                __('Invalid response from server.', 'ai-agent-for-wpos')
            );
        }

        return $decoded;
    }

    /**
     * Check backend API health
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public static function getBackendHealth(\WP_REST_Request $request) {
        // Verify request security
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        $apiUrl = Settings::getApiUrl();

        // Fallback to default if empty
        if (empty($apiUrl)) {
            $apiUrl = \WPOS\Core\LegacyProtocol::API_HOST;
        }

        $healthUrl = rtrim($apiUrl, '/') . '/api/health';

        $startTime = microtime(true);

        $response = wp_remote_get($healthUrl, [
            'timeout' => 10,
            'headers' => [
                'Accept' => 'application/json',
                \WPOS\Core\LegacyProtocol::HEADER_SITE => home_url(),
                \WPOS\Core\LegacyProtocol::HEADER_VERSION => WPOS_VERSION,
            ],
            'sslverify' => true,
        ]);

        $latency = round((microtime(true) - $startTime) * 1000); // ms

        if (is_wp_error($response)) {
            return new \WP_REST_Response([
                'healthy' => false,
                'status' => 'unreachable',
                'message' => $response->get_error_message(),
                'latency' => null,
            ]);
        }

        $code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if ($code !== 200) {
            return new \WP_REST_Response([
                'healthy' => false,
                'status' => 'error',
                'statusCode' => $code,
                'message' => 'Backend returned HTTP ' . $code,
                'latency' => $latency,
            ]);
        }

        return new \WP_REST_Response([
            'healthy' => ($data['status'] ?? '') === 'ok',
            'status' => $data['status'] ?? 'unknown',
            'uptime' => $data['uptime'] ?? null,
            'redis' => $data['redis'] ?? null,
            'latency' => $latency,
        ]);
    }

    /**
     * Validate Figma API key by testing it against Figma API
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public static function validateFigmaKey(\WP_REST_Request $request) {
        // Verify request security
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        $apiKey = $request->get_param('api_key');

        // If '__stored__' is passed, use the currently saved key
        if ($apiKey === '__stored__') {
            $apiKey = Security::getFigmaApiKey();
        }

        if (empty($apiKey)) {
            return new \WP_REST_Response([
                'valid' => false,
                'message' => __('API key is required.', 'ai-agent-for-wpos'),
            ], 400);
        }

        // Test the Figma API key by making a simple request to get current user
        $response = wp_remote_get('https://api.figma.com/v1/me', [
            'timeout' => 15,
            'headers' => [
                'X-Figma-Token' => $apiKey,
            ],
        ]);

        if (is_wp_error($response)) {
            Security::logEvent('figma_key_validation_error', [
                'error' => $response->get_error_message(),
            ]);

            return new \WP_REST_Response([
                'valid' => false,
                'message' => __('Could not connect to Figma. Please try again.', 'ai-agent-for-wpos'),
            ], 500);
        }

        $code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if ($code === 403) {
            return new \WP_REST_Response([
                'valid' => false,
                'message' => __('Invalid API key. Please check your Figma Personal Access Token.', 'ai-agent-for-wpos'),
            ]);
        }

        if ($code !== 200) {
            return new \WP_REST_Response([
                'valid' => false,
                /* translators: %d: HTTP status code. */
                'message' => sprintf(__('Figma API error (code %d). Please try again.', 'ai-agent-for-wpos'), $code),
            ]);
        }

        // Key is valid - return user info
        Security::logEvent('figma_key_validated', [
            'user_email' => $data['email'] ?? 'unknown',
        ]);

        // Register the Figma key with the backend (also include WooCommerce if configured)
        $licenseKey = Security::getLicenseKey();
        $siteId = get_option('wpos_site_id', '');
        $mcpApiKey = Security::getMcpApiKey();

        $syncedWithBackend = false;
        if (!empty($licenseKey) && !empty($siteId) && !empty($mcpApiKey)) {
            $syncedWithBackend = self::registerMcpWithBackend(
                $licenseKey,
                $siteId,
                $mcpApiKey,
                $apiKey,
                Security::getWooConsumerKey(),
                Security::getWooConsumerSecret(),
                Security::getStitchApiKey(),
                Security::getFigmaOfficialApiKey(),
                Security::getMondayApiKey(),
                Security::getShutterstockApiKey()
            );
        }

        if (!$syncedWithBackend) {
            Security::logEvent('figma_key_sync_failed', [
                'siteId' => $siteId,
                'hasLicense' => !empty($licenseKey),
                'hasMcpKey' => !empty($mcpApiKey),
            ]);
        }

        return new \WP_REST_Response([
            'valid' => true,
            'message' => $syncedWithBackend
                ? __('Figma API key is valid!', 'ai-agent-for-wpos')
                : __('Figma API key is valid, but sync with backend failed. Please try saving settings again or start a new chat.', 'ai-agent-for-wpos'),
            'synced' => $syncedWithBackend,
            'user' => [
                'email' => $data['email'] ?? '',
                'handle' => $data['handle'] ?? '',
            ],
        ]);
    }

    /**
     * Validate WooCommerce API keys by testing connection
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public static function validateWooKeys(\WP_REST_Request $request) {
        // Verify request security
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        // Get stored WooCommerce keys
        $consumerKey = Security::getWooConsumerKey();
        $consumerSecret = Security::getWooConsumerSecret();

        // Debug: Log key retrieval status
        Security::logEvent('woo_validation_started', [
            'has_key' => !empty($consumerKey),
            'has_secret' => !empty($consumerSecret),
            'key_length' => strlen($consumerKey),
            'secret_length' => strlen($consumerSecret),
            'key_prefix' => substr($consumerKey, 0, 3),
        ]);

        if (empty($consumerKey) || empty($consumerSecret)) {
            return new \WP_REST_Response([
                'valid' => false,
                'message' => __('WooCommerce API keys are not configured.', 'ai-agent-for-wpos'),
                'debug' => [
                    'has_key' => !empty($consumerKey),
                    'has_secret' => !empty($consumerSecret),
                ],
            ], 400);
        }

        // Check if WooCommerce is active
        if (!class_exists('WooCommerce')) {
            return new \WP_REST_Response([
                'valid' => false,
                'message' => __('WooCommerce is not active on this site.', 'ai-agent-for-wpos'),
            ], 400);
        }

        // Test the keys by making a request to WooCommerce REST API
        $siteUrl = rtrim(home_url(), '/');
        $testUrl = $siteUrl . '/wp-json/wc/v3/system_status';
        $isHttps = strpos($siteUrl, 'https://') === 0;

        // Debug: Log the test URL
        Security::logEvent('woo_validation_request', [
            'url' => $testUrl,
            'site_url' => $siteUrl,
            'is_https' => $isHttps,
        ]);

        // WooCommerce REST API authentication method depends on HTTPS
        // - HTTPS: Basic Auth works directly
        // - HTTP: Must use OAuth 1.0a or query string auth
        $headers = [];
        $authUrl = $testUrl;

        if ($isHttps) {
            // Use Basic Auth for HTTPS
            $headers['Authorization'] = 'Basic ' . base64_encode($consumerKey . ':' . $consumerSecret);
        } else {
            // For HTTP, use query string authentication (less secure but works)
            $authUrl = add_query_arg([
                'consumer_key' => $consumerKey,
                'consumer_secret' => $consumerSecret,
            ], $testUrl);
        }

        $response = wp_remote_get($authUrl, [
            'timeout' => 15,
            'sslverify' => !(defined('WP_DEBUG') && WP_DEBUG), // Only skip SSL in debug mode
            'headers' => $headers,
        ]);

        if (is_wp_error($response)) {
            Security::logEvent('woo_key_validation_error', [
                'error' => $response->get_error_message(),
                'error_code' => $response->get_error_code(),
            ]);
            return new \WP_REST_Response([
                'valid' => false,
                'message' => sprintf(
                    /* translators: %s: error message. */
                    __('Connection error: %s', 'ai-agent-for-wpos'),
                    $response->get_error_message()
                ),
                'debug' => [
                    'error_code' => $response->get_error_code(),
                    'url' => $testUrl,
                ],
            ], 500);
        }

        $statusCode = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        // Debug: Log response details
        Security::logEvent('woo_validation_response', [
            'status_code' => $statusCode,
            'body_length' => strlen($body),
            'has_data' => !empty($data),
        ]);

        if ($statusCode !== 200) {
            $errorMessage = __('Authentication failed.', 'ai-agent-for-wpos');
            $errorDetails = '';

            if ($statusCode === 401) {
                $errorMessage = __('Invalid consumer key or secret.', 'ai-agent-for-wpos');
                // Check if key format is correct
                if (strpos($consumerKey, 'ck_') !== 0) {
                    $errorDetails = __('Consumer key should start with "ck_"', 'ai-agent-for-wpos');
                } elseif (strpos($consumerSecret, 'cs_') !== 0) {
                    $errorDetails = __('Consumer secret should start with "cs_"', 'ai-agent-for-wpos');
                }
            } elseif ($statusCode === 403) {
                $errorMessage = __('API keys do not have sufficient permissions. Make sure keys have "Read" permission.', 'ai-agent-for-wpos');
            } elseif ($statusCode === 404) {
                $errorMessage = __('WooCommerce REST API not found. Is WooCommerce properly configured?', 'ai-agent-for-wpos');
            } elseif ($statusCode >= 500) {
                /* translators: %d: HTTP status code. */
                $errorMessage = sprintf(__('WooCommerce server error (HTTP %d)', 'ai-agent-for-wpos'), $statusCode);
            }

            // Try to extract error from WooCommerce response
            if (isset($data['message'])) {
                $errorMessage .= ' - ' . $data['message'];
            }
            if (isset($data['code'])) {
                $errorDetails = 'Error code: ' . $data['code'];
            }

            return new \WP_REST_Response([
                'valid' => false,
                'message' => $errorMessage,
                'details' => $errorDetails,
                'debug' => [
                    'status_code' => $statusCode,
                    'wc_error' => $data['code'] ?? null,
                ],
            ], 400);
        }

        Security::logEvent('woo_key_validated', [
            'store' => $data['environment']['site_url'] ?? home_url(),
        ]);

        // Re-sync with backend after validating WooCommerce keys
        $licenseKey = Security::getLicenseKey();
        $siteId = get_option('wpos_site_id', '');
        $mcpApiKey = Security::getMcpApiKey();

        if (!empty($licenseKey) && !empty($siteId) && !empty($mcpApiKey)) {
            self::registerMcpWithBackend(
                $licenseKey,
                $siteId,
                $mcpApiKey,
                Security::getFigmaApiKey(),
                $consumerKey,
                $consumerSecret,
                Security::getStitchApiKey(),
                Security::getFigmaOfficialApiKey(),
                Security::getMondayApiKey(),
                Security::getShutterstockApiKey()
            );
        }

        return new \WP_REST_Response([
            'valid' => true,
            'message' => __('WooCommerce API keys are valid!', 'ai-agent-for-wpos'),
            'store' => $data['environment']['site_url'] ?? home_url(),
        ]);
    }

    /**
     * Get Google OAuth authorization URL from backend
     *
     * @return \WP_REST_Response|\WP_Error
     */
    public static function getGoogleAuthUrl(\WP_REST_Request $request) {
        // Verify request security
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        $licenseKey = Security::getLicenseKey();
        $siteId = get_option('wpos_site_id', '');

        if (empty($licenseKey) || empty($siteId)) {
            return new \WP_REST_Response([
                'error' => __('License not configured.', 'ai-agent-for-wpos'),
            ], 400);
        }

        $result = self::callBackend('/api/google/auth-url', null, 'GET', [
            'licenseKey' => $licenseKey,
            'siteId' => $siteId,
        ]);

        if (is_wp_error($result)) {
            return new \WP_REST_Response([
                'error' => $result->get_error_message(),
            ], 500);
        }

        // Bust the 60s probe cache shared with /wpcursor/v1/settings so the
        // post-popup snapshot refetch sees the freshly stored tokens instead
        // of the stale "disconnected" entry written when the Connectors tab
        // first loaded.
        delete_transient('wpos_int_status_google');

        return new \WP_REST_Response($result);
    }

    /**
     * Get Google Workspace connection status from backend
     *
     * @return \WP_REST_Response|\WP_Error
     */
    public static function getGoogleStatus(\WP_REST_Request $request) {
        // Verify request security
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        $licenseKey = Security::getLicenseKey();
        $siteId = get_option('wpos_site_id', '');

        if (empty($licenseKey) || empty($siteId)) {
            return new \WP_REST_Response([
                'connected' => false,
            ]);
        }

        $result = self::callBackend('/api/google/status', null, 'GET', [
            'licenseKey' => $licenseKey,
            'siteId' => $siteId,
        ]);

        if (is_wp_error($result)) {
            return new \WP_REST_Response([
                'connected' => false,
                'error' => $result->get_error_message(),
            ]);
        }

        return new \WP_REST_Response($result);
    }

    /**
     * Disconnect Google Workspace via backend
     *
     * @return \WP_REST_Response|\WP_Error
     */
    public static function disconnectGoogle(\WP_REST_Request $request) {
        // Verify request security
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        $licenseKey = Security::getLicenseKey();
        $siteId = get_option('wpos_site_id', '');

        if (empty($licenseKey) || empty($siteId)) {
            return new \WP_REST_Response([
                'error' => __('License not configured.', 'ai-agent-for-wpos'),
            ], 400);
        }

        $result = self::callBackend('/api/google/disconnect', [
            'licenseKey' => $licenseKey,
            'siteId' => $siteId,
        ]);

        if (is_wp_error($result)) {
            return new \WP_REST_Response([
                'error' => $result->get_error_message(),
            ], 500);
        }

        return new \WP_REST_Response([
            'success' => true,
            'message' => __('Google Workspace disconnected.', 'ai-agent-for-wpos'),
        ]);
    }

    /**
     * Get Jotform OAuth auth URL from backend.
     *
     * Forwards the user-selected scopes from the React Connect modal. Backend
     * validates the scope set against {readOnly, full}; we don't re-validate
     * here. Busts the 60s integration cache so the post-popup snapshot reflects
     * the freshly stored tokens.
     *
     * @return \WP_REST_Response|\WP_Error
     */
    public static function getJotformAuthUrl(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        $licenseKey = Security::getLicenseKey();
        $siteId = get_option('wpos_site_id', '');

        if (empty($licenseKey) || empty($siteId)) {
            return new \WP_REST_Response([
                'error' => __('License not configured.', 'ai-agent-for-wpos'),
            ], 400);
        }

        $scopes = (string) $request->get_param('scopes');
        if ($scopes === '') {
            return new \WP_REST_Response([
                'error' => __('At least one Jotform scope must be selected.', 'ai-agent-for-wpos'),
            ], 400);
        }

        $result = self::callBackend('/api/jotform/auth-url', null, 'GET', [
            'licenseKey' => $licenseKey,
            'siteId'     => $siteId,
            'scopes'     => $scopes,
        ]);

        if (is_wp_error($result)) {
            return new \WP_REST_Response([
                'error' => $result->get_error_message(),
            ], 500);
        }

        delete_transient('wpos_int_status_jotform');

        return new \WP_REST_Response($result);
    }

    /**
     * Get Jotform connection status from backend.
     *
     * @return \WP_REST_Response|\WP_Error
     */
    public static function getJotformStatus(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        $licenseKey = Security::getLicenseKey();
        $siteId = get_option('wpos_site_id', '');

        if (empty($licenseKey) || empty($siteId)) {
            return new \WP_REST_Response(['connected' => false]);
        }

        $result = self::callBackend('/api/jotform/status', null, 'GET', [
            'licenseKey' => $licenseKey,
            'siteId'     => $siteId,
        ]);

        if (is_wp_error($result)) {
            return new \WP_REST_Response([
                'connected' => false,
                'error'     => $result->get_error_message(),
            ]);
        }

        return new \WP_REST_Response($result);
    }

    /**
     * Disconnect Jotform via backend.
     *
     * @return \WP_REST_Response|\WP_Error
     */
    public static function disconnectJotform(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        $licenseKey = Security::getLicenseKey();
        $siteId = get_option('wpos_site_id', '');

        if (empty($licenseKey) || empty($siteId)) {
            return new \WP_REST_Response([
                'error' => __('License not configured.', 'ai-agent-for-wpos'),
            ], 400);
        }

        $result = self::callBackend('/api/jotform/disconnect', [
            'licenseKey' => $licenseKey,
            'siteId'     => $siteId,
        ]);

        if (is_wp_error($result)) {
            return new \WP_REST_Response([
                'error' => $result->get_error_message(),
            ], 500);
        }

        delete_transient('wpos_int_status_jotform');

        return new \WP_REST_Response([
            'success' => true,
            'message' => __('Jotform disconnected.', 'ai-agent-for-wpos'),
        ]);
    }

    /**
     * Register MCP credentials with backend for secure storage
     *
     * This is called after successful license validation to ensure the backend
     * has the MCP API key needed to call WordPress MCP endpoints.
     *
     * @param string $licenseKey The license key
     * @param string $siteId The site ID from backend
     * @param string $mcpApiKey The MCP API key
     * @param string|null $figmaApiKey Optional Figma API key
     * @param string|null $wooConsumerKey Optional WooCommerce Consumer Key
     * @param string|null $wooConsumerSecret Optional WooCommerce Consumer Secret
     * @param string|null $stitchApiKey Optional Google Stitch API key
     * @param string|null $figmaOfficialApiKey Optional Figma Official (mcp.figma.com) API key
     * @return bool True if registration succeeded
     */
    /**
     * Push the current MCP API key to the backend.
     *
     * Rotation (audit C2 / issue #144) is only half a feature if the backend
     * still holds the retired key — every tool call would 401 until the next
     * licence activation happened to re-register. This is the public entry
     * point the rotate endpoint uses to hand the new key over immediately.
     *
     * @param string $mcpApiKey The key the backend should store from now on.
     * @return bool True when the backend accepted it.
     */
    public static function reRegisterMcpKey(string $mcpApiKey): bool {
        $licenseKey = Security::getLicenseKey();
        $siteId = (string) get_option('wpos_site_id', '');

        if (empty($licenseKey) || $siteId === '' || $mcpApiKey === '') {
            return false;
        }

        return self::registerMcpWithBackend($licenseKey, $siteId, $mcpApiKey);
    }

    private static function registerMcpWithBackend(
        string $licenseKey,
        string $siteId,
        string $mcpApiKey,
        ?string $figmaApiKey = null,
        ?string $wooConsumerKey = null,
        ?string $wooConsumerSecret = null,
        ?string $stitchApiKey = null,
        ?string $figmaOfficialApiKey = null,
        ?string $mondayApiKey = null,
        ?string $shutterstockApiKey = null
    ): bool {
        if (empty($mcpApiKey)) {
            return false;
        }

        $payload = [
            'licenseKey' => $licenseKey,
            'siteUrl' => home_url(),
            'siteId' => $siteId,
            'mcpApiKey' => $mcpApiKey,
            'figmaApiKey' => $figmaApiKey,
        ];

        // Only include WooCommerce if both key and secret are provided
        if (!empty($wooConsumerKey) && !empty($wooConsumerSecret)) {
            $payload['wooConsumerKey'] = $wooConsumerKey;
            $payload['wooConsumerSecret'] = $wooConsumerSecret;
        }

        if (!empty($stitchApiKey)) {
            $payload['stitchApiKey'] = $stitchApiKey;
        }

        if (!empty($figmaOfficialApiKey)) {
            $payload['figmaOfficialApiKey'] = $figmaOfficialApiKey;
        }

        if (!empty($mondayApiKey)) {
            $payload['mondayApiKey'] = $mondayApiKey;
        }

        if (!empty($shutterstockApiKey)) {
            $payload['shutterstockApiKey'] = $shutterstockApiKey;
        }

        // Browser mode is no longer a setting: always the server (cloud)
        // browser. Still sent, and explicitly: the backend keeps its own copy
        // per site (registered_sites.browser_mode) and falls back to it when
        // the field is absent, so a site that once chose the local browser
        // would otherwise stay on it. Every backend accepts 'server'.
        $payload['browserMode'] = 'server';

        $response = self::callBackend('/api/license/register-mcp', $payload);

        if (is_wp_error($response)) {
            Security::logEvent('mcp_registration_error', [
                'error' => $response->get_error_message(),
            ]);
            // Mark sync as failed so we can retry later
            update_option('wpos_mcp_sync_status', 'failed');
            return false;
        }

        // Verify the response indicates success
        if (!empty($response['success'])) {
            Security::logEvent('mcp_registered', [
                'siteId' => $siteId,
                'hasFigma' => !empty($figmaApiKey),
                'hasWooCommerce' => !empty($wooConsumerKey) && !empty($wooConsumerSecret),
                'hasStitch' => !empty($stitchApiKey),
                'hasFigmaOfficial' => !empty($figmaOfficialApiKey),
            ]);
            // Store relay credentials for Chrome extension auto-connect
            if (!empty($response['relayApiKey'])) {
                update_option('wpos_relay_api_key', $response['relayApiKey']);
            }
            if (!empty($response['relayUrl'])) {
                update_option('wpos_relay_url', $response['relayUrl']);
            }
            // Older backends echo `browserMode`; there is no setting to store it in.
            // Mark sync as successful with timestamp
            update_option('wpos_mcp_sync_status', 'synced');
            update_option('wpos_mcp_sync_time', time());
            return true;
        }

        Security::logEvent('mcp_registration_failed', [
            'siteId' => $siteId,
            'response' => $response,
        ]);
        update_option('wpos_mcp_sync_status', 'failed');
        return false;
    }

    /**
     * Check if MCP credentials need to be re-synced
     *
     * @return bool True if resync is needed
     */
    public static function needsMcpResync(): bool {
        /* NO KEY IS A REASON TO RESYNC, whatever the bookkeeping says.
         *
         * Everything below this asks WHEN the site last synced. Nothing asked
         * whether it still holds the thing syncing produces, so a site whose
         * MCP key went missing while the status still read 'synced' answered
         * "no resync needed" and kept answering it: forceMcpResync() — the only
         * path that re-mints a key, and the one whose docblock names this exact
         * state ("the option goes missing ... and nothing re-mints it") — was
         * never reached, because this gate sits in front of it.
         *
         * The site is then completely dead to the agent while looking healthy.
         * Every MCP route answers mcp_key_not_provisioned, so listing widgets,
         * listing pages, creating anything all fail at once, and the 24-hour
         * rule below is the only way out: up to a day of an agent that cannot
         * touch the site, on an install that is licensed, registered and
         * showing a normal chat screen.
         *
         * getMcpApiKey(), never ensureMcpApiKey(): this is a question, and the
         * ensure- form would answer it by minting a key, so the condition could
         * never be observed to be true.
         */
        if (Security::getMcpApiKey() === '') {
            return true;
        }

        $syncStatus = get_option('wpos_mcp_sync_status', '');

        // Never synced, sync failed, or explicitly marked for resync
        if (empty($syncStatus) || $syncStatus === 'failed' || $syncStatus === 'needs_resync') {
            return true;
        }

        // Check if sync is older than 24 hours
        $syncTime = (int) get_option('wpos_mcp_sync_time', 0);
        if ($syncTime > 0 && (time() - $syncTime) > DAY_IN_SECONDS) {
            return true;
        }

        return false;
    }

    /**
     * Force resync MCP credentials with backend
     *
     * Uses ensureMcpApiKey(), NOT getMcpApiKey(). A site can end up licensed
     * and registered while holding no MCP key at all — the option goes missing
     * (revoked via /mcp-key/revoke, wiped out of band, restored from a DB dump
     * taken before it existed) and nothing re-mints it. In that state every
     * MCP-authenticated route on the site answers rest_forbidden, because
     * checkPermission compares the caller's header against an empty stored
     * key, so the whole agent goes dead: no widget sync, no page creation, no
     * diagnostics, reads included.
     *
     * This is the only self-heal path there is — needsMcpResync() returns true
     * for an empty sync status, and every chat page load calls it. Reading the
     * key instead of ensuring it made this function bail out with `false` in
     * precisely the case it existed to repair, silently, forever. One site sat
     * locked out for days: the generic 401 reads as "wrong key", so the fix
     * everyone reaches for is regenerating the key in the dashboard — which
     * cannot work, since only the plugin can mint one.
     *
     * @return bool True if resync succeeded
     */
    public static function forceMcpResync(): bool {
        $licenseKey = Security::getLicenseKey();
        $siteId = get_option('wpos_site_id', '');
        // Mints and stores a key when the site has none, then hands it over
        // below. Returns the existing key untouched in the normal case.
        $mcpApiKey = Security::ensureMcpApiKey();
        $figmaApiKey = Security::getFigmaApiKey();
        $wooConsumerKey = Security::getWooConsumerKey();
        $wooConsumerSecret = Security::getWooConsumerSecret();
        $stitchApiKey = Security::getStitchApiKey();
        $figmaOfficialApiKey = Security::getFigmaOfficialApiKey();
        $mondayApiKey = Security::getMondayApiKey();
        $shutterstockApiKey = Security::getShutterstockApiKey();

        if (empty($licenseKey) || empty($siteId) || empty($mcpApiKey)) {
            // Never silent again — and logEventAlways, not logEvent, because
            // logEvent is gated on WP_DEBUG. Production sites run with it off,
            // which is precisely where an unresyncable site shows up as a 401
            // with no trace of why. This fires at most once per chat page load
            // on a site that is already broken.
            Security::logEventAlways('mcp_resync_skipped', [
                'has_license' => !empty($licenseKey),
                'has_site_id' => !empty($siteId),
                'has_mcp_key' => !empty($mcpApiKey),
            ]);
            return false;
        }

        return self::registerMcpWithBackend(
            $licenseKey,
            $siteId,
            $mcpApiKey,
            $figmaApiKey,
            $wooConsumerKey,
            $wooConsumerSecret,
            $stitchApiKey,
            $figmaOfficialApiKey,
            $mondayApiKey,
            $shutterstockApiKey
        );
    }

    /* ── The licence-info cache, which holds one MEMBER's answer ─────────────
     *
     * `wpos_license_info` caches the backend's /license/status response for
     * five minutes. That response used to be a fact about the SITE — is this
     * key valid, which plan is it on — and one site-wide transient was the
     * right shape for it.
     *
     * It stopped being that when per-member identity landed. The backend now
     * resolves the logged-in WordPress user to a workspace member and answers
     * with THAT member's figures: credits.balance, member.role,
     * member.canBuyCredits. A single site-wide slot for a per-member answer is
     * a cache keyed on the wrong thing, and on a site several people work it
     * does exactly what that implies — whoever refreshed last leaves their
     * numbers behind for the next person to be shown.
     *
     * The visible symptom is the credits badge painting somebody else's balance
     * on load and correcting itself a second later, once the socket delivers
     * the real one. Two quieter halves have no correction behind them:
     * /license-info returns the cached response wholesale, so one member's
     * plan, role and balance are readable by another; and ReactChatPage seeds
     * `canBuyCredits` from it, so the out-of-credits dialog can offer or
     * withhold a Buy button on the strength of a different member's
     * permissions.
     *
     * Keyed per WordPress user, like the connection token and the account email
     * below — those were made per-user when per-member identity landed and this
     * one was missed. The WordPress user is the correct key precisely because
     * it is what the backend resolves the member FROM.
     */
    private const LICENSE_INFO_PREFIX = 'wpos_license_info_';

    /** Bumped to invalidate every user's copy at once. See clearLicenseInfoCache. */
    private const LICENSE_INFO_GEN_OPTION = 'wpos_license_info_gen';

    private static function licenseInfoKey(): string {
        $gen = (int) get_option(self::LICENSE_INFO_GEN_OPTION, 0);
        return self::LICENSE_INFO_PREFIX . $gen . '_' . get_current_user_id();
    }

    /** This user's cached /license/status response, or false when there is none.
     *
     *  NEVER CONTAINS `member`. writeLicenseInfoCache strips it, so no caller
     *  of this can accidentally authorize from a stored grant — the shape
     *  simply has nothing to read. Anything needing a permission asks
     *  Security::memberGrantState, which resolves live. */
    public static function readLicenseInfoCache() {
        return get_transient(self::licenseInfoKey());
    }

    /**
     * GET /wpcursor/v1/member-permissions
     *
     * The live affordance map for the signed-in person, in the same '1'/'0'/''
     * shape wp_localize_script hands the app at render, so the client can swap
     * one for the other without a second code path.
     *
     * `known: false` means the backend could not be reached. The client then
     * leaves its current flags alone rather than hiding everything on a network
     * blip — the routes refuse regardless, so a hint that is briefly stale
     * costs nothing, while a panel that vanishes on every hiccup is a bug
     * people report.
     */
    public static function getMemberPermissions(\WP_REST_Request $request) {
        /* THE SECOND GATE, and this route needs it as much as its neighbours.
         *
         * permission_callback answers the capability; verifyRestRequest adds the
         * NONCE and the rate limit, and every other guarded route in this file
         * calls it. Without it this one was reachable cross-site by anything
         * that could ride an admin's cookie, and the suite caught it: the
         * guarded-route grid asserts that an administrator with no nonce, and
         * one with a forged nonce, are both refused.
         *
         * The CHAT capability rather than the default manage_options, for the
         * same reason restConnectPermissionCallback exists: the assigned
         * operator whose panel this drives is an Editor, and reading your own
         * permissions must not require being an administrator. Passed
         * explicitly, so widening here cannot widen the sixty-odd handlers that
         * take the default. */
        $verified = Security::verifyRestRequest($request, \WPOS\Admin\AdminMenu::chatCapability());
        if (is_wp_error($verified)) {
            return $verified;
        }

        $perms = Security::memberAffordancesForDisplay();

        if ($perms === null) {
            return new \WP_REST_Response(['known' => false], 200);
        }

        $flag = static function (array $p, string $key): string {
            return array_key_exists($key, $p) ? ($p[$key] ? '1' : '0') : '';
        };

        return new \WP_REST_Response([
            'known' => true,
            'memberRole' => $perms['role'] ?? '',
            'canBuyCredits' => $flag($perms, 'canBuyCredits'),
            'canHandoff' => $flag($perms, 'canHandoff'),
            // Administrators need no grant — same rule ReactChatPage applies.
            'canUpdatePlugin' => current_user_can('update_plugins') ? '1' : $flag($perms, 'canUpdatePlugin'),
            /* One hint from two grants — the destination cannot know whether
               the key about to be pasted came from a sandbox or a client site.
               Same rule ReactChatPage applies at render. */
            'canMigrate' => (!empty($perms['canMigrateSites']) || !empty($perms['canMigrateSandbox'])) ? '1' : '0',
            'canViewConnectors' => $flag($perms, 'canViewConnectors'),
            'canConnectConnectors' => $flag($perms, 'canConnectConnectors'),
            'canDisconnectConnectors' => $flag($perms, 'canDisconnectConnectors'),
            'canViewHosting' => $flag($perms, 'canViewHosting'),
            'canConnectHosting' => $flag($perms, 'canConnectHosting'),
            'canDisconnectHosting' => $flag($perms, 'canDisconnectHosting'),
            'canViewReferrals' => $flag($perms, 'canViewReferrals'),
            'canShareReferrals' => $flag($perms, 'canShareReferrals'),
        ], 200);
    }

    /**
     * A display payload with this request's real member block attached.
     *
     * The UI wants one object with plan, credits and the member's affordances
     * on it, which is the shape it has always had. The halves now come from
     * different places — display from the transient, member from a live lookup
     * — and this is where they are put back together, once, rather than in
     * every reader.
     *
     * Absent when the backend could not be reached: the UI then draws the
     * conservative thing (see how the React flags treat a missing value), and,
     * far more importantly, the ROUTES refuse regardless. A missing member here
     * can never widen anything.
     */
    private static function withLiveMember(array $info): array {
        $live = Security::memberAffordancesForDisplay();
        if ($live !== null) {
            $info['member'] = $live;
        }
        return $info;
    }

    /** Cache it against this user and nobody else.
     *
     *  Untyped on purpose: this replaces a bare set_transient() that stored
     *  whatever callBackend returned, and an `array` hint here would turn a
     *  shape that used to cache harmlessly into a fatal on the licence path. */
    public static function writeLicenseInfoCache($info): void {
        /* THE `member` BLOCK NEVER ENTERS THE CACHE.
         *
         * What is left here is display: plan, plan name, credits — figures a
         * badge may paint a minute stale without anybody being harmed. `member`
         * is not that. It is the set of grants the gates decide on, and while
         * it sat in this transient a revoked permission stayed usable for five
         * more minutes, and an evicted transient re-opened every panel.
         *
         * Stripped on the way IN rather than ignored on the way out, which is
         * the difference between a rule and a convention: after this there is
         * no stored copy for a future reader to find and trust. Permissions are
         * resolved live per request — see Security::memberPermissions.
         *
         * Kept OUT of the response the caller holds: array_diff_key returns a
         * copy, so /license-info can still send the live member block it
         * fetched while only the display half is persisted. */
        if (is_array($info)) {
            $info = array_diff_key($info, ['member' => null]);
        }
        set_transient(self::licenseInfoKey(), $info, 5 * MINUTE_IN_SECONDS);
    }

    /**
     * Drop it for EVERY user.
     *
     * Every caller of this meant "this answer is stale for the whole site" —
     * the key changed, the licence was cleared, the plan moved — and none of
     * them meant "stale for me alone". So the bust has to reach every user's
     * copy, which naming one transient cannot do.
     *
     * A generation counter rather than the wildcard DELETE clearTokenCache
     * uses, because that DELETE quietly does nothing on a site with a
     * persistent object cache: transients live in Redis there and never reach
     * the options table, so the rows it looks for are not there to delete.
     * Bumping a number the key is built from invalidates both storages at once,
     * and the abandoned entries expire by themselves within five minutes.
     */
    public static function clearLicenseInfoCache(): void {
        $gen = (int) get_option(self::LICENSE_INFO_GEN_OPTION, 0);
        update_option(self::LICENSE_INFO_GEN_OPTION, $gen + 1, false);
    }

    /**
     * Clear cached tokens (useful when license changes)
     */
    public static function clearTokenCache(): void {
        global $wpdb;

        // Delete all user token transients
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like('_transient_wpos_connection_token_') . '%'
            )
        );

        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like('_transient_timeout_wpos_connection_token_') . '%'
            )
        );
    }

    /**
     * Remote handoff toggle — called by backend webhook relay.
     *
     * Authenticates via X-WPC-MCP-Key header (same key used for MCP REST calls).
     * Applies handoff_mode and agency_name to wp_options immediately.
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response
     */
    /**
     * Drop this site's licence key on the dashboard's instruction.
     *
     * Called when a site is assigned to an operator. The site is still holding
     * whatever key connected it — normally the owner's — so the operator who
     * has just been given it would find it already working under somebody
     * else's credential and would never be asked for their own. Clearing the
     * key drops the next admin page load onto the licence screen, which is
     * where they enter it.
     *
     * Same auth as remoteHandoff: the MCP key, which only the backend holds.
     * Note what that means — this endpoint can disconnect the site, so it is
     * exactly as privileged as the handoff toggle beside it and no more.
     *
     * The handover, if there is one, is deliberately left alone; see
     * SettingsApi::clearLicenseStateForReassignment() for why.
     *
     * Answers 200 even when there was no key to clear. The dashboard is
     * reporting an intent ("this site should ask for a key"), and a site that
     * is already in that state has satisfied it — turning that into an error
     * would make the assign flow look broken for a site that is simply not
     * connected yet.
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response
     */
    public static function remoteLicenseClear(\WP_REST_Request $request): \WP_REST_Response {
        $providedKey = $request->get_header('X-WPC-MCP-Key');
        $localKey    = Security::getMcpApiKey();

        if (empty($providedKey) || empty($localKey) || !hash_equals($localKey, $providedKey)) {
            return new \WP_REST_Response(['error' => 'Unauthorized'], 401);
        }

        $reason = sanitize_text_field((string) ($request->get_param('reason') ?? 'reassigned'));

        if (Security::getLicenseKey() === '') {
            Security::logEvent('remote_license_clear_noop', ['reason' => $reason]);
            return new \WP_REST_Response(['success' => true, 'cleared' => false]);
        }

        Security::recordLicenseAudit('license_gate_closed', [
            'source' => 'dashboard_reassignment',
            'reason' => $reason,
        ]);

        SettingsApi::clearLicenseStateForReassignment();

        /* Open pages are now authenticating with a token that no longer exists.
           Same reason the handoff receiver busts its caches: without this the
           operator's colleague sits on a page that looks connected until they
           reload it. */
        delete_transient('wpos_handoff_remote_cache');

        Security::logEvent('remote_license_cleared', ['reason' => $reason]);

        return new \WP_REST_Response(['success' => true, 'cleared' => true]);
    }

    public static function remoteHandoff(\WP_REST_Request $request): \WP_REST_Response {
        // Verify MCP API key
        $providedKey = $request->get_header('X-WPC-MCP-Key');
        $localKey    = Security::getMcpApiKey();

        if (empty($providedKey) || empty($localKey) || !hash_equals($localKey, $providedKey)) {
            return new \WP_REST_Response(['error' => 'Unauthorized'], 401);
        }

        /* An optional handoff password, set from the dashboard/partner side.
         *
         * The hash lives here and nowhere else, so until now the only way to
         * give a site one was a person in its wp-admin — and every push with
         * handoff_mode on was refused with handoff_password_not_set until
         * they did (issue #354). The backend sends the plain password once,
         * over the same MCP-key channel this route already trusts for the
         * mode and branding; it is hashed and stored exactly the way
         * SettingsApi::setHandoffPassword does, with the same bounds
         * (a stricter floor of eight — this password is what keeps a client
         * out of their own admin, and a partner API has no "are you sure").
         *
         * Handled BEFORE the readiness check below, so one push carrying
         * both a password and handoff_mode=true succeeds; and a push carrying
         * ONLY a password answers here without touching mode or branding,
         * which is what POST /sites/:siteId/handoff-password sends. */
        if ($request->has_param('password')) {
            $password = (string) $request->get_param('password');
            if (strlen($password) < 8) {
                return new \WP_REST_Response([
                    'error'   => 'handoff_password_too_short',
                    'message' => __('The handoff password must be at least 8 characters.', 'ai-agent-for-wpos'),
                ], 400);
            }
            if (strlen($password) > 200) {
                return new \WP_REST_Response([
                    'error'   => 'handoff_password_too_long',
                    'message' => __('The handoff password must be 200 characters or fewer.', 'ai-agent-for-wpos'),
                ], 400);
            }
            Security::setHandoffPassword($password);
            Security::logEvent('handoff_password_changed', ['trigger' => 'remote']);
            /* The dashboard is the caller here, so it learns the password is
               set from this response (the backend flips handoff_password_set
               itself). No reportHandoffStateToDashboard(): that would open a
               site → backend round trip inside a backend → site request. */
            if (!$request->has_param('handoff_mode')) {
                return new \WP_REST_Response([
                    'success'      => true,
                    'password_set' => true,
                    'handoff_mode' => Security::isHandoffModeRaw(),
                ]);
            }
        }

        $handoffMode = (bool) $request->get_param('handoff_mode');
        $agencyName  = sanitize_text_field($request->get_param('agency_name') ?? '');

        /* Refuse a handover this site cannot honour.
         *
         * The dashboard has no handoff password to send — the hash lives here
         * and nowhere else — so applying `handoff_mode = true` without one
         * would raise a lock screen with no valid answer: the client shut out
         * of their own admin, and the agency holding nothing to type. The
         * agency name is the other half; see isHandoffReady().
         *
         * 409 with a machine-readable code, because the caller can act on it:
         * licenseService.pushHandoff carries `error` upward and the dashboard
         * declines to record a handover the site never accepted. Disabling is
         * never refused — it only ever restores access.
         *
         * Deliberately does NOT report readiness back from here. This request
         * is the tail of dashboard → backend → site, all of it with the browser
         * waiting, and answering it by opening site → backend would hang a
         * second round trip off the end of that chain. The 409 already tells
         * the caller why; the flag that greys the button out for next time
         * catches up on the next poll — see reportHandoffReadinessIfStale().
         */
        if ($handoffMode && !self::isHandoffReady($agencyName !== '' ? $agencyName : null)) {
            $missingPassword = get_option('wpos_handoff_password', '') === '';

            Security::logEvent('handoff_remote_refused', [
                'reason' => $missingPassword ? 'no_password' : 'no_agency_name',
            ]);

            /* The response carries the same reason the log does. It used to say
               handoff_password_not_set for both halves, so a handover refused
               for a missing agency name sent the operator to set a password
               that was already there — and the dashboard, which switches on
               this code, had no way to tell the two apart. (Review, Atif.) */
            return new \WP_REST_Response($missingPassword ? [
                'error'   => 'handoff_password_not_set',
                'message' => __(
                    'This site has no handoff password yet. Set one in the WPOS plugin on the site (Settings → Handoff), then try again.',
                    'ai-agent-for-wpos'
                ),
            ] : [
                'error'   => 'handoff_agency_name_not_set',
                'message' => __(
                    'This site has no agency name yet. Set one in the WPOS plugin on the site (Settings → Handoff), then try again.',
                    'ai-agent-for-wpos'
                ),
            ], 409);
        }

        update_option('wpos_handoff_mode', $handoffMode);

        // A handover pushed from the dashboard must land locked for everyone —
        // otherwise an admin holding an unlock session from a previous handover
        // would never see it take effect.
        if ($handoffMode) {
            Security::revokeHandoffUnlockSessions();
            // Where "forgot password" links go. Only set when the relay sends
            // one — there is no current user on this request to fall back to,
            // and Security::handoffRecoveryEmail() already falls back to the
            // site admin address on its own.
            if ($request->has_param('recovery_email')) {
                Security::setHandoffRecoveryEmail((string) $request->get_param('recovery_email'));
            }
        }

        if ($handoffMode && !empty($agencyName)) {
            update_option('wpos_handoff_agency_name', $agencyName);
        }
        /* The agency name deliberately SURVIVES a disable, unlike the branding
           cleared below. It used to be dropped here ("fresh next enable"), which
           became a dead end once an agency name turned into a prerequisite:
           lifting a handover from the dashboard would erase the name, and the
           re-enable from that same dashboard would then be refused for not
           having one — with the only fix being a trip to the WordPress site to
           retype what was just deleted. It is kept for the same reason the
           password hash is kept: so the site stays handoverable. */

        // Branding handoff fields. Each is only written when the relay actually
        // sent it, so a partner payload that omits a key leaves the local value
        // alone instead of silently blanking it.
        if ($handoffMode) {
            self::applyHandoffBranding([
                'logo_url'      => $request->has_param('logo_url') ? $request->get_param('logo_url') : null,
                'primary_color' => $request->has_param('primary_color') ? $request->get_param('primary_color') : null,
                'show_chat'     => $request->has_param('show_chat') ? $request->get_param('show_chat') : null,
            ]);
        } else {
            // Symmetric with agency_name above — clear branding on disable so the
            // next enable starts from a clean slate rather than a stale partner's
            // logo/colour.
            self::clearHandoffBranding();
        }

        // Bust the polling cache so next admin_init sync is a no-op (already in sync)
        delete_transient('wpos_handoff_remote_cache');

        /* A push FROM the dashboard supersedes anything this site still owed
           it. Both ends now agree on the value just delivered, and retrying an
           older local report afterwards would overwrite it with history. */
        self::clearHandoffPushDebt();

        return new \WP_REST_Response(['success' => true, 'handoff_mode' => $handoffMode]);
    }

    /**
     * Persist the handoff branding trio, skipping any key passed as null.
     *
     * Shared by the webhook receiver (remoteHandoff) and the 30-minute poll
     * fallback (syncRemoteHandoffState) so both paths sanitize identically —
     * the colour in particular ends up in a CSS custom property.
     *
     * @param array{logo_url: mixed, primary_color: mixed, show_chat: mixed} $fields
     */
    private static function applyHandoffBranding(array $fields): void {
        if ($fields['logo_url'] !== null) {
            update_option(
                'wpos_handoff_logo_url',
                SettingsApi::sanitizeHandoffLogoUrl($fields['logo_url'])
            );
        }
        if ($fields['primary_color'] !== null) {
            update_option(
                'wpos_handoff_primary_color',
                SettingsApi::sanitizeHandoffPrimaryColor($fields['primary_color'])
            );
        }
        if ($fields['show_chat'] !== null) {
            update_option(
                'wpos_handoff_show_chat',
                (bool) rest_sanitize_boolean($fields['show_chat'])
            );
        }
    }

    /**
     * Drop partner branding when handoff is switched off.
     */
    private static function clearHandoffBranding(): void {
        delete_option('wpos_handoff_logo_url');
        delete_option('wpos_handoff_primary_color');
        delete_option('wpos_handoff_show_chat');
    }

    /**
     * Whether this site is in a state where handoff can be switched on.
     *
     * Two things have to exist first, and neither can be supplied from
     * outside:
     *
     *   - A password. Its hash lives only here, so a handover enabled without
     *     one produces a lock screen nobody on earth can answer — the client
     *     is locked out of their own site and the agency has nothing to type.
     *   - An agency name. It is all the lock screen can say about who took the
     *     site over; without it the client meets an unexplained password
     *     prompt and no idea who to ask.
     *
     * Shared by the local REST enable, the dashboard/partner webhook and the
     * readiness reported upward, so all three agree on what "ready" means.
     *
     * @param string|null $agencyNameOverride Name being submitted with the
     *        request, when the caller is about to store one. Null asks about
     *        what is already stored.
     * @return bool
     */
    public static function isHandoffReady(?string $agencyNameOverride = null): bool {
        $agency = $agencyNameOverride !== null
            ? $agencyNameOverride
            : (string) get_option('wpos_handoff_agency_name', '');

        return get_option('wpos_handoff_password', '') !== ''
            && trim($agency) !== '';
    }

    /**
     * Report this site's handoff state UP to the dashboard.
     *
     * The poll below is one-way — it treats the dashboard as authoritative —
     * so without this a handover configured inside WordPress is invisible to
     * app.wpos.ai until the next time someone toggles it from there. Two
     * things depend on the dashboard knowing:
     *
     *   - Its site menu shows the true on/off state instead of a stale one.
     *   - `has_password` is what lets it grey out "Enable handoff" for a site
     *     that cannot accept one, rather than offering a button whose only
     *     possible outcome is a refusal. That flag can ONLY come from here:
     *     the hash never leaves this site.
     *
     * Best-effort and non-blocking on failure — every caller has already
     * committed its local change, and the poll reconciles anything lost.
     *
     * @param bool $force Skip the "nothing changed" cache. Used by the callers
     *        that just mutated state, since that is exactly when the dashboard
     *        is out of date.
     * @return bool True when the dashboard acknowledged.
     */
    public static function reportHandoffStateToDashboard(bool $force = false): bool {
        $token = (string) get_option('wpos_license_token', '');
        if ($token === '') {
            return false;
        }

        $payload = [
            'handoffMode' => Security::isHandoffModeRaw(),
            'agencyName'  => (string) get_option('wpos_handoff_agency_name', ''),
            // Not the hash, and not the password — only whether one exists.
            'hasPassword' => get_option('wpos_handoff_password', '') !== '',
        ];

        /* Skip an unchanged report. Without this the drift check in
           syncRemoteHandoffState would PUT the same three values every 30
           minutes on every admin page load, on every site, forever. */
        $fingerprint = md5((string) wp_json_encode($payload));
        $cacheKey    = 'wpos_handoff_reported';
        if (!$force && get_transient($cacheKey) === $fingerprint) {
            return true;
        }

        $response = wp_remote_request(
            rtrim(Settings::getApiUrl(), '/') . '/api/license/sites/handoff',
            [
                'method'  => 'PUT',
                'headers' => [
                    'Authorization' => 'Bearer ' . $token,
                    'Content-Type'  => 'application/json',
                ],
                'body'    => wp_json_encode($payload),
                /* Three seconds, not eight. This is called with force = true
                   from enableHandoff, disableHandoff, changePassword and
                   updateHandoffSettings — all of them with an admin waiting on
                   the response — and again from the poll on admin_init. A
                   backend that is down should cost a settings save a beat, not
                   the best part of ten seconds; the report is retried from the
                   debt flag below, so a timeout here loses nothing but this
                   attempt. */
                'timeout' => 3,
            ]
        );

        $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);

        if ($code !== 200) {
            // Drop the fingerprint so the next poll retries rather than
            // treating an unsent report as delivered.
            delete_transient($cacheKey);

            /* A 404 is the one failure that must NOT be recorded as debt.
               Debt means "the dashboard's copy is stale because of us", and
               syncRemoteHandoffState() refuses to trust remote state while it
               is set — so a backend that does not serve this route at all (not
               deployed yet, or an older release) would set the flag on the
               first attempt, fail the retry on every poll after it, and take
               the poll fallback down permanently with it. There is no stale
               copy to be responsible for if there is no route holding one.
               (Review, Atif.) */
            if ($code === 404) {
                Security::logEvent('handoff_push_endpoint_missing');
                return false;
            }

            /* Record the debt. Without this the poll would come along, see the
               dashboard's older state, and apply it over the change that never
               got out — turning "we failed to tell them" into "they told us to
               revert". syncRemoteHandoffState() reads this flag before it
               trusts anything remote. */
            update_option(self::HANDOFF_PUSH_PENDING_OPTION, true);
            Security::logEvent('handoff_push_failed', [
                'code' => $code === 0 ? 'transport' : $code,
            ]);
            return false;
        }

        set_transient($cacheKey, $fingerprint, DAY_IN_SECONDS);
        delete_option(self::HANDOFF_PUSH_PENDING_OPTION);
        return true;
    }

    /**
     * Option marking a locally-originated handoff change that never reached the
     * dashboard.
     *
     * Its only job is to stop the poll from mistaking an undelivered change for
     * agreement. While it is set, remote state is not authoritative: the site
     * owes the dashboard an update, so the dashboard's answer is stale by
     * definition and applying it would silently revert whatever the operator
     * just did in WordPress.
     */
    private const HANDOFF_PUSH_PENDING_OPTION = 'wpos_handoff_push_pending';

    /**
     * Clear the debt without paying it — used when a change arrives FROM the
     * dashboard. That push supersedes whatever this site was owed: both ends
     * now agree on the value the dashboard just sent, and retrying the older
     * local report afterwards would overwrite it.
     */
    public static function clearHandoffPushDebt(): void {
        delete_option(self::HANDOFF_PUSH_PENDING_OPTION);
    }

    /**
     * Sync handoff state from the WPOS dashboard.
     *
     * Polls GET /api/license/sites/handoff with the site's JWT token, at most
     * once per cache window (see below). When the remote state differs from
     * local wp_options it applies the change — the operator already
     * authenticated on the dashboard — but only onto a site that can honour it;
     * an enable this site is not ready for is refused here as it is at the
     * webhook, and reported upward instead.
     */
    public static function syncRemoteHandoffState(): void {
        // Only run for admins
        if (!current_user_can('manage_options')) {
            return;
        }

        // Only run if we have a license token (site is connected)
        $token = get_option('wpos_license_token', '');
        if (empty($token)) {
            return;
        }

        // Use a short-lived transient to avoid polling on every page load
        $cacheKey = 'wpos_handoff_remote_cache';
        if (get_transient($cacheKey) !== false) {
            return; // Still within cache window, skip
        }

        /* Two minutes, not thirty.
         *
         * The webhook is what makes a dashboard toggle land instantly — but it
         * only reaches sites the relay can actually call. Local installs,
         * staging, and anything behind a firewall or a WAF that refuses the
         * request never get it, and for those this poll is the ONLY transport.
         * At half an hour, a handover could sit unapplied for half an hour;
         * the client keeps the full product long after the agency believes the
         * site was handed over. Two minutes is a bounded wait, and the request
         * is one small GET per admin page load at most.
         *
         * Claimed here, before anything is sent, rather than after the read.
         * A backend that is down does not refuse, it hangs — and with the
         * window opened at the end, every admin page load that started while
         * it hung fired its own requests and waited its own timeouts, on the
         * push below as well as the read. Claiming it first means one page load
         * pays and the rest are free, whether the requests succeed, fail or
         * never answer. The debt retry below already assumed this. */
        set_transient($cacheKey, 1, 2 * MINUTE_IN_SECONDS);

        /* Settle any debt BEFORE reading remote state.
         *
         * A pending push means this site changed handoff locally and the
         * dashboard was never told. Its copy is therefore known-stale, and the
         * reconcile below would read that stale answer as an instruction —
         * reverting the operator's change and, worse, doing it silently on the
         * next admin page load.
         *
         * So: retry the push. If it lands, the two ends agree and the poll can
         * proceed normally. If it does not, bail entirely and leave local state
         * alone; the poll runs again in two minutes and nothing has been lost
         * but time. The cache is already burned above, which is what stops a
         * dead backend turning this into a retry on every single page load. */
        if (get_option(self::HANDOFF_PUSH_PENDING_OPTION, false)) {
            if (!self::reportHandoffStateToDashboard(true)) {
                Security::logEvent('handoff_poll_deferred_pending_push');
                return;
            }
        }

        // Same reason as Security::sendHandoffResetViaBackend(): the constant is
        // the production default, the option is where this site is actually
        // pointed. Polling handoff state against prod from a dev site is wrong.
        $apiUrl = rtrim(Settings::getApiUrl(), '/');

        $response = wp_remote_get(
            $apiUrl . '/api/license/sites/handoff',
            [
                'headers' => [
                    'Authorization' => 'Bearer ' . $token,
                ],
                // Same reasoning as the report's timeout above: this runs on
                // admin_init, with the page waiting behind it.
                'timeout' => 3,
            ]
        );

        if (is_wp_error($response)) {
            return;
        }

        $code = wp_remote_retrieve_response_code($response);

        /* 404 here is not a transport failure — it is the dashboard saying the
           site is gone.

           requireSiteAuth answers 401 for a token it cannot verify, so reaching
           the handler at all means the token was good; the 404 comes from the
           site row lookup that follows, i.e. somebody removed this site from
           the dashboard. Lumping it in with the `!== 200` bail below is what
           let a removed site keep serving its handoff lock screen forever:
           this poll is the only thing that runs early enough on an admin page
           load to catch it, and it was treating removal as a blip. */
        if ($code === 404) {
            self::handleSiteRemovedFromDashboard();
            return;
        }

        if ($code !== 200) {
            return;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($body) || !isset($body['handoffMode'])) {
            return;
        }

        $remoteHandoff  = (bool) $body['handoffMode'];
        $remoteAgency   = sanitize_text_field($body['agencyName'] ?? '');
        $localHandoff   = (bool) get_option('wpos_handoff_mode', false);

        // Branding is reconciled before the in-sync early-return below: the mode
        // flag can already match while the partner has since changed their logo,
        // colour or chat gate. Those edits never flip handoffMode, so gating them
        // behind the mode check would strand them until the next enable/disable.
        // Accept both key styles — the dashboard payload is camelCase, the webhook
        // relay speaks snake_case, and this endpoint is fed by both.
        if ($remoteHandoff) {
            self::applyHandoffBranding([
                'logo_url'      => $body['logoUrl']      ?? $body['logo_url']      ?? null,
                'primary_color' => $body['primaryColor'] ?? $body['primary_color'] ?? null,
                'show_chat'     => $body['showChat']     ?? $body['show_chat']     ?? null,
            ]);

            /* Where "Forgot the handoff password?" links go. Reconciled on every
               poll, not just on a mode flip: a site handed over before this
               shipped — or one that missed the webhook — would otherwise keep
               falling back to its own admin_email, which on a handed-over site
               is usually the client's address. */
            $remoteRecovery = $body['recoveryEmail'] ?? $body['recovery_email'] ?? null;
            if ($remoteRecovery !== null) {
                Security::setHandoffRecoveryEmail((string) $remoteRecovery);
            }
        }

        if ($remoteHandoff === $localHandoff) {
            /* Modes agree, but the dashboard may still be missing what only
               this site knows — chiefly whether a handoff password exists,
               which is what lets it grey out an "Enable handoff" it would
               otherwise have to offer and then refuse. Sites configured before
               that flag existed, and any report lost to a transport failure,
               heal here on the next poll. Cheap: reportHandoffStateToDashboard
               fingerprints its own payload and skips an unchanged one. */
            self::reportHandoffReadinessIfStale($body);
            return; // Already in sync
        }

        if ($remoteHandoff) {
            /* Refuse a handover this site cannot honour — the same gate the
               webhook applies at Api::remoteHandoff(), for the same reason.
               This path had none ("no password needed"), which made it the way
               the guard got bypassed: any dashboard enable that was never
               confirmed by this site still reached Postgres, and this poll then
               applied it blind. The result is the worst version of a handover —
               the site locked, and no password on file that would open it.

               Report readiness upward instead of applying. That flag is the only
               thing that can tell the dashboard to grey out "Enable handoff"
               for this site, it can only come from here, and a site in exactly
               this state is the one that most needs to send it. Forced, because
               the whole point is that the dashboard's picture is wrong. */
            if (!self::isHandoffReady($remoteAgency !== '' ? $remoteAgency : null)) {
                Security::logEvent('handoff_poll_refused', [
                    'reason' => get_option('wpos_handoff_password', '') === ''
                        ? 'no_password'
                        : 'no_agency_name',
                ]);
                self::reportHandoffStateToDashboard(true);
                return;
            }

            // Enable handoff remotely — the password already exists locally.
            update_option('wpos_handoff_mode', true);
            // Same reasoning as remoteHandoff(): a new handover starts locked
            // regardless of who unlocked the last one.
            Security::revokeHandoffUnlockSessions();
            if (!empty($remoteAgency)) {
                update_option('wpos_handoff_agency_name', $remoteAgency);
            }
        } else {
            // Disable handoff remotely — no password needed
            update_option('wpos_handoff_mode', false);
            self::clearHandoffBranding();
        }

        // Clear the handoff-related transient so the settings page reflects the change
        delete_transient('wpos_license_status');
    }

    /**
     * The handoff poll got a 404: confirm the site really was removed, then
     * wipe local licence state.
     *
     * The confirmation is not ceremony. Clearing a licence key costs the owner
     * a trip to the dashboard to fetch it again, so it must not hang on a
     * single 404 — a WAF, a misrouted proxy, a reverse proxy serving its own
     * error page, or a backend mid-deploy can all produce one without any site
     * having been removed. `/api/license/status/:key` is an independent
     * resource with an independent answer: `siteRegistered` false from it, on
     * top of the 404, is two unrelated systems agreeing. Anything else — an
     * error, a timeout, or a `true` — leaves everything alone and the poll
     * simply tries again in two minutes.
     *
     * Note the two signals really are independent: the poll authenticates with
     * the site token and asks about the site row, while this asks about the
     * licence key and gets `siteRegistered` derived from a URL lookup.
     */
    private static function handleSiteRemovedFromDashboard(): void {
        $licenseKey = Security::getLicenseKey();
        if (empty($licenseKey)) {
            return;
        }

        $status = self::callBackend('/api/license/status/' . urlencode($licenseKey), null, 'GET', [
            'siteUrl' => home_url(),
        ]);

        if (is_wp_error($status) || !is_array($status)) {
            return;
        }

        // Absent means a backend too old to report it — not a removal.
        if (($status['siteRegistered'] ?? null) !== false) {
            return;
        }

        Security::recordLicenseAudit('license_gate_closed', [
            'source' => 'handoff_poll_site_not_found',
        ]);

        SettingsApi::clearLicenseStateForRemovedSite();
    }

    /**
     * Push readiness back up when the dashboard's copy has gone stale.
     *
     * Deliberately compares rather than always reporting: this runs from the
     * poll, so an unconditional PUT would be a second outbound request per
     * sync on every site whose state has not moved. `hasPassword` absent from
     * the answer means a backend that predates the field — report once so it
     * learns, and the fingerprint cache keeps it to once.
     *
     * @param array $remote Decoded GET /sites/handoff body.
     */
    private static function reportHandoffReadinessIfStale(array $remote): void {
        if (!array_key_exists('hasPassword', $remote)) {
            self::reportHandoffStateToDashboard();
            return;
        }

        $remoteHasPassword = (bool) $remote['hasPassword'];
        $localHasPassword  = get_option('wpos_handoff_password', '') !== '';
        $remoteAgency      = (string) ($remote['agencyName'] ?? '');
        $localAgency       = (string) get_option('wpos_handoff_agency_name', '');

        if ($remoteHasPassword !== $localHasPassword || $remoteAgency !== $localAgency) {
            self::reportHandoffStateToDashboard(true);
        }
    }

    /**
     * Save an encrypted connector token.
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public static function saveConnectorToken(\WP_REST_Request $request) {
        // Verify request security
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        $connector = sanitize_text_field($request->get_param('connector'));
        $token     = $request->get_param('token');

        if (empty($connector) || empty($token)) {
            return new \WP_REST_Response(['error' => 'Connector name and token are required.'], 400);
        }

        $optionMap = [
            'Figma'        => 'wpos_figma_api_key',
            'Figma MCP'    => 'wpos_figma_api_key',
            'WooCommerce'  => 'wpos_woo_consumer_key',
        ];

        $optionKey = $optionMap[$connector] ?? null;
        if (!$optionKey) {
            return new \WP_REST_Response(['error' => 'Unknown connector: ' . $connector], 400);
        }

        // Validate Figma tokens before saving
        if ($optionKey === 'wpos_figma_api_key') {
            $testResponse = wp_remote_get('https://api.figma.com/v1/me', [
                'timeout' => 15,
                'headers' => ['X-Figma-Token' => $token],
            ]);
            if (is_wp_error($testResponse) || wp_remote_retrieve_response_code($testResponse) !== 200) {
                return new \WP_REST_Response([
                    'error' => 'Invalid Figma API key. Please check your Personal Access Token.',
                ], 400);
            }
        }

        if (!Security::updateEncryptedOption($optionKey, sanitize_text_field($token))) {
            return Security::encryptionUnavailableError();
        }

        // Immediately sync with backend instead of deferring to next page load
        self::forceMcpResync();

        return new \WP_REST_Response(['success' => true, 'connector' => $connector], 200);
    }

    /**
     * Get connector connection status.
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public static function getConnectorStatus(\WP_REST_Request $request) {
        // Verify request security
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        $statuses = [
            'Figma'        => !empty(get_option('wpos_figma_api_key', '')),
            'WooCommerce'  => !empty(get_option('wpos_woo_consumer_key', '')),
        ];

        return new \WP_REST_Response(['connectors' => $statuses], 200);
    }

    /**
     * Revoke (delete) a connector token.
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public static function revokeConnectorToken(\WP_REST_Request $request) {
        // Verify request security
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        $connector = sanitize_text_field($request->get_param('connector'));

        $optionMap = [
            'Figma'        => 'wpos_figma_api_key',
            'Figma MCP'    => 'wpos_figma_api_key',
            'WooCommerce'  => 'wpos_woo_consumer_key',
        ];

        $optionKey = $optionMap[$connector] ?? null;
        if (!$optionKey) {
            return new \WP_REST_Response(['error' => 'Unknown connector: ' . $connector], 400);
        }

        delete_option($optionKey);
        update_option('wpos_mcp_sync_status', 'needs_resync');

        return new \WP_REST_Response(['success' => true, 'connector' => $connector], 200);
    }
}
