<?php
/**
 * Admin Menu Registration
 *
 * @package WPOS
 */

namespace WPOS\Admin;

defined('ABSPATH') || exit;

use WPOS\Elementor\PageHelper;
use WPOS\Chat\Security;
use WPOS\Chat\Settings as ChatSettings;
use WPOS\Chat\SettingsApi;

/**
 * Handles WordPress admin menu registration
 */
class AdminMenu {

    /**
     * Menu slug (top-level, also used as Chat page slug)
     */
    const MENU_SLUG = 'wpos';

    /**
     * Capability required for the ADMIN surfaces — Settings, Widgets, Snippets,
     * Optimization, SEO. These configure the site and hold the licence key, the
     * API URL and the handoff switches, so they stay administrator-only.
     */
    const CAPABILITY = 'manage_options';

    /**
     * Capability required for the WORKING surface — the top-level item and Chat.
     *
     * Split from CAPABILITY because the two answer different questions. Settings
     * asks "may you reconfigure this site"; Chat asks "may you do work on it".
     * Every menu here used to ask the first question, which made the plugin
     * administrator-only in its entirety — an Author or Editor handed their own
     * WordPress account for this site signed in and found no WPOS menu at all,
     * because add_menu_page() never fired for them.
     *
     * That is the whole point of per-member WordPress accounts: the person works
     * under their own name, so their account is deliberately NOT an admin. Gating
     * chat on manage_options makes the assignment model unusable by design.
     *
     * `edit_posts` is the floor for someone who is meant to produce work on the
     * site — Author and above have it, Subscriber does not.
     */
    const CHAT_CAPABILITY = self::WPOS_CAPABILITY;

    /**
     * "May use WPOS" — the one permission the dashboard's user picker shows.
     *
     * Unset on a user and on their role, it falls back to `edit_posts`
     * (grantWposByDefault), so every site behaves exactly as before until
     * somebody ticks or unticks it: an Author keeps WPOS, a Subscriber does not.
     * Set per user it wins either way, which is the point — a Subscriber can be
     * given WPOS and an Editor can be kept out of it without changing roles.
     */
    const WPOS_CAPABILITY = 'use_wpos';

    /**
     * user_has_cap: fill in `use_wpos` from `edit_posts` when neither the
     * user nor their role says anything about it. An explicit false stays false.
     * The roles endpoint runs a bare role's list through this too, so the
     * dashboard ticks the WPOS box from the role and the backend's grant
     * ceiling reads the same answer.
     *
     * @param array<string, bool> $allcaps
     * @return array<string, bool>
     */
    public static function grantWposByDefault(array $allcaps): array {
        if (!array_key_exists(self::WPOS_CAPABILITY, $allcaps)) {
            $allcaps[self::WPOS_CAPABILITY] = !empty($allcaps['edit_posts']);
        }
        return $allcaps;
    }

    /**
     * The capability that decides who sees Chat, filterable so a site can tighten
     * it (back to `manage_options`) or point it at a custom capability granted
     * only to assigned users.
     */
    public static function chatCapability(): string {
        /**
         * Filter the capability required to see the WPOS chat surface.
         *
         * @param string $capability Default 'use_wpos' (edit_posts unless set per user).
         */
        return (string) apply_filters('wpos_chat_capability', self::CHAT_CAPABILITY);
    }

    /**
     * Dashboard "overview" box with a CTA into chat. Listed in Screen Options
     * like any other dashboard widget. Skipped when chat is hidden (handoff).
     */
    public function registerDashboardWidget(): void {
        if (!current_user_can(self::chatCapability())) {
            return;
        }
        if (Security::isHandoffMode() && !get_option('wpos_handoff_show_chat', false)) {
            return;
        }
        $title = Security::isHandoffMode() ? __('WPOS', 'ai-agent-for-wpos') : __('WPOS AI', 'ai-agent-for-wpos');
        wp_add_dashboard_widget(
            'wpos_dashboard_widget',
            $title,
            [$this, 'renderDashboardWidget']
        );
        wp_enqueue_style(
            'wpos-ewb-dashboard-widget',
            WPOS_URL . 'assets/admin/css/dashboard-widget.css',
            [],
            WPOS_VERSION
        );
        // Not forced to the top: WordPress places it, and the user can move or hide it.
    }

    public function renderDashboardWidget(): void {
        $icon = WPOS_URL . 'assets/admin/icons/wpos-default.svg';
        $url  = admin_url('admin.php?page=' . self::MENU_SLUG);
        ?>
        <div class="wpos-dw">
            <div class="wpos-dw__head">
                <span class="wpos-dw__icon"><img src="<?php echo esc_url($icon); ?>" alt=""></span>
                <h3 class="wpos-dw__title"><?php esc_html_e('WPOS AI chat', 'ai-agent-for-wpos'); ?></h3>
            </div>
            <p class="wpos-dw__desc"><?php esc_html_e('Use the chat to create pages, edit content and manage this site.', 'ai-agent-for-wpos'); ?></p>
            <a class="button wpos-dw__cta" href="<?php echo esc_url($url); ?>"><?php esc_html_e('Open chat', 'ai-agent-for-wpos'); ?><span class="wpos-dw__arrow" aria-hidden="true">→</span></a>
        </div>
        <?php
    }

