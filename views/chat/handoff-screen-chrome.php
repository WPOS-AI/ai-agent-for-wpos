<?php
/**
 * Shared chrome for the two full-screen handoff surfaces:
 *   - views/chat/handoff-unlock.php  (locked: enter the password)
 *   - views/chat/handoff-reset.php   (reset link opened: choose a new one)
 *
 * Both replace the WP admin look with the chat-react palette, both are centred
 * in a fixed full-bleed stage, and both take the partner's accent. Keeping the
 * CSS in one place is what stops the second screen drifting into looking like a
 * different product than the first.
 *
 * Expects in scope:
 *   $accent — sanitised hex, already defaulted by the caller.
 *
 * @package WPOS
 */

if (!defined('ABSPATH')) {
    exit;
}

use WPOS\Chat\SettingsApi;
?>
<script>
    /* Follow the Command Center theme (QA ST-08): same rule as the head
       script in ReactChatPage — localStorage wpchat_theme pinned light/dark,
       'system' follows the OS, anything else is dark. */
    (function () {
        var t = 'dark';
        try {
            var p = localStorage.getItem('wpchat_theme');
            if (p === 'light' || p === 'dark') { t = p; }
            else if (p === 'system') { t = window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'; }
        } catch (e) {}
        document.documentElement.setAttribute('data-theme', t);
    })();
</script>
<style>
    /* Scoped to this screen only — it replaces the WP admin chrome look with
       the chat-react palette so the client sees one consistent product.

       Full-bleed layout: the card is centred in a surface that fills the whole
       admin content area rather than sitting in the top-left of a mostly-empty
       white page. The WP admin bar and sidebar stay put on purpose — handoff
       locks WPOS, not WordPress, and covering them would strand the client with
       no way to reach Posts, Pages or Media. */
    #wpos-handoff-stage {
        position: fixed;
        top: var(--wpc-admin-bar, 32px);
        left: 160px;                 /* WP admin menu width */
        right: 0;
        bottom: 0;
        z-index: 1;
        display: flex;
        align-items: center;
        justify-content: center;
        padding: 24px;
        box-sizing: border-box;
        overflow-y: auto;            /* short viewports scroll instead of clipping */
        background: #0a0a0a;
    }
    html[data-theme="light"] #wpos-handoff-stage { background: #f5f5f4; }
    /* Folded / mobile sidebar widths — keep the stage flush against whichever
       one WP is currently rendering. */
    .folded #wpos-handoff-stage { left: 36px; }
    @media screen and (max-width: 960px) {
        .auto-fold #wpos-handoff-stage { left: 36px; }
    }
    @media screen and (max-width: 782px) {
        #wpos-handoff-stage,
        .auto-fold #wpos-handoff-stage { left: 0; top: 46px; padding: 16px; }
    }
    /* WP hides its own footer/heading area behind our fixed stage; drop them so
       nothing peeks out underneath while scrolling. */
    body.wpos-handoff-locked #wpfooter,
    body.wpos-handoff-locked #screen-meta,
    body.wpos-handoff-locked #screen-meta-links { display: none !important; }
    body.wpos-handoff-locked #wpcontent,
    body.wpos-handoff-locked #wpbody-content { overflow: hidden; }

    #wpos-handoff-screen {
        --wpc-accent: <?php echo esc_html($accent); ?>;
        --wpc-bg: #0f0f0f;
        --wpc-surface: #171717;
        --wpc-border: #2b2b2b;
        --wpc-text: #f2f2f2;
        --wpc-muted: #9f9f9f;

        width: 100%;
        max-width: 520px;
        margin: auto;                /* centres it, and keeps it centred when
                                        the card is taller than the stage */
        padding: 32px;
        border-radius: 14px;
        background: var(--wpc-bg);
        border: 1px solid var(--wpc-border);
        color: var(--wpc-text);
        font-family: system-ui, -apple-system, "Segoe UI", sans-serif;
        text-align: center;
        box-sizing: border-box;
    }
    html[data-theme="light"] #wpos-handoff-screen {
        --wpc-bg: #ffffff;
        --wpc-surface: #f7f7f7;
        --wpc-border: #e2e2e2;
        --wpc-text: #1d1d1f;
        --wpc-muted: #6e6e73;
    }
    html[data-theme="light"] #wpos-handoff-screen .wpc-notice { background: rgba(0,0,0,.03); }
    /* Content is centred, but the form controls stay left-aligned internally —
       centred labels above full-width inputs read as broken, not as design. */
    #wpos-handoff-screen form,
    #wpos-handoff-screen .wpc-card { text-align: left; }
    #wpos-handoff-screen .wpc-logo {
        max-height: 56px; max-width: 220px;
        width: auto; height: auto;
        display: block; margin: 0 auto 20px;
    }
    #wpos-handoff-screen h1 {
        font-size: 20px; font-weight: 600;
        margin: 0 0 6px; padding: 0;
        color: var(--wpc-text);
    }
    #wpos-handoff-screen .wpc-sub {
        font-size: 13px; color: var(--wpc-muted);
        margin: 0 0 24px; line-height: 1.5;
    }
    #wpos-handoff-screen label {
        display: block; font-size: 13px;
        color: var(--wpc-muted); margin-bottom: 8px;
    }
    /* Selected by class, not [type="password"] — the reveal toggle flips the
       type to "text", and a type-based selector would drop every style the
       moment the field is shown. */
    #wpos-handoff-screen .wpc-input {
        width: 100%; height: 40px;
        padding: 0 12px; box-sizing: border-box;
        border-radius: 8px;
        background: var(--wpc-surface);
        border: 1px solid var(--wpc-border);
        color: var(--wpc-text);
        font-size: 13px; outline: none;
    }
    #wpos-handoff-screen .wpc-input:focus {
        border-color: var(--wpc-accent);
        box-shadow: 0 0 0 1px var(--wpc-accent);
    }
    /* Reveal toggle. The field wraps the input so the eye sits inside its right
       edge instead of stealing a column from the row — the password and its
       visibility are one control, the way Go is one act with the field. */
    #wpos-handoff-screen .wpc-field { position: relative; display: block; }
    #wpos-handoff-screen .wpc-field .wpc-input { padding-right: 40px; }
    #wpos-handoff-screen .wpc-eye {
        position: absolute; right: 4px; top: 50%;
        transform: translateY(-50%);
        display: flex; align-items: center; justify-content: center;
        width: 32px; height: 32px; padding: 0;
        background: transparent; border: none; border-radius: 6px;
        color: var(--wpc-muted); cursor: pointer;
    }
    #wpos-handoff-screen .wpc-eye:hover { color: var(--wpc-text); }
    #wpos-handoff-screen .wpc-eye:focus-visible {
        outline: none; color: var(--wpc-text);
        box-shadow: 0 0 0 1px var(--wpc-accent);
    }
    #wpos-handoff-screen .wpc-eye svg { width: 16px; height: 16px; display: block; }
    /* aria-pressed carries the state, so the icon pair needs no JS class juggling. */
    #wpos-handoff-screen .wpc-eye .wpc-eye-off { display: none; }
    #wpos-handoff-screen .wpc-eye[aria-pressed="true"] .wpc-eye-on { display: none; }
    #wpos-handoff-screen .wpc-eye[aria-pressed="true"] .wpc-eye-off { display: block; }
    #wpos-handoff-screen .wpc-btn {
        display: inline-block;
        height: 40px;                /* matches the input it sits beside */
        padding: 0 22px;
        border: none; border-radius: 8px;
        background: var(--wpc-accent);
        color: <?php echo esc_html(SettingsApi::contrastColorFor($accent)); ?>;
        font-size: 13px; font-weight: 600;
        line-height: 1;
        cursor: pointer;
    }
    #wpos-handoff-screen .wpc-btn:hover { filter: brightness(1.1); }
    /* Secondary action — same size, no fill. Disabling handoff is the heavier,
       rarer choice of the two, so it must not compete with Unlock for the eye. */
    #wpos-handoff-screen .wpc-btn-ghost {
        background: transparent;
        color: var(--wpc-muted);
        border: 1px solid var(--wpc-border);
    }
    #wpos-handoff-screen .wpc-btn-ghost:hover {
        filter: none;
        color: var(--wpc-text);
        border-color: var(--wpc-accent);
    }
    /* Password + Go on one line: the field and its submit are a single act, so
       they read as one control rather than a form with a button under it. The
       input takes the slack; Go stays at its intrinsic width. */
    #wpos-handoff-screen .wpc-field-row {
        display: flex; align-items: center; gap: 10px;
    }
    /* The .wpc-field wrapper is the flex child now, not the input itself. */
    #wpos-handoff-screen .wpc-field-row .wpc-field {
        flex: 1 1 auto; min-width: 0;
    }
    #wpos-handoff-screen .wpc-field-row .wpc-btn { flex: 0 0 auto; }
    /* Full width, and set apart from the row above — disabling handoff is a
       different decision from getting in, not a second way to do the same one. */
    #wpos-handoff-screen .wpc-btn-block {
        display: block; width: 100%;
        margin-top: 10px; padding: 0;
    }
    #wpos-handoff-screen .wpc-hint {
        margin: 10px 0 0; font-size: 12px;
        color: var(--wpc-muted); line-height: 1.5;
    }
    /* Text-only, so it reads as a way out rather than a third thing to press.
       It is a real submit button, not a link, because it POSTs the same
       nonce-bearing form as everything else on this screen. */
    #wpos-handoff-screen .wpc-link-btn {
        margin-top: 12px;
        padding: 0; border: none;
        background: none;
        color: var(--wpc-muted);
        font-size: 12px; font-family: inherit;
        text-decoration: underline;
        cursor: pointer;
    }
    #wpos-handoff-screen .wpc-link-btn:hover { color: var(--wpc-text); }
    #wpos-handoff-screen .wpc-notice {
        margin: 0 0 16px; padding: 10px 12px;
        border-radius: 8px; font-size: 13px;
        line-height: 1.5;
        background: rgba(255,255,255,.05);
        border: 1px solid var(--wpc-border);
        color: var(--wpc-text);
    }
    #wpos-handoff-screen .wpc-error {
        margin: 0 0 16px; padding: 10px 12px;
        border-radius: 8px; font-size: 13px;
        background: rgba(219,104,104,.12);
        border: 1px solid rgba(219,104,104,.4);
        color: #DB6868;
    }
    #wpos-handoff-screen .wpc-surfaces {
        margin-top: 28px; padding-top: 24px;
        border-top: 1px solid var(--wpc-border);
    }
    #wpos-handoff-screen .wpc-surfaces h2 {
        font-size: 12px; font-weight: 600;
        text-transform: uppercase; letter-spacing: .06em;
        color: var(--wpc-muted); margin: 0 0 12px; padding: 0;
    }
    #wpos-handoff-screen .wpc-card {
        display: block; text-decoration: none;
        padding: 12px 14px; margin-bottom: 8px;
        border-radius: 8px;
        background: var(--wpc-surface);
        border: 1px solid var(--wpc-border);
    }
    #wpos-handoff-screen .wpc-card:hover { border-color: var(--wpc-accent); }
    #wpos-handoff-screen .wpc-card strong {
        display: block; font-size: 13px;
        font-weight: 600; color: var(--wpc-text);
    }
    #wpos-handoff-screen .wpc-card span {
        display: block; font-size: 12px;
        color: var(--wpc-muted); margin-top: 2px;
    }
    #wpos-handoff-screen .wpc-note {
        margin: 24px 0 0; font-size: 12px;
        color: #6e6e73; line-height: 1.5;
    }
