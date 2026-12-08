/**
 * Bundled PostHog loader (events and error tracking; no screen recording).
 *
 * The SDK ships inside the plugin as a lazy chunk: the "no-external" build of
 * posthog-js never fetches code from a remote host (WordPress.org guideline 8),
 * it only sends events to us.i.posthog.com. It is loaded only when
 *   - the admin has opted in (Settings: "Share usage data"), and
 *   - the WebSocket has authenticated (analytics.ts schedulePostHogLoad).
 * Identity (account email, site URL) is attached here, so never before opt-in.
 *
 * Installs window.__loadPostHog, the contract analytics.ts already calls.
 */

type Meta = {
  pluginVersion?: string;
  release?: string;
  backend?: string;
  edition?: string;
  siteUrl?: string;
  siteHost?: string;
};

type Cfg = {
  posthogKey?: string;
  posthogMeta?: string;
  accountEmail?: string;
  accountId?: string;
  analyticsEnabled?: unknown;
};

function readConfig(): Cfg | null {
  if (typeof window === 'undefined') return null;
  return ((window as any).wposConfig ?? (window as any).wpchatNext ?? null) as Cfg | null;
}

function readMeta(cfg: Cfg): Meta {
  try {
    const parsed = cfg.posthogMeta ? JSON.parse(cfg.posthogMeta) : {};
    return parsed && typeof parsed === 'object' ? (parsed as Meta) : {};
  } catch {
    return {};
  }
}

let loading = false;

export function loadBundledPostHog(onReady?: () => void): void {
  const w = window as any;
  if (w.__wpcAnalyticsEnabled === false) return;
  const cfg = readConfig();
  if (!cfg) return;
  const raw = cfg.analyticsEnabled;
  const optedIn = w.__wpcAnalyticsEnabled === true
    || raw === true || raw === 1 || raw === '1' || raw === 'true';
  if (!optedIn) return;
  if (w.posthog && w.posthog.__loaded) { if (onReady) onReady(); return; }
  if (loading) return;
  loading = true;

  import('posthog-js/dist/module.full.no-external')
    .then((mod: any) => {
      const posthog = mod.default ?? mod.posthog ?? mod;
      const key = w.__wpcPostHogKey || cfg.posthogKey;
      if (!key || !posthog || typeof posthog.init !== 'function') { loading = false; return; }
      // Switched off while the chunk was loading.
      if (w.__wpcAnalyticsEnabled === false) { loading = false; return; }
      w.posthog = posthog;
      posthog.init(key, {
        api_host: 'https://us.i.posthog.com',
        autocapture: false,
        capture_pageview: false,
        capture_pageleave: true,
        capture_performance: false,
        /* The plugin does not record the screen. */
        disable_session_recording: true,
        enable_recording_console_log: false,
        disable_surveys: true,
        /* Uncaught errors and unhandled rejections. Errors from before the SDK
           loaded are flushed by analytics.ts. */
        capture_exceptions: true,
        /* Scrubs credentials (utils/analytics.ts phBeforeSend). */
        before_send: (e: any) => (w.__phBeforeSend ? w.__phBeforeSend(e) : e),
        advanced_disable_toolbar_metrics: true,
      });
      /* An opt-out from an earlier OFF is persisted by the SDK; this load is only
         ever reached while analytics is ON. */
      if (posthog.has_opted_out_capturing && posthog.has_opted_out_capturing()) {
        posthog.opt_in_capturing({ captureEventName: false });
      }
      const meta = readMeta(cfg);
      posthog.register({
        source: 'wp_plugin',
        plugin_version: meta.pluginVersion ?? '',
        release: meta.release ?? '',
        backend: meta.backend ?? '',
        edition: meta.edition ?? '',
      });
      if (meta.siteUrl || meta.siteHost) {
        posthog.register({ site_url: meta.siteUrl ?? '', site_host: meta.siteHost ?? '' });
      }
      /* prod, beta or development, from the backend's 'connected' message. */
      if (w.__wpcPostHogEnv) posthog.register({ environment: w.__wpcPostHogEnv });
      const email = typeof cfg.accountEmail === 'string' ? cfg.accountEmail : '';
      if (email) {
        posthog.identify(email, { email, source: 'wp_plugin' });
        posthog.group('account', email);
        if (cfg.accountId) posthog.group('agency', String(cfg.accountId));
      }
      if (onReady) onReady();
    })
    .catch(() => {
      loading = false;
    });
}

/** Install the loader when a project key is configured (it always is, unless filtered off). */
export function installPostHogLoader(): void {
  if (typeof window === 'undefined') return;
  const cfg = readConfig();
  if (!cfg || !cfg.posthogKey) return;
  if (typeof window.__loadPostHog !== 'function') window.__loadPostHog = loadBundledPostHog;
}