    /**
     * Register admin menu — single "WPOS" top-level menu
     */
    public function register(): void {
        // Sidebar menu-icon stylesheet — must load on every admin page since
        // the WP sidebar is always visible. Handles hover + active state swaps
        // for the icon registered below; see assets/admin/css/menu-icon.css.
        add_action('admin_enqueue_scripts', static function (): void {
            wp_enqueue_style(
                'wpos-ewb-menu-icon',
                WPOS_URL . 'assets/admin/css/menu-icon.css',
                [],
                WPOS_VERSION
            );
        });

        add_action('wp_dashboard_setup', [$this, 'registerDashboardWidget']);

        $handoffMode = Security::isHandoffMode();

        // Same opt-in shape as show_widgets/show_snippets below: outside handoff
        // chat is always on; inside handoff it is off unless the partner opted
        // this site back in. Defaults false — hiding chat is the point of handoff.
        $showChat = !$handoffMode || get_option('wpos_handoff_show_chat', false);

        // Menu title changes in handoff mode (remove AI branding)
        $menuTitle = $handoffMode
            ? __('WPOS', 'ai-agent-for-wpos')
            : __('WPOS AI', 'ai-agent-for-wpos');

        // The top-level page follows handoff, not chat. While handoff is on the
        // sidebar item must land on the handoff screen (views/chat/handoff-unlock.php)
        // — "Disable Handoff Mode" plus the "Available to you" cards for whatever
        // the agency left switched on. That screen is the ONLY route back to
        // admin access, and every WPOS submenu row is CSS-hidden from the
        // sidebar (see admin_head below), so if the top-level item goes to chat
        // instead there is no clickable path to it at all.
        //
        // With show_chat on, Chat stays registered as a submenu under the
        // handoff slug — it keeps working via ?page=wpos and via the
        // Chat card on the handoff screen. Re-parenting changes the page's
        // hook suffix (and body class) from `toplevel_page_wpos` to
        // `wpos-settings_page_wpos`; ReactChatPage::enqueueAssets
        // whitelists that third hook, and its page CSS matches the body class.
        $topLevelCallback = $handoffMode
            ? [$this, 'renderSettings']
            : [ReactChatPage::class, 'renderPage'];

        $topLevelSlug = $handoffMode
            ? 'wpos-settings'
            : self::MENU_SLUG;

        /* In handoff mode the top-level item IS the settings/handoff screen —
           "the ONLY route back to admin access", per the note above — so it keeps
           the administrator gate. Outside handoff the top-level item is Chat, and
           gating that on manage_options is what hid the plugin from every
           non-admin the site was assigned to. WP renders a parent only if its own
           capability passes, so this has to be lowered here or the Chat submenu
           below is unreachable no matter what capability it carries. */
        $topLevelCapability = $handoffMode
            ? self::CAPABILITY
            : self::chatCapability();

        // Top-level menu
        add_menu_page(
            $menuTitle,
            $menuTitle,
            $topLevelCapability,
            $topLevelSlug,
            $topLevelCallback,
            // 'none' skips WP's <img> tag (which would render our 500×500 SVG
            // at intrinsic size and bleed across the page). The icon — and its
            // hover/active swaps — is painted purely via background-image in
            // assets/admin/css/menu-icon.css.
            'none',
            58
        );

        // Chat submenu (replaces auto-generated first submenu)
        if ($showChat) {
            add_submenu_page(
                $topLevelSlug,
                __('Chat', 'ai-agent-for-wpos'),
                __('Chat', 'ai-agent-for-wpos'),
                // The working surface, not an admin one — same gate as the
                // top-level item so an assigned Author/Editor can actually reach
                // it. Settings below deliberately keeps self::CAPABILITY.
                self::chatCapability(),
                self::MENU_SLUG,
                [ReactChatPage::class, 'renderPage']
            );
        }

        // Widgets list — hidden page (accessed via Code tab in chat interface)
        // Hidden pages use an empty parent: null made core 6.9 pass null to
        // plugin_basename() (PHP 8.1+ deprecation on every admin request).
        if (!$handoffMode || get_option('wpos_handoff_show_widgets', true)) {
            add_submenu_page(
                '',
                __('All Widgets', 'ai-agent-for-wpos'),
                __('Widgets', 'ai-agent-for-wpos'),
                self::CAPABILITY,
                'wpos-widgets',
                [$this, 'renderWidgetList']
            );
        }

        // Add New widget — hidden page (accessible via direct URL only)
        if (!$handoffMode) {
            add_submenu_page(
                '',
                __('Add New Widget', 'ai-agent-for-wpos'),
                __('Add New', 'ai-agent-for-wpos'),
                self::CAPABILITY,
                'wpos-widget-new',
                [$this, 'renderWidgetEditor']
            );
        }

        // Snippets list — hidden page (accessed via Code tab in chat interface)
        if (!$handoffMode || get_option('wpos_handoff_show_snippets', true)) {
            add_submenu_page(
                '',
                __('Code Snippets', 'ai-agent-for-wpos'),
                __('Snippets', 'ai-agent-for-wpos'),
                self::CAPABILITY,
                'wpos-snippets',
                [$this, 'renderSnippetList']
            );

            // Snippet execution audit log — hidden page, reached from the
            // snippet list. Follows the same visibility as Snippets.
            add_submenu_page(
                '',
                __('Snippet Activity', 'ai-agent-for-wpos'),
                __('Snippet Activity', 'ai-agent-for-wpos'),
                self::CAPABILITY,
                'wpos-snippet-runs',
                [$this, 'renderSnippetRunList']
            );
        }

        // Plugin file editor — hidden page (admin-only, not exposed to
        // handoff/member accounts; there's no chat-tab entry point, it's
        // reached only via direct URL from an administrator). Actually
        // guarded by !$handoffMode (unlike its neighbours above, this one
        // has no "or show anyway" fallback — there is no legitimate reason
        // to expose it to a handed-off session). Capability is edit_plugins,
        // not self::CAPABILITY (manage_options), so a host that disabled
        // code editing (DISALLOW_FILE_EDIT/DISALLOW_FILE_MODS) hides this
        // page the same way it hides WordPress's own plugin editor.
        if (!$handoffMode && \WPOS\Core\Edition::allows('file_editor')) {
            add_submenu_page(
                '',
                __('File Editor', 'ai-agent-for-wpos'),
                __('File Editor', 'ai-agent-for-wpos'),
                'edit_plugins',
                'wpos-file-editor',
                [$this, 'renderFileEditor']
            );
        }

        // Optimization submenu — hidden in handoff mode
        if (!$handoffMode) {
            add_submenu_page(
                $topLevelSlug,
                __('Optimization', 'ai-agent-for-wpos'),
                __('Optimization', 'ai-agent-for-wpos'),
                self::CAPABILITY,
                'wpos-optimization',
                [$this, 'renderOptimization']
            );
        }

        // SEO submenu — hidden in handoff mode
        if (!$handoffMode) {
            add_submenu_page(
                $topLevelSlug,
                __('SEO', 'ai-agent-for-wpos'),
                __('SEO', 'ai-agent-for-wpos'),
                self::CAPABILITY,
                'wpos-seo',
                [$this, 'renderSeo']
            );
        }

        // Settings submenu — always visible
        // In handoff mode, this is the first submenu replacing the auto-generated one
        add_submenu_page(
            $topLevelSlug,
            __('Settings', 'ai-agent-for-wpos'),
            __('Settings', 'ai-agent-for-wpos'),
            self::CAPABILITY,
            'wpos-settings',
            [$this, 'renderSettings']
        );

        // Hidden pages — Edit Widget (follows same visibility as Widgets submenu)
        if (!$handoffMode || get_option('wpos_handoff_show_widgets', true)) {
            add_submenu_page(
                '',
                __('Edit Widget', 'ai-agent-for-wpos'),
                __('Edit Widget', 'ai-agent-for-wpos'),
                self::CAPABILITY,
                'wpos-widget-edit',
                [$this, 'renderWidgetEditor']
            );
        }

        // Hidden pages — Edit Snippet (follows same visibility as Snippets submenu)
        if (!$handoffMode || get_option('wpos_handoff_show_snippets', true)) {
            add_submenu_page(
                '',
                __('Edit Snippet', 'ai-agent-for-wpos'),
                __('Edit Snippet', 'ai-agent-for-wpos'),
                self::CAPABILITY,
                'wpos-snippet-edit',
                [$this, 'renderSnippetEditor']
            );
        }

        // Hidden pages — New Snippet (hidden in handoff mode, same as Add New widget)
        if (!$handoffMode) {
            add_submenu_page(
                '',
                __('New Snippet', 'ai-agent-for-wpos'),
                __('New Snippet', 'ai-agent-for-wpos'),
                self::CAPABILITY,
                'wpos-snippet-new',
                [$this, 'renderSnippetEditor']
            );
        }

        // The hidden pages above (null parent) have no menu row that
        // get_admin_page_title() can find, so admin-header.php passed a null
        // $title to strip_tags() (a deprecation notice on PHP 8.1+). Give it
        // the page title they were registered with.
        add_action('current_screen', static function (): void {
            global $title, $plugin_page, $submenu;
            if (!empty($title) || !is_string($plugin_page) || empty($submenu[''])) {
                return;
            }
            foreach ($submenu[''] as $item) {
                if (($item[2] ?? null) === $plugin_page && strpos($plugin_page, 'wpos') === 0) {
                    $title = (string) ($item[3] ?? $item[0]);
                    return;
                }
            }
        });

        /*
         * Hide every WPOS submenu row from the sidebar — no inline
         * expansion when on a WPOS sub-page, no hover fly-out, no
         * dropdown, no fly-out notch/arrow. Just the bare top-level
         * "WPOS" icon. The pages themselves stay registered via
         * add_submenu_page above so direct URLs (`?page=wpos-settings`,
         * etc.) still route to their callbacks — only the sidebar
         * presentation is suppressed. Inline CSS via `admin_head` so the
         * rule isn't subject to CSS-file cache busting.
         *
         * Two distinct WP-core selectors need to be neutralized:
         *   1. .wp-submenu — the submenu list itself (and its header).
         *   2. li.wp-has-submenu.wp-not-current-submenu:hover::after — the
         *      fly-out notch (an absolutely-positioned 8px transparent
         *      border triangle drawn next to the icon on hover/focus).
         *      Lives on the <li> itself, not on .wp-submenu, so hiding
         *      the submenu alone leaves the notch flashing on hover.
         *      Source: wp-admin/css/admin-menu.css lines 365–386.
         */
        add_action('admin_head', static function (): void {
            // WP gives toplevel menu li both an id and a class derived from
            // the page slug (e.g. id="toplevel_page_wpos" +
            // class="toplevel_page_wpos"). Build selectors against
            // every WPOS-registered slug we surface so each individual
            // selector carries an id (specificity 0,1,1,X) — guarantees the
            // rule beats any WP-core selector even before the !important
            // tiebreaker kicks in.
            $slugs = [
                'wpos',
                'wpos-settings', // top-level in handoff mode
            ];

            $idSelectors = [];
            $idHoverAfter = [];
            $idFocusAfter = [];
            $idHoverBefore = [];
            $idArrow = [];
            $idFoldedHoverAfter = [];
            $idFoldedFocusAfter = [];
            $idAutoFoldHoverAfter = [];
            $idAutoFoldFocusAfter = [];
            // Current-state notch lives on the <a> inside the li (not on the
            // li itself). Source: wp-admin/css/admin-menu.css:339-360.
            $idCurrentAfter = [];
            foreach ($slugs as $slug) {
                $idSelectors[] = "#adminmenu li#toplevel_page_{$slug} .wp-submenu";
                $idHoverAfter[] = "#adminmenu li#toplevel_page_{$slug}:hover::after";
                $idHoverAfter[] = "#adminmenu li#toplevel_page_{$slug}.opensub:hover::after";
                $idFocusAfter[] = "#adminmenu li#toplevel_page_{$slug}:focus-within::after";
                $idHoverBefore[] = "#adminmenu li#toplevel_page_{$slug}:hover::before";
                $idArrow[] = "#adminmenu li#toplevel_page_{$slug} .wp-menu-arrow";
                $idArrow[] = "#adminmenu li#toplevel_page_{$slug} .wp-menu-arrow div";
                $idFoldedHoverAfter[] = ".folded #adminmenu li#toplevel_page_{$slug}:hover::after";
                $idFoldedFocusAfter[] = ".folded #adminmenu li#toplevel_page_{$slug}:focus-within::after";
                $idAutoFoldHoverAfter[] = ".auto-fold #adminmenu li#toplevel_page_{$slug}:hover::after";
                $idAutoFoldFocusAfter[] = ".auto-fold #adminmenu li#toplevel_page_{$slug}:focus-within::after";

                // Current-state notch ::after on the <a> element. Covers
                // base + folded + auto-fold variants. The "a" wildcard
                // matches both a.current and a.wp-has-current-submenu (both
                // classes the WP CSS targets — see source link above).
                $idCurrentAfter[] = "ul#adminmenu li#toplevel_page_{$slug} > a::after";
                $idCurrentAfter[] = "ul#adminmenu li#toplevel_page_{$slug} a.current::after";
                $idCurrentAfter[] = "ul#adminmenu li#toplevel_page_{$slug} a.wp-has-current-submenu::after";
                $idCurrentAfter[] = ".folded ul#adminmenu li#toplevel_page_{$slug} > a::after";
                $idCurrentAfter[] = ".folded ul#adminmenu li#toplevel_page_{$slug} a.current::after";
                $idCurrentAfter[] = ".folded ul#adminmenu li#toplevel_page_{$slug} a.wp-has-current-submenu::after";
                $idCurrentAfter[] = ".auto-fold ul#adminmenu li#toplevel_page_{$slug} > a::after";
                $idCurrentAfter[] = ".auto-fold ul#adminmenu li#toplevel_page_{$slug} a.current::after";
                $idCurrentAfter[] = ".auto-fold ul#adminmenu li#toplevel_page_{$slug} a.wp-has-current-submenu::after";
            }

            // phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- static CSS; selectors are built only from the hard-coded menu slugs above, no request data
            echo "<style id=\"wpos-menu-suppress\">\n"
                /* 1. Submenu list — hide across every WP "open"/"current" state. */
                . implode(",", $idSelectors)
                . ",#adminmenu li[class*=\"toplevel_page_wpos\"] .wp-submenu,"
                . "#adminmenu li[class*=\"toplevel_page_wpos\"]:hover .wp-submenu,"
                . "#adminmenu li[class*=\"toplevel_page_wpos\"].opensub .wp-submenu,"
                . "#adminmenu li[class*=\"toplevel_page_wpos\"].wp-has-current-submenu .wp-submenu,"
                . "#adminmenu li[class*=\"toplevel_page_wpos\"].wp-menu-open .wp-submenu{display:none !important;visibility:hidden !important;}\n"
                /* 2. Fly-out notch (::after) + companion ::before — kill the
                      pseudos across every state and folded-mode variant. WP
                      core sets `content: " "` on hover/focus-within; we set
                      `content: none !important` to prevent the pseudo from
                      being generated at all. */
                . implode(",", array_merge(
                    $idHoverAfter,
                    $idFocusAfter,
                    $idHoverBefore,
                    $idFoldedHoverAfter,
                    $idFoldedFocusAfter,
                    $idAutoFoldHoverAfter,
                    $idAutoFoldFocusAfter
                ))
                . ",#adminmenu li[class*=\"toplevel_page_wpos\"]:hover::after"
                . ",#adminmenu li[class*=\"toplevel_page_wpos\"]:focus-within::after"
                . ",#adminmenu li[class*=\"toplevel_page_wpos\"].opensub:hover::after"
                . ",.folded #adminmenu li[class*=\"toplevel_page_wpos\"]:hover::after"
                . ",.folded #adminmenu li[class*=\"toplevel_page_wpos\"]:focus-within::after"
                . ",.auto-fold #adminmenu li[class*=\"toplevel_page_wpos\"]:hover::after"
                . ",.auto-fold #adminmenu li[class*=\"toplevel_page_wpos\"]:focus-within::after{"
                . "content:none !important;display:none !important;border:0 !important;background:transparent !important;}\n"
                /* 3. wp-menu-arrow — the small current-page indicator WP
                      injects on the active submenu's parent toplevel li.
                      Visually distinct from the fly-out notch but easy to
                      mistake for it. Kill it too. */
                . implode(",", $idArrow)
                . ",#adminmenu li[class*=\"toplevel_page_wpos\"] .wp-menu-arrow"
                . ",#adminmenu li[class*=\"toplevel_page_wpos\"] .wp-menu-arrow div{"
                . "display:none !important;}\n"
                /* 4. Current-state notch — drawn as ::after on the <a>
                      inside the li when you're ON a WPOS page (active
                      blue highlight). Different element + selector from
                      groups 1-3. Source: wp-admin/css/admin-menu.css:339-360. */
                . implode(",", $idCurrentAfter)
                . ",ul#adminmenu li[class*=\"toplevel_page_wpos\"] > a::after"
                . ",ul#adminmenu li[class*=\"toplevel_page_wpos\"] a.current::after"
                . ",ul#adminmenu li[class*=\"toplevel_page_wpos\"] a.wp-has-current-submenu::after"
                . ",.folded ul#adminmenu li[class*=\"toplevel_page_wpos\"] > a::after"
                . ",.auto-fold ul#adminmenu li[class*=\"toplevel_page_wpos\"] > a::after{"
                . "content:none !important;display:none !important;border:0 !important;background:transparent !important;}\n"
                . "</style>\n";
            // phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
        });
    }