</style>

<?php
/**
 * Render a password field with a reveal toggle.
 *
 * Defined here, in the shared chrome, because both handoff screens include this
 * partial before their forms — so the markup, the CSS above and the toggle
 * script below cannot drift apart. Guarded because a template can legitimately
 * be included more than once per request.
 *
 * @param array $args id, name, and optionally placeholder / autocomplete /
 *                    required / autofocus.
 */
if (!function_exists('wpos_handoff_password_field')) {
    function wpos_handoff_password_field(array $args): void {
        $id   = (string) ($args['id'] ?? '');
        $name = (string) ($args['name'] ?? $id);
        if ($id === '') {
            return;
        }

        $showLabel = __('Show password', 'ai-agent-for-wpos');
        $hideLabel = __('Hide password', 'ai-agent-for-wpos');
        ?>
        <div class="wpc-field">
            <input
                type="password"
                class="wpc-input"
                id="<?php echo esc_attr($id); ?>"
                name="<?php echo esc_attr($name); ?>"
                <?php if (!empty($args['placeholder'])): ?>
                    placeholder="<?php echo esc_attr($args['placeholder']); ?>"
                <?php endif; ?>
                autocomplete="<?php echo esc_attr($args['autocomplete'] ?? 'off'); ?>"
                <?php echo !empty($args['required']) ? 'required' : ''; ?>
                <?php echo !empty($args['autofocus']) ? 'autofocus' : ''; ?>
            />
            <?php
            /* aria-pressed is the state the CSS reads to swap the icon pair, and
               the one a screen reader announces. Both icons ship in the markup so
               toggling costs no request and no flicker. */
            ?>
            <button
                type="button"
                class="wpc-eye"
                aria-pressed="false"
                aria-controls="<?php echo esc_attr($id); ?>"
                data-wpc-reveal="<?php echo esc_attr($id); ?>"
                data-label-show="<?php echo esc_attr($showLabel); ?>"
                data-label-hide="<?php echo esc_attr($hideLabel); ?>"
                aria-label="<?php echo esc_attr($showLabel); ?>"
                title="<?php echo esc_attr($showLabel); ?>"
            >
                <svg class="wpc-eye-on" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                     stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7Z" />
                    <circle cx="12" cy="12" r="3" />
                </svg>
                <svg class="wpc-eye-off" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                     stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M10.7 6.2A9.8 9.8 0 0 1 12 6c6.4 0 10 7 10 7a17 17 0 0 1-2.4 3.2M6.5 7.6A17 17 0 0 0 2 13s3.6 7 10 7a9.7 9.7 0 0 0 4.2-.9" />
                    <path d="M9.9 9.9a3 3 0 0 0 4.2 4.2" />
                    <path d="M3 3l18 18" />
                </svg>
            </button>
        </div>
        <?php
    }
}

