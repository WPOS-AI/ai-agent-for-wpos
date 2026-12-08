<?php
/**
 * WPOS React Chat Page Class
 *
 * Handles the dedicated full-page chat experience using React.
 *
 * @package WPOS\Admin
 */

namespace WPOS\Admin;

defined('ABSPATH') || exit;

use WPOS\Chat\Api;
use WPOS\Chat\Security;
use WPOS\Chat\Settings;
use WPOS\Chat\SettingsApi;
use WPOS\Core\Edition;

/**
 * React Chat Page handler - modern chat experience
 */
class ReactChatPage {

    /**
     * Menu slug for the chat page (now part of unified WPOS menu)
     */
    const MENU_SLUG = 'wpos';

    /**
     * Initialize chat page
     */
    public static function init(): void {
        add_action('admin_enqueue_scripts', [self::class, 'enqueueAssets']);
    }

    /**
     * Check if we're on the chat page
     *
     * @return bool
     */
    private static function isChatPage(): bool {
        global $pagenow;
        return is_admin()
            && $pagenow === 'admin.php'
            && isset($_GET['page'])
            && $_GET['page'] === self::MENU_SLUG;
    }

    /**
     * Check if user can access chat (full functionality)
     *
     * @return bool
     */
    private static function canAccess(): bool {
        if (Security::isChatSuppressed()) {
            return false;
        }

        /* Same gate the menu uses, not manage_options.
         *
         * These two checks and AdminMenu's have to agree or the result is a menu
         * item that leads to a refusal: registering the page for `edit_posts`
         * while the page itself demands `manage_options` shows an assigned
         * Author a WPOS menu whose every entry says they have no permission.
         * One source of truth, so widening it is one edit and not three. */
        if (!current_user_can(AdminMenu::chatCapability())) {
            return false;
        }

        if (!Security::isConfigured()) {
            return false;
        }

        if (!Security::hasValidLicense()) {
            return false;
        }

        return true;
    }

    /**
     * Check if user can view the page (may show onboarding if no license)
     *
     * @return bool
     */
    private static function canView(): bool {
        if (Security::isChatSuppressed()) {
            return false;
        }

        if (!current_user_can(AdminMenu::chatCapability())) {
            return false;
        }

        return true;
    }

