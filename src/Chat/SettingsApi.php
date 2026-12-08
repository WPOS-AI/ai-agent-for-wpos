<?php
/**
 * WPOS Settings REST API
 *
 * Implements `/wpcursor/v1/settings/*` routes per docs/settings-rest-contract.md.
 * Phase 1 of the React settings sunset migration.
 *
 * @package WPOS\Chat
 */

namespace WPOS\Chat;

defined('ABSPATH') || exit;

use WPOS\Admin\TextDirection;
use WPOS\Admin\UiLanguage;
use WPOS\Elementor\PageHelper;
use WPOS\Security\SvgUploads;
use WPOS\Widget\Atomic\AtomicSettings;

/**
 * REST handlers for the React SettingsPanel.
 *
 * Booted from `Plugin::initChat()` after `ChatApi::init()`.
 *
 * Permission model (every handler):
 *   1. capability `manage_options` (via `restPermissionCallback`)
 *   2. nonce `wp_rest` + rate limit (via `verifyRestRequest`)
 */
class SettingsApi {

    /**
     * REST namespace (shared with ChatApi).
     */
    const REST_NAMESPACE = \WPOS\Core\LegacyProtocol::NS_V1;

    /**
     * Initialize REST API
     */
    public static function init(): void {
        add_action('rest_api_init', [self::class, 'registerRoutes']);
    }