/* The stage is position:fixed, so it must clear the admin bar — whose height WP
   itself varies (32px desktop, 46px under 782px). Publishing it as a custom
   property lets the CSS above stay static while still tracking the real bar. */
?>
<script>
    (function () {
        document.body.classList.add('wpos-handoff-locked');
        var sync = function () {
            var bar = document.getElementById('wpadminbar');
            document.documentElement.style.setProperty(
                '--wpc-admin-bar',
                (bar ? bar.offsetHeight : 32) + 'px'
            );
        };
        sync();
        window.addEventListener('resize', sync);

        /* Reveal toggles. Delegated from the document so it covers however many
           password fields the including screen renders (one on the lock screen,
           two on the reset screen) with no per-field wiring. */
        document.addEventListener('click', function (e) {
            var btn = e.target && e.target.closest ? e.target.closest('.wpc-eye') : null;
            if (!btn) { return; }

            var input = document.getElementById(btn.getAttribute('data-wpc-reveal'));
            if (!input) { return; }

            var show = input.type === 'password';
            input.type = show ? 'text' : 'password';

            var label = show
                ? btn.getAttribute('data-label-hide')
                : btn.getAttribute('data-label-show');
            btn.setAttribute('aria-pressed', show ? 'true' : 'false');
            btn.setAttribute('aria-label', label);
            btn.setAttribute('title', label);

            /* Keep the caret where the user left it — changing `type` moves it to
               the end in some browsers, which is jarring mid-typing. */
            var caret = input.value.length;
            try { caret = input.selectionStart === null ? caret : input.selectionStart; } catch (err) {}
            input.focus();
            try { input.setSelectionRange(caret, caret); } catch (err) {}
        });
    }());

    /* ── Watch for the handover ending ──
       This screen is where a client waits while their agency lifts the handover
       from the WPOS dashboard, and until now it could not tell that it had:
       the webhook does not reach a site behind a firewall, and the plugin's poll
       only runs when a page loads — so this page sat here asking for a password
       that no longer guarded anything, until someone thought to refresh.

       One boolean, polled. Reloading (rather than rewriting the DOM) is the
       honest move here: what replaces this screen is a whole different admin
       page that only PHP can build, and there is nothing on this one to lose —
       no draft, no scroll position, at most a half-typed password. */
    (function () {
        var ROOT = <?php echo wp_json_encode(esc_url_raw(rest_url(\WPOS\Core\LegacyProtocol::NS_V1 . '/handoff-state'))); ?>;
        if (!ROOT || typeof window.fetch !== 'function') { return; }

        /* What this page was built for. A reload is only warranted when the
           server disagrees with it. */
        var RENDERED_AS = true;

        /* 15s while the tab is in front. Nothing at all while it is hidden —
           a backgrounded tab has nobody to show a reload to, and a client who
           leaves this open for a week should not be a standing request every
           15 seconds for a week. The visibility handler checks once on the way
           back, so returning to the tab is as fast as a poll. */
        var INTERVAL = 15000;
        var timer = null;

        /* Consecutive failures. A dropped wifi or a restarting server answers
           nothing, and treating that as "handover ended" would reload a locked
           screen into another locked screen, repeatedly. Silence is never a
           state change; it only backs the poll off so a site that is genuinely
           down is not hammered by every open lock screen it has. */
        var misses = 0;

        var check = function () {
            fetch(ROOT, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                .then(function (r) { return r.ok ? r.json() : null; })
                .then(function (body) {
                    if (!body || typeof body.mode !== 'boolean') { misses++; return; }
                    misses = 0;
                    if (body.mode !== RENDERED_AS) { window.location.reload(); }
                })
                .catch(function () { misses++; })
                .then(function () {
                    if (misses >= 4) { stop(); }
                });
        };

        var stop = function () {
            if (timer) { window.clearInterval(timer); timer = null; }
        };

        var start = function () {
            if (timer || misses >= 4) { return; }
            timer = window.setInterval(check, INTERVAL);
        };

        document.addEventListener('visibilitychange', function () {
            if (document.hidden) { stop(); return; }
            check();
            start();
        });

        if (!document.hidden) { start(); }
    }());
</script>