    /**
     * Enqueue chat page assets
     *
     * @param string $hook
     */
    public static function enqueueAssets(string $hook): void {
        // Skip enqueuing while the chat surface is suppressed
        if (Security::isChatSuppressed()) {
            return;
        }

        // Match on the hook's page-slug suffix rather than a fixed list.
        // WP builds the prefix from the PARENT MENU'S TITLE, not its slug
        // (get_plugin_page_hookname → $admin_page_hooks), so chat's hook is
        // 'toplevel_page_wpos' normally but 'wpos_page_wpos'
        // in handoff mode — where AdminMenu::register makes the handoff screen
        // the top-level and re-parents chat beneath it. A literal list has to
        // be re-derived every time the menu title changes; the suffix is the
        // page slug itself, so it stays correct and is just as precise.
        if (!str_ends_with($hook, '_page_' . self::MENU_SLUG)) {
            return;
        }

        // Stamp the theme on <html> BEFORE first paint. The design tokens
        // default to dark and React applies data-theme only after mount, so a
        // light user saw one dark frame (a black flash of the dark canvas) on
        // every load. This head script mirrors useTheme exactly: pinned
        // 'light'/'dark' from localStorage wpchat_theme; 'system' follows the
        // OS scheme; missing/invalid means dark. React later sets the same
        // attribute, so the two can never disagree.
        add_action('admin_print_scripts', static function (): void {
            echo "<script>(function(){var t='dark';try{var p=localStorage.getItem('wpchat_theme');"
                . "if(p==='light'||p==='dark'){t=p;}else if(p==='system'){var d=true;"
                . "try{d=window.matchMedia('(prefers-color-scheme: dark)').matches;}catch(e){}"
                . "t=d?'dark':'light';}}catch(e){}"
                . "document.documentElement.setAttribute('data-theme',t);})();</script>\n";
        }, 0);

        // Check if React build exists
        $assetFile = WPOS_PATH . 'assets/chat-react/chat.asset.php';

        if (!file_exists($assetFile)) {
            // Fallback to legacy chat if React build doesn't exist
            ChatPage::enqueueAssets($hook);
            return;
        }

        $asset = include $assetFile;

        // Core styles
        wp_enqueue_style('dashicons');

        // Interface fonts, self-hosted in assets/fonts (SIL OFL 1.1). Nothing is
        // fetched from Google: WordPress.org forbids remote assets in admin.
        wp_enqueue_style(
            'wpos-chat-fonts',
            WPOS_URL . 'assets/fonts/fonts.css',
            [],
            WPOS_VERSION
        );

        // React Chat CSS
        wp_enqueue_style(
            'wpos-chat-react',
            WPOS_URL . 'assets/chat-react/chat.css',
            ['wpos-chat-fonts'],
            $asset['version'] ?? WPOS_VERSION
        );

        // chat.css is a Tailwind build and carries Preflight, which is written
        // against `*` and bare element names rather than our root — so on this
        // screen it also resets WordPress's sidebar, admin bar and footer.
        // This puts the initial values back over those regions; see the file
        // for which rules leak and why Preflight can't simply be scoped.
        // Depends on the bundle so it always prints after it.
        wp_enqueue_style(
            'wpos-admin-chrome-guard',
            WPOS_URL . 'assets/admin/css/admin-chrome-guard.css',
            ['wpos-chat-react'],
            WPOS_VERSION
        );

        // CRITICAL: Inject form element overrides into <head> so they load alongside
        // WordPress forms.css — prevents the white textarea flash during page load.
        // Background matches the chat command-center bg (App.tsx root → bg-[#171717])
        // so there is no dark-to-darker flash between WP-admin and the React app
        // mounting. Earlier value #050505 was much darker than the loaded chat and
        // read as a black flicker before React painted.
        wp_add_inline_style('wpos-chat-react', '
            #wpos-chat-root,
            #wpchat-next-root {
                background: var(--surface-canvas) !important;
                color: var(--text-body) !important;
                font-family: "Reddit Sans", system-ui, sans-serif !important;
            }
            #wpos-chat-root input,
            #wpos-chat-root textarea,
            #wpos-chat-root select,
            #wpchat-next-root input,
            #wpchat-next-root textarea,
            #wpchat-next-root select {
                background: none !important;
                background-color: transparent !important;
                border: none !important;
                box-shadow: none !important;
                outline: none !important;
                color: inherit !important;
                font-family: inherit !important;
                -webkit-appearance: none !important;
                appearance: none !important;
            }
            /* Buttons: reset WP styles but allow border override via inline style */
            #wpos-chat-root button,
            #wpchat-next-root button {
                background: none !important;
                background-color: transparent !important;
                box-shadow: none !important;
                outline: none !important;
                color: inherit !important;
                font-family: inherit !important;
            }
            /* License onboarding: override the global resets above */
            #wpos-chat-root input[data-onboarding-input] {
                background: var(--surface-composer) !important;
                background-color: var(--surface-composer) !important;
                border: 1px solid var(--border-composer) !important;
                border-radius: 14px !important;
                color: var(--text-primary) !important;
                font-family: "Geist", "Inter", system-ui, sans-serif !important;
                height: 57px !important;
                padding: 0 18px !important;
                box-sizing: border-box !important;
            }
            #wpos-chat-root input[data-onboarding-input]:focus {
                border-color: var(--border-input) !important;
                outline: none !important;
            }
            #wpos-chat-root input[data-onboarding-input]::placeholder {
                color: #797979 !important;
                opacity: 1 !important;
            }
            #wpos-chat-root [data-onboarding-btn] {
                background-color: #D9D9D9 !important;
                color: #171717 !important;
                font-family: "JetBrains Mono", "Geist Mono", monospace !important;
            }
            #wpos-chat-root [data-onboarding-btn]:hover:not(:disabled) {
                background-color: #E8E8E8 !important;
            }
            #wpos-chat-root [data-onboarding-btn]:disabled {
                opacity: 0.7;
                cursor: not-allowed;
            }
            /* Plugin update banner button */
            #wpos-chat-root button[data-update-btn],
            #wpos-chat-root button[data-update-btn]:hover,
            #wpos-chat-root button[data-update-btn]:focus,
            #wpos-chat-root button[data-update-btn]:active {
                background: #033863 !important;
                background-color: #033863 !important;
                color: #d3ecff !important;
            }
            #wpos-chat-root button[data-update-btn]:hover {
                background: #044a80 !important;
                background-color: #044a80 !important;
            }
            /* NotificationBanner.tsx action buttons (#512). The global button
               reset above (transparent !important / inherit !important) beats
               inline styles, so per-variant colours are passed in as CSS vars
               on the element and applied here with higher specificity
               (id+element+class > id+element) so they win the !important tie. */
            #wpos-chat-root button.ewb-notif-pill,
            #wpchat-next-root button.ewb-notif-pill {
                background: var(--ewb-pill-bg) !important;
                background-color: var(--ewb-pill-bg) !important;
                color: var(--ewb-pill-fg) !important;
                font-family: "Geist", system-ui, sans-serif !important;
            }
            #wpos-chat-root button.ewb-notif-link,
            #wpchat-next-root button.ewb-notif-link {
                color: var(--ewb-link-fg) !important;
                font-family: "Geist", system-ui, sans-serif !important;
            }
            /* Browser preview frame: force canvas to fill container with no gaps.
               position:absolute+inset:0 guarantees filling regardless of canvas buffer dimensions. */
            #wpos-chat-root canvas[data-browser-frame],
            #wpos-chat-root img[data-browser-frame] {
                position: absolute !important;
                top: 0 !important;
                left: 0 !important;
                width: 100% !important;
                height: 100% !important;
                max-width: none !important;
                display: block !important;
            }
        ');

        // Partner primary colour — override the --accent-primary design token at
        // :root so every surface reading it re-themes at once. Injected here
        // rather than baked into chat.css because the value is per-site and
        // arrives from the dashboard; it also means changing a partner's colour
        // needs no bundle rebuild. Only emitted in handoff mode — outside it
        // there is no client to brand for.
        if (Security::isHandoffMode()) {
            $primaryColor = SettingsApi::sanitizeHandoffPrimaryColor(
                get_option('wpos_handoff_primary_color', '')
            );
            if ($primaryColor !== '') {
                // Ship a contrast partner alongside the accent. The send button
                // paints its glyph on top of the accent fill; the stock token is
                // near-white, so dark text works — but a partner red or navy
                // needs white text instead. Deciding here (where the hex is
                // known) keeps it out of CSS, which cannot compute luminance.
                $contrast = SettingsApi::contrastColorFor($primaryColor);

                // Both values are regex-clamped / literal, so it is safe to
                // interpolate into a declaration verbatim.
                wp_add_inline_style(
                    'wpos-chat-react',
                    ':root, #wpos-chat-root, #wpchat-next-root {'
                        . ' --accent-primary: ' . $primaryColor . ';'
                        . ' --accent-primary-contrast: ' . $contrast . ';'
                        . ' }'
                );
            }
        }

        /* DEV AUTO-RELOAD.
         *
         * `npm run watch` is `vite build --watch` and rebuilds chat.js on every
         * save — but it does NOT re-run scripts/generate-asset-php.js, so
         * chat.asset.php keeps its old hash, WordPress keeps emitting the same
         * ?ver=, and the browser keeps serving the JS it already cached. The
         * rebuild happened and nothing on screen changed, which reads as "the
         * watch is broken".
         *
         * In dev, version the file by its own mtime instead: every rebuild is a
         * new URL, so a reload always gets the new bundle. Paired with the
         * poller below, saving a file is the only thing left to do by hand.
         *
         * Off unless asked for — a constant in wp-config.php or the option, so
         * this can be switched on without editing files. */
        $devReload = (defined('WPOS_DEV') && WPOS_DEV)
            || get_option('wpos_dev_autoreload') === '1';

        $bundlePath = WPOS_PATH . 'assets/chat-react/chat.js';
        $bundleVer  = $devReload && file_exists($bundlePath)
            ? (string) filemtime($bundlePath)
            : ($asset['version'] ?? WPOS_VERSION);

        // The bundle uses WordPress core's React (react, react-dom, wp-element)
        // and its JSX runtime. Core registers 'react-jsx-runtime' only from
        // WordPress 6.6; on 6.2-6.5 (React 18 already in core) a tiny
        // equivalent built on React.createElement stands in for it.
        if (!wp_script_is('react-jsx-runtime', 'registered')) {
            wp_register_script('react-jsx-runtime', false, ['react'], WPOS_VERSION, false);
            wp_add_inline_script(
                'react-jsx-runtime',
                'window.ReactJSXRuntime=window.ReactJSXRuntime||(function(R){'
                . 'function j(t,p,k){var q=p||{};if(k!==undefined){q=Object.assign({},q,{key:k});}return R.createElement(t,q);}'
                // jsxs: static children are passed as arguments, as the real runtime does, so
                // development React does not ask for keys on them.
                . 'function s(t,p,k){var q=Object.assign({},p);if(k!==undefined){q.key=k;}var c=q.children;delete q.children;'
                . 'return Array.isArray(c)?R.createElement.apply(R,[t,q].concat(c)):(c===undefined?R.createElement(t,q):R.createElement(t,q,c));}'
                . 'return{jsx:j,jsxs:s,jsxDEV:function(t,p,k,st){return st?s(t,p,k):j(t,p,k);},Fragment:R.Fragment};})(window.React);'
            );
        }

        // React Chat JavaScript
        wp_enqueue_script(
            'wpos-chat-react',
            WPOS_URL . 'assets/chat-react/chat.js',
            $asset['dependencies'] ?? ['react', 'react-dom', 'react-jsx-runtime', 'wp-element'],
            $bundleVer,
            true
        );

        if ($devReload) {
            /* Watch the built bundle and reload when it changes.
             *
             * A HEAD against the static file, reading Last-Modified — no REST
             * route, so no nonce to go stale, and nothing to authenticate. Not
             * true HMR: React state is lost on reload. Doing HMR properly means
             * serving modules from Vite's dev server on :5173 and pointing the
             * enqueue at it, which is a bigger change than this and brings CORS
             * and admin-bar problems of its own.
             *
             * WHEN IT ASKS, which used to be "every second, always", and that
             * was wrong in both directions.
             *
             * Wrong on cost: a HEAD a second is 3,600 requests an hour per open
             * admin tab, for as long as the tab exists — overnight, on a tab
             * pushed to the back of the window, on a machine where nobody has
             * run `npm run watch` in a week. It also buries every real request
             * in devtools under a wall of identical polls, which is how this
             * got reported: the network tab was unreadable.
             *
             * Wrong on shape: the interval was never the thing that made this
             * feel fast. The workflow is save-in-editor, then switch to the
             * browser — so the moment that matters is the switch, and checking
             * ON that moment beats any interval. That is what focus and
             * visibilitychange are for here.
             *
             * So: check the instant the tab is looked at, and otherwise tick
             * slowly and only while it is actually visible. A backgrounded tab
             * costs nothing at all. A second monitor showing the browser
             * unfocused still reloads by itself, just on the slow tick — which
             * is fine, the rebuild it is waiting for takes longer than that.
             *
             * `inFlight` because focus and visibilitychange both fire on a
             * single alt-tab, and a slow HEAD would otherwise overlap the tick.
             *
             * Registered against a handle that is already enqueued so it lands
             * in the footer after the app itself. */
            $bundleUrl = WPOS_URL . 'assets/chat-react/chat.js';
            wp_add_inline_script('wpos-chat-react', sprintf(
                '(function(){var u=%s,last=null,busy=false;'
                . 'function check(){'
                . 'if(busy||document.visibilityState!=="visible")return;'
                . 'busy=true;'
                . 'fetch(u,{method:"HEAD",cache:"no-store"}).then(function(r){'
                . 'var m=r.headers.get("last-modified");if(!m)return;'
                . 'if(last===null){last=m;return;}'
                . 'if(m!==last){console.log("[WPOS dev] bundle changed - reloading");location.reload();}'
                . '}).catch(function(){}).then(function(){busy=false;});}'
                . 'setInterval(check,5000);'
                . 'window.addEventListener("focus",check);'
                . 'document.addEventListener("visibilitychange",check);'
                . 'check();})();',
                wp_json_encode($bundleUrl)
            ));
        }

        // Vite outputs ES module format — add type="module" to the script tag
        add_filter('script_loader_tag', function ($tag, $handle) {
            if ($handle === 'wpos-chat-react') {
                return str_replace(' src=', ' type="module" src=', $tag);
            }
            return $tag;
        }, 10, 2);

        // Localize script data
        $config = self::getConfig();
        wp_localize_script('wpos-chat-react', 'wposConfig', $config);

        // PostHog events and error tracking (no screen recording). The SDK is
        // bundled into chat-react (posthog-js "no-external" build, a lazy chunk);
        // nothing is loaded from a remote host. chat-react utils/posthogLoader.ts
        // loads it only after the admin has opted in (wposConfig.analyticsEnabled)
        // and the WebSocket has authenticated. Identity (account email, site URL)
        // is attached only inside that opted-in load.
        if (!empty($config['posthogKey'])) {
            // Save native WebSocket before PostHog can interfere
            wp_add_inline_script('wpos-chat-react', "window.__NativeWebSocket = window.WebSocket;", 'before');
        }
    }

    /**
     * Get configuration for React app
     *
     * @return array
     */
    private static function getConfig(): array {
        $currentUser = wp_get_current_user();

        /* ONE LIVE LOOKUP FOR THE WHOLE OBJECT.
         *
         * The member fields below used to be nine separate reads - two off the
         * licence transient and, once the gates arrived, five more calls to
         * memberHolds(). With permissions resolved live rather than cached that
         * would be five HTTP round trips while rendering one admin page.
         *
         * It is one call, resolved here and read from below. Security memoizes
         * the answer for the duration of THIS PHP request, so asking again
         * costs nothing - and the memo dies with the request, so the next page
         * load resolves from the database again and a revoked grant is gone
         * from this object immediately.
         *
         * NULL means the backend could not be reached. Every field derived from
         * it then goes out as '' - "not known" - and the React side keeps its
         * existing behaviour of drawing the control. That is correct for a HINT
         * precisely because it is only a hint: the request behind the button is
         * refused with a 503 that says what happened, which is a better
         * experience than panels silently vanishing on a network hiccup.
         *
         * PRESENTATION ONLY, all of it. Every route behind these controls calls
         * Security::memberGrantState on its own authority and refuses there, so
         * a stale, absent or forged value here widens nothing. */
        $perms = Security::memberAffordancesForDisplay();
        $flag = static function (?array $p, string $key): string {
            if ($p === null || !array_key_exists($key, $p)) {
                return '';
            }
            return $p[$key] ? '1' : '0';
        };

        return [
            // Connection
            'wsUrl' => Settings::getBrowserWsUrl() ?: '',
            'relayUrl' => get_option('wpos_relay_url', ''),
            'relayApiKey' => get_option('wpos_relay_api_key', ''),
            'restUrl' => rest_url(\WPOS\Core\LegacyProtocol::NS_V1) ?: '',
            // ?rest_route= form of restUrl — WordPress routes it with NO
            // rewrite rules at all. The onboarding screen retries license
            // activation through this when the pretty /wp-json/ form 404s
            // (stale rules on a fresh/migrated install, #1171).
            'restUrlFallback' => esc_url_raw(add_query_arg('rest_route', '/' . \WPOS\Core\LegacyProtocol::NS_V1, home_url('/'))),
            'apiUrl' => (Settings::getBrowserApiUrl() ?: '') . '/api',
            'nonce' => wp_create_nonce('wp_rest') ?: '',
            // "Revert this turn" in the chat (undo ledger). Presentation only; the
            // route checks manage_options itself. Off with option wpos_undo_revert_ui = '0'.
            'undoRevertUi' => \WPOS\Undo\UndoApi::revertUiEnabled() ? '1' : '0',

            // Authentication token - fetched on page load for immediate connection
            'token' => self::getConnectionToken(),

            // Site info. ensureSiteId() (not a bare get_option) because a
            // licensed site with no stored site id — a freshly provisioned
            // sandbox, a partial restore — otherwise boots into a chat whose
            // every Composio / Google / Jotform call answers 400 "License not
            // configured.", and the Connectors panel paints that over the
            // composer the moment it mounts. Healing here, on the page load
            // that renders the app, means the id is in place before the panel
            // ever fetches. Costs nothing once the option is set.
            'siteId' => Api::ensureSiteId(),
            'siteName' => get_bloginfo('name') ?: '',

            // Layout direction ('ltr' | 'rtl'): the user's Settings → Language
            // choice, else the admin language. The mount point carries it as
            // dir="" too; this copy is for code that runs before the root
            // exists or outside it (portals). The preference and WordPress's
            // own direction let Settings switch it live without a reload.
            'textDirection' => self::textDirection(),
            'textDirectionPreference' => TextDirection::preference(),
            'wpTextDirection' => TextDirection::wordpress(),

            // UI language (Settings → Language): the resolved code the app
            // loads before its first paint, the saved choice ('auto' follows
            // WordPress), and the WordPress user locale 'auto' maps to.
            'uiLanguage' => UiLanguage::current(),
            'uiLanguagePreference' => UiLanguage::preference(),
            'wpLocale' => UiLanguage::wordpressLocale(),
            'siteUrl' => home_url() ?: '',

            // Preferred page builder (gutenberg|elementor) — forwarded in the
            // setup_mcp_for_site WS handshake so the backend can build/edit
            // pages with the builder the user selected in Settings.
            'preferredEditor' => \WPOS\Chat\Settings::effectivePreferredEditor(),

            // User info
            'userId' => get_current_user_id(),
            'userName' => $currentUser->display_name ?? '',
            'userEmail' => $currentUser->user_email ?? '',

            // URLs
            'adminUrl' => admin_url() ?: '',
            'ajaxUrl' => admin_url('admin-ajax.php') ?: '',
            'pluginUrl' => WPOS_URL,

            // Version
            'version' => WPOS_VERSION,

            // Edition ('free' | 'full') and the FULL_ONLY feature map. Nested
            // values keep their real booleans (wp_localize_script only casts
            // top-level scalars). React reads features.<name>; undefined = true.
            'edition' => Edition::current(),
            'features' => Edition::features(),

            // Free edition: "Connect an AI client (MCP)". The URL of the hosted
            // WPOS MCP server, which reaches this site through the backend's own
            // site key (spec/wporg-free/FREE-MCP.md). Absent in the full edition.
            'mcpConnect' => Edition::isFree()
                ? ['url' => rtrim((string) Settings::getBrowserApiUrl(), '/') . '/api/connect/mcp']
                : null,

            // Plugin update
            'updateAvailable' => self::isUpdateAvailable(),
            'updateVersion' => self::getAvailableVersion(),
            'updateNonce' => wp_create_nonce('updates'),
            'pluginFile' => WPOS_BASENAME,

            // License status (cast to "1"/"0" — wp_localize_script drops booleans)
            // needsLicense also trips when the backend just rejected the WS token
            // (connection_rejected, set in getConnectionToken on 401/403) — that
            // means this site can't authenticate and must reconnect, so route to
            // LicenseOnboarding instead of stranding the user on "Connecting…".
            'licenseValid' => Security::hasValidLicense() ? '1' : '0',
            'needsLicense' => (!Security::isConfigured() || !Security::hasValidLicense() || get_transient('wpos_connection_rejected')) ? '1' : '0',

            // What a migration would permanently delete from THIS install:
            // every page and post, force-deleted past the trash. The licence
            // screen states the number before the key is pasted, because
            // afterwards there is nothing on screen — or in the database — to
            // undo it with. Counted here rather than guessed at from
            // `licenseValid`: an install with no WPOS licence at all can still
            // be a full WordPress site, and that is the one this used to wipe
            // without a word. Statuses match clearExistingContent()'s 'any'.
            'localContentCount' => (string) (static function () {
                $total = 0;
                foreach (['page', 'post'] as $type) {
                    $counts = (array) wp_count_posts($type);
                    foreach (['publish', 'future', 'draft', 'pending', 'private'] as $status) {
                        $total += (int) ($counts[$status] ?? 0);
                    }
                }
                return $total;
            })(),

            // everActivated — has this site EVER had a valid license, even if the
            // key was later removed/revoked? Lets the onboarding screen show
            // "Welcome back" (reconnect) instead of "Welcome" (brand-new user).
            // A dedicated persistent flag that we set the moment a license is
            // valid and NEVER clear on removal (only on uninstall). Lazily
            // backfilled here so sites activated before this flag existed still
            // count as returning users.
            'everActivated' => (static function () {
                if (get_option('wpos_activated_before')) {
                    return '1';
                }
                if (Security::hasValidLicense()) {
                    update_option('wpos_activated_before', '1', false);
                    return '1';
                }
                return '0';
            })(),

            // isStagingDomain — dev/staging install (WP Engine staging,
            // .local/.test, ngrok, etc. — see DomainLock::isStagingDomain).
            // Already used to suppress the "update available" nag on these
            // installs; the auto site-scan below reuses it too, so a
            // developer's local/staging clone never burns a scan/credits on
            // content nobody asked to have summarized. Deliberately NOT how
            // our own trial sandboxes are detected (see `isTrialSandbox`
            // below) — isStagingDomain's suffix list also drives
            // DomainLock::verifyDomain()'s license domain-lock bypass, which
            // is a much bigger blast radius than this one UX decision, so it
            // stays scoped to the hosts it already covered (kanban #357
            // review, blocking 1).
            'isStagingDomain' => \WPOS\Security\DomainLock::isStagingDomain(\WPOS\Security\DomainLock::getCurrentDomain()) ? '1' : '0',

            // isTrialSandbox — is this WordPress running inside one of our own
            // disposable trial-sandbox containers (try.wpos.ai)? Every
            // sandbox container is created with TRIAL_ID=<id> in its Docker
            // env (backend's trial.js / sandboxPoolService.js) — a
            // presence check, domain-independent (works under a custom
            // domain too) and unrelated to license/domain-lock enforcement.
            // The trial image runs Apache+mod_php (not PHP-FPM), so the
            // container's env reaches PHP directly with no extra wiring.
            // Used only to skip the auto site-scan below — never touches
            // DomainLock/license verification.
            'isTrialSandbox' => (getenv('TRIAL_ID') !== false && getenv('TRIAL_ID') !== '') ? '1' : '0',

            // siteScanned — has the one-time auto site-scan already fired for
            // THIS SITE (see ChatContext's fire effect / SiteScanningScreen)?
            // A WP option, not a browser flag: it's read fresh on every page
            // render, so it holds across every admin, device and browser
            // profile touching this install — unlike the old localStorage gate,
            // which re-fired the (billed) scan for each new browser/device/user
            // on the same site. Set via POST /wpcursor/v1/site-scan/mark (see
            // SettingsApi::markSiteScanned), never cleared client-side.
            'siteScanned' => get_option('wpos_site_scanned') ? '1' : '0',

            // Which conversation the scan itself created, once known — lets
            // the client exclude it from the "earlier work" history note by
            // exact id instead of guessing from its title (see
            // buildAutoScanPrompt / siteScanConversationId in ChatContext).
            'siteScanConversationId' => (string) get_option('wpos_site_scan_conversation_id', ''),

            // Credits balance from the cached /license-info transient (5 min TTL).
            // Injected so the React app can show the credits-exhausted modal
            // immediately on load — without waiting for the WS to connect and
            // deliver `credits_info`/`credits_exhausted` (which never arrives if
            // the backend refuses to connect an out-of-credits account, leaving
            // the UI stuck on "Connecting…"). Empty string when unknown so JS
            // reads it as absent (wp_localize_script drops nulls/booleans).
            'creditsBalance' => (static function () {
                $info = Api::readLicenseInfoCache();
                if (is_array($info) && isset($info['credits']['balance']) && is_numeric($info['credits']['balance'])) {
                    return (string) (int) $info['credits']['balance'];
                }
                return '';
            })(),

            /* Who this site is connected AS, from the same cached response.
             *
             * The out-of-credits dialog offered everyone a "Buy credits"
             * button. Only the owner — or a member the owner has trusted with
             * the plan — can actually buy any; for everybody else that button
             * led to a billing page that refuses them, when what they needed
             * was the name of the person to ask. These two fields are what let
             * the dialog tell those cases apart.
             *
             * '1'/'0'/'' strings, not booleans: wp_localize_script drops real
             * booleans and nulls, so '' means "not known yet" (no cached
             * licence response) and the dialog falls back to the button, which
             * is the pre-existing behaviour. */
            /* All nine read off the one map resolved at the top of this method.
               '1'/'0'/'' strings, not booleans: wp_localize_script drops real
               booleans and nulls, and '' is the "not known" the React side
               already treats as "draw the control". */
            'memberRole' => $perms['role'] ?? '',
            'canBuyCredits' => $flag($perms, 'canBuyCredits'),
            'canHandoff' => $flag($perms, 'canHandoff'),
            /* An administrator never needs the grant (they could update from
               the Plugins screen), so the hint says yes for them whatever the
               map holds — the same two ways in restPluginUpdatePermissionCallback
               accepts. */
            'canUpdatePlugin' => current_user_can('update_plugins') ? '1' : $flag($perms, 'canUpdatePlugin'),

            /* `canMigrate` is one hint from two grants, because the destination
               cannot know whether the key about to be pasted came from a
               sandbox or a client site - that is a property of the SOURCE. See
               Security::currentMemberCanMigrate, which is what the route
               enforces. Unknown on either side leaves it unknown. */
            'canMigrate' => ($perms === null)
                ? ''
                : ((!empty($perms['canMigrateSites']) || !empty($perms['canMigrateSandbox'])) ? '1' : '0'),
            'canViewConnectors' => $flag($perms, 'canViewConnectors'),
            'canConnectConnectors' => $flag($perms, 'canConnectConnectors'),
            'canDisconnectConnectors' => $flag($perms, 'canDisconnectConnectors'),
            'canViewHosting' => $flag($perms, 'canViewHosting'),
            'canConnectHosting' => $flag($perms, 'canConnectHosting'),
            'canDisconnectHosting' => $flag($perms, 'canDisconnectHosting'),
            /* Referral programme: the tab and rail card follow the first, the
               link and share buttons the second. The backend's site-summary
               and site-share routes enforce the same two grants. */
            'canViewReferrals' => $flag($perms, 'canViewReferrals'),
            'canShareReferrals' => $flag($perms, 'canShareReferrals'),

            /* "What's new": what this user has already seen or closed, so the
               modal/banner decision is made on first paint with no request.
               JSON in a string: wp_localize_script mangles nested arrays. */
            'announcements' => (string) wp_json_encode(\WPOS\Chat\AnnouncementsApi::stateFor(get_current_user_id())),
            // The last good copy of the portal's "What's new" feed; the chat
            // refreshes it from the /announcements/feed route after load.
            'announcementsFeed' => (string) wp_json_encode(\WPOS\Chat\AnnouncementsApi::cachedFeed()),

            // Analytics consent (cast to string "1"/"0" — wp_localize_script drops booleans)
            'analyticsEnabled' => Settings::analyticsEnabled() ? '1' : '0',

            // Handoff branding. The colour is already applied as a CSS token via
            // wp_add_inline_style above — these are for the cases CSS can't cover
            // (canvas/inline SVG fills, and the logo in the React header). Empty
            // string when unset or outside handoff, so JS reads it as absent.
            // '1'/'0' string — wp_localize_script drops real booleans. Drives the
            // client-side settings lockout: chat can be re-exposed via show_chat,
            // but Settings must stay behind the handoff password either way.
            'handoffMode' => Security::isHandoffMode() ? '1' : '0',
            // '0' only when the backend reports Site Agents off; hides the tab.
            'siteAgentsAvailable' => \WPOS\SiteAgents\SiteAgents::backendEnabled() ? '1' : '0',

            /* Right-panel surfaces this handover withholds. JSON rather than a
               plain array because wp_localize_script stringifies array members
               and would turn an empty list into '' — the app has to be able to
               tell "nothing withheld" from "not sent". Empty outside handoff.

               Presentation only, and the app treats it that way: it decides
               what to draw. Anything that must hold against a client who opens
               devtools is enforced in the REST layer, which this does not and
               cannot replace. */
            'handoffHiddenPanels' => (string) wp_json_encode(Security::hiddenHandoffPanels()),
            'handoffLogoUrl' => Security::isHandoffMode()
                ? (string) get_option('wpos_handoff_logo_url', '')
                : '',
            'handoffPrimaryColor' => Security::isHandoffMode()
                ? SettingsApi::sanitizeHandoffPrimaryColor(get_option('wpos_handoff_primary_color', ''))
                : '',

            // PostHog session replay (account email = shared identity with user-app)
            // Per-tier project key: the option (set for beta/dev/try sites) wins,
            // production sites keep the current key.
            'posthogKey' => (string) apply_filters(
                'wpos_posthog_key',
                (string) get_option('wpos_posthog_key', '') ?: 'phc_WpD8BFKAYUNIpEUU7ggxUue33nwbYg36d2Qyx0AlmqD'
            ),
            'accountEmail' => get_transient('wpos_account_email_' . get_current_user_id()) ?: '',
            'accountId' => get_transient('wpos_account_id_' . get_current_user_id()) ?: '',
            // Read only by the bundled PostHog loader, and only after opt-in.
            // JSON in a string, like 'announcements' above.
            'posthogMeta' => (string) wp_json_encode([
                'pluginVersion' => WPOS_VERSION,
                // Matches the --release-version the release workflow uploads
                // source maps under, so stack traces resolve against this build.
                'release' => WPOS_VERSION . '+' . WPOS_BUILD_SHA,
                'backend' => Settings::getApiUrl(),
                'edition' => Edition::current(),
                // Origin only (no path/query, so no tokens).
                'siteUrl' => untrailingslashit(home_url()),
                'siteHost' => (string) wp_parse_url(home_url(), PHP_URL_HOST),
            ]),

            // i18n strings
            'strings' => self::getStrings(),
        ];
    }

    /**
     * Get translatable strings
     *
     * @return array
     */
    private static function getStrings(): array {
        return [
            // Connection status
            'connecting' => __('Connecting...', 'ai-agent-for-wpos'),
            'connected' => __('Connected', 'ai-agent-for-wpos'),
            'disconnected' => __('Disconnected', 'ai-agent-for-wpos'),
            'reconnecting' => __('Reconnecting...', 'ai-agent-for-wpos'),

            // Input
            'sendPlaceholder' => __('Type your message...', 'ai-agent-for-wpos'),
            'send' => __('Send', 'ai-agent-for-wpos'),
            'abort' => __('Stop', 'ai-agent-for-wpos'),

            // Permissions
            'approve' => __('Approve', 'ai-agent-for-wpos'),
            'deny' => __('Deny', 'ai-agent-for-wpos'),
            'permissionTitle' => __('Permission Required', 'ai-agent-for-wpos'),
            'toolRequest' => __('Claude wants to use:', 'ai-agent-for-wpos'),

            // Errors
            'errorConnection' => __('Failed to connect. Please try again.', 'ai-agent-for-wpos'),
            'errorToken' => __('Failed to get connection token.', 'ai-agent-for-wpos'),

            // Conversations
            'newChat' => __('New Chat', 'ai-agent-for-wpos'),
            'noChats' => __('No conversations yet', 'ai-agent-for-wpos'),
            'searchPlaceholder' => __('Search conversations...', 'ai-agent-for-wpos'),
            'loadMore' => __('Load More', 'ai-agent-for-wpos'),
            'deleteConfirm' => __('Are you sure you want to delete this conversation?', 'ai-agent-for-wpos'),

            // Time
            'today' => __('Today', 'ai-agent-for-wpos'),
            'yesterday' => __('Yesterday', 'ai-agent-for-wpos'),

            // Credits
            'credits' => __('Credits', 'ai-agent-for-wpos'),
            'creditsRemaining' => __('credits remaining', 'ai-agent-for-wpos'),

            // Actions
            'copy' => __('Copy', 'ai-agent-for-wpos'),
            'copied' => __('Copied!', 'ai-agent-for-wpos'),
            'retry' => __('Retry', 'ai-agent-for-wpos'),
            'cancel' => __('Cancel', 'ai-agent-for-wpos'),

            // Tool states
            'running' => __('Running...', 'ai-agent-for-wpos'),
            'completed' => __('Completed', 'ai-agent-for-wpos'),
            'failed' => __('Failed', 'ai-agent-for-wpos'),
            'pending' => __('Pending', 'ai-agent-for-wpos'),
        ];
    }

    /**
     * Layout direction of the chat app for this request: the user's
     * Settings → Language preference when they forced one, otherwise the
     * admin language's (is_rtl()). See TextDirection.
     */
    public static function textDirection(): string {
        return TextDirection::current();
    }

    /**
     * The React mount point. `dir` is set explicitly rather than inherited
     * from <html> so the app's direction is fixed before React paints, and
     * so CSS logical properties inside it resolve the same way everywhere.
     * Anything other than 'rtl' falls back to 'ltr'.
     */
    public static function mountPointHtml(string $dir): string {
        $dir = $dir === 'rtl' ? 'rtl' : 'ltr';
        return '<div id="wpos-chat-root" class="wpos-chat-app" dir="' . $dir . '"></div>';
    }

    /**
     * Render chat page
     */
    public static function renderPage(): void {
        if (!self::canView()) {
            self::renderAccessDenied();
            return;
        }

        // Check if React build exists
        $assetFile = WPOS_PATH . 'assets/chat-react/chat.asset.php';

        if (!file_exists($assetFile)) {
            // Fallback to legacy chat
            include WPOS_PATH . 'views/chat/chat-page.php';
            return;
        }

        /* Body class of THIS page. WP derives it from the hook suffix
           (admin-header.php: preg_replace('/[^a-z0-9_-]+/i', '-', $hook_suffix)),
           and the hook suffix in turn carries the parent menu's TITLE — so chat
           is body.toplevel_page_wpos normally but body.wpos_page_wpos
           in handoff mode, where AdminMenu re-parents it under the handoff screen.
           Deriving it here keeps the overflow rules below applying in both. */
        $bodyClass = preg_replace(
            '/[^a-z0-9_-]+/i',
            '-',
            (string) ($GLOBALS['hook_suffix'] ?? 'toplevel_page_' . self::MENU_SLUG)
        );

        // Render React mount point
        ?>
        <?php echo self::mountPointHtml(self::textDirection()); // phpcs:ignore WordPress.Security.EscapeOutput -- built from a two-value allowlist ?>
        <style>
            /* Hide WordPress admin footer on chat page */
            #wpfooter { display: none; }

            /* Suppress any horizontal scroll at the body / wp-admin container
               level. The React app is position:fixed and self-clips internally,
               but a wide WP admin notice or sibling element could still trigger
               body-level horizontal scroll during a splitter drag. Pinning the
               admin containers to overflow-x:hidden on this page guarantees
               only the React UI scrolls (and only where it explicitly opts in).
               $bodyClass is computed above so this keeps matching in handoff
               mode, where the page's body class is parent-title-derived. */
            html.wp-toolbar,
            body.<?php echo esc_attr($bodyClass); ?>,
            body.<?php echo esc_attr($bodyClass); ?> #wpwrap,
            body.<?php echo esc_attr($bodyClass); ?> #wpcontent,
            body.<?php echo esc_attr($bodyClass); ?> #wpbody,
            body.<?php echo esc_attr($bodyClass); ?> #wpbody-content,
            body.<?php echo esc_attr($bodyClass); ?> .wrap {
                overflow: hidden !important;
                max-width: 100vw !important;
                max-height: 100vh !important;
            }

            /* Full height chat container — dark theme. The offsets clear the
               WordPress admin menu, so they follow WordPress's direction
               (body.rtl puts the menu on the right), never the plugin's own:
               Settings → Language can make the app RTL inside an LTR admin. */
            #wpos-chat-root {
                position: fixed;
                top: 32px; /* WordPress admin bar height */
                left: 160px; /* WordPress admin menu width */
                right: 0;
                bottom: 0;
                overflow: hidden;
                background: var(--surface-canvas);
                color: var(--text-body);
                font-family: 'Reddit Sans', system-ui, sans-serif;
                border: none !important;
                outline: none !important;
                box-shadow: none !important;
            }

            /* Kill any WP-inherited seam border on the right panel wrapper */
            #wpos-chat-root [data-panel="right"] {
                border-inline-start: none !important;
            }

            /* Prevent WordPress admin textarea/input styles from flashing before React CSS loads */
            #wpos-chat-root input,
            #wpos-chat-root textarea,
            #wpos-chat-root select {
                background: none !important;
                border: none !important;
                box-shadow: none !important;
                outline: none !important;
                color: inherit !important;
                font-family: inherit !important;
            }
            #wpos-chat-root button {
                background: none !important;
                box-shadow: none !important;
                outline: none !important;
                color: inherit !important;
                font-family: inherit !important;
            }
            #wpos-chat-root *,
            #wpos-chat-root *::before,
            #wpos-chat-root *::after {
                box-sizing: border-box;
            }

            /* Collapsed menu adjustment */
            .folded #wpos-chat-root {
                left: 36px;
            }

            /* RTL admin language: the menu is on the right. */
            body.rtl #wpos-chat-root {
                left: 0;
                right: 160px;
            }
            body.rtl.folded #wpos-chat-root {
                right: 36px;
            }

            /* Mobile adjustments */
            @media screen and (max-width: 782px) {
                #wpos-chat-root {
                    top: 46px;
                    left: 0;
                }
                body.rtl #wpos-chat-root {
                    right: 0;
                }
            }

            /* Hide admin notices on chat page */
            .wrap > .notice,
            .wrap > .updated,
            .wrap > .error {
                display: none;
            }
        </style>
        <?php
    }

    /**
     * Render access denied message
     */
    private static function renderAccessDenied(): void {
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('WPOS Chat', 'ai-agent-for-wpos'); ?></h1>
            <div class="notice notice-error">
                <p>
                    <?php if (Security::isHandoffMode()): ?>
                        <?php esc_html_e('Chat is not available in handoff mode.', 'ai-agent-for-wpos'); ?>
                        <a href="<?php echo esc_url(admin_url('admin.php?page=wpos-settings')); ?>">
                            <?php esc_html_e('Go to Settings', 'ai-agent-for-wpos'); ?>
                        </a>
                    <?php elseif (!Security::isConfigured()): ?>
                        <?php /* The licence lives on Settings, which is
                                 administrator-only. Offering the link to someone
                                 who cannot open it turns a fixable problem into a
                                 dead end — they click, get "you are not allowed
                                 to access this page", and have been told nothing
                                 they can act on. Non-admins get the one sentence
                                 that IS actionable for them instead. */ ?>
                        <?php if (current_user_can(AdminMenu::CAPABILITY)): ?>
                            <?php esc_html_e('Please configure your license key to use WPOS Chat.', 'ai-agent-for-wpos'); ?>
                            <a href="<?php echo esc_url(admin_url('admin.php?page=wpos-settings')); ?>">
                                <?php esc_html_e('Configure License', 'ai-agent-for-wpos'); ?>
                            </a>
                        <?php else: ?>
                            <?php esc_html_e('This site is not connected to WPOS yet. Ask a site administrator to enter the license key, then reload this page.', 'ai-agent-for-wpos'); ?>
                        <?php endif; ?>
                    <?php elseif (!Security::hasValidLicense()): ?>
                        <?php if (current_user_can(AdminMenu::CAPABILITY)): ?>
                            <?php esc_html_e('Your license is invalid or expired.', 'ai-agent-for-wpos'); ?>
                            <a href="<?php echo esc_url(admin_url('admin.php?page=wpos-settings')); ?>">
                                <?php esc_html_e('Check License', 'ai-agent-for-wpos'); ?>
                            </a>
                        <?php else: ?>
                            <?php esc_html_e('This site\'s WPOS license is invalid or expired. Ask a site administrator to check it, then reload this page.', 'ai-agent-for-wpos'); ?>
                        <?php endif; ?>
                    <?php else: ?>
                        <?php esc_html_e('You do not have permission to access this page.', 'ai-agent-for-wpos'); ?>
                    <?php endif; ?>
                </p>
            </div>
        </div>
        <?php
    }

    /**
     * Get chat page URL
     *
     * @return string
     */
    public static function getUrl(): string {
        return admin_url('admin.php?page=wpos');
    }

    /**
     * Check if a plugin update is available
     */
    private static function isUpdateAvailable(): bool {
        // Dev/staging installs (localhost, *.trycloudflare.com, .local/.test,
        // staging.* …) run intentionally-behind builds — never nag them to
        // "update" to the production release, which would overwrite the dev
        // build. Honors the SAME staging detection the licence/domain-lock uses.
        if (\WPOS\Security\DomainLock::isStagingDomain(\WPOS\Security\DomainLock::getCurrentDomain())) {
            return false;
        }
        $transient = get_site_transient('update_plugins');
        return is_object($transient)
            && !empty($transient->response[WPOS_BASENAME]);
    }

    /**
     * Get available update version (empty string if none)
     */
    private static function getAvailableVersion(): string {
        // Match isUpdateAvailable(): no advertised version on dev/staging.
        if (\WPOS\Security\DomainLock::isStagingDomain(\WPOS\Security\DomainLock::getCurrentDomain())) {
            return '';
        }
        $transient = get_site_transient('update_plugins');
        if (!is_object($transient) || empty($transient->response[WPOS_BASENAME])) {
            return '';
        }
        $entry = $transient->response[WPOS_BASENAME];
        return is_object($entry) ? ($entry->new_version ?? '') : '';
    }

    /**
     * Get connection token for WebSocket/API authentication
     *
     * Checks cache first, then fetches from backend if needed.
     *
     * @return string The JWT token, or empty string if unavailable
     */
    private static function getConnectionToken(): string {
        // Trigger MCP resync if needed (e.g. an integration key changed in settings)
        // This must run before the cache check so settings changes propagate immediately
        if (Api::needsMcpResync()) {
            Api::forceMcpResync();
        }

        // Check cached token first. A cached token exists only because the
        // backend issued one within the last 14 minutes, i.e. it accepts this
        // site — so clear any stale connection-rejected flag here too. Without
        // this, a flag set by one failed mint kept forcing needsLicense="1"
        // (and the "Time to reconnect" screen) on a site that had already
        // recovered via the REST /token route.
        $cachedToken = get_transient('wpos_connection_token_' . get_current_user_id());
        if ($cachedToken) {
            // A token minted before the site was disconnected from the dashboard
            // stays cached for 14 minutes, so the first load after "Connect Site"
            // rendered the full chat on a dead licence and only a reload showed
            // "Time to reconnect". Ask the licence itself (rate-limited to once
            // per 5 minutes by inlineRevalidate); only an explicit 'invalid'
            // detaches, 'error'/'skipped' leave a working site alone.
            if (Security::licenseVerdict() === 'invalid') {
                delete_transient('wpos_connection_token_' . get_current_user_id());
                set_transient('wpos_connection_rejected', 1, DAY_IN_SECONDS);
                delete_transient('wpos_license_status');
                Api::clearLicenseInfoCache();
                Security::recordLicenseAudit('license_gate_closed', [
                    'source'  => 'cached_token_revalidate',
                    'verdict' => 'invalid',
                ]);
                return '';
            }
            delete_transient('wpos_connection_rejected');
            return $cachedToken;
        }

        // Need to fetch new token from backend
        $licenseKey = Security::getLicenseKey();
        if (empty($licenseKey)) {
            return '';
        }

        $currentUser = wp_get_current_user();
        $defaultApiUrl = \WPOS\Core\LegacyProtocol::API_HOST;
        $apiUrl = Settings::getApiUrl();
        // Whether this request is going to a dev/staging override rather than
        // the real production endpoint — see the 401/403 branch below (kanban
        // #909): a custom endpoint legitimately not recognizing this site's
        // license is an expected "wrong environment" outcome, not proof the
        // license itself was revoked.
        $isCustomApiUrl = !empty($apiUrl) && rtrim($apiUrl, '/') !== $defaultApiUrl;
        if (empty($apiUrl)) {
            $apiUrl = $defaultApiUrl;
        }

        $response = wp_remote_post(rtrim($apiUrl, '/') . '/api/license/token', [
            'timeout' => 10,
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                \WPOS\Core\LegacyProtocol::HEADER_SITE => home_url(),
                \WPOS\Core\LegacyProtocol::HEADER_VERSION => WPOS_VERSION,
            ],
            'body' => wp_json_encode([
                'licenseKey' => $licenseKey,
                'siteUrl' => home_url(),
                'userId' => get_current_user_id(),
                'userEmail' => $currentUser->user_email,
                'userName' => $currentUser->display_name,
            ]),
            'sslverify' => true,
        ]);

        if (is_wp_error($response)) {
            Security::logEvent('token_fetch_error', [
                'error' => $response->get_error_message(),
            ]);
            return '';
        }

        $code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if ($code !== 200 || empty($data['token'])) {
            Security::logEvent('token_fetch_failed', [
                'code' => $code,
                'response' => $data,
            ]);
            // Auth/registration rejection (NOT a transient network/5xx blip):
            // the backend refuses to issue a WS token because this site/license
            // is no longer registered or accepted (e.g. went live on a new
            // domain, removed from dashboard, license revoked). Without a token
            // the WS can never authenticate, so the user would otherwise sit on
            // "Connecting…" forever with no way to reconnect. Flag it + drop the
            // stale "valid" caches so needsLicense flips to "1" and the app shows
            // LicenseOnboarding (reconnect). Only on 401/403 — 5xx/timeouts are
            // transient and must NOT bounce a working user to onboarding. The
            // flag is cleared on the next successful token fetch (below) and on
            // license (re)activation.
            //
            // Skipped entirely when $isCustomApiUrl (kanban #909): a dev/
            // staging override naturally doesn't recognize a production
            // license, so its 401/403 means "wrong environment," not "license
            // revoked." Without this guard, saving a custom API URL would
            // poison the cached license status on the very next token fetch
            // and force the user into the reconnect screen even though their
            // real license/session was never touched.
            //
            // CORROBORATED, never assumed (see Security::licenseVerdict).
            // A 401/403 from this endpoint is not an answer to the licence
            // question. generateSiteToken refuses for things that have nothing
            // to do with whether the key is good — an operator hold on the
            // site, a site row that has not caught up, a WordPress user bound
            // to a different member — and until the backend was taught to
            // answer 503, every internal failure it had arrived here as a 403
            // too. Closing a DAY-long gate on one of those took a customer
            // whose key was valid the whole time to "Time to reconnect", and
            // the only way back was to reload until a mint happened to work.
            //
            // So ask the licence itself and act on what it says. Only an
            // explicit `valid: false` detaches; 'error' and 'skipped' mean the
            // question went unanswered, and an unanswered question is not
            // grounds to take a working site off the air. The stored key is
            // never touched on any of these paths — only the user, via
            // Settings → Clear license, removes a key.
            if (($code === 401 || $code === 403) && !$isCustomApiUrl) {
                $verdict = Security::licenseVerdict();

                if ($verdict === 'invalid') {
                    set_transient('wpos_connection_rejected', 1, DAY_IN_SECONDS);
                    delete_transient('wpos_license_status');
                    Api::clearLicenseInfoCache();
                    Security::recordLicenseAudit('license_gate_closed', [
                        'source'    => 'ws_token_rejected',
                        'http_code' => $code,
                        'verdict'   => $verdict,
                    ]);
                } else {
                    // Logged rather than silent: this is the branch that now
                    // keeps a site online through a rejection, so when one does
                    // turn out to be real, the audit log has to show how long
                    // it went unconfirmed and why. Reads as
                    // `wp option get wpos_license_audit_log`.
                    Security::recordLicenseAudit('token_rejection_unconfirmed', [
                        'source'    => 'ws_token_rejected',
                        'http_code' => $code,
                        'verdict'   => $verdict,
                    ]);
                }
            }
            return '';
        }

        // Token issued — the site is registered and accepted again, so clear any
        // prior connection-rejected flag so the app leaves the reconnect screen.
        delete_transient('wpos_connection_rejected');

        // Cache token (14 minutes, token expires at 15)
        set_transient(
            'wpos_connection_token_' . get_current_user_id(),
            $data['token'],
            840
        );

        // Cache account email for PostHog identity
        if (!empty($data['accountEmail'])) {
            set_transient(
                'wpos_account_email_' . get_current_user_id(),
                $data['accountEmail'],
                840
            );
        }

        // Cache account ID for the PostHog "agency" group
        if (!empty($data['accountId'])) {
            set_transient(
                'wpos_account_id_' . get_current_user_id(),
                $data['accountId'],
                840
            );
        }

        return $data['token'];
    }
}