    /**
     * Register all settings routes.
     */
    public static function registerRoutes(): void {
        // GET /wpcursor/v1/settings — full snapshot.
        // Available in handoff mode too: an admin who somehow lands on the
        // settings panel needs to see state. Mutating endpoints are gated below.
        register_rest_route(self::REST_NAMESPACE, '/settings', [
            [
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => [self::class, 'getSettings'],
                'permission_callback' => [Security::class, 'restPermissionCallback'],
                'args'                => [
                    // `?refresh=1` bypasses the account-level status caches so a
                    // connection made elsewhere (dashboard) is reflected at once.
                    'refresh' => [
                        'required' => false,
                        'type'     => 'boolean',
                        'default'  => false,
                    ],
                ],
            ],
            // PATCH /wpcursor/v1/settings — partial update of plain (non-secret) settings.
            // Refused while in handoff mode; admin must disable handoff first.
            [
                'methods'             => \WP_REST_Server::EDITABLE, // PUT, PATCH, POST
                'callback'            => [self::class, 'patchSettings'],
                'permission_callback' => [Security::class, 'restPermissionCallback'],
            ],
        ]);

        // PUT /wpcursor/v1/settings/secrets/{key} — set/replace an encrypted credential.
        // Empty value is rejected (use DELETE to clear).
        register_rest_route(self::REST_NAMESPACE, '/settings/secrets/(?P<key>[a-z_]+)', [
            [
                'methods'             => 'PUT',
                'callback'            => [self::class, 'putSecret'],
                'permission_callback' => [Security::class, 'restPermissionCallback'],
                'args'                => [
                    'key' => [
                        'required'          => true,
                        'type'              => 'string',
                        'validate_callback' => function ($value) {
                            return in_array($value, ['license', 'figma', 'woo_key', 'woo_secret', 'stitch', 'figma_official', 'monday', 'shutterstock'], true);
                        },
                    ],
                ],
            ],
            // DELETE /wpcursor/v1/settings/secrets/{key} — clear an encrypted credential.
            // {key} for DELETE accepts an extra "woo" sugar that clears both halves atomically.
            [
                'methods'             => 'DELETE',
                'callback'            => [self::class, 'deleteSecret'],
                'permission_callback' => [Security::class, 'restPermissionCallback'],
                'args'                => [
                    'key' => [
                        'required'          => true,
                        'type'              => 'string',
                        'validate_callback' => function ($value) {
                            return in_array($value, ['license', 'figma', 'woo_key', 'woo_secret', 'woo', 'stitch', 'figma_official', 'monday', 'shutterstock'], true);
                        },
                    ],
                ],
            ],
        ]);

        // POST /wpcursor/v1/settings/validate/{key} — test credentials without saving.
        // Single-shape wrapper around upstream validators (Figma /v1/me, WooCommerce
        // /wc/v3/system_status, backend /api/license/validate). Always returns 200
        // when the call succeeded — the credential's validity is in the response
        // body's `valid` field, not the HTTP status.
        register_rest_route(self::REST_NAMESPACE, '/settings/validate/(?P<key>[a-z_]+)', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'validateSecret'],
            'permission_callback' => [Security::class, 'restPermissionCallback'],
            'args'                => [
                'key' => [
                    'required'          => true,
                    'type'              => 'string',
                    'validate_callback' => function ($value) {
                        return in_array($value, ['license', 'figma', 'woo', 'stitch', 'figma_official'], true);
                    },
                ],
            ],
        ]);

        // THE GRANT, not just the WP capability. Enabling handoff, changing
        // its branding, setting its password and locking it now also require
        // the workspace's "Handoff mode" permission (Security::
        // restHandoffPermissionCallback) — the dashboard withholds the same
        // switch from a member without it, and this panel was a second door
        // onto it that any WP admin could walk through.
        //
        // /handoff/disable is deliberately NOT among them: it is the way OUT,
        // and gating the exit is how a site ends up behind a client screen with
        // nobody able to open it.
        // Handoff routes (Phase 1.6–1.9). All handoff routes are registered
        // unconditionally — POST /handoff/disable specifically MUST be reachable
        // when handoff mode is active so admins can always unlock. SettingsApi
        // has no handoff-mode early return, so this is automatically satisfied
        // (unlike ChatApi::registerRoutes which skips chat-specific routes when
        // handoff is on; see Chat/Api.php:93).

        // GET /wpcursor/v1/handoff — read state.
        // PATCH /wpcursor/v1/handoff — update flags/agency_name only (refused while in handoff).
        register_rest_route(self::REST_NAMESPACE, '/handoff', [
            [
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => [self::class, 'getHandoff'],
                // Member-gated, not admin-only, and NOT grant-gated either.
                //
                // getHandoff's own second gate is verifyMemberGatedRequest, so
                // an admin-only callback here disagreed with its own handler:
                // a manager assigned this site, signed in with the Editor
                // account WPOS minted for them and holding the handoff grant,
                // was refused at the door with a message about their WordPress
                // role. The Handoff tab drew an empty form under it.
                //
                // The GRANT is deliberately not asked for on the read. This
                // snapshot is what the panel needs to know WHICH face to draw —
                // the unlock screen, the enable form, or the live-handover
                // state — and a member without canHandoff should meet a
                // withheld toggle, not a tab that cannot load. Nothing in it is
                // a secret: has_password is a bool and the recovery address is
                // masked. The mutations below still ask for the grant.
                'permission_callback' => [Security::class, 'restMemberGatedPermissionCallback'],
            ],
            [
                'methods'             => \WP_REST_Server::EDITABLE, // PUT, PATCH, POST
                'callback'            => [self::class, 'patchHandoff'],
                'permission_callback' => [Security::class, 'restHandoffPermissionCallback'],
            ],
        ]);

        // POST /wpcursor/v1/handoff/enable — enable handoff mode (requires password).
        register_rest_route(self::REST_NAMESPACE, '/handoff/enable', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'enableHandoff'],
            'permission_callback' => [Security::class, 'restHandoffPermissionCallback'],
        ]);

        // POST /wpcursor/v1/handoff/disable — disable handoff mode (requires password).
        // MUST work in handoff mode; this is the unlock path.
        //
        // Member-gated for the same reason as the read above, and it would be a
        // worse hole to leave than the read: the assigned manager who is
        // allowed to PUT a site into handoff must be able to take it back out.
        // Admin-only here meant an operator could hand a site over and then be
        // locked out of the only door back, which is precisely the outcome the
        // "no grant on the exit" rule exists to prevent.
        //
        // Still no grant on it, still a password. disableHandoff refuses any
        // caller without an unlock session unless they present the handoff
        // password, so widening the capability widens who may TRY, not who may
        // succeed.
        register_rest_route(self::REST_NAMESPACE, '/handoff/disable', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'disableHandoff'],
            'permission_callback' => [Security::class, 'restMemberGatedPermissionCallback'],
        ]);

        // POST /wpcursor/v1/handoff/password — rotate the handoff password
        // without lifting the handover. Refused from a locked caller.
        register_rest_route(self::REST_NAMESPACE, '/handoff/password', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'setHandoffPassword'],
            'permission_callback' => [Security::class, 'restHandoffPermissionCallback'],
        ]);

        // POST /wpcursor/v1/handoff/lock — end this user's unlock session and
        // drop back to the client-facing lock screen. No password: giving up
        // access you already hold needs no proof.
        register_rest_route(self::REST_NAMESPACE, '/handoff/lock', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'lockHandoff'],
            'permission_callback' => [Security::class, 'restHandoffPermissionCallback'],
        ]);

        // POST /wpcursor/v1/plugin-update — install the WPOS release the
        // update transient already holds. What the chat's "Update now" banner
        // calls, instead of core's update-plugin AJAX, which refused every
        // manager and operator (their WordPress account is an Editor).
        // Full edition only (self_updater): the free edition updates from WordPress.org.
        if (\WPOS\Core\Edition::allows('self_updater')) {
            register_rest_route(self::REST_NAMESPACE, '/plugin-update', [
                'methods'             => 'POST',
                'callback'            => [self::class, 'updatePlugin'],
                'permission_callback' => [Security::class, 'restPluginUpdatePermissionCallback'],
            ]);
        }

        // Widget Builder routes — native elements opt-in and preview-page picker.
        // The opt-in exists only where atomic widgets do (feature atomic_widgets).
        if (\WPOS\Core\Edition::allows('atomic_widgets') && class_exists(AtomicSettings::class)) {
        register_rest_route(self::REST_NAMESPACE, '/widget-builder/native-widgets', [
            [
                'methods' => 'GET',
                'callback' => [self::class, 'getNativeWidgets'],
                'permission_callback' => [Security::class, 'restPermissionCallback'],
            ],
            [
                'methods' => 'PUT',
                'callback' => [self::class, 'putNativeWidgets'],
                'permission_callback' => [Security::class, 'restPermissionCallback'],
            ],
        ]);
        }

        // GET     /widget-builder/preview-page    — current selection
        // PUT     /widget-builder/preview-page    — set { id }
        // DELETE  /widget-builder/preview-page    — clear
        // GET     /widget-builder/elementor-pages — dropdown source
        register_rest_route(self::REST_NAMESPACE, '/widget-builder/preview-page', [
            [
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => [self::class, 'getPreviewPage'],
                'permission_callback' => [Security::class, 'restPermissionCallback'],
            ],
            [
                'methods'             => 'PUT',
                'callback'            => [self::class, 'putPreviewPage'],
                'permission_callback' => [Security::class, 'restPermissionCallback'],
            ],
            [
                'methods'             => 'DELETE',
                'callback'            => [self::class, 'deletePreviewPage'],
                'permission_callback' => [Security::class, 'restPermissionCallback'],
            ],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/widget-builder/elementor-pages', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [self::class, 'getElementorPages'],
            'permission_callback' => [Security::class, 'restPermissionCallback'],
        ]);

        // GET /wpcursor/v1/integration-status — single payload powering the
        // React status sidebar. Fans out to license-info, backend-health,
        // google-status, and local config (mcp/figma/woo). Caches the
        // expensive parts 60s server-side.
        register_rest_route(self::REST_NAMESPACE, '/integration-status', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [self::class, 'getIntegrationStatus'],
            'permission_callback' => [Security::class, 'restPermissionCallback'],
        ]);

        // GET /wpcursor/v1/system-info — environment summary for the React panel.
        register_rest_route(self::REST_NAMESPACE, '/system-info', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [self::class, 'getSystemInfo'],
            'permission_callback' => [Security::class, 'restPermissionCallback'],
        ]);

        // POST /wpcursor/v1/site-scan/mark — durable, site-level gate for the
        // one-time auto site-scan (ChatContext's fire effect / kanban #353).
        // A WP option rather than localStorage: read fresh on every page load
        // (ReactChatPage::getConfig's `siteScanned`), so it holds across every
        // admin, device and browser touching this site instead of re-firing
        // (and re-billing) the scan once per browser profile.
        register_rest_route(self::REST_NAMESPACE, '/site-scan/mark', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'markSiteScanned'],
            'permission_callback' => [Security::class, 'restPermissionCallback'],
        ]);

        // POST /wpcursor/v1/auth/logout — caller-only session invalidation.
        // Per §4 of resolved design decisions: MUST NOT use Api::clearTokenCache
        // (which wipes ALL admins). Drops only the calling user's transients.
        register_rest_route(self::REST_NAMESPACE, '/auth/logout', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'logout'],
            'permission_callback' => [Security::class, 'restPermissionCallback'],
        ]);

        // GET /wpcursor/v1/usage?period=this_month|last_month|all_time
        // Proxies backend /api/license/usage with date bucketing. Returns
        // { period, summary, daily[] }.
        register_rest_route(self::REST_NAMESPACE, '/usage', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [self::class, 'getUsage'],
            'permission_callback' => [Security::class, 'restPermissionCallback'],
            'args'                => [
                'period' => [
                    'required'          => false,
                    'type'              => 'string',
                    'default'           => 'this_month',
                    'validate_callback' => function ($value) {
                        return in_array($value, ['this_month', 'last_month', 'all_time'], true);
                    },
                ],
            ],
        ]);

        // POST /wpcursor/v1/settings/connectors/woo/connect — one-click WC key generation.
        //
        // Generates a fresh consumer key/secret pair directly in the wp_woocommerce_api_keys
        // table (read_write scope, owned by the current admin), then stores the plaintext
        // halves in our two wpos_woo_consumer_* options and validates against
        // /wc/v3/system_status. No copy-paste required — the plugin is already on-site
        // with admin caps, so we don't need the WC Auth API roundtrip.
        register_rest_route(self::REST_NAMESPACE, '/settings/connectors/woo/connect', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'connectWoo'],
            'permission_callback' => [Security::class, 'restConnectorConnectPermissionCallback'],
        ]);

        // POST /wpcursor/v1/settings/connectors/woo/disconnect — drop the plugin-owned
        // API key row + clear local options + backend clear-mcp-credential. Mirrors the
        // DELETE /settings/secrets/woo path but additionally removes the WC DB row that
        // /connect created, so the admin's WC > Settings > Advanced > REST API list
        // doesn't accumulate orphan "WPOS" entries each reconnect cycle.
        register_rest_route(self::REST_NAMESPACE, '/settings/connectors/woo/disconnect', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'disconnectWoo'],
            'permission_callback' => [Security::class, 'restConnectorDisconnectPermissionCallback'],
        ]);

        /* POST /wpcursor/v1/settings/connectors/woo/remote-connect — the same
           key generation, driven by the backend on the dashboard's behalf.
           permission_callback is __return_true because there is no logged-in
           user on a machine-to-machine call; the MCP key is checked inside the
           callback, exactly as /remote-handoff does it. */
        register_rest_route(self::REST_NAMESPACE, '/settings/connectors/woo/remote-connect', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'remoteConnectWoo'],
            'permission_callback' => '__return_true',
        ]);

        // Phase 1 plugin endpoints complete.
    }

    /**
     * GET /wpcursor/v1/settings
     *
     * Returns the full settings snapshot per the contract:
     *   - Plain values (enabled, preferred_editor, analytics_enabled)
     *   - api_url (always included); api_url_editable (whether the UI should
     *     expose a control for changing it — false on a production build)
     *   - License/figma/woo as { configured, masked } — never plaintext
     *   - Google connection status (read from cache, not proxied here)
     *   - Widget Builder preview page id
     *   - Status flags (is_handoff_mode, dev_mode, site_id, site_url, version)
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public static function getSettings(\WP_REST_Request $request) {
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        $devMode = defined('WP_DEBUG') && WP_DEBUG;

        // The API URL override is only useful for pointing a site at a non-production
        // backend, so it stays hidden in the Settings UI on a production build.
        // WPOS_BUILD_ENV is stamped by build-plugin.sh ('production', 'dev',
        // 'beta') and defaults to 'source' for a plain git checkout, which we also
        // treat as non-production so local/dev installs keep the control.
        $apiUrlEditable = defined('WPOS_BUILD_ENV') && WPOS_BUILD_ENV !== 'production';

        // Cache-busting: `?refresh=1` drops the account-level status caches
        // (first-party / Google / Jotform) BEFORE they're read below, forcing a
        // fresh backend probe. The Connectors panel passes this on mount so a
        // connection made elsewhere (e.g. the dashboard) shows up immediately
        // instead of waiting out the 60s transient — the first-party transient
        // is otherwise never invalidated on this site (a dashboard connect
        // happens on a different origin and can't reach it).
        $forceRefresh = (bool) $request->get_param('refresh');
        if ($forceRefresh) {
            delete_transient('wpos_int_status_first_party');
            delete_transient('wpos_int_status_google');
            delete_transient('wpos_int_status_jotform');
            delete_transient('wpos_int_status_figma_official');
        }

        // ===== License =====
        $licenseKey   = Security::getLicenseKey();
        $licenseValid = Security::hasValidLicense();
        $licenseInfoCached = Api::readLicenseInfoCache();
        $licensePayload = [
            'configured'        => !empty($licenseKey),
            'valid'             => $licenseValid,
            'masked'            => $licenseKey ? Security::maskLicenseKey($licenseKey) : '',
            /* The key in full, so the Settings card can offer reveal + copy.
               It is the agency's own product key and is stored recoverably
               (Security::encrypt, not a hash), so there is nothing to
               reconstruct — this only stops the UI having to.

               Withheld from a caller behind an active handover. manage_options
               is not the boundary here: the client usually IS an administrator
               of their own site, which is the whole reason every other secret
               in this payload is masked rather than trusted to the capability
               check.

               Spelled out as raw-flag-plus-unlock rather than isHandoffMode(),
               which reads the same today but is not the same guarantee.
               isHandoffMode() also answers false when the licence gate is shut,
               and that gate is not this decision's business: it is one
               condition away from the client's own hands (review, Atif — the
               domain-mismatch path, now closed in Security::isHandoffMode),
               and this is the one caller where being wrong hands over the
               agency's product key rather than merely showing a screen. The
               unlock half is kept deliberately: the agency who typed the
               password still gets the key for reveal + copy. */
            'key'               => ($licenseKey && (!Security::isHandoffModeRaw() || Security::isHandoffUnlocked()))
                ? $licenseKey
                : '',
            'plan'              => null,
            'plan_name'         => null,
            'credits_remaining' => null,
            'credits_used'      => null,
        ];
        if (is_array($licenseInfoCached)) {
            $licensePayload['plan']      = $licenseInfoCached['plan']     ?? null;
            $licensePayload['plan_name'] = $licenseInfoCached['planName'] ?? null;
            if (isset($licenseInfoCached['credits']) && is_array($licenseInfoCached['credits'])) {
                $licensePayload['credits_remaining'] = $licenseInfoCached['credits']['balance'] ?? null;
                $licensePayload['credits_used']      = $licenseInfoCached['credits']['used']    ?? null;
            }
        }

        // ===== First-party account-level connectors (Figma / Stitch / Woo) =====
        // These can be connected account-wide from the dashboard, where the
        // credential lives on the backend (not this site's WP options). Probe the
        // backend once (60s cached, same pattern as Google/Jotform) and OR it
        // with any locally-stored key, so a dashboard connection shows
        // "Connected" here too — the Connectors tab otherwise reads local-only.
        $fpCacheKey = 'wpos_int_status_first_party';
        $fpPayload  = get_transient($fpCacheKey);
        if (!is_array($fpPayload)) {
            $licenseKeyForFp = (string) ($licenseKey ?? '');
            $siteIdForFp     = (string) get_option('wpos_site_id', '');
            $fpPayload = self::probeFirstParty($licenseKeyForFp, $siteIdForFp);
            set_transient($fpCacheKey, $fpPayload, MINUTE_IN_SECONDS);
        }

        // ===== Figma =====
        $figmaKey = Security::getFigmaApiKey();
        $figmaPayload = [
            'configured' => !empty($figmaKey) || !empty($fpPayload['figma']['configured']),
            'masked'     => $figmaKey ? Security::maskLicenseKey($figmaKey) : '',
        ];

        // ===== WooCommerce (key + secret tracked independently per contract) =====
        $wooKey    = Security::getWooConsumerKey();
        $wooSecret = Security::getWooConsumerSecret();
        $wooPayload = [
            'key_configured'    => !empty($wooKey)    || !empty($fpPayload['woo']['key_configured']),
            'secret_configured' => !empty($wooSecret) || !empty($fpPayload['woo']['secret_configured']),
            'key_masked'        => $wooKey    ? Security::maskLicenseKey($wooKey)    : '',
            'secret_masked'     => $wooSecret ? Security::maskLicenseKey($wooSecret) : '',
            // Lets the Connectors row say "not installed" instead of offering a
            // Connect that can only fail.
            'installed'         => class_exists('WooCommerce'),
        ];

        // ===== Google Workspace =====
        // State lives on the backend (/api/google/status). We share the 60s
        // probe cache with /integration-status so a single round-trip serves
        // both endpoints. Without this, the Connectors tab in the React panel
        // would show Google as "Connect" forever — its status comes only
        // from this snapshot.
        $googleCacheKey = 'wpos_int_status_google';
        $googlePayload = get_transient($googleCacheKey);
        if (!is_array($googlePayload)) {
            $licenseKeyForGoogle = (string) ($licenseKey ?? '');
            $siteIdForGoogle     = (string) get_option('wpos_site_id', '');
            $googlePayload = self::probeGoogle($licenseKeyForGoogle, $siteIdForGoogle);
            set_transient($googleCacheKey, $googlePayload, MINUTE_IN_SECONDS);
        }

        // ===== Jotform =====
        // Same 60s-cached pattern as Google. Backend tracks the OAuth tokens;
        // we surface { connected, username, scopes_granted } so the React
        // Connectors tile can show "Connected as X (full access)" badges.
        $jotformCacheKey = 'wpos_int_status_jotform';
        $jotformPayload = get_transient($jotformCacheKey);
        if (!is_array($jotformPayload)) {
            $licenseKeyForJotform = (string) ($licenseKey ?? '');
            $siteIdForJotform     = (string) get_option('wpos_site_id', '');
            $jotformPayload = self::probeJotform($licenseKeyForJotform, $siteIdForJotform);
            set_transient($jotformCacheKey, $jotformPayload, MINUTE_IN_SECONDS);
        }

        // ===== Stitch =====
        // Local API key, same shape as Figma. The key lives in a WP option and
        // is pushed to the backend on save via Api::forceMcpResync().
        $stitchKey = Security::getStitchApiKey();
        $stitchPayload = [
            'configured' => !empty($stitchKey) || !empty($fpPayload['stitch']['configured']),
            'masked'     => $stitchKey ? Security::maskLicenseKey($stitchKey) : '',
        ];

        // ===== Figma Official =====
        // Local API key, same shape as Stitch. Drives Figma's official remote
        // MCP (mcp.figma.com); pushed to the backend on save via Api::forceMcpResync().
        // `valid` is a LIVE check against Figma (5-min cached) — a saved token
        // that Figma has since expired or revoked reports valid:false here, and
        // the Connectors panel turns the row into "Reconnect" instead of
        // leaving it green. null = not checkable (account-level key, or Figma
        // unreachable); the panel treats null as "connected, unverified".
        $figmaOfficialKey = Security::getFigmaOfficialApiKey();
        $figmaOfficialCheck = self::figmaOfficialValidity();
        $figmaOfficialPayload = [
            'configured' => !empty($figmaOfficialKey) || !empty($fpPayload['figma_official']['configured']),
            'masked'     => $figmaOfficialKey ? Security::maskLicenseKey($figmaOfficialKey) : '',
            'valid'      => $figmaOfficialCheck['valid'],
            'reason'     => $figmaOfficialCheck['reason'],
            'user_email' => $figmaOfficialCheck['user_email'],
        ];

        // ===== Widget Builder =====
        $previewPageId = (int) (PageHelper::getPreviewPageId() ?? 0);

        // ===== Assemble =====
        $response = [
            'enabled'           => (bool) get_option('wpos_enabled', true),
            'preferred_editor'  => Settings::getPreferredEditor(),
            'elementor_active'  => Settings::isElementorActive(),
            'analytics_enabled' => Settings::analyticsEnabled(),
            'remove_data_on_uninstall' => (bool) get_option('wpos_remove_data_on_uninstall', false),
            'seo_indexnow_enabled' => (bool) get_option('wpos_seo_indexnow_enabled', false),
            // Settings → Preferences: let users who can upload files add SVGs
            // through WordPress's own uploaders, sanitised (PG-046). Off by default.
            'svg_uploads_enabled' => SvgUploads::isEnabled(),
            // Settings → Language: this user's plugin layout direction
            // ('auto' follows WordPress), plus WordPress's own direction so the
            // panel can say what Auto resolves to.
            'text_direction'    => TextDirection::preference(),
            'wp_text_direction' => TextDirection::wordpress(),
            // Settings → Language: this user's UI language ('auto' follows the
            // WordPress user locale, reported alongside).
            'ui_language'       => UiLanguage::preference(),
            'wp_locale'         => UiLanguage::wordpressLocale(),
            'license'           => $licensePayload,
            'figma'             => $figmaPayload,
            'woo'               => $wooPayload,
            'google'            => $googlePayload,
            'jotform'           => $jotformPayload,
            'stitch'            => $stitchPayload,
            'figma_official'    => $figmaOfficialPayload,
            'monday'            => ['configured' => !empty(Security::getMondayApiKey()) || !empty($fpPayload['monday']['configured'])],
            'shutterstock'      => ['configured' => !empty(Security::getShutterstockApiKey()) || !empty($fpPayload['shutterstock']['configured'])],
            'preview_page_id'   => $previewPageId,
            'is_handoff_mode'   => Security::isHandoffMode(),
            'dev_mode'          => $devMode,
            'site_id'           => (string) get_option('wpos_site_id', ''),
            'site_url'          => home_url(),
            'version'           => defined('WPOS_VERSION') ? WPOS_VERSION : '',
        ];

        // api_url is always exposed (the plugin needs it regardless of environment);
        // api_url_editable tells the UI whether to show the control for changing it.
        $response['api_url'] = Settings::getApiUrl();
        $response['api_url_editable'] = $apiUrlEditable;

        $rest = new \WP_REST_Response($response, 200);
        // Settings snapshot must not be cached by the browser/CDN — it includes
        // license validity that can change on token expiry.
        $rest->header('Cache-Control', 'no-store, max-age=0');
        return $rest;
    }

    /**
     * PATCH /wpcursor/v1/settings
     *
     * Partial update. Only keys explicitly present in the request body are
     * touched — keys not in the body preserve their existing value. This matches
     * legacy `createPreservingSanitizeCallback` semantics from Settings.php.
     *
     * Body shape (all optional):
     *   { enabled, preferred_editor, analytics_enabled, svg_uploads_enabled, api_url }
     *
     * `browser_mode` is no longer a setting (always the server browser); an
     * older client that still sends it is ignored like any unknown key.
     *
     * Returns the full snapshot (same shape as GET /settings) on success.
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public static function patchSettings(\WP_REST_Request $request) {
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        /* `api_url` REPOINTS THIS SITE AT ANOTHER BACKEND, which is
           `workspace.manage` - owner-only, and not a grant anybody can be given.
           It is also a credential-exfiltration primitive: whoever controls the
           endpoint receives the licence key and every call this site makes.
           Gated here rather than on the route because the route also carries
           the ordinary preferences (theme, editor, analytics) that any
           administrator may set, and refusing the whole PATCH would take those
           away from members who have always had them. */
        if ($request->get_param('api_url') !== null) {
            if ($deny = self::denyUnless(
                'canManageWorkspace',
                __('Only the workspace owner can change the WPOS API URL for this site.', 'ai-agent-for-wpos')
            )) {
                return $deny;
            }
        }

        // Refuse while in handoff mode — settings UI shouldn't be reachable then.
        if (Security::isHandoffMode()) {
            return new \WP_Error(
                \WPOS\Core\LegacyProtocol::ERR_HANDOFF_ACTIVE,
                __('Settings cannot be changed while handoff mode is active.', 'ai-agent-for-wpos'),
                ['status' => 409]
            );
        }

        $body = $request->get_json_params();
        if (!is_array($body)) {
            $body = $request->get_body_params();
        }
        if (!is_array($body)) {
            $body = [];
        }

        $touched = [];
        $eventProps = [];

        // ─── enabled (bool) ─────────────────────────────────────────────────
        if (array_key_exists('enabled', $body)) {
            $value = rest_sanitize_boolean($body['enabled']);
            self::persistOption('wpos_enabled', $value);
            $touched[] = 'enabled';
            $eventProps['enabled'] = $value;
        }

        // ─── analytics_enabled (bool) ───────────────────────────────────────
        if (array_key_exists('analytics_enabled', $body)) {
            $value = rest_sanitize_boolean($body['analytics_enabled']);
            self::persistOption('wpos_analytics_enabled', $value);
            $touched[] = 'analytics_enabled';
            $eventProps['analytics_enabled'] = $value;
        }

        // ─── remove_data_on_uninstall (bool), read by uninstall.php ─────────
        if (array_key_exists('remove_data_on_uninstall', $body)) {
            $value = rest_sanitize_boolean($body['remove_data_on_uninstall']);
            update_option('wpos_remove_data_on_uninstall', $value ? '1' : '0');
            $touched[] = 'remove_data_on_uninstall';
            $eventProps['remove_data_on_uninstall'] = $value;
        }

        // ─── seo_indexnow_enabled (bool): opt-in for IndexNow pings ─────────
        if (array_key_exists('seo_indexnow_enabled', $body)) {
            $value = rest_sanitize_boolean($body['seo_indexnow_enabled']);
            update_option('wpos_seo_indexnow_enabled', $value ? '1' : '0');
            $touched[] = 'seo_indexnow_enabled';
            $eventProps['seo_indexnow_enabled'] = $value;
        }

        // ─── svg_uploads_enabled (bool) ─────────────────────────────────────
        if (array_key_exists('svg_uploads_enabled', $body)) {
            $value = rest_sanitize_boolean($body['svg_uploads_enabled']);
            update_option(SvgUploads::OPTION, $value ? '1' : '0');
            $touched[] = 'svg_uploads_enabled';
            $eventProps['svg_uploads_enabled'] = $value;
        }

        // ─── preferred_editor (enum: gutenberg|elementor) ───────────────────
        if (array_key_exists('preferred_editor', $body)) {
            $value = is_string($body['preferred_editor']) ? $body['preferred_editor'] : '';
            if (!in_array($value, ['gutenberg', 'elementor'], true)) {
                return new \WP_Error(
                    'wpos_invalid_preferred_editor',
                    __("preferred_editor must be 'gutenberg' or 'elementor'.", 'ai-agent-for-wpos'),
                    ['status' => 400]
                );
            }
            update_option('wpos_preferred_editor', $value);
            $touched[] = 'preferred_editor';
            $eventProps['preferred_editor'] = $value;
        }

        // ─── text_direction (enum: auto|ltr|rtl), per user ──────────────────
        // A display preference of the CALLER, so it is stored on their user,
        // never on the site: another administrator keeps their own layout.
        if (array_key_exists('text_direction', $body)) {
            $value = TextDirection::sanitize($body['text_direction']);
            if ($value === null) {
                return new \WP_Error(
                    'wpos_invalid_text_direction',
                    __("text_direction must be 'auto', 'ltr' or 'rtl'.", 'ai-agent-for-wpos'),
                    ['status' => 400]
                );
            }
            TextDirection::save(get_current_user_id(), $value);
            $touched[] = 'text_direction';
            $eventProps['text_direction'] = $value;
        }

        // ─── ui_language ('auto' | BCP 47 code), per user ───────────────────
        // Like text_direction, a display preference of the caller. Only the
        // shape of the code is checked here: the app owns the language list
        // and falls back to English for a code it has no catalog for.
        if (array_key_exists('ui_language', $body)) {
            $value = UiLanguage::sanitize($body['ui_language']);
            if ($value === null) {
                return new \WP_Error(
                    'wpos_invalid_ui_language',
                    __("ui_language must be 'auto' or a language code such as 'ur' or 'zh-CN'.", 'ai-agent-for-wpos'),
                    ['status' => 400]
                );
            }
            UiLanguage::save(get_current_user_id(), $value);
            $touched[] = 'ui_language';
            $eventProps['ui_language'] = $value;
        }

        // ─── api_url ────────────────────────────────────────────────────────
        // Editable from the UI on any site (no longer gated behind WP_DEBUG).
        if (array_key_exists('api_url', $body)) {
            $sanitized = Security::sanitizeUrl((string) $body['api_url']);
            if ($sanitized === false) {
                return new \WP_Error(
                    'wpos_invalid_api_url',
                    __('api_url must be a valid HTTPS URL.', 'ai-agent-for-wpos'),
                    ['status' => 400]
                );
            }

            // A license key is only ever valid against the backend that issued
            // it — switching endpoints (e.g. prod → dev/staging) makes the
            // cached license/site-id/domain-lock state meaningless and, worse,
            // lets a dev backend's 401 on the stale key get read as "revoked"
            // (see the isCustomApiUrl guard in ReactChatPage). Clear it here so
            // the user re-enters a key against the new backend instead of
            // silently running with state from the old one.
            if (rtrim(Settings::getApiUrl(), '/') !== rtrim($sanitized, '/')) {
                self::clearLicenseState('api_url_changed');
            }

            update_option('wpos_api_url', $sanitized);
            $touched[] = 'api_url';
            $eventProps['api_url'] = $sanitized;
        }

        if (!empty($touched)) {
            Security::logEvent('settings_changed', array_merge(
                ['keys' => $touched],
                $eventProps
            ));
        }

        // Return the full snapshot so the client can reconcile state in one round-trip.
        return self::getSettings($request);
    }

    /**
     * PUT /wpcursor/v1/settings/secrets/{key}
     *
     * Set or replace an encrypted credential. Empty value rejected (use DELETE).
     *
     * Body:
     *   { "value": "<the credential>", "validate": true|false }
     *
     * Per the contract: when `validate=true`, the credential is tested against
     * its upstream service (Figma /v1/me, Woo /wc/v3/system_status, backend
     * /api/license/validate) BEFORE saving. Failure → 400, no state change.
     *
     * Side effects vary per key — see the contract doc and the per-key helpers
     * below.
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public static function putSecret(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        /* Writing a stored credential is `siteCredentials.manage`, which is an
           owner-only CAPABILITY rather than a grant - there is no switch that
           hands it to a member. A delegated role that can rewrite a site's
           login can rotate the password on a client the owner is paying for and
           lock them out of it, which is the one thing no delegated role should
           be able to do (see CAPABILITIES in the backend's workspaceService).
           A `license` value here is the CONNECT path, which is deliberately
           open to an assigned member pasting their own key - that route is
           /validate-license, not this one, so nothing about connecting is
           narrowed by this. */
        if ($deny = self::denyUnless(
            'canManageSiteCredentials',
            __('Only the workspace owner can change this site\'s stored credentials.', 'ai-agent-for-wpos')
        )) {
            return $deny;
        }

        if (Security::isHandoffMode()) {
            return new \WP_Error(
                \WPOS\Core\LegacyProtocol::ERR_HANDOFF_ACTIVE,
                __('Settings cannot be changed while handoff mode is active.', 'ai-agent-for-wpos'),
                ['status' => 409]
            );
        }

        $key = $request->get_param('key');

        $body = $request->get_json_params();
        if (!is_array($body)) {
            $body = $request->get_body_params();
        }
        if (!is_array($body)) {
            $body = [];
        }

        $value = isset($body['value']) ? (string) $body['value'] : '';
        $validate = !empty($body['validate']);
        /* THE ANSWER TO Migration\Guard, carried through the settings save the
           same way the onboarding screen carries it.

           A full clone drops every table on this install, so the guard refuses
           one onto a destination that already holds content unless it is told
           the replacement is wanted. This path sent `confirm: false`
           unconditionally and had nowhere to say otherwise — so a paste onto an
           occupied site was refused with a sentence asking for a confirmation
           the panel could not give, AFTER the licence half had already been
           applied. Absent, it is false and the guard is exactly as strict as it
           has always been. */
        $confirmReplace = !empty($body['confirm_replace']);

        if ($value === '') {
            return new \WP_Error(
                'wpos_empty_value',
                __('Empty value rejected. Use DELETE to clear a credential.', 'ai-agent-for-wpos'),
                ['status' => 400]
            );
        }

        // Trim whitespace — paste-from-clipboard often has trailing newlines.
        $value = trim($value);

        switch ($key) {
            case 'license':
                // The generic trim() above only catches a trailing newline.
                // Internal whitespace, lowercase and the Unicode paste
                // artifacts (NBSP, zero-width space, BOM) need the same
                // normalisation the onboarding screen applies, or a key that
                // connects there still fails here.
                return self::setLicenseSecret(Security::normalizePastedKey($value), $validate, $confirmReplace);
            case 'figma':
                return self::setFigmaSecret($value, $validate);
            case 'woo_key':
                return self::setWooSecret('key', $value, $validate);
            case 'woo_secret':
                return self::setWooSecret('secret', $value, $validate);
            case 'stitch':
                return self::setStitchSecret($value, $validate);
            case 'figma_official':
                return self::setFigmaOfficialSecret($value, $validate);
            case 'monday':
                return self::setMondaySecret($value);
            case 'shutterstock':
                return self::setShutterstockSecret($value);
        }

        // validate_callback already enforces the enum, but defense in depth:
        return new \WP_Error(
            'wpos_unknown_secret_key',
            __('Unknown secret key.', 'ai-agent-for-wpos'),
            ['status' => 400]
        );
    }

    /**
     * Save (and optionally activate) a license key.
     *
     * When `validate=true` we run the full activation: backend /api/license/validate
     * → store license_token → register domain → ensure MCP key → register MCP with
     * backend (which also pushes any existing figma/woo secrets and provisions a
     * relay key for local browser mode).
     *
     * When `validate=false` we only encrypt+store. The plugin will be in a
     * half-configured state until POST /settings/validate/license runs.
     */
    private static function setLicenseSecret(string $value, bool $validate, bool $confirmReplace = false) {
        if (!Security::validateLicenseFormat($value)) {
            return new \WP_Error(
                'wpos_invalid_license_format',
                __('License key must be 16–64 alphanumeric/dash characters.', 'ai-agent-for-wpos'),
                ['status' => 400]
            );
        }

        /* This field takes either of the account's two keys. A migration key
           moves an EXISTING site onto this URL — same site record, so its chat
           history, connectors and settings come with it — where a license key
           registers this URL as a new, empty site. See Security::isMigrationKey.

           A migration key must never be stored as the license key: it is not
           one, and nothing downstream would accept it. So the unvalidated
           save path below refuses it outright rather than writing a credential
           that quietly breaks the site — a migration is an action, and it has
           to actually run. */
        $isMigration = Security::isMigrationKey($value);

        if ($isMigration && !$validate) {
            return new \WP_Error(
                'wpos_migration_requires_validation',
                __('A migration key has to be applied, not just saved. Try again with validation enabled.', 'ai-agent-for-wpos'),
                ['status' => 400]
            );
        }

        if (!$validate) {
            // Per person, not per site — see Security::setLicenseKeyForCurrentUser.
            if (!Security::setLicenseKeyForCurrentUser($value)) {
                return Security::encryptionUnavailableError();
            }
            Security::logEvent('connector_connected', ['connector' => 'license', 'validated' => false]);
            return new \WP_REST_Response([
                'saved'     => true,
                'validated' => false,
                'meta'      => null,
            ]);
        }

        // Full activation flow — mirrors Api::validateLicense:311.
        $apiUrl = Settings::getApiUrl();
        if (empty($apiUrl)) {
            return new \WP_Error(
                'wpos_backend_unreachable',
                __('Backend API URL not configured.', 'ai-agent-for-wpos'),
                ['status' => 502]
            );
        }

        $endpoint = $isMigration ? '/api/license/migrate' : '/api/license/validate';
        $payload  = $isMigration
            ? [
                'migrationKey'  => $value,
                'siteUrl'       => home_url(),
                'siteTitle'     => get_bloginfo('name'),
                'wpVersion'     => get_bloginfo('version'),
                'pluginVersion' => defined('WPOS_VERSION') ? WPOS_VERSION : '',
                'edition'       => \WPOS\Core\Edition::current(),
                'features'      => \WPOS\Core\Edition::features(),
                // Settings has one field and no mode picker, so it takes the
                // reading that loses nothing: ADD this site with a copy of the
                // source's work, leaving the source connected. A move is
                // offered on the onboarding screen, which does have the choice.
                'mode'          => 'copy',
                // Whoever is already connected here is who this copy belongs
                // to. See the same field on Api.php's migrate call.
                'licenseKey'    => Security::getLicenseKey(),
                'installId'     => Security::getInstallId(),
            ]
            : [
                'licenseKey'    => $value,
                'siteUrl'       => home_url(),
                'siteTitle'     => get_bloginfo('name'),
                'wpVersion'     => get_bloginfo('version'),
                'pluginVersion' => defined('WPOS_VERSION') ? WPOS_VERSION : '',
                'edition'       => \WPOS\Core\Edition::current(),
                'features'      => \WPOS\Core\Edition::features(),
                /* Someone is saving a key in Settings — a deliberate connect,
                   so this is allowed to re-add a site the user had removed. */
                'intent'        => 'connect',
                'installId'     => Security::getInstallId(),
            ];

        $response = wp_remote_post(rtrim($apiUrl, '/') . $endpoint, [
            'timeout' => 15,
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept'       => 'application/json',
            ],
            'body'     => wp_json_encode($payload),
            'sslverify' => true,
        ]);

        if (is_wp_error($response)) {
            Security::logEvent('license_validation_failed', ['reason' => 'backend_unreachable']);
            return new \WP_Error(
                'wpos_backend_unreachable',
                $response->get_error_message(),
                ['status' => 502]
            );
        }

        $code = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);

        if ($code !== 200 || empty($body['valid'])) {
            $reason = $body['reason'] ?? ($code === 403 ? 'domain_locked' : 'invalid_key');
            Security::logEvent('license_validation_failed', ['reason' => $reason]);
            return new \WP_REST_Response([
                'saved'     => false,
                'validated' => false,
                'meta'      => [
                    'message' => $body['message'] ?? __('License validation failed.', 'ai-agent-for-wpos'),
                ] + (isset($body['reason']) && is_string($body['reason']) ? ['code' => sanitize_key($body['reason'])] : [])
                  + self::supportUrlField($body),
            ], 400);
        }

        /* Persist the key this site is now driven by.
         *
         * For a migration that is NOT the key that was pasted: the migration
         * key authenticated the move and has no further use, while every later
         * call — token requests, MCP registration, the scheduled re-validation
         * — is keyed on the account's license key, which the migrate response
         * carries. Storing the pasted value instead would leave the site
         * reporting itself connected and then failing at the first token
         * request. A success without one is refused rather than half-applied. */
        $effectiveKey = $isMigration ? (string) ($body['licenseKey'] ?? '') : $value;

        if ($effectiveKey === '') {
            Security::logEvent('license_validation_failed', ['reason' => 'migration_missing_license_key']);
            return new \WP_REST_Response([
                'saved'     => false,
                'validated' => false,
                'meta'      => [
                    'message' => __('The migration completed but the server did not return a license key. Please try again.', 'ai-agent-for-wpos'),
                ],
            ], 502);
        }

        // Per person, not per site — see Security::setLicenseKeyForCurrentUser.
        if (!Security::setLicenseKeyForCurrentUser($effectiveKey)) {
            return Security::encryptionUnavailableError();
        }

        // Store signed license token (gates Security::hasValidLicense).
        if (!empty($body['licenseToken'])) {
            update_option('wpos_license_token', $body['licenseToken']);
        }
        // Fast-path status cache + durable last-known-good stamp (#1172)
        Security::markLicenseValidated('settings_license_activation');

        /* The credit figure cached against the PREVIOUS key.
         *
         * The licence-info cache holds the balance the admin-bar badge reads,
         * for five minutes. Every other path that changes the licence clears
         * it; the successful-save path — the one that changes it most often —
         * did not. So connecting as somebody else stored the new key and the
         * new token, and then went on showing the old person's balance until
         * the transient happened to expire: an operator connected with their
         * own key and watched the badge report the agency owner's credits,
         * which reads as "the key did not work" when in fact everything but
         * this one cache had already switched over.
         *
         * Still cleared here, and still for that reason. The cache is now
         * per-WordPress-user as well (see Api::clearLicenseInfoCache), which
         * closes the other half of the same symptom — one badge showing
         * another member's balance with no key change involved at all. */
        Api::clearLicenseInfoCache();

        // Drop any previously cached chat session token — it may predate this
        // license/site being valid (e.g. an empty/rejected token cached before
        // the key was added), which would otherwise keep failing auth for up
        // to 14 more minutes and surface as 401s on /api/conversations.
        $userId = get_current_user_id();
        delete_transient('wpos_connection_token_' . $userId);
        delete_transient('wpos_account_email_' . $userId);

        // Domain lock — ties license to home_url(); subsequent re-validations
        // from another domain will be rejected by backend.
        \WPOS\Security\DomainLock::registerDomain();

        // Auto-generate MCP API key if missing.
        $mcpApiKey = Security::ensureMcpApiKey();

        // Store site_id and push MCP credentials (incl. existing figma/woo) so
        // backend can spawn STDIO MCP servers with the right secrets.
        if (!empty($body['siteId'])) {
            update_option('wpos_site_id', $body['siteId']);
            // forceMcpResync re-reads everything from options and POSTs to backend.
            Api::forceMcpResync();
        }

        /* The site itself — its whole database and the whole of its wp-content —
           which no key can carry on its own: all of it lives on the SOURCE's
           server. Same clone the onboarding screen runs, for the same reason,
           and equally non-fatal: the licence is already applied by this point.

           Queued, not run here. A full migration is minutes of copying, and
           this is a browser request — the proxy in front of PHP cuts one off
           long before that and hands the panel an HTML 504 where it expected
           JSON, which reads as "the REST API is blocked" over a migration that
           was running fine. The panel polls /migrate/status for the ending.

           `confirm` is the CALLER'S, not a hard false. It used to be false here
           unconditionally, on the reasoning that Settings has no confirmation
           step — but the guard refuses an occupied destination either way, so
           what that actually produced was a refusal with no answer to it: a
           paste onto a real site was told to "confirm the replacement to go
           ahead" by a panel that had nothing to confirm with, after the licence
           half had already run. Still false unless the caller explicitly sent
           `confirm_replace`. See Migration\Guard. */
        $queued   = $isMigration
            ? Migration\Bridge::queue($value, ['mode' => 'copy', 'confirm' => $confirmReplace])
            : null;
        /* Which engine took it, and what that engine cannot carry — see the
           matching note in Chat\Api::validateLicense. Empty for the full clone. */
        $engineFields = $queued === null ? [] : [
            'engine' => (string) ($queued['engine'] ?? ''),
            'note'   => (string) ($queued['note'] ?? ''),
            'limits' => (array) ($queued['limits'] ?? []),
        ];
        $transfer = $queued === null
            ? null
            : (!empty($queued['queued'])
                ? ['ran' => null, 'queued' => true, 'message' => '', 'summary' => [], 'reason' => ''] + $engineFields
                /* WHY it did not run, as a code rather than a sentence. The
                   caller cannot tell "refused before it touched anything" from
                   "started and could not read the source" by reading prose, and
                   the two need opposite things from the user. Omitting it is
                   what made every refusal on this path render as a half-finished
                   migration. */
                : ['ran' => false, 'queued' => false, 'message' => (string) $queued['message'], 'summary' => [], 'reason' => (string) ($queued['reason'] ?? '')] + $engineFields);

        Security::logEvent($isMigration ? 'site_migrated' : 'license_validated', [
            'plan'             => $body['plan']          ?? null,
            'site_id_present'  => !empty($body['siteId']),
            'moved_from'       => $isMigration ? ($body['movedFrom'] ?? null) : null,
            'content'          => $transfer['summary'] ?? null,
        ]);
        Security::logEvent('connector_connected', ['connector' => 'license', 'validated' => true]);

        return new \WP_REST_Response([
            'saved'     => true,
            'validated' => true,
            'meta'      => [
                'plan'      => $body['plan']      ?? null,
                'plan_name' => $body['planName']  ?? null,
                'credits'   => $body['credits']   ?? null,
                // So the settings panel can say a site was moved here rather
                // than reporting a plain connection.
                'migrated'   => $isMigration,
                'moved_from' => $isMigration ? ($body['movedFrom'] ?? null) : null,
                // The key was pasted back into the site it belongs to while
                // that site was deactivated — this one came back rather than
                // arriving from somewhere else, and the panel should say so.
                'reconnected' => $isMigration ? !empty($body['reconnected']) : false,
                // What of the source's WordPress landed here, or why it didn't.
                'content'     => $transfer,
            ],
        ]);
    }

    /**
     * Save (and optionally validate) a Figma personal access token.
     *
     * `validate=true` hits `https://api.figma.com/v1/me` first; on 200 we save,
     * on anything else we 400 without touching the option.
     */
    private static function setFigmaSecret(string $value, bool $validate) {
        $userEmail = null;

        if ($validate) {
            $resp = wp_remote_get('https://api.figma.com/v1/me', [
                'timeout' => 15,
                'headers' => ['X-Figma-Token' => $value],
            ]);

            if (is_wp_error($resp)) {
                Security::logEvent('connector_validation_failed', [
                    'connector' => 'figma',
                    'reason'    => 'network_error',
                ]);
                return new \WP_Error(
                    'wpos_figma_unreachable',
                    __('Could not reach Figma. Check your network and try again.', 'ai-agent-for-wpos'),
                    ['status' => 502]
                );
            }

            $code = wp_remote_retrieve_response_code($resp);
            if ($code === 403 || $code === 401) {
                Security::logEvent('connector_validation_failed', [
                    'connector' => 'figma',
                    'reason'    => 'invalid_token',
                ]);
                return new \WP_Error(
                    'wpos_invalid_figma_token',
                    __('Invalid Figma token. Generate a new Personal Access Token from figma.com/settings.', 'ai-agent-for-wpos'),
                    ['status' => 400]
                );
            }
            if ($code !== 200) {
                Security::logEvent('connector_validation_failed', [
                    'connector' => 'figma',
                    'reason'    => 'api_error',
                ]);
                return new \WP_Error(
                    'wpos_figma_api_error',
                    /* translators: %d: HTTP status code. */
                    sprintf(__('Figma returned HTTP %d.', 'ai-agent-for-wpos'), $code),
                    ['status' => 502]
                );
            }

            $data = json_decode(wp_remote_retrieve_body($resp), true);
            $userEmail = is_array($data) ? ($data['email'] ?? null) : null;
        }

        if (!Security::updateEncryptedOption('wpos_figma_api_key', $value)) {
            return Security::encryptionUnavailableError();
        }

        // Push to backend immediately — fixes the legacy bug where the new key
        // didn't reach the spawned figma-context MCP server until the next
        // chat-page load.
        Api::forceMcpResync();

        Security::logEvent('connector_connected', [
            'connector' => 'figma',
            'validated' => $validate,
        ]);

        return new \WP_REST_Response([
            'saved'     => true,
            'validated' => $validate,
            'meta'      => $userEmail ? ['user_email' => $userEmail] : null,
        ]);
    }

    /**
     * Save (and optionally validate) a Google Stitch API key.
     *
     * `validate=true` probes Google's official Stitch MCP endpoint
     * (https://stitch.googleapis.com/mcp) with a read-only `list_projects`
     * tool call. The server accepts `initialize`/`tools/list` WITHOUT auth
     * (verified 2026-07-16: stateless server, credentials are only enforced
     * per tools/call), so an actual tool call is the only probe that proves
     * the key works. A 401/403 means the key is bad and we 400 without
     * saving; other non-2xx statuses save anyway (validated=false) so a
     * transient Google outage never blocks connecting.
     */
    private static function setStitchSecret(string $value, bool $validate) {
        $validated = false;

        if ($validate) {
            $resp = self::probeStitchEndpoint($value);

            if (is_wp_error($resp)) {
                Security::logEvent('connector_validation_failed', [
                    'connector' => 'stitch',
                    'reason'    => 'network_error',
                ]);
                return new \WP_Error(
                    'wpos_stitch_unreachable',
                    __('Could not reach Stitch. Check your network and try again.', 'ai-agent-for-wpos'),
                    ['status' => 502]
                );
            }

            $code = wp_remote_retrieve_response_code($resp);
            if ($code === 401 || $code === 403) {
                Security::logEvent('connector_validation_failed', [
                    'connector' => 'stitch',
                    'reason'    => 'invalid_key',
                ]);
                return new \WP_Error(
                    'wpos_invalid_stitch_key',
                    __('Invalid Stitch API key. Create a key under Stitch settings > API key at stitch.withgoogle.com.', 'ai-agent-for-wpos'),
                    ['status' => 400]
                );
            }
            $validated = $code >= 200 && $code < 300 && !self::stitchBodyIsError($resp);
        }

        if (!Security::updateEncryptedOption('wpos_stitch_api_key', $value)) {
            return Security::encryptionUnavailableError();
        }

        // Push to backend immediately so the stitch MCP server reaches the
        // user's workspace without waiting for the next chat-page load.
        Api::forceMcpResync();

        Security::logEvent('connector_connected', [
            'connector' => 'stitch',
            'validated' => $validated,
        ]);

        return new \WP_REST_Response([
            'saved'     => true,
            'validated' => $validated,
            'meta'      => null,
        ]);
    }

    /**
     * Save a monday.com personal API token. Stored encrypted under its own
     * option and pushed to the backend, which drives the official monday.com
     * MCP server from it. No pre-save probe: the token is only enforced per
     * tool call, so a bad one surfaces on first use.
     */
    private static function setMondaySecret(string $value) {
        if (!Security::updateEncryptedOption('wpos_monday_api_key', $value)) {
            return Security::encryptionUnavailableError();
        }

        Api::forceMcpResync();

        Security::logEvent('connector_connected', [
            'connector' => 'monday',
            'validated' => false,
        ]);

        return new \WP_REST_Response([
            'saved'     => true,
            'validated' => false,
            'meta'      => null,
        ]);
    }

    /**
     * Save a Shutterstock access token (the customer's own). Stored encrypted
     * and pushed to the backend; the backend verifies it live on the
     * account-level connect path, and a rejected token surfaces as a 401 in the
     * picker with a "reconnect" message.
     */
    private static function setShutterstockSecret(string $value) {
        if (!Security::updateEncryptedOption('wpos_shutterstock_api_key', $value)) {
            return Security::encryptionUnavailableError();
        }

        Api::forceMcpResync();

        Security::logEvent('connector_connected', [
            'connector' => 'shutterstock',
            'validated' => false,
        ]);

        return new \WP_REST_Response([
            'saved'     => true,
            'validated' => false,
            'meta'      => null,
        ]);
    }

    /**
     * Save (and optionally validate) a Figma Official API key.
     *
     * Figma Official uses a Figma personal access token (same credential type
     * as the Framelink `figma` connector), stored under its OWN option so the
     * two connectors are independent. `validate=true` probes
     * `https://api.figma.com/v1/me` with the `X-Figma-Token` header — the
     * canonical PAT check — and rejects a bad token before saving. The token is
     * pushed to the backend on save, where it drives Figma's official remote
     * MCP at mcp.figma.com.
     */
    private static function setFigmaOfficialSecret(string $value, bool $validate) {
        $userEmail = null;

        if ($validate) {
            $resp = wp_remote_get('https://api.figma.com/v1/me', [
                'timeout' => 15,
                'headers' => ['X-Figma-Token' => $value],
            ]);

            if (is_wp_error($resp)) {
                Security::logEvent('connector_validation_failed', [
                    'connector' => 'figma_official',
                    'reason'    => 'network_error',
                ]);
                return new \WP_Error(
                    'wpos_figma_official_unreachable',
                    __('Could not reach Figma. Check your network and try again.', 'ai-agent-for-wpos'),
                    ['status' => 502]
                );
            }

            $code = wp_remote_retrieve_response_code($resp);
            if ($code === 403 || $code === 401) {
                Security::logEvent('connector_validation_failed', [
                    'connector' => 'figma_official',
                    'reason'    => 'invalid_token',
                ]);
                return new \WP_Error(
                    'wpos_invalid_figma_official_token',
                    __('Invalid Figma token. Generate a new Personal Access Token from figma.com/settings.', 'ai-agent-for-wpos'),
                    ['status' => 400]
                );
            }
            if ($code !== 200) {
                Security::logEvent('connector_validation_failed', [
                    'connector' => 'figma_official',
                    'reason'    => 'api_error',
                ]);
                return new \WP_Error(
                    'wpos_figma_official_api_error',
                    /* translators: %d: HTTP status code. */
                    sprintf(__('Figma returned HTTP %d.', 'ai-agent-for-wpos'), $code),
                    ['status' => 502]
                );
            }

            $data = json_decode(wp_remote_retrieve_body($resp), true);
            $userEmail = is_array($data) ? ($data['email'] ?? null) : null;
        }

        if (!Security::updateEncryptedOption('wpos_figma_official_api_key', $value)) {
            return Security::encryptionUnavailableError();
        }

        // Drop the validity cache — the row must not keep showing the OLD
        // token's "expired" verdict after the user pastes a working one.
        delete_transient('wpos_int_status_figma_official');

        // Push to backend immediately so the figma-official MCP server reaches
        // the user's workspace without waiting for the next chat-page load.
        Api::forceMcpResync();

        Security::logEvent('connector_connected', [
            'connector' => 'figma_official',
            'validated' => $validate,
        ]);

        return new \WP_REST_Response([
            'saved'     => true,
            'validated' => $validate,
            'meta'      => $userEmail ? ['user_email' => $userEmail] : null,
        ]);
    }

    /**
     * Save (and optionally validate) a WooCommerce credential.
     *
     * Side: `key` or `secret`. Validation requires BOTH halves present, so:
     *   - first PUT with `validate=true` will save without validating if the
     *     other half isn't yet stored, returning `validated:false` so the
     *     client knows to validate after the pair is complete.
     *   - second PUT will run validation against /wc/v3/system_status.
     *
     * Always calls forceMcpResync after save (no-op if pair incomplete; backend
     * `storeMcpCredentials` only persists when both are present).
     */
    private static function setWooSecret(string $side, string $value, bool $validate) {
        // Light format check — Woo always issues ck_/cs_ prefixed keys.
        $expectedPrefix = $side === 'key' ? 'ck_' : 'cs_';
        if (strpos($value, $expectedPrefix) !== 0) {
            return new \WP_Error(
                'wpos_invalid_woo_format',
                /* translators: 1: "key" or "secret", 2: expected prefix. */
                sprintf(__('WooCommerce consumer %1$s should start with "%2$s".', 'ai-agent-for-wpos'), $side, $expectedPrefix),
                ['status' => 400]
            );
        }

        $optionKey = $side === 'key'
            ? 'wpos_woo_consumer_key'
            : 'wpos_woo_consumer_secret';

        // Save first — if validation is requested but the other half is missing,
        // we still want this half persisted so the next PUT can validate the pair.
        if (!Security::updateEncryptedOption($optionKey, $value)) {
            return Security::encryptionUnavailableError();
        }

        $consumerKey    = Security::getWooConsumerKey();
        $consumerSecret = Security::getWooConsumerSecret();
        $pairComplete   = !empty($consumerKey) && !empty($consumerSecret);

        $validatedThisCall = false;
        $storeUrl = null;

        if ($validate && $pairComplete) {
            $siteUrl = rtrim(home_url(), '/');
            $testUrl = $siteUrl . '/wp-json/wc/v3/system_status';
            $isHttps = strpos($siteUrl, 'https://') === 0;

            $args = ['timeout' => 15, 'sslverify' => true, 'headers' => []];
            if ($isHttps) {
                $args['headers']['Authorization'] = 'Basic ' . base64_encode($consumerKey . ':' . $consumerSecret);
            } else {
                // HTTP fallback — Woo accepts query-string auth but it's plaintext.
                $testUrl = add_query_arg([
                    'consumer_key'    => $consumerKey,
                    'consumer_secret' => $consumerSecret,
                ], $testUrl);
            }

            $resp = wp_remote_get($testUrl, $args);
            if (is_wp_error($resp)) {
                Security::logEvent('connector_validation_failed', [
                    'connector' => 'woo',
                    'reason'    => 'network_error',
                ]);
                // Save succeeded; validation didn't. Tell the client.
                return new \WP_REST_Response([
                    'saved'     => true,
                    'validated' => false,
                    'meta'      => [
                        'message' => $resp->get_error_message(),
                    ],
                ], 200);
            }

            $code = wp_remote_retrieve_response_code($resp);
            if ($code === 401 || $code === 403) {
                Security::logEvent('connector_validation_failed', [
                    'connector' => 'woo',
                    'reason'    => 'invalid_token',
                ]);
                return new \WP_REST_Response([
                    'saved'     => true,
                    'validated' => false,
                    'meta'      => [
                        'message' => __('WooCommerce rejected the credentials. Verify Read/Write permissions.', 'ai-agent-for-wpos'),
                    ],
                ], 200);
            }
            if ($code !== 200) {
                Security::logEvent('connector_validation_failed', [
                    'connector' => 'woo',
                    'reason'    => 'api_error',
                ]);
                return new \WP_REST_Response([
                    'saved'     => true,
                    'validated' => false,
                    'meta'      => [
                        /* translators: %d: HTTP status code. */
                        'message' => sprintf(__('WooCommerce returned HTTP %d.', 'ai-agent-for-wpos'), $code),
                    ],
                ], 200);
            }

            $data = json_decode(wp_remote_retrieve_body($resp), true);
            $storeUrl = is_array($data) && isset($data['environment']['site_url'])
                ? $data['environment']['site_url']
                : home_url();
            $validatedThisCall = true;
        }

        // Push to backend — storeMcpCredentials only persists when both halves
        // are present, so a mid-flight single-half call is a safe no-op.
        Api::forceMcpResync();

        Security::logEvent('connector_connected', [
            'connector' => 'woo',
            'validated' => $validatedThisCall,
        ]);

        return new \WP_REST_Response([
            'saved'     => true,
            'validated' => $validatedThisCall,
            'meta'      => $storeUrl
                ? ['store_url' => $storeUrl]
                : ($pairComplete ? null : ['pair_incomplete' => true]),
        ]);
    }

    /**
     * Clears all local license state (key, token, site id, status/info
     * caches, domain lock, and the caller's chat session token). Shared by
     * the explicit license-disconnect path and the api_url-changed path —
     * both leave the site license-less so the user re-enters a key against
     * whichever backend is now configured.
     */
    private static function clearLicenseState(string $source = 'settings', bool $liftHandoff = true, bool $keepSiteId = false): void {
        Security::recordLicenseAudit('license_state_cleared', ['source' => $source]);

        // Handoff cannot outlive the licence that justifies it. A handed-over
        // site with no licence is the worst of both: the client still meets a
        // password prompt on their own dashboard, the agency has no working
        // Settings panel to lift it from, and the dashboard row that carried
        // the remote Disable action is gone with the registration. Whoever
        // clears the licence would be handing the site to nobody.
        //
        // Deliberately first, and deliberately not password-gated. It runs
        // ahead of the deletions below because reporting upward authenticates
        // with the very token this method is about to drop; and clearing a
        // licence is already a strictly-greater privilege than knowing the
        // handoff password, so demanding the password here would only be able
        // to strand the site, never to protect it.
        //
        // $liftHandoff is false for exactly one caller — a re-key, where the
        // site is not leaving the licence at all and is only being asked which
        // credential to reconnect with. There the handover is still true: the
        // same client still has the site, and only the operator managing it
        // changed. Lifting it would hand a client's site back to them as a
        // side effect of an internal staffing change. Nothing is stranded by
        // leaving it on, because the licence gate outranks the handoff gate
        // (Security::isHandoffMode) — with no key on file the site shows the
        // licence screen, not the lock screen, and the handover resumes intact
        // the moment a key is entered.
        if ($liftHandoff) {
            self::liftHandoffForLicenseClear($source);
        }

        /* Drops the caller's own key AND the site's.
         *
         * Every path into clearLicenseState is a deliberate disconnect of the
         * INSTALL — Clear licence, migration, removal from the dashboard, an
         * API-URL change — not "I am done for the day". So the site option goes
         * too, and the person's own key with it, or the next page load would
         * read a stale personal key for a site that is no longer connected.
         *
         * Note what this does NOT do: it cannot reach into another WordPress
         * user's meta, so a colleague who holds their own key keeps it. That is
         * correct for the ordinary case (they re-enter nothing, the site
         * reconnects under whoever connects first) and is the one place this
         * change leaves a loose end worth watching — a stale personal key on a
         * site that was disconnected under someone else resolves on their next
         * validation, which refuses it and drops them onto the licence screen. */
        Security::clearLicenseKeyForCurrentUser(true);
        delete_option('wpos_license_token');

        /* The site id is identity, not a credential, and $keepSiteId is how a
           caller says the install is not going anywhere.
           Dropping it makes the next registration arrive anonymous, and the
           backend can only read that as a new install: it vacates the row
           holding this URL, stamps it `#removed-<id>`, and mints a fresh id.
           Everything keyed to the old id is left pointing at a dead row —
           including the site-assignment the dashboard had just written, which
           is why a site handed to a member came back reading "0 of 1 assigned"
           and had to be assigned again, every time.
           The credentials still go. Without a licence key or token the install
           authenticates nothing and still lands on the licence screen; it just
           knows which site it is when the new key arrives, so re-registering
           updates that row instead of replacing it. */
        if (!$keepSiteId) {
            delete_option('wpos_site_id');
        }

        delete_option(Security::LICENSE_LAST_VALID_OPTION);
        delete_transient('wpos_license_status');
        Api::clearLicenseInfoCache();

        // Revoke the local domain lock so re-validation from a different
        // home_url() works cleanly. The backend's domain lock is a separate
        // concern handled by re-validation against the same license key.
        if (class_exists('\\WPOS\\Security\\DomainLock')) {
            \WPOS\Security\DomainLock::clearRegisteredDomain();
        }

        // Drop caller's chat session token + PostHog identity (caller-only,
        // per §4 of resolved design decisions).
        $userId = get_current_user_id();
        delete_transient('wpos_connection_token_' . $userId);
        delete_transient('wpos_account_email_'   . $userId);
    }

    /**
     * Wipe local licence state because the site no longer exists on the
     * dashboard — somebody removed it there.
     *
     * The public door onto clearLicenseState for the removal paths in
     * Chat\Api, which have no other way in. Deliberately the SAME teardown as
     * a manual disconnect rather than a lighter "close the gate" variant:
     * removal from the dashboard means the same thing a disconnect means —
     * this site is no longer using the licence — and the two leaving different
     * amounts of state behind is precisely how a site ends up handed over to a
     * client with a key that authenticates nothing.
     *
     * Skips the deregistration call a manual disconnect makes: there is
     * nothing left up there to deregister from.
     */
    /**
     * Wipe local licence state because this install has just MIGRATED a site
     * onto itself.
     *
     * A migration brings work and connects nothing — that is the whole shape of
     * it — so the install has to end up genuinely disconnected, and "genuinely"
     * means the same teardown a disconnect does rather than simply not writing
     * a new key. An install that was already connected would otherwise keep the
     * old key, the old token and the old site id while sitting on somebody
     * else's content, which is a site quietly acting as a registration that no
     * longer describes it.
     *
     * Handoff is lifted with it, for the reason clearLicenseState explains at
     * length: a handed-over site with no licence strands both sides.
     */
    public static function clearLicenseStateForMigration(): void {
        self::clearLicenseState('site_migrated_awaiting_license');
    }

    public static function clearLicenseStateForRemovedSite(): void {
        self::clearLicenseState('site_removed_from_dashboard');
    }

    /**
     * Drop the licence key because the dashboard reassigned this site and wants
     * a different credential entered — see Chat\Api::remoteLicenseClear().
     *
     * The same teardown as a removal with ONE difference: handoff survives it.
     * A removal means the site has left the licence, so a handover with nothing
     * behind it must be lifted. A reassignment means the opposite — the site is
     * staying, the client keeps it, and only which member's key connects it has
     * changed. Lifting the handover there would quietly return a client's site
     * to them because their agency moved the work between operators.
     *
     * The credentials go, deliberately — key, token, domain lock — because a
     * half-cleared state is how a site ends up authenticating with a key its
     * new holder cannot see. The SITE ID stays, and that is the one difference
     * from every other teardown here.
     *
     * It used to go with them, on the reasoning that "the operator's key must
     * re-register this site from scratch". From scratch turned out to mean as
     * a stranger: an anonymous registration is indistinguishable from a new
     * install, so the backend vacated this URL's row and minted another id,
     * and the assignment written moments earlier was left pointing at the dead
     * one. The dashboard then showed the site it had just handed over as
     * unassigned, and each retry burned another site record. Re-registering is
     * still required; arriving nameless never was.
     */
    public static function clearLicenseStateForReassignment(): void {
        /* Keeps the site id, unlike every other caller. This docblock already
           says the site is staying and only the connecting credential changes;
           the teardown was contradicting it by throwing away the identity that
           makes "staying" true. */
        self::clearLicenseState('site_reassigned_by_dashboard', false, true);
    }

    /**
     * Turn handoff off as part of clearing the licence.
     *
     * Mirrors disableHandoff()'s teardown exactly — flag off, unlock stamp
     * ended, dashboard told — minus the password check, which the caller has
     * already outranked. Kept as its own method rather than inlined so the two
     * teardowns stay visibly the same thing; if disableHandoff ever grows a
     * step, this is where the omission will be obvious.
     *
     * What it deliberately does NOT touch: the password hash, agency name,
     * logo, colour and per-panel switches. Those survive a normal disable too,
     * so re-licensing the site and handing it over again picks up where it
     * left off instead of demanding the whole handover be rebuilt.
     *
     * Silent no-op when handoff was already off, so the common path costs one
     * option read.
     */
    private static function liftHandoffForLicenseClear(string $source): void {
        if (!Security::isHandoffModeRaw()) {
            return;
        }

        update_option('wpos_handoff_mode', false);
        Security::endHandoffUnlockSession();

        Security::logEvent('handoff_disabled', [
            'trigger' => 'license_cleared',
            'source'  => $source,
        ]);

        /* Tell the dashboard — unless the reason we are here is that the
           dashboard has no row left to tell. Reporting into a deleted site
           404s, and a failed report books the debt in
           wpos_handoff_push_pending: a standing note to re-push handoff
           state, which the FIRST poll after the site is licensed again would
           read and act on, pushing the dead handover onto the new
           registration. Drop the note instead.

           Everywhere else this is best-effort and last: a backend that is down
           must not undo the local teardown that has already happened. */
        if ($source === 'site_removed_from_dashboard') {
            delete_option('wpos_handoff_push_pending');
            return;
        }

        Api::reportHandoffStateToDashboard(true);
    }

    /**
     * Tell WPOS this site is no longer using the licence, so the dashboard
     * stops listing it. Same endpoint the plugin's deactivation hook uses.
     *
     * MUST be called before clearLicenseState() — the site's JWT is what
     * authenticates it, and that is one of the options being cleared.
     *
     * Blocking, unlike the deactivation-hook call: there the request is on its
     * way out of WordPress and nobody is waiting, whereas here the answer
     * decides what the Settings panel tells the user. Kept to 8s so a dead
     * backend delays the disconnect noticeably but not painfully.
     *
     * @return bool True when the backend confirmed. False for every other
     *              outcome, including "no token to authenticate with" — the
     *              caller treats that as "dashboard may still list this site".
     */
    private static function deregisterSiteFromDashboard(): bool {
        $token = (string) get_option('wpos_license_token', '');
        if ($token === '') {
            return false;
        }

        // The option, not the constant: WPOS_API_URL is the production
        // default, Settings::getApiUrl() is where this site is actually
        // pointed. Deregistering from prod because a dev site was disconnected
        // would be worse than not deregistering at all.
        $response = wp_remote_request(
            rtrim(Settings::getApiUrl(), '/') . '/api/license/sites/me',
            [
                'method'  => 'DELETE',
                'headers' => [
                    'Authorization' => 'Bearer ' . $token,
                    'Content-Type'  => 'application/json',
                ],
                'timeout' => 8,
            ]
        );

        if (is_wp_error($response)) {
            Security::logEvent('license_deregister_failed', ['reason' => 'transport']);
            return false;
        }

        $code = wp_remote_retrieve_response_code($response);

        /* Two non-2xx answers still mean "done", because both describe the
           state we were asking for:

             404 — the backend has no such site.
             401 — the credential no longer names a live site, so as far as
                   WPOS is concerned this site is already unregistered. Warning
                   the user to go and remove something the dashboard cannot see
                   would send them looking for a row that isn't there.

           Anything else is a real failure and is reported. */
        if ($code >= 200 && $code < 300) {
            return true;
        }
        if ($code === 404 || $code === 401) {
            return true;
        }

        Security::logEvent('license_deregister_failed', ['code' => $code]);
        return false;
    }

    /**
     * Marker stored in `description` for plugin-owned API key rows.
     *
     * Used by /connect to clean up its own prior rows and by /disconnect to
     * scope the DELETE so we never touch keys the admin generated elsewhere.
     */
    const WOO_KEY_DESCRIPTION = 'WPOS Plugin';

    /** Description of keys created before the WPOS rename; still recognised as ours (old-name alias). */
    const LEGACY_WOO_KEY_DESCRIPTION = 'WPCursor Plugin';

    /**
     * POST /wpcursor/v1/settings/connectors/woo/connect
     *
     * One-click WooCommerce REST key generation. We're already in-process on
     * the same WP as Woo with admin caps, so the WC Auth API roundtrip is
     * unnecessary — we generate the key pair ourselves the same way Woo's
     * admin UI does, save the plaintext halves into our encrypted options,
     * and validate against /wc/v3/system_status.
     *
     * Returns:
     *   200 { connected:true, validated:bool, meta:{ store_url, store_name? } }
     *   400 { code:\WPOS\Core\LegacyProtocol::ERR_WOO_INACTIVE }   — WooCommerce plugin missing
     *   403 { code:'wpos_woo_cap_missing' }— current user lacks manage_woocommerce
     *   500 { code:'wpos_woo_db_error' }   — INSERT into wc_api_keys failed
     */
    /**
     * Mint a WooCommerce REST key pair and persist it locally.
     *
     * The shared core of both connect paths: the admin clicking Connect in
     * this site's WPOS panel, and the dashboard asking every site to connect
     * itself (see remoteConnectWoo). Extracted rather than duplicated because
     * the two must converge on the SAME single plugin-owned key row — two
     * implementations drifting apart is how a site ends up with one key in
     * wp_options and a different one in wc_api_keys, authenticating as
     * neither.
     *
     * @param int $ownerId User the key acts as. 0 lets the method choose (the
     *                     remote path has no logged-in user).
     * @return array{consumer_key:string,consumer_secret:string}|\WP_Error
     */
    private static function mintWooKeyPair(int $ownerId = 0) {
        global $wpdb;
        $table = $wpdb->prefix . 'woocommerce_api_keys';

        /* A WooCommerce key acts as the user it is attached to, so the row
           needs an owner who can actually manage the store. The local path
           passes the admin who clicked; the remote path has nobody logged in
           and must pick one, or the key would be attached to user 0 and every
           write would come back 401 — the same misleading "not allowed to
           create resources" the whole flow already trips over. */
        $userId = $ownerId && user_can($ownerId, 'manage_woocommerce') ? $ownerId : 0;
        if (!$userId) {
            $admins = get_users([
                'role'    => 'administrator',
                'number'  => 1,
                'orderby' => 'ID',
                'order'   => 'ASC',
                'fields'  => 'ID',
            ]);
            $userId = !empty($admins) ? (int) $admins[0] : 0;
        }
        if (!$userId) {
            return new \WP_Error(
                'wpos_woo_no_owner',
                __('No administrator account is available to own the WooCommerce key.', 'ai-agent-for-wpos'),
                ['status' => 500]
            );
        }

        // Clean up any prior plugin-owned rows site-wide so reconnect
        // doesn't accumulate orphan plugin-owned entries in
        // WC > Settings > Advanced > REST API. The site stores only ONE
        // active credential pair (in options), so we treat the WC table
        // as a 1:1 mirror — multiple admins re-running /connect must
        // converge to a single row, not one per admin (which used to
        // leave the previous admin's row behind forever).
        foreach ([self::WOO_KEY_DESCRIPTION, self::LEGACY_WOO_KEY_DESCRIPTION] as $description) {
            $wpdb->delete($table, ['description' => $description], ['%s']);
        }

        // Generate the pair using Woo's own helpers — same path Woo's admin UI takes.
        $consumerKey       = 'ck_' . wc_rand_hash();
        $consumerSecret    = 'cs_' . wc_rand_hash();
        $consumerKeyHashed = wc_api_hash($consumerKey);
        $truncatedKey      = substr($consumerKey, -7);

        $inserted = $wpdb->insert($table, [
            'user_id'         => $userId,
            'description'     => self::WOO_KEY_DESCRIPTION,
            'permissions'     => 'read_write',
            'consumer_key'    => $consumerKeyHashed,
            'consumer_secret' => $consumerSecret,
            'truncated_key'   => $truncatedKey,
        ], ['%d', '%s', '%s', '%s', '%s', '%s']);

        if ($inserted === false) {
            Security::logEvent('connector_connect_failed', [
                'connector' => 'woo',
                'reason'    => 'db_insert_failed',
            ]);
            return new \WP_Error(
                'wpos_woo_db_error',
                __('Could not save the generated key to the WooCommerce table.', 'ai-agent-for-wpos'),
                ['status' => 500]
            );
        }

        if (!Security::updateEncryptedOption('wpos_woo_consumer_key', $consumerKey)
            || !Security::updateEncryptedOption('wpos_woo_consumer_secret', $consumerSecret)) {
            return Security::encryptionUnavailableError();
        }

        return [
            'consumer_key'    => $consumerKey,
            'consumer_secret' => $consumerSecret,
        ];
    }

    /**
     * Whether this site can mint its own WooCommerce key right now.
     *
     * @return \WP_Error|null Null when ready.
     */
    private static function wooGeneratorBlocked() {
        if (!class_exists('WooCommerce') || !function_exists('wc_rand_hash') || !function_exists('wc_api_hash')) {
            return new \WP_Error(
                \WPOS\Core\LegacyProtocol::ERR_WOO_INACTIVE,
                __('WooCommerce is not installed or activated on this site.', 'ai-agent-for-wpos'),
                ['status' => 400]
            );
        }
        return null;
    }

    /**
     * POST /wpcursor/v1/settings/connectors/woo/remote-connect
     *
     * The dashboard's one-click, from the other end. Authenticated by the MCP
     * key exactly like /remote-handoff — there is no logged-in user on this
     * request, so the nonce/capability checks the local path uses cannot
     * apply; possession of the site's MCP key is the credential.
     *
     * Exists because a WooCommerce REST key can only be minted from INSIDE
     * WordPress: it needs wc_rand_hash/wc_api_hash and a row in this site's
     * wc_api_keys table. The dashboard is outside the site and has no way to
     * do that, so "one click in the dashboard" necessarily means the dashboard
     * asking each site to connect itself.
     *
     * Returns the freshly minted pair so the backend can store it against THIS
     * site. Deliberately per-site: each store has its own keys, and handing
     * one store's credentials to every site in an account would authenticate
     * against the wrong shop.
     */
    public static function remoteConnectWoo(\WP_REST_Request $request): \WP_REST_Response {
        $providedKey = $request->get_header('X-WPC-MCP-Key');
        $localKey    = Security::getMcpApiKey();

        if (empty($providedKey) || empty($localKey) || !hash_equals($localKey, $providedKey)) {
            return new \WP_REST_Response(['error' => 'Unauthorized'], 401);
        }

        /* Handoff is honoured here for the same reason the local path honours
           it: a handed-over site is not the agency's to reconfigure, and the
           dashboard is precisely where an agency would be standing. */
        if (Security::isHandoffMode()) {
            return new \WP_REST_Response([
                'error' => 'handoff_active',
                'code'  => \WPOS\Core\LegacyProtocol::ERR_HANDOFF_ACTIVE,
            ], 409);
        }

        $blocked = self::wooGeneratorBlocked();
        if (is_wp_error($blocked)) {
            return new \WP_REST_Response([
                'error' => $blocked->get_error_message(),
                'code'  => $blocked->get_error_code(),
            ], 400);
        }

        $minted = self::mintWooKeyPair();
        if (is_wp_error($minted)) {
            return new \WP_REST_Response([
                'error' => $minted->get_error_message(),
                'code'  => $minted->get_error_code(),
            ], 500);
        }

        // The sidebar's cached integration status is now stale.
        Api::clearLicenseInfoCache();

        Security::logEvent('connector_connected', [
            'connector' => 'woo',
            'method'    => 'dashboard_one_click',
        ]);

        /* No forceMcpResync() here, unlike the local path. The backend is the
           caller: it is about to store these credentials itself and rewrite
           the workspace, so resyncing from this end would push the same pair
           back up the chain the response is already travelling down. */
        return new \WP_REST_Response([
            'connected'       => true,
            'consumer_key'    => $minted['consumer_key'],
            'consumer_secret' => $minted['consumer_secret'],
            'site_url'        => home_url(),
        ]);
    }

    public static function connectWoo(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        if (Security::isHandoffMode()) {
            return new \WP_Error(
                \WPOS\Core\LegacyProtocol::ERR_HANDOFF_ACTIVE,
                __('Settings cannot be changed while handoff mode is active.', 'ai-agent-for-wpos'),
                ['status' => 409]
            );
        }

        // WooCommerce must be active so its helpers (wc_rand_hash, wc_api_hash)
        // and the wc_api_keys table both exist.
        if (!class_exists('WooCommerce') || !function_exists('wc_rand_hash') || !function_exists('wc_api_hash')) {
            return new \WP_Error(
                \WPOS\Core\LegacyProtocol::ERR_WOO_INACTIVE,
                __('WooCommerce is not installed or activated on this site.', 'ai-agent-for-wpos'),
                ['status' => 400]
            );
        }

        // restPermissionCallback already enforces manage_options; we additionally
        // require manage_woocommerce because that's the cap WC's own REST key UI
        // checks before letting an admin generate keys.
        if (!current_user_can('manage_woocommerce')) {
            return new \WP_Error(
                'wpos_woo_cap_missing',
                __('You need the manage_woocommerce capability to connect WooCommerce.', 'ai-agent-for-wpos'),
                ['status' => 403]
            );
        }

        $minted = self::mintWooKeyPair(get_current_user_id());
        if (is_wp_error($minted)) {
            return $minted;
        }
        $consumerKey    = $minted['consumer_key'];
        $consumerSecret = $minted['consumer_secret'];

        // Validate against /wc/v3/system_status — HTTPS only, via Basic auth
        // header. We intentionally do NOT fall back to query-string auth on
        // HTTP sites because that would leak the freshly minted secret into
        // web server access logs / reverse proxy logs / any path-level
        // monitoring. On HTTP we skip validation and surface a warning; the
        // credential is still saved and the chat agent will exercise it on
        // first use.
        $siteUrl           = rtrim(home_url(), '/');
        $isHttps           = strpos($siteUrl, 'https://') === 0;
        $validated         = false;
        $storeUrl          = null;
        $storeName         = null;
        $validationMessage = null;

        /* Why this is separate from $validated: there are two different reasons
           the flag comes back false, and they mean opposite things to the user.
           'failed' — we asked Woo and Woo said no; the credential is suspect.
           'skipped' — we never asked, because the site is HTTP and sending the
           freshly minted secret over plaintext (or in a query string, into
           every access log on the path) is a worse outcome than not checking.
           The credential is fine; it is simply unproven.

           Collapsed into one boolean, a perfectly good connection on a local
           or staging HTTP site is indistinguishable from a rejected one, and
           the caller has nothing to branch on but the wording of a translated
           string. */
        $validationState = 'failed';

        if (!$isHttps) {
            $validationState   = 'skipped';
            $validationMessage = __(
                'Skipped automatic validation: site is not HTTPS. Credentials saved; first chat call will exercise them.',
                'ai-agent-for-wpos'
            );
        } else {
            $testUrl = $siteUrl . '/wp-json/wc/v3/system_status';
            $args    = [
                'timeout'   => 15,
                'sslverify' => true,
                'headers'   => [
                    'Authorization' => 'Basic ' . base64_encode($consumerKey . ':' . $consumerSecret),
                ],
            ];
            $resp = wp_remote_get($testUrl, $args);

            if (is_wp_error($resp)) {
                $validationMessage = $resp->get_error_message();
            } else {
                $code = wp_remote_retrieve_response_code($resp);
                if ($code === 200) {
                    $data      = json_decode(wp_remote_retrieve_body($resp), true);
                    $storeUrl  = is_array($data) && isset($data['environment']['site_url'])
                        ? $data['environment']['site_url']
                        : home_url();
                    $storeName = is_array($data) && isset($data['settings']['title'])
                        ? $data['settings']['title']
                        : null;
                    $validated       = true;
                    $validationState = 'ok';
                } else {
                    /* translators: %d: HTTP status code. */
                    $validationMessage = sprintf(__('WooCommerce returned HTTP %d during validation.', 'ai-agent-for-wpos'), $code);
                }
            }
        }

        // Bust integration-status sidebar cache so the Connectors tab flips to
        // "Running" on the next snapshot fetch.
        Api::clearLicenseInfoCache();

        // Push fresh creds to backend so the woocommerce-mcp server picks them
        // up on next chat session without waiting for a page reload.
        Api::forceMcpResync();

        Security::logEvent('connector_connected', [
            'connector'  => 'woo',
            'method'     => 'one_click',
            'validated'  => $validated,
            'validation' => $validationState,
        ]);

        $meta = [];
        if ($storeUrl)          { $meta['store_url']  = $storeUrl; }
        if ($storeName)         { $meta['store_name'] = $storeName; }
        if ($validationMessage) { $meta['message']    = $validationMessage; }
        $meta['validation'] = $validationState;

        return new \WP_REST_Response([
            'connected' => true,
            'validated' => $validated,
            'meta'      => empty($meta) ? null : $meta,
        ]);
    }

    /**
     * POST /wpcursor/v1/settings/connectors/woo/disconnect
     *
     * Deletes the plugin-owned wc_api_keys row(s) for the current user, clears
     * the wpos_woo_consumer_* options, NULLs the backend's encrypted column
     * via /api/license/clear-mcp-credential, and forces an MCP resync.
     *
     * Scoped strictly to rows with description = WOO_KEY_DESCRIPTION owned by
     * the current admin — we never touch keys created outside the plugin.
     */
    public static function disconnectWoo(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        if (Security::isHandoffMode()) {
            return new \WP_Error(
                \WPOS\Core\LegacyProtocol::ERR_HANDOFF_ACTIVE,
                __('Settings cannot be changed while handoff mode is active.', 'ai-agent-for-wpos'),
                ['status' => 409]
            );
        }

        // Delete the WC row(s) we own. If WooCommerce was deactivated since
        // /connect ran, the wc_api_keys table may still exist (WC doesn't
        // drop tables on deactivate), so we attempt the delete unconditionally
        // and just count what came back.
        global $wpdb;
        $table     = $wpdb->prefix . 'woocommerce_api_keys';
        $removed   = 0;
        $tableLike = $wpdb->esc_like($table);
        $exists    = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $tableLike));

        // Site-wide predicate (no user_id filter): the site has ONE active
        // credential pair in options, so the WC table should also have at
        // most one plugin-owned row. If a previous admin connected
        // and a different admin disconnects, we still want their row gone
        // — the description marker is the source of truth for ownership.
        if ($exists === $table) {
            foreach ([self::WOO_KEY_DESCRIPTION, self::LEGACY_WOO_KEY_DESCRIPTION] as $description) {
                $deleted = $wpdb->delete($table, ['description' => $description], ['%s']);
                if ($deleted !== false) {
                    $removed += (int) $deleted;
                }
            }
        }

        // Clear local options + busts caches.
        delete_option('wpos_woo_consumer_key');
        delete_option('wpos_woo_consumer_secret');
        Api::clearLicenseInfoCache();

        // Backend cleanup — mirrors the DELETE /settings/secrets/woo path.
        $backendWarning = null;
        $licenseKey     = Security::getLicenseKey();
        $siteId         = get_option('wpos_site_id', '');

        if (!empty($licenseKey) && !empty($siteId)) {
            $apiUrl = Settings::getApiUrl();
            if (!empty($apiUrl)) {
                $resp = wp_remote_post(rtrim($apiUrl, '/') . '/api/license/clear-mcp-credential', [
                    'timeout'   => 10,
                    'headers'   => [
                        'Content-Type' => 'application/json',
                        'Accept'       => 'application/json',
                    ],
                    'body'      => wp_json_encode([
                        'licenseKey' => $licenseKey,
                        'siteUrl'    => home_url(),
                        'siteId'     => $siteId,
                        'key'        => 'woo',
                    ]),
                    'sslverify' => true,
                ]);
                if (is_wp_error($resp)) {
                    $backendWarning = 'backend_unreachable';
                } else {
                    $code = wp_remote_retrieve_response_code($resp);
                    if ($code !== 200) {
                        $backendWarning = 'backend_error_' . $code;
                    }
                }
            } else {
                $backendWarning = 'backend_url_missing';
            }
        }

        Api::forceMcpResync();

        Security::logEvent('connector_disconnected', [
            'connector'    => 'woo',
            'method'       => 'one_click',
            'rows_removed' => $removed,
        ]);

        $response = [
            'disconnected' => true,
            'rows_removed' => $removed,
        ];
        if ($backendWarning !== null) {
            $response['warning'] = $backendWarning;
        }

        return new \WP_REST_Response($response);
    }

    /**
     * DELETE /wpcursor/v1/settings/secrets/{key}
     *
     * Clears an encrypted credential locally AND on backend. Per the contract:
     *   1. delete_option(local) for the relevant WP option(s)
     *   2. POST backend /api/license/clear-mcp-credential to NULL the matching
     *      registered_sites column. Without this, storeMcpCredentials only
     *      writes when a non-empty value is passed, so the encrypted column
     *      persists indefinitely after we clear locally (B4 from the audit).
     *   3. Api::forceMcpResync() to rewrite workspace .mcp.json — drops the
     *      figma-context / woocommerce server from the user's environment
     *      without waiting for next chat-page load (B5).
     *   4. Bust the licence-info cache, for every user, so the
     *      integration-status sidebar reflects the change immediately (B6).
     *
     * Backend reachability failure is non-fatal — local state wins, response
     * carries `warning: backend_unreachable`. The next forceMcpResync will
     * reconcile when backend is back.
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    /**
     * Refuse unless the live grant says otherwise, in the handlers that cannot
     * use a permission_callback.
     *
     * Three of the gates below sit MID-HANDLER rather than on the route,
     * because what they guard depends on a parameter the callback never sees:
     * `/settings/secrets/{key}` means "disconnect this site" for one value of
     * {key} and "rotate a connector credential" for the others, and PATCH
     * /settings only touches the workspace when `api_url` is in the body. A
     * route-level callback would have to refuse all of them or none.
     *
     * Same three-state contract as Security::grantGate: allowed passes, denied
     * is a 403 naming who can lift it, and unreachable is a 503 that says we
     * could not ask - never a pass. Returns null when allowed, so callers read
     * `if ($deny = self::denyUnless(...)) return $deny;`.
     */
    private static function denyUnless(string $flag, string $message) {
        $state = Security::memberGrantState($flag);
        if ($state === Security::GRANT_ALLOWED) {
            return null;
        }
        if ($state === Security::GRANT_UNREACHABLE) {
            return new \WP_Error(
                'wpos_permission_unavailable',
                __('WPOS could not be reached to check your permissions, so this action was not allowed. Try again in a moment.', 'ai-agent-for-wpos'),
                ['status' => 503]
            );
        }
        return new \WP_Error('wpos_forbidden', $message, ['status' => 403]);
    }

    public static function deleteSecret(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        /* WHICH SECRET DECIDES WHICH GRANT.
         *
         * `license` is not a credential rotation, it is a DISCONNECTION: it
         * clears the key and deregisters the site from the workspace, which is
         * `sites.remove` / `sites.deactivate` in the dashboard's language and
         * owner-only by default there. Every other key here is a stored
         * connector credential, which is `siteCredentials.manage` - owner-only
         * as a capability, because a delegated role that can rewrite a site's
         * login can lock the owner out of a client they are paying for.
         *
         * Read before the handoff check below on purpose: somebody who may not
         * do this at all should be told that, not told the site is busy. */
        $secretKey = (string) $request->get_param('key');
        if ($secretKey === 'license') {
            $deny = self::denyUnless(
                'canRemoveSites',
                __('Your workspace owner has not given you permission to remove this site from the workspace.', 'ai-agent-for-wpos')
            );
        } else {
            $deny = self::denyUnless(
                'canManageSiteCredentials',
                __('Only the workspace owner can change this site\'s stored credentials.', 'ai-agent-for-wpos')
            );
        }
        if ($deny) {
            return $deny;
        }

        if (Security::isHandoffMode()) {
            return new \WP_Error(
                \WPOS\Core\LegacyProtocol::ERR_HANDOFF_ACTIVE,
                __('Settings cannot be changed while handoff mode is active.', 'ai-agent-for-wpos'),
                ['status' => 409]
            );
        }

        $key = $request->get_param('key');

        // Map plugin keys → (local options to delete, backend key to clear).
        // The backend `key` enum is { figma, woo, google, jotform, stitch,
        // license, mcp }; both halves of woo collapse to a single 'woo' for
        // the backend call.
        $cleanupMap = [
            'license'    => ['options' => ['wpos_license_key'],            'backend' => 'license'],
            'figma'      => ['options' => ['wpos_figma_api_key'],          'backend' => 'figma'],
            'woo_key'    => ['options' => ['wpos_woo_consumer_key'],       'backend' => 'woo'],
            'woo_secret' => ['options' => ['wpos_woo_consumer_secret'],    'backend' => 'woo'],
            'woo'        => ['options' => ['wpos_woo_consumer_key', 'wpos_woo_consumer_secret'], 'backend' => 'woo'],
            'stitch'     => ['options' => ['wpos_stitch_api_key'],         'backend' => 'stitch'],
            'figma_official' => ['options' => ['wpos_figma_official_api_key'], 'backend' => 'figma_official'],
            'monday'     => ['options' => ['wpos_monday_api_key'],         'backend' => 'monday'],
            'shutterstock' => ['options' => ['wpos_shutterstock_api_key'], 'backend' => 'shutterstock'],
        ];

        if (!isset($cleanupMap[$key])) {
            return new \WP_Error(
                'wpos_unknown_secret_key',
                __('Unknown secret key.', 'ai-agent-for-wpos'),
                ['status' => 400]
            );
        }

        $plan = $cleanupMap[$key];
        $licenseKey = Security::getLicenseKey();
        $siteId     = get_option('wpos_site_id', '');

        // ──────────────────────────────────────────────────────────────────
        // License clear is special — it also deregisters the site.
        //
        // This used to be local-only (§1 of the resolved design decisions:
        // "site stays registered server-side, re-enter the key to reconnect"),
        // which left a site listed on the dashboard long after it had been
        // disconnected from the plugin — a row you could still hand over,
        // still be billed a seat for, and could only get rid of by removing it
        // from the dashboard as well. Clearing the key here now means the same
        // thing it means from the plugin's deactivation hook: this site is no
        // longer using the licence.
        //
        // The dashboard does NOT drop the row for it. WPOS records the reason
        // as 'plugin' and keeps listing the site, badged "Deactivated", with
        // its site licence key on hand — the site still holds its chats,
        // connectors and settings, and pasting that key back into this field
        // reconnects all of it. Only removing the site in the dashboard takes
        // it off the list. It stops counting against the plan's site limit
        // either way, which is what the seat complaint above was about.
        //
        // Order matters: the backend authenticates the call with the very
        // token clearLicenseState() is about to delete, so the deregistration
        // has to go out first. It is not allowed to fail the request, though —
        // an unreachable backend must never strand a user with a licence key
        // they cannot clear, so the local wipe happens either way and the
        // response says which half went through.
        // ──────────────────────────────────────────────────────────────────
        if ($key === 'license') {
            $deregistered = self::deregisterSiteFromDashboard();

            self::clearLicenseState('manual_disconnect');
            Security::logEvent('connector_disconnected', [
                'connector'    => 'license',
                'deregistered' => $deregistered,
            ]);

            $payload = [
                'deleted' => true,
                'key'     => 'license',
                'message' => __(
                    'Licence cleared. This site now shows as Deactivated in your WPOS dashboard — nothing was deleted. Paste its site licence key here to reconnect it with its chats, connectors and settings.',
                    'ai-agent-for-wpos'
                ),
            ];
            if (!$deregistered) {
                $payload['warning'] = 'backend_unreachable';
                $payload['message'] = __(
                    'Licence cleared on this site. We could not reach WPOS, so your dashboard may still show it as connected until its next check.',
                    'ai-agent-for-wpos'
                );
            }

            return new \WP_REST_Response($payload);
        }

        // ──────────────────────────────────────────────────────────────────
        // Non-license keys: clear local options, then propagate to backend.
        // ──────────────────────────────────────────────────────────────────
        foreach ($plan['options'] as $option) {
            delete_option($option);
        }

        // Bust the integration-status sidebar cache.
        Api::clearLicenseInfoCache();
        if ($key === 'figma_official') {
            delete_transient('wpos_int_status_figma_official');
        }

        // Push to backend so the encrypted column gets NULL'd. Without this,
        // backend keeps spawning the figma-context/woocommerce MCP server
        // even after the plugin clears its local secret.
        $backendCleared = false;
        $backendWarning = null;

        if (!empty($licenseKey) && !empty($siteId)) {
            $apiUrl = Settings::getApiUrl();
            if (!empty($apiUrl)) {
                $resp = wp_remote_post(rtrim($apiUrl, '/') . '/api/license/clear-mcp-credential', [
                    'timeout'   => 10,
                    'headers'   => [
                        'Content-Type' => 'application/json',
                        'Accept'       => 'application/json',
                    ],
                    'body'      => wp_json_encode([
                        'licenseKey' => $licenseKey,
                        'siteUrl'    => home_url(),
                        'siteId'     => $siteId,
                        'key'        => $plan['backend'],
                    ]),
                    'sslverify' => true,
                ]);

                if (is_wp_error($resp)) {
                    $backendWarning = 'backend_unreachable';
                    Security::logEvent('connector_disconnected_backend_failed', [
                        'connector' => $key,
                        'reason'    => $resp->get_error_message(),
                    ]);
                } else {
                    $code = wp_remote_retrieve_response_code($resp);
                    if ($code === 200) {
                        $backendCleared = true;
                    } else {
                        $backendWarning = 'backend_error_' . $code;
                        Security::logEvent('connector_disconnected_backend_failed', [
                            'connector' => $key,
                            'reason'    => "http_$code",
                        ]);
                    }
                }
            } else {
                $backendWarning = 'backend_url_missing';
            }
        } else {
            // No license/siteId means nothing to clear server-side anyway.
            $backendCleared = true;
        }

        // Force resync — rewrites workspace .mcp.json so the corresponding MCP
        // server stops being spawned for the next chat session. Safe even if
        // backend already has the column NULL'd; resync is idempotent.
        Api::forceMcpResync();

        Security::logEvent('connector_disconnected', ['connector' => $plan['backend']]);

        $response = [
            'deleted' => true,
            'key'     => $key,
        ];
        if ($backendWarning !== null) {
            $response['warning'] = $backendWarning;
            $response['message'] = __('Local credentials cleared. Backend cleanup will retry on next resync.', 'ai-agent-for-wpos');
        }

        return new \WP_REST_Response($response);
    }

    /**
     * POST /wpcursor/v1/settings/validate/{key}
     *
     * Test a credential WITHOUT saving. Body shape:
     *   { "value": "<credential>" }                       // license/figma
     *   { "value": { "consumer_key": "ck_...",
     *               "consumer_secret": "cs_..." } }       // woo
     * If `value` is omitted, validates the currently stored credential
     * (allows the React UI's "Test connection" button to work without
     * re-typing).
     *
     * The HTTP response is 200 on a SUCCESSFUL CALL (regardless of credential
     * validity). The `valid` field in the body says whether the credential
     * itself passed. 502 only when the upstream service is unreachable.
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public static function validateSecret(\WP_REST_Request $request) {
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        $key = $request->get_param('key');

        $body = $request->get_json_params();
        if (!is_array($body)) {
            $body = $request->get_body_params();
        }
        if (!is_array($body)) {
            $body = [];
        }

        switch ($key) {
            case 'license':
                // Same reasoning as setSecret() above: trim() alone leaves a
                // line-wrapped or lowercased paste unrecognised here even
                // though it would connect through onboarding.
                $value = isset($body['value']) ? Security::normalizePastedKey((string) $body['value']) : Security::getLicenseKey();
                return self::validateLicenseValue($value);
            case 'figma':
                $value = isset($body['value']) ? trim((string) $body['value']) : Security::getFigmaApiKey();
                return self::validateFigmaValue($value);
            case 'stitch':
                $value = isset($body['value']) ? trim((string) $body['value']) : Security::getStitchApiKey();
                return self::validateStitchValue($value);
            case 'figma_official':
                // Same credential type as Figma (a Figma PAT), so reuse the
                // Figma /v1/me validator.
                $value = isset($body['value']) ? trim((string) $body['value']) : Security::getFigmaOfficialApiKey();
                return self::validateFigmaValue($value);
            case 'woo':
                $consumerKey    = '';
                $consumerSecret = '';
                if (isset($body['value']) && is_array($body['value'])) {
                    $consumerKey    = isset($body['value']['consumer_key'])    ? trim((string) $body['value']['consumer_key'])    : '';
                    $consumerSecret = isset($body['value']['consumer_secret']) ? trim((string) $body['value']['consumer_secret']) : '';
                }
                if ($consumerKey === '')    $consumerKey    = Security::getWooConsumerKey();
                if ($consumerSecret === '') $consumerSecret = Security::getWooConsumerSecret();
                return self::validateWooValue($consumerKey, $consumerSecret);
        }

        return new \WP_Error(
            'wpos_unknown_validate_key',
            __('Unknown validate key.', 'ai-agent-for-wpos'),
            ['status' => 400]
        );
    }

    /**
     * Validate a license key against backend /api/license/validate.
     * Does NOT save anything. Pure read-only check.
     */
    private static function validateLicenseValue(string $value) {
        if ($value === '') {
            return new \WP_REST_Response([
                'valid'   => false,
                'message' => __('No license key configured.', 'ai-agent-for-wpos'),
                'meta'    => null,
            ]);
        }
        if (!Security::validateLicenseFormat($value)) {
            return new \WP_REST_Response([
                'valid'   => false,
                'message' => __('License key format is invalid.', 'ai-agent-for-wpos'),
                'meta'    => null,
            ]);
        }

        $apiUrl = Settings::getApiUrl();
        if (empty($apiUrl)) {
            return new \WP_Error(
                'wpos_backend_unreachable',
                __('Backend API URL not configured.', 'ai-agent-for-wpos'),
                ['status' => 502]
            );
        }

        $response = wp_remote_post(rtrim($apiUrl, '/') . '/api/license/validate', [
            'timeout' => 15,
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept'       => 'application/json',
            ],
            /* DELIBERATELY {licenseKey, siteUrl} AND NOTHING ELSE.
             *
             * Narrower than the activation call beside it, and the narrowness
             * is the guarantee: this is a read-only "does the key still work"
             * check that saves nothing, so it sends nothing the backend could
             * read as a request to register or mutate this site.
             *
             * `wpUserId` was added here while the other outbound calls were
             * being taught to name the person at the keyboard, and it did not
             * belong. The reason given at the time - "so the member affordances
             * in the answer describe whoever is validating" - is not true of
             * this call: its response is {valid, message, meta:{plan,
             * plan_name, credits}} and carries no `member` block at all, and
             * permissions are no longer read from a validate response by
             * anything. They are resolved live from /member-permissions.
             *
             * The one thing it did affect was the credits figure in `meta`,
             * which the panel uses to repaint the balance. That self-corrects:
             * handleValidateStored refreshes the settings snapshot on the very
             * next line, and THAT read (/license-info) does send wpUserId - so
             * a member still lands on their own balance, from the path that
             * owns it. */
            'body'     => wp_json_encode([
                'licenseKey' => $value,
                'siteUrl'    => home_url(),
            ]),
            'sslverify' => true,
        ]);

        if (is_wp_error($response)) {
            return new \WP_Error(
                'wpos_backend_unreachable',
                $response->get_error_message(),
                ['status' => 502]
            );
        }

        $code = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);
        $isValid = ($code === 200) && !empty($body['valid']);

        if (!$isValid) {
            $reason = $body['reason'] ?? ($code === 403 ? 'domain_locked' : 'invalid_key');
            Security::logEvent('license_validation_failed', ['reason' => $reason]);
        }

        return new \WP_REST_Response([
            'valid'   => $isValid,
            'message' => $isValid
                ? __('License is valid.', 'ai-agent-for-wpos')
                : ($body['message'] ?? __('License validation failed.', 'ai-agent-for-wpos')),
            'meta'    => $isValid ? [
                'plan'      => $body['plan']      ?? null,
                'plan_name' => $body['planName']  ?? null,
                'credits'   => $body['credits']   ?? null,
            ] : null,
        ]);
    }

    /**
     * Validate a Figma PAT against /v1/me. No save.
     */
    private static function validateFigmaValue(string $value) {
        if ($value === '') {
            return new \WP_REST_Response([
                'valid'   => false,
                'message' => __('No Figma token configured.', 'ai-agent-for-wpos'),
                'meta'    => null,
            ]);
        }

        $resp = wp_remote_get('https://api.figma.com/v1/me', [
            'timeout' => 15,
            'headers' => ['X-Figma-Token' => $value],
        ]);

        if (is_wp_error($resp)) {
            return new \WP_Error(
                'wpos_figma_unreachable',
                __('Could not reach Figma. Check your network and try again.', 'ai-agent-for-wpos'),
                ['status' => 502]
            );
        }

        $code = wp_remote_retrieve_response_code($resp);
        if ($code === 401 || $code === 403) {
            Security::logEvent('connector_validation_failed', [
                'connector' => 'figma',
                'reason'    => 'invalid_token',
            ]);
            return new \WP_REST_Response([
                'valid'   => false,
                'message' => __('Invalid Figma token.', 'ai-agent-for-wpos'),
                'meta'    => null,
            ]);
        }
        if ($code !== 200) {
            return new \WP_REST_Response([
                'valid'   => false,
                /* translators: %d: HTTP status code. */
                'message' => sprintf(__('Figma returned HTTP %d.', 'ai-agent-for-wpos'), $code),
                'meta'    => null,
            ]);
        }

        $data = json_decode(wp_remote_retrieve_body($resp), true);
        $userEmail = is_array($data) ? ($data['email'] ?? null) : null;

        return new \WP_REST_Response([
            'valid'   => true,
            'message' => $userEmail
                /* translators: %s: account email address. */
                ? sprintf(__('Connected as %s.', 'ai-agent-for-wpos'), $userEmail)
                : __('Figma token is valid.', 'ai-agent-for-wpos'),
            'meta'    => $userEmail ? ['user_email' => $userEmail] : null,
        ]);
    }

    /**
     * Probe Google's official Stitch MCP endpoint with a read-only
     * `list_projects` tool call under the given API key.
     *
     * `initialize` and `tools/list` succeed WITHOUT credentials on this
     * server, so only a real tools/call proves the key is accepted.
     *
     * @param string $value Stitch API key.
     * @return array|\WP_Error wp_remote_post result.
     */
    private static function probeStitchEndpoint(string $value) {
        return wp_remote_post('https://stitch.googleapis.com/mcp', [
            'timeout' => 15,
            'headers' => [
                'Content-Type'   => 'application/json',
                'Accept'         => 'application/json, text/event-stream',
                'X-Goog-Api-Key' => $value,
            ],
            'body' => wp_json_encode([
                'jsonrpc' => '2.0',
                'id'      => 1,
                'method'  => 'tools/call',
                'params'  => [
                    'name'      => 'list_projects',
                    'arguments' => new \stdClass(),
                ],
            ]),
        ]);
    }

    /**
     * True when a 2xx Stitch MCP response body carries a JSON-RPC tool error
     * (`result.isError`), e.g. an auth failure the server chose not to map to
     * an HTTP status.
     *
     * @param array $resp wp_remote_post result (non-WP_Error).
     * @return bool
     */
    private static function stitchBodyIsError(array $resp): bool {
        $data = json_decode(wp_remote_retrieve_body($resp), true);
        if (!is_array($data)) {
            return false;
        }
        if (isset($data['error'])) {
            return true;
        }
        return !empty($data['result']['isError']);
    }

    /**
     * Validate a Stitch API key by probing Google's official MCP endpoint
     * with a read-only `list_projects` tool call. No save.
     */
    private static function validateStitchValue(string $value) {
        if ($value === '') {
            return new \WP_REST_Response([
                'valid'   => false,
                'message' => __('No Stitch API key configured.', 'ai-agent-for-wpos'),
                'meta'    => null,
            ]);
        }

        $resp = self::probeStitchEndpoint($value);

        if (is_wp_error($resp)) {
            return new \WP_Error(
                'wpos_stitch_unreachable',
                __('Could not reach Stitch. Check your network and try again.', 'ai-agent-for-wpos'),
                ['status' => 502]
            );
        }

        $code = wp_remote_retrieve_response_code($resp);
        if ($code === 401 || $code === 403) {
            Security::logEvent('connector_validation_failed', [
                'connector' => 'stitch',
                'reason'    => 'invalid_key',
            ]);
            return new \WP_REST_Response([
                'valid'   => false,
                'message' => __('Invalid Stitch API key.', 'ai-agent-for-wpos'),
                'meta'    => null,
            ]);
        }
        if ($code < 200 || $code >= 300) {
            return new \WP_REST_Response([
                'valid'   => false,
                /* translators: %d: HTTP status code. */
                'message' => sprintf(__('Stitch returned HTTP %d.', 'ai-agent-for-wpos'), $code),
                'meta'    => null,
            ]);
        }
        if (self::stitchBodyIsError($resp)) {
            return new \WP_REST_Response([
                'valid'   => false,
                'message' => __('Stitch rejected the API key.', 'ai-agent-for-wpos'),
                'meta'    => null,
            ]);
        }

        return new \WP_REST_Response([
            'valid'   => true,
            'message' => __('Stitch API key is valid.', 'ai-agent-for-wpos'),
            'meta'    => null,
        ]);
    }

    /**
     * Validate a Woo key/secret pair against /wc/v3/system_status. No save.
     */
    private static function validateWooValue(string $consumerKey, string $consumerSecret) {
        if ($consumerKey === '' || $consumerSecret === '') {
            return new \WP_REST_Response([
                'valid'   => false,
                'message' => __('Both Woo consumer key and secret are required.', 'ai-agent-for-wpos'),
                'meta'    => null,
            ]);
        }

        if (!class_exists('WooCommerce')) {
            return new \WP_REST_Response([
                'valid'   => false,
                'message' => __('WooCommerce is not active on this site.', 'ai-agent-for-wpos'),
                'meta'    => null,
            ]);
        }

        $siteUrl = rtrim(home_url(), '/');
        $testUrl = $siteUrl . '/wp-json/wc/v3/system_status';
        $isHttps = strpos($siteUrl, 'https://') === 0;

        $args = ['timeout' => 15, 'sslverify' => true, 'headers' => []];
        if ($isHttps) {
            $args['headers']['Authorization'] = 'Basic ' . base64_encode($consumerKey . ':' . $consumerSecret);
        } else {
            $testUrl = add_query_arg([
                'consumer_key'    => $consumerKey,
                'consumer_secret' => $consumerSecret,
            ], $testUrl);
        }

        $resp = wp_remote_get($testUrl, $args);
        if (is_wp_error($resp)) {
            return new \WP_Error(
                'wpos_woo_unreachable',
                $resp->get_error_message(),
                ['status' => 502]
            );
        }

        $code = wp_remote_retrieve_response_code($resp);
        if ($code === 401 || $code === 403) {
            Security::logEvent('connector_validation_failed', [
                'connector' => 'woo',
                'reason'    => 'invalid_token',
            ]);
            return new \WP_REST_Response([
                'valid'   => false,
                'message' => __('WooCommerce rejected the credentials. Verify Read/Write permissions.', 'ai-agent-for-wpos'),
                'meta'    => null,
            ]);
        }
        if ($code !== 200) {
            return new \WP_REST_Response([
                'valid'   => false,
                /* translators: %d: HTTP status code. */
                'message' => sprintf(__('WooCommerce returned HTTP %d.', 'ai-agent-for-wpos'), $code),
                'meta'    => null,
            ]);
        }

        $data = json_decode(wp_remote_retrieve_body($resp), true);
        $storeUrl = is_array($data) && isset($data['environment']['site_url'])
            ? $data['environment']['site_url']
            : home_url();

        return new \WP_REST_Response([
            'valid'   => true,
            'message' => __('WooCommerce credentials are valid.', 'ai-agent-for-wpos'),
            'meta'    => ['store_url' => $storeUrl],
        ]);
    }

    /**
     * Sanitize a handoff logo URL.
     *
     * Rendered into admin chrome via esc_url(), but we also clamp the scheme
     * here so a stored value can never be a javascript:/data: payload waiting
     * on a future consumer that forgets to escape.
     *
     * @param mixed $value
     */
    public static function sanitizeHandoffLogoUrl($value): string {
        $url = esc_url_raw(trim((string) $value), ['http', 'https']);
        return is_string($url) ? $url : '';
    }

    /**
     * Sanitize a handoff primary colour.
     *
     * Strict #RGB / #RRGGBB only. This value is interpolated into a CSS custom
     * property (ReactChatPage injects it at :root), so anything looser is a
     * stylesheet-injection vector. Deliberately not sanitize_hex_color() —
     * that lives in the customizer bootstrap and is not guaranteed loaded in a
     * REST request. Returns '' for anything invalid, which callers treat as
     * "no override" rather than as an error.
     *
     * @param mixed $value
     */
    public static function sanitizeHandoffPrimaryColor($value): string {
        $color = trim((string) $value);
        if ($color === '') {
            return '';
        }
        return preg_match('/^#([A-Fa-f0-9]{3}|[A-Fa-f0-9]{6})$/', $color) ? $color : '';
    }

    /**
     * Pick a readable foreground for a partner accent colour.
     *
     * Uses WCAG relative luminance rather than a naive average — plain
     * (r+g+b)/3 calls pure green dark and pure blue light, both wrong. The
     * 0.179 threshold is the standard crossover where white and black text
     * reach equal contrast ratio against the background.
     *
     * Lives here rather than in the view or ReactChatPage because both the
     * handoff screen and the chat send-button paint on top of the accent and
     * must agree; two copies would drift.
     *
     * @param string $hex Already sanitized to #RGB or #RRGGBB.
     * @return string '#ffffff' or '#0f0f0f'
     */
    public static function contrastColorFor(string $hex): string {
        $raw = ltrim($hex, '#');
        if (strlen($raw) === 3) {
            // Expand shorthand: #abc -> #aabbcc
            $raw = $raw[0] . $raw[0] . $raw[1] . $raw[1] . $raw[2] . $raw[2];
        }
        if (strlen($raw) !== 6) {
            return '#0f0f0f';
        }

        $channels = [];
        foreach ([0, 2, 4] as $offset) {
            $value = hexdec(substr($raw, $offset, 2)) / 255;
            // sRGB -> linear
            $channels[] = $value <= 0.03928
                ? $value / 12.92
                : pow(($value + 0.055) / 1.055, 2.4);
        }

        $luminance = (0.2126 * $channels[0]) + (0.7152 * $channels[1]) + (0.0722 * $channels[2]);

        return $luminance > 0.179 ? '#0f0f0f' : '#ffffff';
    }

    /**
     * Build the handoff snapshot used by GET, PATCH, enable, disable.
     *
     * Note the asymmetric default on show_chat: widgets/snippets default to
     * TRUE to match legacy AdminMenu behaviour, but chat defaults to FALSE
     * because hiding the AI surface is the entire point of handoff mode.
     * Defaulting it true would silently un-hide chat on every existing
     * handoff site the moment this ships.
     */
    private static function getHandoffSnapshot(): array {
        return [
            // Raw, not the per-request view: this snapshot answers "is this site
            // handed over", and the Handoff tab is reached precisely BY holding
            // an unlock session. Reporting the effective value would show the
            // unlocked admin an "enable handoff" form for a site already in it.
            'mode'         => Security::isHandoffModeRaw(),
            // True when the caller is only seeing this because they entered the
            // password — the site is still locked for everyone else.
            'unlocked'     => Security::isHandoffUnlocked(),
            'agency_name'  => (string) get_option('wpos_handoff_agency_name', ''),
            'show_widgets' => (bool) get_option('wpos_handoff_show_widgets', true),
            'show_snippets'=> (bool) get_option('wpos_handoff_show_snippets', true),
            'show_chat'    => (bool) get_option('wpos_handoff_show_chat', false),
            'logo_url'     => (string) get_option('wpos_handoff_logo_url', ''),
            'primary_color'=> (string) get_option('wpos_handoff_primary_color', ''),
            'has_password' => !empty(get_option('wpos_handoff_password', '')),
            // Resolved visibility for every gateable right-panel surface, so
            // the Handoff tab can draw a switch per panel without knowing the
            // defaults. Always the full map, even though only overrides are
            // stored — see Security::getHandoffPanels().
            'panels'       => Security::getHandoffPanels(),
            // Masked, never raw: this snapshot is also served to a locked
            // caller (GET /handoff stays open so the lock UI can render), and
            // the recovery address is what the whole reset flow rests on.
            'recovery_email_masked' => Security::maskEmail(Security::handoffRecoveryEmail()),
        ];
    }

    /**
     * GET /wpcursor/v1/handoff — read handoff state.
     *
     * Available even when handoff mode is ON so the React UI can render the
     * unlock screen with the correct agency_name, etc.
     */
    public static function getHandoff(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        $rest = new \WP_REST_Response(self::getHandoffSnapshot(), 200);
        $rest->header('Cache-Control', 'no-store, max-age=0');
        return $rest;
    }

    /**
     * POST /wpcursor/v1/handoff/enable
     *
     * Body:
     *   { "password": "...", "agency_name"?: "...",
     *     "show_widgets"?: bool, "show_snippets"?: bool }
     *
     * 409 if already in handoff. 400 if password missing/short.
     *
     * Side effects ordered carefully so partial failures don't lock admin out:
     *   1. Set password hash
     *   2. Update flags + agency_name
     *   3. Flip wpos_handoff_mode to true LAST
     */
    public static function enableHandoff(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        // Raw: an unlocked admin is still standing on a handed-over site, and
        // re-enabling on top of that would be a no-op that silently discards
        // the flags they just submitted.
        if (Security::isHandoffModeRaw()) {
            return new \WP_Error(
                'wpos_already_handoff',
                __('Handoff mode is already enabled. Disable first.', 'ai-agent-for-wpos'),
                ['status' => 409]
            );
        }

        $body = $request->get_json_params();
        if (!is_array($body)) {
            $body = $request->get_body_params();
        }
        if (!is_array($body)) {
            $body = [];
        }

        $password = isset($body['password']) ? (string) $body['password'] : '';

        /* An agency name is a prerequisite, not a nicety. It is the only thing
           the lock screen can say about who took the site over — without it the
           client meets an unexplained password prompt on their own dashboard
           with no idea who to ask. Checked against the submitted value falling
           back to the stored one, so re-enabling a site that already carries a
           name does not have to resend it.

           Enforced BELOW the password rules rather than here: a caller who sent
           a four-character password and no name has two problems, and "your
           password is too short" is the more specific, more actionable of the
           two to lead with. */
        $agencyName = array_key_exists('agency_name', $body)
            ? sanitize_text_field((string) $body['agency_name'])
            : (string) get_option('wpos_handoff_agency_name', '');

        /* Disabling handoff deliberately keeps the password hash, so a site that
           has been handed off before can be re-enabled with the same password.
           An omitted/blank password therefore means "reuse what is stored" — but
           ONLY when something is actually stored. With no hash on file there
           would be no way to ever disable handoff again, so that case still
           demands a password. */
        $existingHash = (string) get_option('wpos_handoff_password', '');
        $reuseExisting = $password === '' && $existingHash !== '';

        if (!$reuseExisting) {
            if (strlen($password) < 6) {
                return new \WP_Error(
                    'wpos_password_required',
                    __('Password must be at least 6 characters.', 'ai-agent-for-wpos'),
                    ['status' => 400]
                );
            }
            if (strlen($password) > 200) {
                return new \WP_Error(
                    'wpos_password_too_long',
                    __('Password must be 200 characters or fewer.', 'ai-agent-for-wpos'),
                    ['status' => 400]
                );
            }
        }

        if (trim($agencyName) === '') {
            return new \WP_Error(
                'wpos_handoff_agency_required',
                __('Add an agency name before enabling handoff mode — it is what the client sees on the lock screen.', 'ai-agent-for-wpos'),
                ['status' => 400]
            );
        }

        // 1. Hash + store password (skipped when reusing the stored one).
        if (!$reuseExisting) {
            Security::setHandoffPassword($password);
        }

        // 2. Update flags. Default true to match legacy AdminMenu behavior:
        //    show submenus unless explicitly hidden.
        //    $agencyName was resolved above and is guaranteed non-empty, so
        //    writing it unconditionally cannot blank a stored name.
        update_option('wpos_handoff_agency_name', $agencyName);
        self::persistOption(
            'wpos_handoff_show_widgets',
            array_key_exists('show_widgets', $body)
                ? (bool) rest_sanitize_boolean($body['show_widgets'])
                : true
        );
        self::persistOption(
            'wpos_handoff_show_snippets',
            array_key_exists('show_snippets', $body)
                ? (bool) rest_sanitize_boolean($body['show_snippets'])
                : true
        );
        // Defaults false — see getHandoffSnapshot() for why chat differs.
        self::persistOption(
            'wpos_handoff_show_chat',
            array_key_exists('show_chat', $body)
                ? (bool) rest_sanitize_boolean($body['show_chat'])
                : false
        );
        if (array_key_exists('logo_url', $body)) {
            self::persistOption('wpos_handoff_logo_url', self::sanitizeHandoffLogoUrl($body['logo_url']));
        }
        if (array_key_exists('primary_color', $body)) {
            self::persistOption('wpos_handoff_primary_color', self::sanitizeHandoffPrimaryColor($body['primary_color']));
        }

        // 3. Flip mode last.
        self::persistOption('wpos_handoff_mode', true);

        // A fresh handover starts locked for everyone — including this admin,
        // who would otherwise keep an unlock session from the last one and
        // never see the screen they just built for the client.
        Security::revokeHandoffUnlockSessions();

        // Whoever performs the handover is the agency, so their address is
        // where a "forgot password" link has to go — the client must never be
        // able to mail themselves back in. Explicit recovery_email wins, for
        // the case where the operator's WP account isn't the agency's inbox.
        Security::setHandoffRecoveryEmail(
            isset($body['recovery_email'])
                ? (string) $body['recovery_email']
                : (string) wp_get_current_user()->user_email
        );

        Security::logEvent('handoff_enabled', [
            'agency_name_set' => !empty(get_option('wpos_handoff_agency_name', '')),
            'show_widgets'    => (bool) get_option('wpos_handoff_show_widgets', true),
            'show_snippets'   => (bool) get_option('wpos_handoff_show_snippets', true),
            'show_chat'       => (bool) get_option('wpos_handoff_show_chat', false),
            'logo_set'        => !empty(get_option('wpos_handoff_logo_url', '')),
            'trigger'         => 'local',
        ]);

        // Tell the dashboard, or its site menu keeps offering "Enable handoff"
        // for a site that is already handed over.
        Api::reportHandoffStateToDashboard(true);

        return new \WP_REST_Response(self::getHandoffSnapshot());
    }

    /**
     * POST /wpcursor/v1/handoff/disable
     *
     * Body: { "password": "..." } — required ONLY from a locked caller.
     *
     * Available even when handoff mode is ON, because it is one of the two
     * ways out of it. Which one you are determines whether a password is
     * asked for:
     *
     *   - Holding an unlock session → no password. You typed it on the lock
     *     screen already; asking again is a second toll on the same road, and
     *     it is what made this card feel unlike the enable form next to it.
     *   - Otherwise → password required, verified, 401 on mismatch. This is
     *     the case that matters: during handoff the CLIENT is a WordPress
     *     admin too, so `manage_options` alone must never lift the handover.
     *
     * Does NOT delete the password hash on disable (matches legacy behavior;
     * re-enabling reuses the same password).
     */
    public static function disableHandoff(\WP_REST_Request $request) {
        /* The desk agrees with the door. verifyRestRequest defaults to
           manage_options, so leaving it here would let the assigned manager
           past the widened callback and refuse them one line later — the exact
           door/desk split verifyRestRequest's own comment warns about. */
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        $body = $request->get_json_params();
        if (!is_array($body)) {
            $body = $request->get_body_params();
        }
        if (!is_array($body)) {
            $body = [];
        }

        if (!Security::isHandoffUnlocked()) {
            $password = isset($body['password']) ? (string) $body['password'] : '';
            if ($password === '') {
                return new \WP_Error(
                    'wpos_password_required',
                    __('Password is required to disable handoff mode.', 'ai-agent-for-wpos'),
                    ['status' => 400]
                );
            }

            if (!Security::verifyHandoffPassword($password)) {
                // No properties on telemetry — don't leak attempt counts to product
                // analytics. Audit log captures it via logEvent for security review.
                Security::logEvent('handoff_unlock_failed', [
                    'ip' => Security::getClientIp(),
                ]);
                return new \WP_Error(
                    'wpos_invalid_password',
                    __('Incorrect handoff password.', 'ai-agent-for-wpos'),
                    ['status' => 401]
                );
            }
        }

        self::turnHandoffOff('local');

        return new \WP_REST_Response(self::getHandoffSnapshot());
    }

    /**
     * The one password-verified way to switch handoff off: flag off, unlock
     * stamp ended, event logged, dashboard told.
     *
     * Shared by POST /handoff/disable and the lock screen's "Disable Handoff
     * Mode" button (AdminMenu::maybeRedirectSettingsToReact). The lock screen
     * used to inline the first three steps and skip the report — so the
     * dashboard kept `handoffMode: true`, and the very next
     * syncRemoteHandoffState() poll saw remote ON vs local OFF and switched
     * handoff straight back on. Disable behaved exactly like Unlock: one visit
     * in, then the password again on reload.
     *
     * The report is what stops that. If it lands, both ends agree; if it
     * fails, reportHandoffStateToDashboard books the push debt, and the poll
     * refuses to trust remote state until the debt is paid — either way the
     * poll can no longer revert this.
     *
     * Callers MUST have verified the password (or hold an unlock session).
     */
    public static function turnHandoffOff(string $trigger): void {
        update_option('wpos_handoff_mode', false);

        // Handoff is off, so the stamp grants nothing today — but it would
        // pre-unlock the next handover for its remaining TTL if left behind.
        Security::endHandoffUnlockSession();

        Security::logEvent('handoff_disabled', ['trigger' => $trigger]);

        Api::reportHandoffStateToDashboard(true);
    }

    /**
     * POST /wpcursor/v1/handoff/password
     *
     * Body: { "password": "..." } — the NEW password, min 6 / max 200 chars.
     *
     * Sets a fresh handoff password without touching handoff mode. The enable
     * form covers this while handoff is off; this route is what lets an
     * unlocked admin rotate a password mid-handover (leaked, forgotten by the
     * client, or just due for a change) instead of having to disable and
     * re-enable the whole handover to do it.
     *
     * The current password is NOT asked for: a live unlock session already
     * proves it. A locked caller is refused outright — during handoff the
     * client is a WordPress admin too, and letting them rotate the password
     * would lock the agency out of its own site.
     */
    public static function setHandoffPassword(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        if (Security::isHandoffModeRaw() && !Security::isHandoffUnlocked()) {
            return new \WP_Error(
                'wpos_handoff_locked',
                __('Enter the handoff password before changing it.', 'ai-agent-for-wpos'),
                ['status' => 403]
            );
        }

        $body = $request->get_json_params();
        if (!is_array($body)) {
            $body = $request->get_body_params();
        }
        if (!is_array($body)) {
            $body = [];
        }

        $password = isset($body['password']) ? (string) $body['password'] : '';
        if (strlen($password) < 6) {
            return new \WP_Error(
                'wpos_password_required',
                __('Password must be at least 6 characters.', 'ai-agent-for-wpos'),
                ['status' => 400]
            );
        }
        if (strlen($password) > 200) {
            return new \WP_Error(
                'wpos_password_too_long',
                __('Password must be 200 characters or fewer.', 'ai-agent-for-wpos'),
                ['status' => 400]
            );
        }

        Security::setHandoffPassword($password);

        Security::logEvent('handoff_password_changed', ['trigger' => 'local']);

        // First password on a site that had none flips it from "cannot be
        // handed over" to "can" — the dashboard's Enable button depends on
        // hearing about that.
        Api::reportHandoffStateToDashboard(true);

        return new \WP_REST_Response(self::getHandoffSnapshot());
    }

    /**
     * POST /wpcursor/v1/handoff/lock
     *
     * Ends the caller's unlock session, putting them back on the client-facing
     * handoff screen. The counterpart to entering the password: handoff mode
     * itself is untouched, so this is how an agency finishes a work session
     * without disabling the handover.
     *
     * No password required — surrendering access you already hold proves
     * nothing. 409 when handoff mode isn't on at all (nothing to lock).
     */
    public static function lockHandoff(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        if (!Security::isHandoffModeRaw()) {
            return new \WP_Error(
                'wpos_handoff_inactive',
                __('Handoff mode is not active, so there is nothing to lock.', 'ai-agent-for-wpos'),
                ['status' => 409]
            );
        }

        Security::endHandoffUnlockSession();

        Security::logEvent('handoff_relocked', ['trigger' => 'local']);

        return new \WP_REST_Response(self::getHandoffSnapshot());
    }

    /**
     * PATCH /wpcursor/v1/handoff
     *
     * Update flags/agency_name only when handoff mode is OFF. While handoff is
     * active these are frozen — admin must disable first.
     *
     * Body (all optional):
     *   { "agency_name": "...", "show_widgets": bool, "show_snippets": bool,
     *     "show_chat": bool, "logo_url": "https://...", "primary_color": "#rrggbb" }
     */
    public static function patchHandoff(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        /* isHandoffMode(), not Raw: an unlocked admin MAY edit these flags.
           Getting into an unlock session requires the handoff password, so the
           only party who can reach this branch while the handover is live is the
           agency — the same party that set the flags in the first place. Freezing
           them on Raw meant the agency had to lift the whole handover (dropping
           the client to the normal product, then re-enabling) just to correct a
           typo'd agency name or swap a logo.

           A locked caller is still refused. The client is an admin too, so Raw
           alone would have let them retitle the lock screen they're staring at. */
        if (Security::isHandoffMode()) {
            return new \WP_Error(
                'wpos_handoff_locked',
                __('Enter the handoff password before changing these settings.', 'ai-agent-for-wpos'),
                ['status' => 409]
            );
        }

        $body = $request->get_json_params();
        if (!is_array($body)) {
            $body = $request->get_body_params();
        }
        if (!is_array($body)) {
            $body = [];
        }

        if (array_key_exists('agency_name', $body)) {
            update_option('wpos_handoff_agency_name', sanitize_text_field((string) $body['agency_name']));
            // Half of what the dashboard checks before offering "Enable
            // handoff" — setting the name here is often what makes a site
            // eligible, so it must not wait for the next poll.
            Api::reportHandoffStateToDashboard(true);
        }
        if (array_key_exists('show_widgets', $body)) {
            self::persistOption('wpos_handoff_show_widgets', (bool) rest_sanitize_boolean($body['show_widgets']));
        }
        if (array_key_exists('show_snippets', $body)) {
            self::persistOption('wpos_handoff_show_snippets', (bool) rest_sanitize_boolean($body['show_snippets']));
        }
        if (array_key_exists('show_chat', $body)) {
            self::persistOption('wpos_handoff_show_chat', (bool) rest_sanitize_boolean($body['show_chat']));
        }
        if (array_key_exists('logo_url', $body)) {
            self::persistOption('wpos_handoff_logo_url', self::sanitizeHandoffLogoUrl($body['logo_url']));
        }
        if (array_key_exists('primary_color', $body)) {
            self::persistOption('wpos_handoff_primary_color', self::sanitizeHandoffPrimaryColor($body['primary_color']));
        }

        /* Panel switches, merged rather than replaced: the tab saves one toggle
           at a time, so a whole-map write would blank every other decision on
           each flip. Security::patchHandoffPanels drops unknown keys. */
        if (array_key_exists('panels', $body) && is_array($body['panels'])) {
            Security::patchHandoffPanels($body['panels']);
        }

        return new \WP_REST_Response(self::getHandoffSnapshot());
    }

    /**
     * Build a preview-page summary for API responses.
     * Returns null when nothing is set OR when the post no longer exists.
     */
    private static function buildPreviewPageSummary(): ?array {
        $pageId = PageHelper::getPreviewPageId();
        if (!$pageId) {
            return null;
        }

        $post = get_post($pageId);
        if (!$post) {
            // Stale option — referenced post was deleted. Don't auto-clear here
            // (that's a side effect on a GET); just return null and let the
            // client clean up via DELETE if it wants.
            return null;
        }

        return [
            'id'        => (int) $pageId,
            'title'     => get_the_title($pageId),
            'edit_url'  => admin_url('post.php?post=' . $pageId . '&action=elementor'),
            'view_url'  => get_permalink($pageId) ?: '',
        ];
    }

    /** Read the effective native-widget setting without compiling widgets. */
    public static function getNativeWidgets(\WP_REST_Request $request) {
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }
        $rest = new \WP_REST_Response(AtomicSettings::snapshot(Security::isHandoffMode()), 200);
        $rest->header('Cache-Control', 'no-store, max-age=0');
        return $rest;
    }

    /** Site-wide opt-in. No force-disable is exposed to the SPA. */
    public static function putNativeWidgets(\WP_REST_Request $request) {
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }
        if (Security::isHandoffMode()) {
            return new \WP_Error(\WPOS\Core\LegacyProtocol::ERR_HANDOFF_ACTIVE, __('Settings cannot be changed while handoff mode is active.', 'ai-agent-for-wpos'), ['status' => 409]);
        }
        $body = $request->get_json_params();
        if (!is_array($body) || !isset($body['enabled']) || !is_bool($body['enabled'])) {
            return new \WP_Error('wpos_invalid_native_widgets', __('enabled must be a JSON boolean.', 'ai-agent-for-wpos'), ['status' => 400]);
        }
        $result = AtomicSettings::setEnabled($body['enabled']);
        if (is_wp_error($result)) {
            return $result;
        }
        $rest = new \WP_REST_Response($result, 200);
        $rest->header('Cache-Control', 'no-store, max-age=0');
        return $rest;
    }

    /**
     * GET /wpcursor/v1/widget-builder/preview-page
     *
     * Returns the current preview-page summary or null when unset.
     */
    public static function getPreviewPage(\WP_REST_Request $request) {
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        $rest = new \WP_REST_Response(self::buildPreviewPageSummary(), 200);
        $rest->header('Cache-Control', 'no-store, max-age=0');
        return $rest;
    }

    /**
     * PUT /wpcursor/v1/widget-builder/preview-page
     *
     * Body: { "id": <post_id> }
     *
     * PageHelper::setPreviewPageId initializes the page as Elementor if needed.
     * Returns 400 when the page doesn't exist or can't be initialized.
     */
    public static function putPreviewPage(\WP_REST_Request $request) {
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        if (Security::isHandoffMode()) {
            return new \WP_Error(
                \WPOS\Core\LegacyProtocol::ERR_HANDOFF_ACTIVE,
                __('Settings cannot be changed while handoff mode is active.', 'ai-agent-for-wpos'),
                ['status' => 409]
            );
        }

        $body = $request->get_json_params();
        if (!is_array($body)) {
            $body = $request->get_body_params();
        }
        if (!is_array($body)) {
            $body = [];
        }

        $pageId = isset($body['id']) ? absint($body['id']) : 0;
        if ($pageId <= 0) {
            return new \WP_Error(
                'wpos_invalid_page_id',
                __('A positive page id is required.', 'ai-agent-for-wpos'),
                ['status' => 400]
            );
        }

        $ok = PageHelper::setPreviewPageId($pageId);
        if (!$ok) {
            return new \WP_Error(
                'wpos_invalid_page',
                __('Page not found or cannot be initialized as Elementor.', 'ai-agent-for-wpos'),
                ['status' => 400]
            );
        }

        $summary = self::buildPreviewPageSummary();
        Security::logEvent('widget_builder_preview_set', [
            'page_id_present'         => !empty($summary),
            'elementor_initialized'   => PageHelper::isElementorPage($pageId),
        ]);

        return new \WP_REST_Response($summary, 200);
    }

    /**
     * DELETE /wpcursor/v1/widget-builder/preview-page
     *
     * Clears the stored preview-page id. Idempotent — returns deleted:true
     * even if nothing was set.
     */
    public static function deletePreviewPage(\WP_REST_Request $request) {
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        if (Security::isHandoffMode()) {
            return new \WP_Error(
                \WPOS\Core\LegacyProtocol::ERR_HANDOFF_ACTIVE,
                __('Settings cannot be changed while handoff mode is active.', 'ai-agent-for-wpos'),
                ['status' => 409]
            );
        }

        // PageHelper::clearPreviewPageId calls delete_option which returns
        // false when the option didn't exist — not an error for our contract.
        PageHelper::clearPreviewPageId();

        Security::logEvent('widget_builder_preview_cleared');

        return new \WP_REST_Response([
            'deleted' => true,
        ], 200);
    }

    /**
     * GET /wpcursor/v1/widget-builder/elementor-pages
     *
     * Returns the Elementor-built pages on this site for the dropdown source.
     * Degrades gracefully when Elementor isn't active.
     */
    public static function getElementorPages(\WP_REST_Request $request) {
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        $elementorActive = did_action('elementor/loaded') > 0;

        if (!$elementorActive) {
            return new \WP_REST_Response([
                'elementor_active' => false,
                'pages'            => [],
            ], 200);
        }

        // PageHelper::getElementorPages returns [page_id => title].
        $raw = PageHelper::getElementorPages();
        $pages = [];
        if (is_array($raw)) {
            foreach ($raw as $id => $title) {
                $pages[] = [
                    'id'    => (int) $id,
                    'title' => (string) $title,
                ];
            }
        }

        return new \WP_REST_Response([
            'elementor_active' => true,
            'pages'            => $pages,
        ], 200);
    }

    /**
     * GET /wpcursor/v1/integration-status
     *
     * Aggregated status for the React status sidebar. Replaces 5+ legacy
     * AJAX calls (license-info, backend-health, validate-figma, validate-woo,
     * google-status). One server round-trip; expensive parts cached 60s.
     *
     * Response shape per docs/settings-rest-contract.md §1.11:
     *   { license, backend, mcp, figma, woo, google }
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public static function getIntegrationStatus(\WP_REST_Request $request) {
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        $licenseKey = Security::getLicenseKey();
        $siteId     = (string) get_option('wpos_site_id', '');

        // ── License + plan + credits ────────────────────────────────────────
        // Pull from the cached /license-info transient (5 min TTL).
        $licenseStatus = [
            'valid'   => Security::hasValidLicense(),
            'plan'    => null,
            'plan_name' => null,
            'credits' => null,
        ];
        $cachedLicenseInfo = Api::readLicenseInfoCache();
        if (is_array($cachedLicenseInfo)) {
            $licenseStatus['plan']      = $cachedLicenseInfo['plan']     ?? null;
            $licenseStatus['plan_name'] = $cachedLicenseInfo['planName'] ?? null;
            if (isset($cachedLicenseInfo['credits']) && is_array($cachedLicenseInfo['credits'])) {
                $licenseStatus['credits'] = [
                    'balance' => $cachedLicenseInfo['credits']['balance'] ?? null,
                    'used'    => $cachedLicenseInfo['credits']['used']    ?? null,
                ];
            }
        }

        // ── Backend health (60s cache) ───────────────────────────────────────
        $backendCacheKey = 'wpos_int_status_backend';
        $backendStatus = get_transient($backendCacheKey);
        if (!is_array($backendStatus)) {
            $backendStatus = self::probeBackend();
            set_transient($backendCacheKey, $backendStatus, MINUTE_IN_SECONDS);
        }

        // ── MCP sync state (local options, no HTTP) ─────────────────────────
        $mcpKey = Security::getMcpApiKey();
        $mcpStatus = [
            'configured' => !empty($mcpKey) && !empty($siteId),
            'synced_at'  => (int) get_option('wpos_mcp_sync_time', 0),
            'status'     => (string) get_option('wpos_mcp_sync_status', 'never'),
        ];

        // ── Figma + Woo (configured-only; valid is null until tested) ───────
        $figmaStatus = [
            'configured' => !empty(Security::getFigmaApiKey()),
            'valid'      => null,
        ];

        $wooKey    = Security::getWooConsumerKey();
        $wooSecret = Security::getWooConsumerSecret();
        $wooStatus = [
            'configured' => !empty($wooKey) && !empty($wooSecret),
            'valid'      => null,
        ];

        $stitchStatus = [
            'configured' => !empty(Security::getStitchApiKey()),
            'valid'      => null,
        ];

        // Shares the 5-min probe cache with the settings snapshot above, so the
        // two endpoints never disagree about whether the token still works.
        $figmaOfficialCheckStatus = self::figmaOfficialValidity();
        $figmaOfficialStatus = [
            'configured' => !empty(Security::getFigmaOfficialApiKey()),
            'valid'      => $figmaOfficialCheckStatus['valid'],
            'reason'     => $figmaOfficialCheckStatus['reason'],
        ];

        // ── Google Workspace (60s cache, requires backend) ──────────────────
        $googleCacheKey = 'wpos_int_status_google';
        $googleStatus = get_transient($googleCacheKey);
        if (!is_array($googleStatus)) {
            $googleStatus = self::probeGoogle($licenseKey, $siteId);
            set_transient($googleCacheKey, $googleStatus, MINUTE_IN_SECONDS);
        }

        // ── Jotform (60s cache, requires backend) ──────────────────
        $jotformCacheKey = 'wpos_int_status_jotform';
        $jotformStatus = get_transient($jotformCacheKey);
        if (!is_array($jotformStatus)) {
            $jotformStatus = self::probeJotform($licenseKey, $siteId);
            set_transient($jotformCacheKey, $jotformStatus, MINUTE_IN_SECONDS);
        }

        $rest = new \WP_REST_Response([
            'license' => $licenseStatus,
            'backend' => $backendStatus,
            'mcp'     => $mcpStatus,
            'figma'   => $figmaStatus,
            'woo'     => $wooStatus,
            'google'  => $googleStatus,
            'jotform' => $jotformStatus,
            'stitch'  => $stitchStatus,
            'figma_official' => $figmaOfficialStatus,
        ], 200);
        $rest->header('Cache-Control', 'no-store, max-age=0');
        return $rest;
    }

    /**
     * Probe the backend /api/health endpoint.
     * Short timeout (5s) so the sidebar doesn't hang on a slow backend.
     */
    private static function probeBackend(): array {
        $apiUrl = Settings::getApiUrl();
        if (empty($apiUrl)) {
            return [
                'healthy'    => false,
                'latency_ms' => null,
                'uptime'     => null,
                'message'    => 'Backend URL not configured',
            ];
        }

        $start = microtime(true);
        $resp  = wp_remote_get(rtrim($apiUrl, '/') . '/api/health', [
            'timeout'   => 5,
            'sslverify' => true,
            'headers'   => [
                'Accept'             => 'application/json',
                \WPOS\Core\LegacyProtocol::HEADER_SITE    => home_url(),
                \WPOS\Core\LegacyProtocol::HEADER_VERSION => defined('WPOS_VERSION') ? WPOS_VERSION : '',
            ],
        ]);
        $latency = (int) round((microtime(true) - $start) * 1000);

        if (is_wp_error($resp)) {
            return [
                'healthy'    => false,
                'latency_ms' => null,
                'uptime'     => null,
                'message'    => $resp->get_error_message(),
            ];
        }

        $code = wp_remote_retrieve_response_code($resp);
        if ($code !== 200) {
            return [
                'healthy'    => false,
                'latency_ms' => $latency,
                'uptime'     => null,
                'message'    => "Backend returned HTTP $code",
            ];
        }

        $body = json_decode(wp_remote_retrieve_body($resp), true);
        return [
            'healthy'    => is_array($body) && (($body['status'] ?? null) === 'ok'),
            'latency_ms' => $latency,
            'uptime'     => is_array($body) ? ($body['uptime'] ?? null) : null,
        ];
    }

    /**
     * Probe Google Workspace status via backend /api/google/status.
     * Requires a license + siteId; returns disconnected stub otherwise.
     */
    private static function probeGoogle(string $licenseKey, string $siteId): array {
        if ($licenseKey === '' || $siteId === '') {
            return ['connected' => false, 'email' => null];
        }

        $apiUrl = Settings::getApiUrl();
        if (empty($apiUrl)) {
            return ['connected' => false, 'email' => null];
        }

        $url = add_query_arg(
            ['licenseKey' => $licenseKey, 'siteId' => $siteId],
            rtrim($apiUrl, '/') . '/api/google/status'
        );

        $resp = wp_remote_get($url, [
            'timeout'   => 5,
            'sslverify' => true,
            'headers'   => ['Accept' => 'application/json'],
        ]);

        if (is_wp_error($resp) || wp_remote_retrieve_response_code($resp) !== 200) {
            return ['connected' => false, 'email' => null];
        }

        $body = json_decode(wp_remote_retrieve_body($resp), true);
        return [
            'connected' => is_array($body) && !empty($body['connected']),
            'email'     => is_array($body) ? ($body['email'] ?? null) : null,
        ];
    }

    /**
     * Probe Jotform status via backend /api/jotform/status.
     * Mirrors probeGoogle. Returns disconnected stub when license/siteId or
     * backend URL is missing so the snapshot stays well-typed.
     */
    private static function probeJotform(string $licenseKey, string $siteId): array {
        if ($licenseKey === '' || $siteId === '') {
            return ['connected' => false, 'username' => null, 'scopes_granted' => null];
        }

        $apiUrl = Settings::getApiUrl();
        if (empty($apiUrl)) {
            return ['connected' => false, 'username' => null, 'scopes_granted' => null];
        }

        $url = add_query_arg(
            ['licenseKey' => $licenseKey, 'siteId' => $siteId],
            rtrim($apiUrl, '/') . '/api/jotform/status'
        );

        $resp = wp_remote_get($url, [
            'timeout'   => 5,
            'sslverify' => true,
            'headers'   => ['Accept' => 'application/json'],
        ]);

        if (is_wp_error($resp) || wp_remote_retrieve_response_code($resp) !== 200) {
            return ['connected' => false, 'username' => null, 'scopes_granted' => null];
        }

        $body = json_decode(wp_remote_retrieve_body($resp), true);
        return [
            'connected'      => is_array($body) && !empty($body['connected']),
            'username'       => is_array($body) ? ($body['username'] ?? null) : null,
            'scopes_granted' => is_array($body) ? ($body['scopesGranted'] ?? null) : null,
        ];
    }

    /**
     * Probe whether the stored Figma Official token is STILL good.
     *
     * "Configured" only means a token is on disk — it says nothing about
     * whether Figma still honours it. Personal access tokens expire (Figma
     * offers 30/60/90-day and no-expiry options) and can be revoked from
     * figma.com at any time, and neither event touches this site. Without this
     * probe the Connectors panel keeps showing a cheerful green "Connected"
     * while every `mcp__figma-official__*` call 401s.
     *
     * Same endpoint the save-time validation uses (`GET /v1/me` with
     * `X-Figma-Token`), so a token that passes here is exactly a token that
     * passed on connect.
     *
     * Distinguishes "definitely dead" from "couldn't tell":
     *   - 401/403        → valid:false, reason:'invalid_token'  (show Reconnect)
     *   - 200            → valid:true
     *   - network/other  → valid:null  (Figma or our network is down; do NOT
     *                      cry expiry at the user over a blip)
     *
     * @param string $token Decrypted Figma PAT. Empty string → not configured.
     */
    private static function probeFigmaOfficial(string $token): array {
        $unknown = ['valid' => null, 'reason' => null, 'user_email' => null];
        if ($token === '') {
            return $unknown;
        }

        $resp = wp_remote_get('https://api.figma.com/v1/me', [
            'timeout' => 5,
            'headers' => ['X-Figma-Token' => $token],
        ]);

        if (is_wp_error($resp)) {
            return ['valid' => null, 'reason' => 'unreachable', 'user_email' => null];
        }

        $code = wp_remote_retrieve_response_code($resp);
        if ($code === 401 || $code === 403) {
            Security::logEvent('connector_token_expired', ['connector' => 'figma_official']);
            return ['valid' => false, 'reason' => 'invalid_token', 'user_email' => null];
        }
        if ($code !== 200) {
            return ['valid' => null, 'reason' => 'api_error', 'user_email' => null];
        }

        $data = json_decode(wp_remote_retrieve_body($resp), true);
        return [
            'valid'      => true,
            'reason'     => null,
            'user_email' => is_array($data) ? ($data['email'] ?? null) : null,
        ];
    }

    /**
     * Read the cached Figma Official validity, probing at most once per 5 min.
     *
     * Longer TTL than the 60s account-status caches because this hits Figma's
     * API (rate-limited, and not ours to hammer) and a token's validity is
     * near-static. Freshness on demand comes from the two events that actually
     * change it: `?refresh=1` (the Connectors panel sends it on mount) and an
     * explicit save/disconnect, both of which drop this transient.
     *
     * Only a LOCAL token can be checked. When the credential lives account-wide
     * on the backend, this site never sees it — validity stays null and the
     * panel shows plain "Connected" rather than a verdict it can't support.
     */
    private static function figmaOfficialValidity(): array {
        $token = Security::getFigmaOfficialApiKey();
        if (empty($token)) {
            return ['valid' => null, 'reason' => null, 'user_email' => null];
        }

        $cacheKey = 'wpos_int_status_figma_official';
        $cached   = get_transient($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $result = self::probeFigmaOfficial((string) $token);
        // Don't cache "couldn't tell" for the full window — a transient network
        // blip would otherwise pin the row to an unknown state for 5 minutes.
        set_transient($cacheKey, $result, $result['valid'] === null ? 30 : 5 * MINUTE_IN_SECONDS);
        return $result;
    }

    /**
     * Probe the backend for the RESOLVED connected-state of the first-party
     * connectors that this plugin otherwise only knows from LOCAL WP options
     * (Figma / Stitch / WooCommerce). A user can connect these account-wide from
     * the dashboard, where the credential lives on the backend (account row) and
     * is inherited by every site — so without this probe the plugin's Connectors
     * tab would show them as "Connect" even though the agent can already use them.
     *
     * Returns a normalised shape; on any failure returns all-false so the caller
     * simply falls back to the local WP option.
     */
    private static function probeFirstParty(string $licenseKey, string $siteId): array {
        $empty = [
            'figma'  => ['configured' => false],
            'figma_official' => ['configured' => false],
            'stitch' => ['configured' => false],
            'woo'    => ['key_configured' => false, 'secret_configured' => false],
            'monday' => ['configured' => false],
            'shutterstock' => ['configured' => false],
        ];
        if ($licenseKey === '' || $siteId === '') {
            return $empty;
        }

        $apiUrl = Settings::getApiUrl();
        if (empty($apiUrl)) {
            return $empty;
        }

        $url = add_query_arg(
            ['licenseKey' => $licenseKey, 'siteId' => $siteId],
            rtrim($apiUrl, '/') . '/api/composio/first-party/status'
        );

        $resp = wp_remote_get($url, [
            'timeout'   => 5,
            'sslverify' => true,
            'headers'   => ['Accept' => 'application/json'],
        ]);

        if (is_wp_error($resp) || wp_remote_retrieve_response_code($resp) !== 200) {
            return $empty;
        }

        $body = json_decode(wp_remote_retrieve_body($resp), true);
        if (!is_array($body)) {
            return $empty;
        }

        return [
            'figma'  => ['configured' => !empty($body['figma']['configured'])],
            'figma_official' => ['configured' => !empty($body['figma_official']['configured'])],
            'stitch' => ['configured' => !empty($body['stitch']['configured'])],
            'woo'    => [
                'key_configured'    => !empty($body['woo']['key_configured']),
                'secret_configured' => !empty($body['woo']['secret_configured']),
            ],
            'monday' => ['configured' => !empty($body['monday']['configured'])],
            'shutterstock' => ['configured' => !empty($body['shutterstock']['configured'])],
        ];
    }

    /**
     * GET /wpcursor/v1/system-info
     *
     * Static environment summary. Used by the React Settings panel's
     * "Plugin Status" card (Phase 8). No external HTTP, no caching needed.
     */
    public static function getSystemInfo(\WP_REST_Request $request) {
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        $elementorActive = did_action('elementor/loaded') > 0;
        $elementorVersion = defined('ELEMENTOR_VERSION') ? ELEMENTOR_VERSION : null;

        return new \WP_REST_Response([
            'version'     => defined('WPOS_VERSION') ? WPOS_VERSION : '',
            'php_version' => PHP_VERSION,
            'wp_version'  => get_bloginfo('version'),
            'ssl'         => is_ssl(),
            'locale'      => get_locale(),
            'multisite'   => is_multisite(),
            'elementor'   => [
                'active'  => $elementorActive,
                'version' => $elementorVersion,
            ],
        ], 200);
    }

    /**
     * POST /wpcursor/v1/auth/logout
     *
     * Caller-only session invalidation per §4 of resolved design decisions.
     * MUST NOT use Api::clearTokenCache (cross-user nuke). Drops:
     *   - wpos_connection_token_<user_id>   — current chat session JWT
     *   - wpos_account_email_<user_id>       — PostHog identity cache
     *
     * Does NOT call backend /api/license/sites/me — that's site deactivation,
     * not a logout. The user's WordPress session itself is killed by the
     * client following redirect_url to wp-login.php?action=logout.
     */
    /**
     * POST /wpcursor/v1/site-scan/mark
     *
     * Sets the durable, site-level "auto-scan already ran" flag. Idempotent —
     * safe to call more than once (a retried request, or the client calling
     * it again after a dropped connection, never un-marks the site).
     *
     * Body (optional): { "conversationId": "…" } — which conversation the
     * scan created, so the client can exclude it from its "earlier work"
     * history note by exact id rather than guessing from its title.
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public static function markSiteScanned(\WP_REST_Request $request) {
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        update_option('wpos_site_scanned', '1', false);

        $body = $request->get_json_params();
        if (!is_array($body)) {
            $body = [];
        }
        $conversationId = is_string($body['conversationId'] ?? null) ? $body['conversationId'] : '';
        if ($conversationId !== '') {
            update_option('wpos_site_scan_conversation_id', $conversationId, false);
        }

        return new \WP_REST_Response(['saved' => true], 200);
    }

    public static function logout(\WP_REST_Request $request) {
        $verified = Security::verifyRestRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        $userId = get_current_user_id();
        delete_transient('wpos_connection_token_' . $userId);
        delete_transient('wpos_account_email_'   . $userId);

        Security::logEvent('auth_logged_out');

        return new \WP_REST_Response([
            'logged_out'   => true,
            'redirect_url' => wp_logout_url(home_url()),
        ], 200);
    }

    /**
     * GET /wpcursor/v1/usage?period=this_month|last_month|all_time
     *
     * Proxies backend /api/license/usage using the plugin's cached connection
     * token. Buckets the period server-side so the React UI doesn't need to
     * compute date ranges. Backend's getUsageStats LIMIT was raised to 365
     * (paired backend commit) so all_time covers a full year.
     *
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public static function getUsage(\WP_REST_Request $request) {
        $verified = Security::verifyMemberGatedRequest($request);
        if (is_wp_error($verified)) {
            return $verified;
        }

        /* The Usage tab reads what the workspace has spent, which is `plan.view`
           - the grant an owner uses to say "this person may look after the
           plan". It is owner-only by default and never offered to an operator
           at all. Backend-scoped as well (the figures follow whichever key
           opened the connection), so this narrows who may open the tab rather
           than fixing a leak; both halves are wanted. */
        if ($deny = self::denyUnless(
            'canViewPlan',
            __('Your workspace owner has not given you permission to see the plan and usage.', 'ai-agent-for-wpos')
        )) {
            return $deny;
        }

        $period = $request->get_param('period') ?: 'this_month';

        // Compute date bounds.
        list($startDate, $endDate) = self::computeUsagePeriodBounds($period);

        // Get a connection token (cached 14min via existing transient flow).
        $token = self::getOrFetchConnectionToken();
        if (is_wp_error($token)) {
            return $token;
        }

        $apiUrl = Settings::getApiUrl();
        if (empty($apiUrl)) {
            return new \WP_Error(
                'wpos_backend_unreachable',
                __('Backend API URL not configured.', 'ai-agent-for-wpos'),
                ['status' => 502]
            );
        }

        $url = rtrim($apiUrl, '/') . '/api/license/usage';
        $query = [];
        if ($startDate) $query['startDate'] = $startDate;
        if ($endDate)   $query['endDate']   = $endDate;
        if (!empty($query)) {
            $url = add_query_arg($query, $url);
        }

        $resp = wp_remote_get($url, [
            'timeout'   => 10,
            'sslverify' => true,
            'headers'   => [
                'Accept'        => 'application/json',
                'Authorization' => 'Bearer ' . $token,
            ],
        ]);

        if (is_wp_error($resp)) {
            return new \WP_Error(
                'wpos_backend_unreachable',
                $resp->get_error_message(),
                ['status' => 502]
            );
        }

        $code = wp_remote_retrieve_response_code($resp);
        if ($code === 401) {
            // Token expired — clear cache so the next call re-fetches.
            delete_transient('wpos_connection_token_' . get_current_user_id());
            return new \WP_Error(
                'wpos_auth_expired',
                __('Authentication expired. Please retry.', 'ai-agent-for-wpos'),
                ['status' => 401]
            );
        }
        if ($code !== 200) {
            return new \WP_Error(
                'wpos_backend_error',
                /* translators: %d: HTTP status code. */
                sprintf(__('Backend returned HTTP %d.', 'ai-agent-for-wpos'), $code),
                ['status' => 502]
            );
        }

        $body = json_decode(wp_remote_retrieve_body($resp), true);
        $rows = is_array($body) && isset($body['usage']) && is_array($body['usage']) ? $body['usage'] : [];

        // Build summary by summing the daily rows.
        $summary = [
            'messages' => 0,
            'credits'  => 0,
            'widgets'  => 0,
            'tokens'   => 0,
            'cost_usd' => 0.0,
        ];
        $daily = [];
        foreach ($rows as $row) {
            // Backend returns string SUM() values; cast to numeric.
            $messages = (int)   ($row['messages'] ?? 0);
            $credits  = (int)   ($row['credits']  ?? 0);
            $widgets  = (int)   ($row['widgets']  ?? 0);
            $tokens   = (int)   ($row['tokens']   ?? 0);
            $cost     = (float) ($row['cost']     ?? 0);

            $summary['messages'] += $messages;
            $summary['credits']  += $credits;
            $summary['widgets']  += $widgets;
            $summary['tokens']   += $tokens;
            $summary['cost_usd'] += $cost;

            $daily[] = [
                'date'     => (string) ($row['date'] ?? ''),
                'messages' => $messages,
                'credits'  => $credits,
                'widgets'  => $widgets,
                'tokens'   => $tokens,
                'cost_usd' => $cost,
            ];
        }

        return new \WP_REST_Response([
            'period'  => $period,
            'summary' => $summary,
            'daily'   => $daily,
        ], 200);
    }

    /**
     * Compute [startDate, endDate] bounds (YYYY-MM-DD) for a usage period.
     */
    private static function computeUsagePeriodBounds(string $period): array {
        switch ($period) {
            case 'last_month':
                $start = (new \DateTime('first day of last month'))->format('Y-m-d');
                $end   = (new \DateTime('last day of last month'))->format('Y-m-d');
                return [$start, $end];

            case 'all_time':
                // Pass no bounds — backend returns the LIMIT 365 most recent days.
                return [null, null];

            case 'this_month':
            default:
                $start = (new \DateTime('first day of this month'))->format('Y-m-d');
                $end   = (new \DateTime('today'))->format('Y-m-d');
                return [$start, $end];
        }
    }

    /**
     * Get a cached connection token, fetching one from backend if needed.
     * Mirrors ReactChatPage::getConnectionToken but kept here to avoid
     * coupling SettingsApi to ReactChatPage's full enqueue flow.
     */
    private static function getOrFetchConnectionToken() {
        $userId = get_current_user_id();
        $cached = get_transient('wpos_connection_token_' . $userId);
        if ($cached) {
            return $cached;
        }

        $licenseKey = Security::getLicenseKey();
        if (empty($licenseKey)) {
            return new \WP_Error(
                'wpos_no_license',
                __('No license key configured.', 'ai-agent-for-wpos'),
                ['status' => 403]
            );
        }

        $apiUrl = Settings::getApiUrl();
        if (empty($apiUrl)) {
            return new \WP_Error(
                'wpos_backend_unreachable',
                __('Backend API URL not configured.', 'ai-agent-for-wpos'),
                ['status' => 502]
            );
        }

        $currentUser = wp_get_current_user();
        $resp = wp_remote_post(rtrim($apiUrl, '/') . '/api/license/token', [
            'timeout'   => 10,
            'sslverify' => true,
            'headers'   => [
                'Content-Type'       => 'application/json',
                'Accept'             => 'application/json',
                \WPOS\Core\LegacyProtocol::HEADER_SITE    => home_url(),
                \WPOS\Core\LegacyProtocol::HEADER_VERSION => defined('WPOS_VERSION') ? WPOS_VERSION : '',
            ],
            'body' => wp_json_encode([
                'licenseKey' => $licenseKey,
                'siteUrl'    => home_url(),
                'userId'     => $userId,
                'userEmail'  => $currentUser->user_email,
                'userName'   => $currentUser->display_name,
            ]),
        ]);

        if (is_wp_error($resp)) {
            return new \WP_Error(
                'wpos_backend_unreachable',
                $resp->get_error_message(),
                ['status' => 502]
            );
        }

        $code = wp_remote_retrieve_response_code($resp);
        $body = json_decode(wp_remote_retrieve_body($resp), true);
        if ($code !== 200 || empty($body['token'])) {
            return new \WP_Error(
                'wpos_token_error',
                __('Could not obtain backend authentication token.', 'ai-agent-for-wpos'),
                ['status' => 502]
            );
        }

        // Cache 14 min — token expires in 15.
        set_transient('wpos_connection_token_' . $userId, $body['token'], 14 * MINUTE_IN_SECONDS);
        return $body['token'];
    }

    /**
     * Persist an option even when WP would treat the write as a no-op.
     *
     * Why: update_option('foo', false) when 'foo' doesn't exist yet does:
     *   - get_option('foo') returns false (default for missing)
     *   - WP compares: new value (false) === old value (false) → "no change"
     *   - Returns false WITHOUT calling add_option
     *   - Option remains missing
     *   - Next get_option('foo', true) returns the default true
     *
     * Manifests in handoff: PATCH show_widgets:false on a fresh install
     * silently doesn't persist, then GET /handoff reports show_widgets:true.
     * This helper forces the write via add_option when missing.
     *
     * @param string $option
     * @param mixed  $value
     */
    private static function persistOption(string $option, $value): void {
        $sentinel = '__wpos_missing__';
        if (get_option($option, $sentinel) === $sentinel) {
            add_option($option, $value);
        } else {
            update_option($option, $value);
        }
    }

    /**
     * The backend's support link for a refusal, https only. A link that is
     * missing or fails the filter is left out entirely rather than sent empty.
     *
     * @param mixed $body backend response body
     * @return array{support_url?: string}
     */
    private static function supportUrlField($body): array {
        if (!is_array($body) || empty($body['supportUrl']) || !is_string($body['supportUrl'])) {
            return [];
        }
        $url = esc_url_raw($body['supportUrl'], ['https']);
        return $url !== '' ? ['support_url' => $url] : [];
    }

    /**
     * POST /wpcursor/v1/plugin-update — upgrade this plugin, and only this one.
     *
     * The same steps core's wp_ajax_update_plugin takes, minus its
     * `update_plugins` check: the permission callback has already answered
     * who may do this (an administrator, or a member holding canUpdatePlugin).
     * Nothing in the request chooses WHAT is installed — the plugin file is our
     * own basename and the package is whatever UpdateChecker put in the update
     * transient, which has already been through its signature and hash checks.
     */
    public static function updatePlugin(\WP_REST_Request $request) {
        // The install lives in src/Update (self_updater, full edition only).
        if (!\WPOS\Core\Edition::allows('self_updater')) {
            return new \WP_Error('rest_no_route', __('No route was found matching the URL and request method.', 'ai-agent-for-wpos'), ['status' => 404]);
        }
        return \WPOS\Update\PluginUpdateRoute::handle($request);
    }
}