    /**
     * Render a WPOS admin page in the user's Settings → Language direction.
     * With the default ('auto') no wrapper is printed and the page renders
     * exactly as before; a forced direction that differs from the admin
     * language wraps the page content in dir="".
     */
    private function withDirection(callable $render): void {
        $direction = TextDirection::current();
        $wordpress = TextDirection::wordpress();
        echo TextDirection::pageWrapperOpen($direction, $wordpress); // phpcs:ignore WordPress.Security.EscapeOutput -- fixed markup, two-value allowlist
        $render();
        echo TextDirection::pageWrapperClose($direction, $wordpress); // phpcs:ignore WordPress.Security.EscapeOutput -- fixed markup
    }

    /**
     * Render optimization dashboard page
     */
    public function renderOptimization(): void {
        $this->withDirection(fn () => (new OptimizationPage())->render());
    }

    /**
     * Render SEO dashboard page
     */
    public function renderSeo(): void {
        $this->withDirection(fn () => (new SeoPage())->render());
    }

    /**
     * Render widget list page
     */
    public function renderWidgetList(): void {
        $this->withDirection(fn () => (new WidgetList())->render());
    }

    /**
     * Render widget editor page
     */
    public function renderWidgetEditor(): void {
        $this->withDirection(fn () => (new WidgetEditor())->render());
    }

