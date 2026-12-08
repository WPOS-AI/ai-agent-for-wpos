/**
 * Dashboard (Workspace) links for the environment this site talks to.
 *
 * The plugin only knows its API URL. Non-production backends follow the
 * `<env>.api.<domain>` → `<env>.app.<domain>` pattern (beta.api.wpos.ai →
 * beta.app.wpos.ai, dev.api.wpcursor.com → dev.app.wpcursor.com). Anything
 * else — production's api.wpcursor.com / api.wpos.ai, localhost — falls back
 * to the production dashboard. QA ST-03: hard-coded app.wpos.ai links sent
 * beta users to production.
 */
export const PRODUCTION_DASHBOARD_ORIGIN = 'https://app.wpos.ai';

export function dashboardOrigin(apiUrl?: string | null): string {
  if (apiUrl) {
    try {
      const u = new URL(apiUrl);
      const m = u.hostname.match(/^(.+)\.api\.(.+)$/);
      if (m) return `${u.protocol}//${m[1]}.app.${m[2]}`;
    } catch { /* not a URL — production */ }
  }
  return PRODUCTION_DASHBOARD_ORIGIN;
}

function configuredApiUrl(): string | undefined {
  if (typeof window === 'undefined') return undefined;
  const w = window as any;
  return (w.wposConfig ?? w.wpchatNext)?.apiUrl;
}

/** Absolute dashboard URL for `path` (e.g. "/dashboard/plan") on this environment. */
export function dashboardUrl(path: string, apiUrl: string | null | undefined = configuredApiUrl()): string {
  return `${dashboardOrigin(apiUrl)}${path.startsWith('/') ? path : `/${path}`}`;
}

/** Bare host for copy text, e.g. "beta.app.wpos.ai". */
export function dashboardHost(apiUrl: string | null | undefined = configuredApiUrl()): string {
  return new URL(dashboardOrigin(apiUrl)).host;
}
