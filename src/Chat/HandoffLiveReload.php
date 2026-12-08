<?php
/**
 * Reload open pages when handoff mode is flipped from somewhere else.
 *
 * Enabling or disabling handoff from the dashboard lands here as a server-side
 * option write (Api::remoteHandoff, or the poll fallback). Every browser already
 * sitting on a page of this site keeps rendering the state from before the
 * push — an admin stays inside a UI the site has just handed over, and a client
 * on the lock screen stays locked after the handover was lifted. Both only
 * corrected themselves on the next manual navigation.
 *
 * So the state carries a stamp, bumped on every real change to
 * `wpos_handoff_mode`, and open pages poll it and reload when it moves.
 *
 * Deliberately narrow — everything this fixes (the admin menu, the WPOS pages,
 * the lock screen) lives in wp-admin, so the watcher is printed for as few
 * page loads as it can be and still do its job:
 *   - wp-admin only. The first cut also ran on `wp_footer`, which on a
 *     membership or WooCommerce site meant a background request per logged-in
 *     visitor per interval, forever, to fix nothing they can see: the front end
 *     renders the same for a handed-over site as for an open one.
 *   - administrators only. Handoff gates `manage_options` surfaces; a user
 *     without the capability never sees a screen the flag changes.
 *   - connected sites only. An unlicensed install has no dashboard that could
 *     flip the flag underneath it.
 *   - editor screens are skipped. A reload there discards unsaved work, which
 *     is a worse outcome than a stale menu.
 *
 * Note what is NOT gated on: whether handoff is currently ON. The enable is the
 * case that matters most — a client browsing wp-admin at the moment the agency
 * takes the site over — and at that moment every open page was rendered while
 * the flag was still off.
 *
 * @package WPOS\Chat
 */

namespace WPOS\Chat;

defined('ABSPATH') || exit;

/**
 * Handoff state watcher — server stamp + client poller.
 */
class HandoffLiveReload {

    const REST_NAMESPACE = \WPOS\Core\LegacyProtocol::NS_V1;

    /**
     * Monotonic counter, bumped whenever handoff mode actually changes.
     * Autoloaded: it is read on every page render this fires on.
     */
    const STAMP_OPTION = 'wpos_handoff_reload_stamp';

    /**
     * Second counter, bumped when what a handover WITHHOLDS changes — the
     * per-panel switches (Abilities among them) and the show_* menu flags.
     * Kept apart from STAMP_OPTION because only a locked client needs the
     * reload: the agency flipping these switches is unlocked, and reloading
     * their page on every toggle would throw away the tab they are working in.
     */
    const PERMISSIONS_STAMP_OPTION = 'wpos_handoff_permissions_stamp';

    /**
     * Options whose change alters what a locked client may see or use.
     */
    const PERMISSION_OPTIONS = [
        'wpos_handoff_panels',
        'wpos_handoff_show_widgets',
        'wpos_handoff_show_snippets',
        'wpos_handoff_show_chat',
    ];

    /**
     * How often an open page asks. Slower than the first cut's 4s: at that rate
     * a single admin left on a screen all day was ~900 requests an hour, and
     * nothing here is worth that. Ten seconds still reads as part of clicking
     * Enable/Disable in the dashboard, and sits inside WordPress's own heartbeat
     * band (15–60s) rather than well below it.
     */
    const POLL_MS = 10000;

    /**
     * Hook everything up. Safe to call on every request.
     */
    public static function register(): void {
        // Bumping from the option hooks rather than from each caller catches
        // every path that can flip the flag — the dashboard webhook, the poll
        // fallback, the local Handoff tab, and licence clearing — including any
        // added later. update_option only fires this when the value really
        // changed, so an idempotent re-push doesn't reload anyone.
        add_action('update_option_wpos_handoff_mode', [self::class, 'bumpStamp'], 10, 0);
        add_action('add_option_wpos_handoff_mode', [self::class, 'bumpStamp'], 10, 0);

        foreach (self::PERMISSION_OPTIONS as $option) {
            add_action('update_option_' . $option, [self::class, 'bumpPermissionsStamp'], 10, 0);
            add_action('add_option_' . $option, [self::class, 'bumpPermissionsStamp'], 10, 0);
        }

        add_action('rest_api_init', [self::class, 'registerRoutes']);

        // admin_footer only — see the class docblock for why the front end was
        // dropped. The hooks above still run everywhere, which is the point:
        // the flag is usually flipped by a REST request, and the bump has to
        // happen there for the admin pages to have something to notice.
        add_action('admin_footer', [self::class, 'printWatcher']);
    }

    /**
     * Advance the stamp. Every open page is now one poll away from reloading.
     */
    public static function bumpStamp(): void {
        update_option(self::STAMP_OPTION, self::stamp() + 1, true);
    }