    /**
     * Render snippet list page
     */
    public function renderSnippetList(): void {
        $this->withDirection(fn () => (new SnippetList())->render());
    }

    /**
     * Render snippet execution audit log page
     */
    public function renderSnippetRunList(): void {
        $this->withDirection(fn () => (new SnippetRunList())->render());
    }

    /**
     * Get snippet activity (audit log) URL
     *
     * @return string
     */
    public static function getSnippetRunsUrl(): string {
        return admin_url('admin.php?page=wpos-snippet-runs');
    }

    /**
     * Render snippet editor page
     */
    public function renderSnippetEditor(): void {
        $this->withDirection(fn () => (new SnippetEditor())->render());
    }

    /**
     * Render the plugin file editor page
     */
    public function renderFileEditor(): void {
        if (!\WPOS\Core\Edition::allows('file_editor')) {
            return;
        }
        $this->withDirection(fn () => (new FileEditorPage())->render());
    }

    /**
     * Handle ?page=wpos-settings BEFORE admin-header.php flushes HTML.
     * Once chrome is on the wire, wp_safe_redirect silently fails and any
     * exit() leaves the browser staring at an empty admin shell.
     *
     * Three things need to happen pre-header for ?page=wpos-settings:
     *   1. If handoff mode is ON and the user POSTed a correct password →
     *      either open an unlock session (Unlock) or flip handoff_mode off
     *      (Disable handoff mode), then redirect to the dashboard. admin_init
     *      runs again on the redirected GET and, with handoff no longer
     *      applying to this user, routes to the regular React surfaces.
     *   2. If handoff is OFF and the React feature flag is on → redirect
     *      to the React panel with the right ?settings=<tab>.
     *   3. Otherwise (handoff still on, or flag off) → fall through and let
     *      renderSettings handle it (handoff-unlock template OR legacy view).
     *
     * Hooked from Plugin::register() at admin_init priority 1.
     */
    public static function maybeRedirectSettingsToReact(): void {
        if (!is_admin() || wp_doing_ajax()) {
            return;
        }
        if (!isset($_GET['page']) || $_GET['page'] !== 'wpos-settings') {
            return;
        }
        if (!Security::currentUserCanManage()) {
            return;
        }

        // Branch 0a — someone clicked "Forgot password?" on the lock screen.
        // No password to check, so the only gates are the nonce (already on the
        // form) and the cooldown; the link itself goes to the recovery address,
        // never back to the browser that asked for it.
        if (
            Security::isHandoffMode()
            && isset($_POST['wpos_handoff_forgot'])
            && check_admin_referer('wpos_handoff_unlock')
        ) {
            wp_safe_redirect(self::sendHandoffResetLink());
            exit;
        }

        /* Branch 0a2 — the site is being claimed: handoff is on but no password
           was ever set, so this POST is what creates one.

           No password is verified because there is none to verify — that is the
           whole condition being repaired. The guards that remain are the nonce,
           manage_options (checked above), and the state itself: the moment a
           hash exists this branch stops being reachable, so it cannot be used
           to overwrite a password that someone already set. */
        if (
            isset($_POST['wpos_handoff_claim_save'])
            && Security::isHandoffModeRaw()
            && !Security::hasHandoffPassword()
            && check_admin_referer('wpos_handoff_claim')
        ) {
            $new     = (string) ($_POST['wpos_handoff_claim_password'] ?? '');
            $confirm = (string) ($_POST['wpos_handoff_claim_confirm'] ?? '');

            if (strlen($new) >= 6 && strlen($new) <= 200 && $new === $confirm) {
                Security::setHandoffPassword($new);

                /* Whoever claims the site owns recovery of it. They were at the
                   WordPress admin when the handover landed, and there is no
                   other address on file — the dashboard never sent one. */
                Security::setHandoffRecoveryEmail((string) wp_get_current_user()->user_email);
                Security::logEvent('handoff_password_claimed');

                /* Straight to the lock screen, not into the product. Setting the
                   password proves nothing about holding it a moment later — the
                   same reasoning as the reset screen, which also returns you to
                   sign in with what you just chose. */
                wp_safe_redirect(admin_url(
                    'admin.php?page=wpos-settings&handoff_password_updated=1'
                ));
                exit;
            }

            // Rejected: fall through and let renderSettings re-draw the claim
            // screen with the reason.
        }

        // Branch 0b — the new password was submitted from the reset screen.
        // This, not opening the link, is what consumes the token: a mail client
        // prefetching the URL must not be able to burn it, and the agency must
        // not be left holding a dead link and an unchanged password.
        if (
            isset($_POST['wpos_handoff_reset_save'])
            && check_admin_referer('wpos_handoff_reset')
        ) {
            $token   = sanitize_text_field(wp_unslash((string) ($_POST['wpos_handoff_reset_token'] ?? '')));
            $new     = (string) ($_POST['wpos_handoff_reset_password'] ?? '');
            $confirm = (string) ($_POST['wpos_handoff_reset_confirm'] ?? '');

            if (
                Security::verifyHandoffResetToken($token)
                && strlen($new) >= 6
                && strlen($new) <= 200
                && $new === $confirm
            ) {
                Security::setHandoffPassword($new);
                Security::clearHandoffResetToken();
                Security::logEvent('handoff_password_reset_completed', ['ip' => Security::getClientIp()]);

                /* No unlock session here, deliberately. Setting a password and
                   holding one are different claims: the link that got you this
                   far could have been forwarded, or be sitting in an inbox
                   someone else reads, and admin access is a far
                   bigger grant than "can choose a new password". So this lands
                   back on the lock screen and asks for the password just set —
                   the same shape as the dashboard's own reset, which returns
                   you to sign-in rather than logging you straight in. */
                wp_safe_redirect(admin_url(
                    'admin.php?page=wpos-settings&handoff_password_updated=1'
                ));
                exit;
            }

            // Rejected: fall through to renderSettings, which re-renders the
            // reset screen with the reason (the token is still live, so the
            // agency can just retype rather than start over).
        }

        // Branch 0c — a reset link was opened. A valid token only earns the
        // "choose a new password" screen; renderSettings draws it. Nothing is
        // consumed and no session is granted here, because reaching the inbox
        // proves less than knowing the password does.
        if (isset($_GET['handoff_reset'])) {
            $token = sanitize_text_field(wp_unslash((string) $_GET['handoff_reset']));

            if (!Security::verifyHandoffResetToken($token)) {
                Security::logEvent('handoff_reset_token_rejected', ['ip' => Security::getClientIp()]);
                wp_safe_redirect(admin_url('admin.php?page=wpos-settings&handoff_reset_invalid=1'));
                exit;
            }

            Security::logEvent('handoff_reset_token_opened', ['ip' => Security::getClientIp()]);

            // Return, not fall through: the branches below would otherwise
            // redirect an already-unlocked admin to the React panel and swallow
            // the token they came here to spend.
            return;
        }

        // Branch 1 — handle the handoff screen's POSTs while still in handoff
        // mode. The successful redirect needs to happen before admin-header.php
        // flushes; doing it from renderSettings is too late ("headers already
        // sent" → empty page).
        //
        // Both buttons on that screen submit the same password against the same
        // nonce, and differ only in what they do with a correct one:
        //   wpos_handoff_unlock  → admit this one page load to the regular
        //                              dashboard, leaving the site handed over
        //                              for everyone else (and for the next load).
        //   wpos_handoff_disable → switch handoff off entirely.
        $unlockRequested  = isset($_POST['wpos_handoff_unlock']);
        $disableRequested = isset($_POST['wpos_handoff_disable']);

        if (
            Security::isHandoffMode()
            && ($unlockRequested || $disableRequested)
            && check_admin_referer('wpos_handoff_unlock')
        ) {
            $unlockPassword = isset($_POST['wpos_handoff_unlock_password'])
                ? (string) $_POST['wpos_handoff_unlock_password']
                : '';
            if ($unlockPassword !== '' && Security::verifyHandoffPassword($unlockPassword)) {
                if ($disableRequested) {
                    // Same teardown as POST /handoff/disable, INCLUDING the
                    // dashboard report. Without it the dashboard still said
                    // handoff was on and the next handoff poll switched it
                    // straight back on — Disable acted like Unlock.
                    SettingsApi::turnHandoffOff('unlock_screen');
                    $flag = 'handoff_disabled=1';
                } else {
                    // Arms a one-time grant, held server-side, that admits the
                    // redirected GET and only that one GET — refreshing it, or
                    // opening WPOS again later, gets the lock screen back. See
                    // Security::isHandoffUnlocked(). Nothing goes on the URL:
                    // this is a handed-over site, and the address bar is the
                    // client's to read.
                    Security::startHandoffUnlockSession();
                    $flag = '';
                }

                // Straight to the dashboard, not back to ?page=wpos-settings:
                // whichever button was pressed, handoff no longer applies to this
                // user, and the point of the password is to get to the product.
                //
                // Unlock adds nothing to the query string (its grant is armed in
                // user meta); disable still reports itself, since 'handoff
                // mode is off' is not a secret and the notice reads from it.
                wp_safe_redirect(admin_url(
                    'admin.php?page=' . self::MENU_SLUG . ($flag !== '' ? '&' . $flag : '')
                ));
                exit;
            }
            // Wrong password: fall through; renderSettings will draw the
            // unlock template again with an inline error.
        }

        // Still in handoff: do not redirect to React (the panel is hidden).
        if (Security::isHandoffMode()) {
            return;
        }

        if (defined('WPOS_REACT_SETTINGS') && !WPOS_REACT_SETTINGS) {
            return;
        }

        // Branch 2 — handoff off + flag on: redirect to React.
        $tab = isset($_GET['tab']) ? sanitize_key((string) $_GET['tab']) : '';
        $allowedTabs = ['preferences', 'connectors', 'handoff', 'account', 'usage'];
        $settingsParam = in_array($tab, $allowedTabs, true) ? $tab : 'true';

        $target = admin_url('admin.php?page=' . self::MENU_SLUG . '&settings=' . rawurlencode($settingsParam));
        wp_safe_redirect($target);
        exit;
    }

