/**
 * Redacts secret query/fragment parameters from a URL before it is sent to
 * PostHog: ?token=abc123 -> ?token=[REDACTED]. Only the value is replaced.
 * Non-strings (null, undefined) are returned as they are.
 *
 * Same rule as user-app's src/lib/sanitizeUrl.ts and the backend's
 * src/utils/sanitizeUrl.js; keep the lists and the path rules identical.
 */
// loginToken / email: user-app's /email-verified and /check-email links (a
// working sign-in link and the address). invite: pilot-invite tokens. nonce:
// Slack account linking. wpos_login: the sandbox administrator autologin
// credential in wp-admin links.
export const SENSITIVE_PARAMS = ['token', 'key', 'license', 'api_key', 'secret', 'auth', 'loginToken', 'email', 'invite', 'nonce', 'wpos_login'] as const;

const SENSITIVE_PARAM = new RegExp(`([?&#;])(${SENSITIVE_PARAMS.join('|')})=([^&#]*)`, 'gi');

// Pages whose path segment is the secret (user-app's /invite/<token> and
// /transfer/<token>): the links a recipient opens from an email.
const SENSITIVE_PATH = /\/(invite|transfer)\/[^/?#]+/gi;
// The same path URL-encoded inside another URL's query: ?next=%2Finvite%2F<token>.
const SENSITIVE_PATH_ENCODED = /%2F(invite|transfer)%2F[^&#%]+/gi;

/** Only the secret path segments, for free text (sanitizeUrl's query rule would swallow the text after a token=). */
export function redactSecretPaths(text: string): string {
  return text
    .replace(SENSITIVE_PATH, '/$1/[REDACTED]')
    .replace(SENSITIVE_PATH_ENCODED, '%2F$1%2F[REDACTED]');
}

export function sanitizeUrl<T>(url: T): T {
  if (typeof url !== 'string') return url;
  return url
    .replace(SENSITIVE_PATH, '/$1/[REDACTED]')
    .replace(SENSITIVE_PATH_ENCODED, '%2F$1%2F[REDACTED]')
    .replace(SENSITIVE_PARAM, '$1$2=[REDACTED]') as unknown as T;
}

/** An absolute URL or a path, as opposed to free text that happens to contain "&key=". */
const URL_LIKE = /^(?:[a-z][a-z0-9+.-]*:\/\/|\/)/i;

/**
 * Sanitise every URL-like string in a property bag, not just a fixed list of
 * keys: posthog-js builds names dynamically ($session_entry_url,
 * $initial_current_url in $set_once on the person profile). Same rule as
 * user-app's sanitizeDeep.
 */
export function sanitizeUrlProps(props: Record<string, unknown>): Record<string, unknown> {
  const out: Record<string, unknown> = {};
  for (const [k, v] of Object.entries(props)) {
    out[k] = typeof v === 'string' && URL_LIKE.test(v) ? sanitizeUrl(v) : v;
  }
  return out;
}