    /**
     * Current stamp.
     */
    public static function stamp(): int {
        return (int) get_option(self::STAMP_OPTION, 0);
    }

    /**
     * Advance the permissions stamp. Locked clients are one poll from reloading.
     */
    public static function bumpPermissionsStamp(): void {
        update_option(self::PERMISSIONS_STAMP_OPTION, self::permissionsStamp() + 1, true);
    }

    /**
     * Current permissions stamp.
     */
    public static function permissionsStamp(): int {
        return (int) get_option(self::PERMISSIONS_STAMP_OPTION, 0);
    }

    /**
     * GET /wpcursor/v1/handoff/state — the poll target.
     *
     * Separate from GET /handoff (which returns the full snapshot behind
     * Security::restPermissionCallback) because this one is hit every few
     * seconds by every open tab and must stay cheap, and because it has to
     * answer a LOCKED admin too — someone sitting on the lock screen is exactly
     * who needs the reload when the handover is lifted.
     */
    public static function registerRoutes(): void {
        register_rest_route(self::REST_NAMESPACE, '/handoff/state', [
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => [self::class, 'getState'],
            'permission_callback' => 'is_user_logged_in',
        ]);
    }

    /**
     * @return \WP_REST_Response Two scalars, no secrets — everything here is
     *                           already visible in the page that asked.
     */
    public static function getState(): \WP_REST_Response {
        $response = new \WP_REST_Response([
            'stamp'             => self::stamp(),
            'permissions_stamp' => self::permissionsStamp(),
            'mode'              => Security::isHandoffModeRaw(),
        ]);
        // A cached answer would defeat the whole point.
        $response->header('Cache-Control', 'no-store, max-age=0');

        return $response;
    }

    /**
     * Emit the poller. Runs in the admin footer, for the users a handoff flip
     * can actually change the screen for. See the class docblock.
     */
    public static function printWatcher(): void {
        if (!is_user_logged_in() || !current_user_can('manage_options')) {
            return;
        }

        // An install that was never connected has no dashboard to be flipped
        // from, so there is nothing for it to watch.
        if ((string) get_option('wpos_license_token', '') === '') {
            return;
        }

        $stamp = self::stamp();
        $url   = esc_url_raw(rest_url(self::REST_NAMESPACE . '/handoff/state'));
        $nonce = wp_create_nonce('wp_rest');

        /* `pagenow` is WP's own global, present on every admin screen. The
           editors listed are the screens where a reload would throw away
           typing; they pick the change up when the editor is left. */
        ?>
        <script id="wpos-handoff-live-reload">
        (function () {
            var screens = ['post.php', 'post-new.php', 'widgets.php', 'customize.php', 'site-editor.php'];
            if (typeof window.pagenow === 'string' && screens.indexOf(window.pagenow) !== -1) return;

            var stamp = <?php echo (int) $stamp; ?>;
            // Permission changes reload only a page rendered behind the
            // handover; see PERMISSIONS_STAMP_OPTION.
            var permissionsStamp = <?php echo (int) self::permissionsStamp(); ?>;
            var locked = <?php echo Security::isHandoffMode() ? 'true' : 'false'; ?>;
            var url = <?php echo wp_json_encode($url); ?>;
            var nonce = <?php echo wp_json_encode($nonce); ?>;
            var reloading = false;
            // One request at a time. On a slow host a poll can take longer
            // than the interval; without this each tick added another request
            // to the queue, which slowed the host further — the plugin's own
            // requests (and the preview) then waited behind the pile-up.
            var inFlight = false;

            function check() {
                // A backgrounded tab reloads when it is looked at again — see
                // the visibilitychange handler — so there is nothing to gain
                // from polling while nobody is watching.
                if (reloading || inFlight || document.hidden) return;
                inFlight = true;

                fetch(url, {
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: { 'X-WP-Nonce': nonce }
                })
                    .then(function (r) { return r.ok ? r.json() : null; })
                    .then(function (d) {
                        if (!d || typeof d.stamp !== 'number') return;
                        var permissionsChanged = locked
                            && typeof d.permissions_stamp === 'number'
                            && d.permissions_stamp !== permissionsStamp;
                        if (d.stamp === stamp && !permissionsChanged) return;
                        reloading = true;
                        window.location.reload();
                    })
                    // Offline, or an expired nonce on a page left open for a
                    // day. Either way the next poll can still succeed, so this
                    // stays quiet rather than tearing the watcher down.
                    .catch(function () {})
                    .then(function () { inFlight = false; });
            }

            setInterval(check, <?php echo (int) self::POLL_MS; ?>);
            document.addEventListener('visibilitychange', function () {
                if (!document.hidden) check();
            });
        })();
        </script>
        <?php
    }
}