    /**
     * Last line of defence against a WPOS page dead-ending on WP's 403.
     *
     * maybeRedirectHandoffHiddenPages, hooked at the tail of admin_menu,
     * catches the cases we know about — the slugs handoff hides, listed
     * against the flags that hide them. This catches the ones we do not: a
     * slug added later and not added to that list, a capability filter on the
     * site, a role plugin narrowing manage_options. Any of those produce the
     * same wall, and on a handed-over site the wall is a dead end because the
     * lock screen is the only route back in and nothing on that page links to
     * it.
     *
     * Scoped to `wpos` / `wpos-*` so it only ever rescues our own pages; every
     * other plugin's 403 is left exactly as WordPress rendered it. And scoped
     * to handoff, because outside it a 403 on a WPOS page is a genuine
     * permission answer that ought to be shown, not routed around.
     *
     * WP fires this immediately before wp_die(), while nothing has been sent,
     * so a redirect still works.
     */
    public static function rescueAccessDenied(): void {
        $page = isset($_GET['page']) ? sanitize_key((string) $_GET['page']) : '';
        if ($page === '' || ($page !== self::MENU_SLUG && strpos($page, 'wpos-') !== 0)) {
            return;
        }

        // The lock screen itself must never redirect to itself.
        if ($page === 'wpos-settings') {
            return;
        }

        /* "Build with AI" in the dashboard always links to the chat page, and
           the dashboard cannot know whether this person was given WPOS. Someone
           who was not (or a Subscriber) would get WordPress's bare "not allowed"
           wall; send them to their own dashboard instead. */
        if (!Security::isHandoffMode()) {
            if ($page === self::MENU_SLUG && is_user_logged_in() && !current_user_can(self::chatCapability())) {
                wp_safe_redirect(admin_url());
                exit;
            }
            return;
        }

        Security::logEvent('handoff_access_denied_rescued', ['page' => $page]);
        wp_safe_redirect(admin_url('admin.php?page=wpos-settings'));
        exit;
    }

    /**
     * Scrub the retired handoff tokens out of the address bar.
     *
     * Nothing emits these any more: `handoff_unlocked` and `handoff_open` used
     * to carry one-time grants through a redirect, and both now live in user
     * meta instead (Security::HANDOFF_UNLOCK_PENDING_META and
     * HANDOFF_SURFACE_GRANT_META) precisely so a handed-over site stops
     * displaying a credential to the client sitting in front of it.
     *
     * This stays for the URLs already out there — in browser history, in a
     * bookmark, in a pasted link. The values are inert, but they read as
     * though they mean something, which invites copying the URL and being
     * puzzled when the copy lands on the lock screen. Cheap to keep, and it
     * costs nothing on the overwhelming majority of loads that carry neither.
     *
     * Literal strings rather than constants: the constants are gone with the
     * mechanism, and these two names now exist only as history to clean up.
     *
     * replaceState, not a redirect: a second round trip would cost a page load
     * for something purely cosmetic. This rewrites only what the browser
     * displays; the request already rendering is untouched.
     *
     * Hooked to admin_head from Plugin::register().
     */
    public static function stripHandoffTokensFromUrl(): void {
        $params = ['handoff_unlocked', 'handoff_open'];

        $present = false;
        foreach ($params as $param) {
            if (isset($_GET[$param])) {
                $present = true;
                break;
            }
        }
        if (!$present) {
            return;
        }

        /* wp_json_encode, printed raw — it emits a complete JS array literal,
           so esc_js() would escape its quotes and break the syntax. Safe
           because the contents are two class constants; no request data
           reaches this. */
        $encoded = wp_json_encode(array_values($params));
        ?>
        <script>
        (function () {
            try {
                var url = new URL(window.location.href);
                <?php echo $encoded; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_json_encode of two class constants, a JS array literal; esc_js would break it ?>.forEach(function (p) { url.searchParams.delete(p); });
                window.history.replaceState(null, '', url.pathname + url.search + url.hash);
            } catch (e) {
                /* Old browser, or a URL it won't parse — leaving the token on
                   screen is cosmetic, so never let this break the page. */
            }
        })();
        </script>
        <?php
    }

    /**
     * Send a locked request for a hidden WPOS page to the lock screen.
     *
     * An unlock admits exactly one page load, so the URL an admin was left on
     * — usually ?page=wpos — is locked again the moment they refresh it
     * or open it in a new tab. register() does not register the pages handoff
     * hides, and admin.php answers an unregistered slug with "Sorry, you are not
     * allowed to access this page." That is a dead end: the lock screen is the
     * only route back in, so send them there instead.
     *
     * Widgets and Snippets, when the agency left them switched on, are not
     * touched — they stay directly reachable. Chat is the exception and is
     * gated even with show_chat on; see the block below for why and for how the
     * client still gets in without a password.
     *
     * Hooked from Plugin::register() at the TAIL of admin_menu (PHP_INT_MAX),
     * with admin_init priority 1 kept as a fallback. Ordering is the whole
     * point: wp-admin/admin.php requires wp-admin/menu.php (line 163) long
     * before it fires admin_init (line 180), and the access check that ends in
     * "Sorry, you are not allowed to access this page." lives at the bottom of
     * wp-admin/includes/menu.php — same include, 200 lines after the
     * `admin_menu` action it also fires. An admin_init hook is simply never
     * reached for a slug handoff leaves unregistered.
     *
     * Running inside admin_menu is safe for the unlock token: the first
     * isHandoffMode() call of the request spends it and every later one agrees,
     * so an admin arriving on a valid ?handoff_unlocked=… link is already
     * unlocked by register() above and falls straight through here.
     */
    public static function maybeRedirectHandoffHiddenPages(): void {
        if (!is_admin() || wp_doing_ajax()) {
            return;
        }

        $page = isset($_GET['page']) ? sanitize_key((string) $_GET['page']) : '';
        if ($page === '' || ($page !== self::MENU_SLUG && strpos($page, 'wpos-') !== 0)) {
            return;
        }

        // wpos-settings is the lock screen itself — redirecting it would
        // loop, and renderSettings() already draws the right thing there.
        if ($page === 'wpos-settings') {
            return;
        }

        if (!Security::isHandoffMode()) {
            return;
        }

        /* An unclaimed handover closes EVERYTHING, including the read-only
           surfaces a handover normally leaves the client. A site whose handoff
           password does not exist cannot be unlocked or lifted by anybody, so
           until one is set the only page that means anything is the claim
           screen — leaving Widgets and Snippets open would just be somewhere
           else to be stuck. */
        if (!Security::hasHandoffPassword()) {
            wp_safe_redirect(admin_url('admin.php?page=wpos-settings'));
            exit;
        }

        // Mirrors the visibility conditions in register(). Anything registered
        // there under `!$handoffMode || get_option(...)` is listed against its
        // flag; anything under a bare `!$handoffMode` is always hidden.
        $showWidgets  = (bool) get_option('wpos_handoff_show_widgets', true);
        $showSnippets = (bool) get_option('wpos_handoff_show_snippets', true);
        $showChat     = (bool) get_option('wpos_handoff_show_chat', false);

        /*
         * Chat is never reachable by URL alone — it is the surface handoff exists
         * to hide, so every fresh open of it starts at the handoff screen.
         *
         * With show_chat off it isn't registered at all and this is the redirect
         * that replaces WP's "not allowed" wall. With show_chat on the client is
         * entitled to chat, so the handoff screen's Chat card carries a one-time
         * grant (Security::mintHandoffSurfaceGrant) and the click through it
         * lands here holding one. Reloading spends nothing and comes back.
         *
         * Widgets and Snippets are deliberately NOT treated this way: they are
         * read-only browsing surfaces whose rows link to per-item edit pages, and
         * a one-shot grant would break that navigation on the second click.
         */
        if ($page === self::MENU_SLUG) {
            if ($showChat && Security::consumeHandoffSurfaceGrant($page)) {
                return;
            }

            wp_safe_redirect(admin_url('admin.php?page=wpos-settings'));
            exit;
        }

        $hidden = [
            'wpos-widgets'      => !$showWidgets,
            'wpos-widget-edit'  => !$showWidgets,
            'wpos-widget-new'   => true,
            'wpos-snippets'     => !$showSnippets,
            'wpos-snippet-edit' => !$showSnippets,
            'wpos-snippet-new'  => true,
            'wpos-optimization' => true,
            'wpos-seo'          => true,
        ];

        if (empty($hidden[$page])) {
            return;
        }

        wp_safe_redirect(admin_url('admin.php?page=wpos-settings'));
        exit;
    }


    /**
     * Issue a handoff password reset link and mail it to the recovery address.
     *
     * Returns the URL to redirect to — every outcome is reported through a
     * query flag on the lock screen rather than by echoing here, because this
     * runs pre-header where output is fatal to the redirect.
     *
     * Note what is NOT branched on: whether the request is legitimate. There is
     * exactly one recovery address per site and it is never shown, so there is
     * nothing to enumerate and no reason to vary the response.
     *
     * @return string
     */
    private static function sendHandoffResetLink(): string {
        $base = admin_url('admin.php?page=wpos-settings');

        // Nowhere to send: neither a WPOS account (the backend path) nor a local
        // recovery address. Said plainly rather than faking a send — and it
        // names no address, so the client reading it learns nothing.
        $hasBackend = get_option('wpos_license_token', '') !== '';
        if (!$hasBackend && Security::handoffRecoveryEmail() === '') {
            Security::logEvent('handoff_reset_no_recipient');
            return $base . '&handoff_reset_error=norecipient';
        }

        $cooldown = Security::handoffResetCooldown();
        if ($cooldown > 0) {
            // Not an error — the link is already in their inbox. Report the
            // wait so the agency knows to look rather than to keep clicking.
            return $base . '&handoff_reset_wait=' . (int) ceil($cooldown / MINUTE_IN_SECONDS);
        }

        $token  = Security::createHandoffResetToken();
        $result = Security::deliverHandoffResetLink($token);

        if (!$result['sent']) {
            // The token is live but undeliverable. Drop it rather than leave a
            // valid key lying in the options table with nobody holding it.
            Security::clearHandoffResetToken();
            Security::logEvent('handoff_reset_send_failed');

            // A site with no working mailer would otherwise be unrecoverable,
            // so on a debug build put the link where the developer can reach it.
            if (defined('WP_DEBUG') && WP_DEBUG) {
                \error_log('[WPOS] handoff reset link (mail failed, WP_DEBUG): '
                    . admin_url('admin.php?page=wpos-settings&handoff_reset=' . rawurlencode($token)));
            }

            return $base . '&handoff_reset_error=send';
        }

        /* Carry the masked address in a transient rather than the query string.
           On the backend path the destination is the WPOS account's address,
           which this site deliberately does not store — so the confirmation
           notice has no other way to name the inbox. Short-lived and per-user,
           because it is only needed for the very next page render. */
        if ($result['email_masked'] !== '') {
            set_transient(
                'wpos_handoff_reset_to_' . get_current_user_id(),
                $result['email_masked'],
                10 * MINUTE_IN_SECONDS
            );
        }

        Security::logEvent('handoff_reset_sent', [
            'ip'  => Security::getClientIp(),
            'via' => $result['via'],
        ]);

        return $base . '&handoff_reset_sent=1';
    }

    /**
     * Render the WPOS settings surface.
     *
     * Three branches (in order):
     *   1. Handoff active → minimal unlock template (Phase 10.3 fallback).
     *   2. WPOS_REACT_SETTINGS feature flag true → redirect to React
     *      Settings panel at ?page=wpos&settings=true (Phase 10.1).
     *   3. Otherwise → include legacy tabbed view (rollback path).
     */
    public function renderSettings(): void {
        if (!Security::currentUserCanManage()) {
            wp_die(esc_html__('You do not have permission to access this page.', 'ai-agent-for-wpos'));
        }

        // Branch 0 — a live reset link, or a rejected submission from its
        // screen. Checked before handoff mode because it outranks it in both
        // directions: the token holder may already be unlocked (in which case
        // the branches below would bounce them to the React panel), and a
        // locked one must get the reset screen rather than the lock screen.
        $resetToken = isset($_POST['wpos_handoff_reset_token'])
            ? sanitize_text_field(wp_unslash((string) $_POST['wpos_handoff_reset_token']))
            : (isset($_GET['handoff_reset'])
                ? sanitize_text_field(wp_unslash((string) $_GET['handoff_reset']))
                : '');

        if ($resetToken !== '' && Security::verifyHandoffResetToken($resetToken)) {
            include WPOS_PATH . 'views/chat/handoff-reset.php';
            return;
        }

        // The handoff-unlock POST handler runs in maybeRedirectSettingsToReact
        // (admin_init priority 1) so the success redirect fires before the
        // admin chrome flushes. If we get here in handoff mode, either no
        // POST came in or the password was wrong — both render the unlock
        // template (with an inline error if POST was present).
        $handoffMode = Security::isHandoffMode();

        // Branch 1 — Handoff active. Render the minimal unlock-only template.
        // This is the only PHP surface that survives Phase 10. The React panel
        // is hidden by Plugin::initChat in handoff mode, so this is the only
        // path back to admin access.
        if ($handoffMode) {
            /* An unclaimed handover — pushed from the dashboard, so no local
               password exists — has to be claimed before the lock screen means
               anything. Drawing the unlock form here would ask for a password
               that was never set, and every button on it would fail. */
            if (!Security::hasHandoffPassword()) {
                include WPOS_PATH . 'views/chat/handoff-set-password.php';
                return;
            }

            include WPOS_PATH . 'views/chat/handoff-unlock.php';
            return;
        }

        // Legacy enable-handoff form is only emitted by the legacy settings-page.php,
        // so we only need this fallback when the legacy view is the chosen branch.
        if (defined('WPOS_REACT_SETTINGS') && !WPOS_REACT_SETTINGS) {
            if (isset($_POST['wpos_handoff_enable']) && check_admin_referer('wpos_handoff_settings')) {
                $handoff_password = isset($_POST['wpos_handoff_new_password']) ? $_POST['wpos_handoff_new_password'] : '';
                $handoff_agency   = sanitize_text_field($_POST['wpos_handoff_agency_name'] ?? '');
                // Both halves, same rule as SettingsApi::enableHandoff — a
                // handover with no password cannot be answered, and one with no
                // agency name cannot be explained. settings-page.php renders the
                // matching error when either is missing.
                if (!empty($handoff_password) && trim($handoff_agency) !== '') {
                    Security::setHandoffPassword($handoff_password);
                    update_option('wpos_handoff_show_widgets', !empty($_POST['wpos_handoff_show_widgets']));
                    update_option('wpos_handoff_show_snippets', !empty($_POST['wpos_handoff_show_snippets']));
                    update_option('wpos_handoff_show_chat', !empty($_POST['wpos_handoff_show_chat']));
                    update_option('wpos_handoff_agency_name', $handoff_agency);
                    // Same sanitizers as the REST path — the colour reaches a CSS
                    // custom property and the logo a url() token either way.
                    update_option(
                        'wpos_handoff_logo_url',
                        SettingsApi::sanitizeHandoffLogoUrl($_POST['wpos_handoff_logo_url'] ?? '')
                    );
                    update_option(
                        'wpos_handoff_primary_color',
                        SettingsApi::sanitizeHandoffPrimaryColor($_POST['wpos_handoff_primary_color'] ?? '')
                    );
                    update_option('wpos_handoff_mode', true);
                    // Handing the site over must start locked for everyone,
                    // including whoever unlocked the previous handover.
                    Security::revokeHandoffUnlockSessions();
                    // Same as the REST path: the operator performing the
                    // handover is the agency, so reset links go to them.
                    Security::setHandoffRecoveryEmail((string) wp_get_current_user()->user_email);
                    // Keep the dashboard's site menu in step with what just
                    // happened here — same call the REST enable path makes.
                    \WPOS\Chat\Api::reportHandoffStateToDashboard(true);
                    wp_safe_redirect(admin_url('admin.php?page=wpos-settings&handoff_enabled=1'));
                    exit;
                }
            }

            // Legacy widget-builder preview-page POST handlers (only relevant to legacy view).
            if (isset($_POST['ewb_save_preview_page']) && check_admin_referer('ewb_preview_settings')) {
                $page_id = isset($_POST['ewb_preview_page_id']) ? absint($_POST['ewb_preview_page_id']) : 0;
                if ($page_id > 0) {
                    if (PageHelper::setPreviewPageId($page_id)) {
                        echo '<div class="notice notice-success"><p>' . esc_html__('Preview page saved! New widgets will be added to this page.', 'ai-agent-for-wpos') . '</p></div>';
                    } else {
                        echo '<div class="notice notice-error"><p>' . esc_html__('Invalid page. Please select an Elementor page or enable Elementor on the page first.', 'ai-agent-for-wpos') . '</p></div>';
                    }
                }
            }
            if (isset($_POST['ewb_clear_preview_page']) && check_admin_referer('ewb_preview_settings')) {
                PageHelper::clearPreviewPageId();
                echo '<div class="notice notice-info"><p>' . esc_html__('Preview page cleared. Widgets will no longer be auto-added to a page.', 'ai-agent-for-wpos') . '</p></div>';
            }

            include WPOS_PATH . 'views/chat/settings-page.php';
            return;
        }

        // Branch 2 — Default. Redirect to the React Settings panel.
        // ?settings=<tab> deep-link is parsed by chat-react/src/App.tsx on mount
        // and routes the user straight into the right tab.
        $tab = isset($_GET['tab']) ? sanitize_key((string) $_GET['tab']) : '';
        $allowedTabs = ['preferences', 'connectors', 'handoff', 'account', 'usage'];
        $settingsParam = in_array($tab, $allowedTabs, true) ? $tab : 'true';
        $target = admin_url('admin.php?page=' . self::MENU_SLUG . '&settings=' . rawurlencode($settingsParam));
        wp_safe_redirect($target);
        exit;
    }

    /**
     * Get menu slug
     *
     * @return string
     */
    public static function getMenuSlug(): string {
        return self::MENU_SLUG;
    }

    /**
     * Get edit URL for a widget
     *
     * @param int $id Widget ID
     * @return string
     */
    public static function getEditUrl(int $id): string {
        return admin_url('admin.php?page=wpos-widget-edit&widget_id=' . $id);
    }

    /**
     * Get new widget URL
     *
     * @return string
     */
    public static function getNewUrl(): string {
        return admin_url('admin.php?page=wpos-widget-new');
    }

    /**
     * Get list URL
     *
     * @return string
     */
    public static function getListUrl(): string {
        return admin_url('admin.php?page=wpos-widgets');
    }

    /**
     * Get snippet list URL
     *
     * @return string
     */
    public static function getSnippetListUrl(): string {
        return admin_url('admin.php?page=wpos-snippets');
    }

    /**
     * Get snippet edit URL
     *
     * @param int $id Snippet ID
     * @return string
     */
    public static function getSnippetEditUrl(int $id): string {
        return admin_url('admin.php?page=wpos-snippet-edit&snippet_id=' . $id);
    }

    /**
     * Get the plugin file editor URL
     *
     * @return string
     */
    public static function getFileEditorUrl(): string {
        return admin_url('admin.php?page=wpos-file-editor');
    }

    /**
     * Get new snippet URL
     *
     * @return string
     */
    public static function getSnippetNewUrl(): string {
        return admin_url('admin.php?page=wpos-snippet-new');
    }

    /**
     * Get settings URL
     *
     * @param string $tab Optional tab name
     * @return string
     */
    public static function getSettingsUrl(string $tab = ''): string {
        $url = admin_url('admin.php?page=wpos-settings');
        if ($tab) {
            $url .= '&tab=' . $tab;
        }
        return $url;
    }

}
