/**
 * Composio API client for the plugin.
 *
 * Talks to the plugin's WP REST forwarders at /wpcursor/v1/composio-*,
 * which proxy through to the backend at /api/composio/*. The license key
 * + site id are injected server-side — we never put them on the wire from
 * the browser.
 *
 * Auth is by WP nonce (X-WP-Nonce), same as every other plugin-REST call
 * in this codebase.
 */

import { COMPOSIO_OAUTH_SOURCE } from '../constants/legacyProtocol';

export interface ComposioToolkit {
    slug: string;
    name: string;
    description?: string;
    logo_url?: string;
    categories?: string[];
    auth_schemes?: string[];
    /** Intersection of `auth_schemes` and what backend supports
     *  for BYO setup. Empty array → toolkit can't be set up via plugin
     *  (e.g. OAUTH1-only or CUSTOM scheme). Plugin uses this to decide
     *  whether to show the toolkit as connectable or as "not supported". */
    supported_schemes?: ComposioAuthScheme[];
    managed_auth_config_id?: string;
    tool_count?: number;
    /** True when Composio offers a managed-OAuth auth config for this
     *  toolkit (one-click connect). False/undefined → BYO required. */
    composio_managed_auth?: boolean;
    /** True for toolkits that connect via the backend's DCR_OAUTH path
     *  (dynamic client registration, e.g. Mobbin). Also one-click. */
    dcr_oauth?: boolean;
}

export type ComposioAuthScheme =
    | 'API_KEY'
    | 'BEARER_TOKEN'
    | 'BASIC_AUTH'
    | 'OAUTH2'
    | 'S2S_OAUTH2'
    | 'NO_AUTH'
    | 'GOOGLE_SERVICE_ACCOUNT';

export interface ComposioAuthConfig {
    id: number;
    scope: 'site' | 'account';
    siteId: string | null;
    accountId: string;
    toolkitSlug: string;
    authScheme: ComposioAuthScheme;
    composioAuthConfigId: string;
    label: string | null;
    status: 'ACTIVE' | 'INACTIVE';
    createdAt: string;
    updatedAt: string;
}

export interface ComposioAuthConfigsResponse {
    authConfigs: ComposioAuthConfig[];
}

export interface ComposioToolkitsResponse {
    toolkits: ComposioToolkit[];
    next_cursor?: string | null;
    total?: number;
    /** Slugs a PostHog connector flag switches off for this account. */
    hidden_connectors?: string[];
}

export interface ComposioConnection {
    id: number;
    scope: 'site' | 'account';
    siteId: string | null;
    accountId: string;
    toolkitSlug: string;
    status: 'INITIATED' | 'ACTIVE' | 'EXPIRED' | 'FAILED' | 'INACTIVE';
    connectedAccountId: string | null;
    lastStatusCheckAt: string | null;
    createdAt: string;
    updatedAt: string;
}

export interface ComposioConnectResponse {
    /** null when the backend completed the connection server-side from stored
     *  BYO credentials (API_KEY / BEARER_TOKEN / BASIC_AUTH). Nothing to open —
     *  the connection is already ACTIVE. Only OAuth-style flows return a URL. */
    redirectUrl: string | null;
    stateToken?: string;
    pendingConnectionId?: number;
    expiresAt?: string;
    connected?: boolean;
}

/** Answer from /composio-connect-status — the live view of an in-flight connect. */
export interface ComposioConnectStatusResponse {
    /** null when nothing live exists for this target. */
    status: ComposioConnection['status'] | null;
    connected: boolean;
    connectedAccountId?: string | null;
    scope?: 'site' | 'account';
    toolkitSlug?: string;
}

export interface ComposioConnectionsResponse {
    connections: ComposioConnection[];
}

// Window typing for wposConfig / wpchatNext is declared globally in
// src/types/index.ts — do not redeclare here (clashes with the canonical
// WPChatNextConfig shape).

function getWpConfig() {
    const cfg = (window as any).wposConfig ?? (window as any).wpchatNext;
    if (!cfg?.restUrl || !cfg?.nonce) {
        throw new Error('Plugin REST config missing (restUrl / nonce)');
    }
    return { base: String(cfg.restUrl).replace(/\/+$/, ''), nonce: String(cfg.nonce) };
}

async function wpFetch<T>(
    path: string,
    init: RequestInit = {}
): Promise<T> {
    const { base, nonce } = getWpConfig();
    const url = `${base}${path}`;
    const response = await fetch(url, {
        credentials: 'same-origin',
        ...init,
        headers: {
            'Content-Type': 'application/json',
            'X-WP-Nonce': nonce,
            ...(init.headers || {}),
        },
    });
    if (!response.ok) {
        let message = `Request failed (${response.status})`;
        try {
            const errBody = await response.json();
            if (errBody?.error) message = String(errBody.error);
            else if (errBody?.message) message = String(errBody.message);
        } catch (_) {}
        const err = new Error(message) as Error & { status: number };
        err.status = response.status;
        throw err;
    }
    if (response.status === 204) return undefined as unknown as T;
    return response.json() as Promise<T>;
}

/* ── Catalog warm-cache ───────────────────────────────────────────
 * Fetches the FULL Composio toolkit catalog (all ~1040 entries)
 * exactly once per session. Subsequent callers (the Connectors tab
 * specifically) get the cached array without waiting on Composio.
 *
 * The cache stores both the resolved value and the in-flight promise,
 * so concurrent callers during the warmup window all wait on the same
 * fetch instead of firing duplicates.
 */
/* ONE STORE, TWO SURFACES. The composer's Use connector strip and the
   Connectors tab both show these caches. Each used to copy them into its own
   React state, so a connect made in one left the other on its old copy, and
   the tab re-fetched and re-drew its skeleton on every open even with the
   data in hand. Every write below now emits, and both surfaces read through
   useComposioStore (useSyncExternalStore), so there is one copy and it is
   live. */
const _listeners = new Set<() => void>();
function _emit(): void {
    for (const fn of _listeners) {
        try { fn(); } catch { /* keep the other subscribers alive */ }
    }
}
/** Subscribe to any change in the catalog, connections or auth configs. */
export function subscribeComposio(fn: () => void): () => void {
    _listeners.add(fn);
    return () => { _listeners.delete(fn); };
}

/* Connectors a PostHog `connector-<slug>` flag switches OFF for this account (the
 * backend returns them with the `all` catalog). Keys are normalised (a-z0-9 only). */
let _hiddenConnectorKeys = new Set<string>();
export const isConnectorHiddenByFlag = (...candidates: (string | undefined)[]) =>
    candidates.some((c) => c && _hiddenConnectorKeys.has(c.toLowerCase().replace(/[^a-z0-9]/g, '')));

let _catalogCache: ComposioToolkit[] | null = null;
let _catalogPromise: Promise<ComposioToolkit[]> | null = null;

async function _fetchCatalog(): Promise<ComposioToolkit[]> {
    const all: ComposioToolkit[] = [];
    const seen = new Set<string>();
    const absorb = (page: ComposioToolkit[] | undefined) => {
        for (const t of (page || [])) {
            if (t?.slug && !seen.has(t.slug)) {
                seen.add(t.slug);
                all.push(t);
            }
        }
    };

    // One-shot first. Backends that support `all` page the catalog themselves
    // (behind a shared 24h cache) and answer with the whole thing and no
    // cursor. This used to be a six-round-trip walk from here — each hop
    // browser → WP forwarder → backend → Composio, strictly sequential
    // because every page needs the previous page's cursor, and the panel's
    // skeleton was gated on all of it: ~8s before the list could paint.
    //
    // `limit` is sent alongside `all` and is NOT redundant: a backend that
    // supports `all` handles it before parsing `limit` and ignores it by
    // design, but one that does not falls back to its own default page size
    // of 50 — so omitting it would make the fallback walk 50 + 200×5 + 20 =
    // 7 requests where the old code did 200×5 + 70 = 6. Sending 200 keeps
    // the pre-`all` path exactly as fast as it was, rather than one round
    // trip slower.
    const first = await composioApi.listToolkits({ all: true, limit: 200 });
    absorb(first.toolkits);
    _hiddenConnectorKeys = new Set((first.hidden_connectors || []).map((s) => String(s).toLowerCase().replace(/[^a-z0-9]/g, '')));
    if (!first.next_cursor) return all;

    // Fallback: an older backend ignored `all` and gave us an ordinary first
    // page. Walk the cursor from there, as before. Capped at 20 in case the
    // cursor ever fails to terminate.
    let cursor: string | undefined = first.next_cursor;
    for (let i = 0; i < 20 && cursor; i++) {
        const resp: ComposioToolkitsResponse = await composioApi.listToolkits({ limit: 200, cursor });
        absorb(resp.toolkits);
        cursor = resp.next_cursor || undefined;
    }
    return all;
}

/** Synchronous read of the catalog cache — null if nothing has fetched
 *  yet. Used by callers that can't (or don't want to) await, e.g. the
 *  universal-search hits inside NewTabLauncher's `useMemo`. The cache is
 *  populated by `preloadComposioCatalog()` at app boot. */
export function getCachedComposioCatalog(): ComposioToolkit[] | null {
    return _catalogCache;
}

/** Resolve the full catalog. Cached after the first call. */
export async function getComposioCatalog(): Promise<ComposioToolkit[]> {
    if (_catalogCache) return _catalogCache;
    if (!_catalogPromise) {
        _catalogPromise = _fetchCatalog().then(
            (v) => { _catalogCache = v; _emit(); return v; },
            (err) => { _catalogPromise = null; throw err; },
        );
    }
    return _catalogPromise;
}

/* Resolve a single toolkit's logo by slug, deduped per slug. Prefers the
 * already-loaded catalog (zero network); otherwise does ONE search per slug and
 * caches the promise so connected rows (or remounts) reusing the same slug share
 * a single request instead of each firing `composio-toolkits?q=<slug>`. */
const _logoBySlug = new Map<string, Promise<string | null>>();
export function getToolkitLogo(slug: string): Promise<string | null> {
    const key = slug.toLowerCase();
    const inCatalog = _catalogCache?.find((t) => t.slug.toLowerCase() === key);
    if (inCatalog) return Promise.resolve(inCatalog.logo_url || null);
    let p = _logoBySlug.get(key);
    if (!p) {
        p = composioApi
            .listToolkits({ q: slug, limit: 50 })
            .then((r) => (r.toolkits || []).find((t) => t.slug.toLowerCase() === key)?.logo_url || null)
            .catch(() => null);
        _logoBySlug.set(key, p);
    }
    return p;
}

/**
 * Fire-and-forget warm-up. Safe to call from app boot — quietly populates
 * the cache so the Connectors tab doesn't pay the network cost on open.
 * No throw, no await, no UI side-effects.
 */
export function preloadComposioCatalog(): void {
    if (_catalogCache || _catalogPromise) return;
    void getComposioCatalog().catch(() => {
        // Errors here are silent on purpose — the Connectors tab will
        // re-attempt and surface a real error message if needed.
    });
}

/* ── Connections + auth-configs SWR cache ────────────────────────
 * The Connectors panel previously re-fetched both endpoints on every
 * mount. With these caches it can paint instantly from memory and
 * revalidate in the background, dropping perceived load time to ~0
 * after the first open. Mutations (connect, disconnect, create/update
 * auth-config) invalidate so the next read pulls fresh data.
 */
let _connectionsCache: ComposioConnection[] | null = null;
let _connectionsPromise: Promise<ComposioConnection[]> | null = null;
let _authConfigsCache: ComposioAuthConfig[] | null = null;
let _authConfigsPromise: Promise<ComposioAuthConfig[]> | null = null;
/* STALE, NOT GONE. Invalidating used to null the cache. Once the surfaces read
   the cache directly, any render between an invalidate and the refetch that
   follows it read null and emptied the connected list for a moment, and the
   connect poll invalidates on every attempt. So invalidate marks the data
   stale and leaves it on screen; the refresh replaces it. Nothing relied on
   the null: both refresh functions fetch whatever the cache holds. */
let _connectionsStale = false;
let _authConfigsStale = false;

/** True when connections have never loaded, or were invalidated since. */
export function composioConnectionsNeedFetch(): boolean {
    return _connectionsCache === null || _connectionsStale;
}

/** Synchronous cache read — null when nothing fetched yet. */
export function getCachedComposioConnections(): ComposioConnection[] | null {
    return _connectionsCache;
}

/** Fetch + cache. Concurrent callers share the same in-flight promise. */
export async function refreshComposioConnections(): Promise<ComposioConnection[]> {
    if (!_connectionsPromise) {
        _connectionsPromise = composioApi
            .listConnections()
            .then(
                (r) => {
                    _connectionsCache = r.connections;
                    _connectionsStale = false;
                    _connectionsPromise = null;
                    _emit();
                    return r.connections;
                },
                (err) => { _connectionsPromise = null; throw err; },
            );
    }
    return _connectionsPromise;
}

export function invalidateComposioConnections(): void {
    _connectionsStale = true;
}

export function preloadComposioConnections(): void {
    if ((_connectionsCache && !_connectionsStale) || _connectionsPromise) return;
    void refreshComposioConnections().catch(() => { /* silent */ });
}

/** Synchronous cache read — null when nothing fetched yet. */
export function getCachedComposioAuthConfigs(): ComposioAuthConfig[] | null {
    return _authConfigsCache;
}

/* Backends from before the BYO auth_configs ship 404 this endpoint.
   Treat 404 as "no BYO configs", same fallback the Connectors panel
   used to do inline — that way the cache fills with `[]` instead of
   re-throwing every call. */
export async function refreshComposioAuthConfigs(): Promise<ComposioAuthConfig[]> {
    if (!_authConfigsPromise) {
        _authConfigsPromise = composioApi
            .listAuthConfigs()
            .then(
                (r) => {
                    _authConfigsCache = r.authConfigs;
                    _authConfigsStale = false;
                    _authConfigsPromise = null;
                    _emit();
                    return r.authConfigs;
                },
                (err) => {
                    _authConfigsPromise = null;
                    if (err?.status === 404) {
                        _authConfigsCache = [];
                        _authConfigsStale = false;
                        _emit();
                        return [];
                    }
                    throw err;
                },
            );
    }
    return _authConfigsPromise;
}

export function invalidateComposioAuthConfigs(): void {
    _authConfigsStale = true;
}

export function preloadComposioAuthConfigs(): void {
    if ((_authConfigsCache && !_authConfigsStale) || _authConfigsPromise) return;
    void refreshComposioAuthConfigs().catch(() => { /* silent */ });
}

export const composioApi = {
    /**
     * List all toolkits Composio supports. 24h cached server-side; safe
     * to call on every Connectors-tab mount.
     */
    async listToolkits(opts: { q?: string; category?: string; limit?: number; cursor?: string; all?: boolean } = {}): Promise<ComposioToolkitsResponse> {
        const params = new URLSearchParams();
        if (opts.q) params.set('q', opts.q);
        if (opts.category) params.set('category', opts.category);
        if (opts.limit) params.set('limit', String(opts.limit));
        if (opts.cursor) params.set('cursor', opts.cursor);
        // Whole catalog in one response. Mutually exclusive with the paging
        // params above — the backend ignores them when `all` is set.
        if (opts.all) params.set('all', '1');
        const qs = params.toString();
        return wpFetch<ComposioToolkitsResponse>(
            `/composio-toolkits${qs ? '?' + qs : ''}`
        );
    },

    /**
     * List connections visible to the current site — its own site-scoped
     * rows + every account-scoped row owned by the same account.
     */
    async listConnections(opts: { status?: string } = {}): Promise<ComposioConnectionsResponse> {
        const params = new URLSearchParams();
        if (opts.status) params.set('status', opts.status);
        const qs = params.toString();
        return wpFetch<ComposioConnectionsResponse>(
            `/composio-connections${qs ? '?' + qs : ''}`
        );
    },

    /**
     * Initiate an OAuth connection. Returns a redirect URL the caller
     * must open in a popup; the user finishes the handshake at the
     * provider and Composio redirects to our /api/composio/callback,
     * which then postMessages window.opener.
     */
    async connect(toolkitSlug: string, scope: 'site' | 'account' = 'site'): Promise<ComposioConnectResponse> {
        return wpFetch<ComposioConnectResponse>('/composio-connect', {
            method: 'POST',
            body: JSON.stringify({ toolkitSlug, scope }),
        });
    },

    /**
     * Live status of the connect flow currently in the popup, read from
     * Composio rather than from our own row. Cheap enough to poll every couple
     * of seconds, and authoritative: `connected` true means the backend has
     * already promoted the connection.
     *
     * It exists because the popup's postMessage is not a reliable witness —
     * see openComposioOAuthPopup below.
     */
    async connectStatus(
        toolkitSlug: string,
        scope: 'site' | 'account' = 'site',
    ): Promise<ComposioConnectStatusResponse> {
        const params = new URLSearchParams({ toolkitSlug, scope });
        return wpFetch<ComposioConnectStatusResponse>(
            `/composio-connect-status?${params.toString()}`
        );
    },

    /**
     * Revoke a connection. Idempotent.
     */
    async disconnect(id: number): Promise<void> {
        await wpFetch<void>('/composio-disconnect', {
            method: 'POST',
            body: JSON.stringify({ id }),
        });
    },

    // ── BYO auth_configs ─────────────────────────────────────────────
    // Customer-supplied credentials for the ~990 toolkits without
    // managed OAuth. See backend docs/composio-byo-auth.md.

    /** List BYO auth_configs visible to this site (own + account-shared). */
    async listAuthConfigs(): Promise<ComposioAuthConfigsResponse> {
        return wpFetch<ComposioAuthConfigsResponse>('/composio-auth-configs');
    },

    /** Create a new BYO auth_config. Returns the new id + Composio-side id.
     *  `credentials` shape depends on `authScheme` — see the SetupModal for
     *  the field-name contract per scheme. */
    async createAuthConfig(input: {
        scope: 'site' | 'account';
        toolkitSlug: string;
        authScheme: ComposioAuthScheme;
        credentials: Record<string, string>;
        label?: string;
    }): Promise<
        | { id: number; composioAuthConfigId: string }
        | { ok: true; noSetupRequired: true; toolkitSlug: string; message?: string }
    > {
        return wpFetch('/composio-auth-configs', {
            method: 'POST',
            body: JSON.stringify(input),
        });
    },

    /** Update credentials/label on an existing config. Updating credentials
     *  invalidates all derived connections — user must reconnect. */
    async updateAuthConfig(id: number, input: {
        credentials?: Record<string, string>;
        label?: string;
    }): Promise<void> {
        await wpFetch<void>('/composio-auth-configs-update', {
            method: 'POST',
            body: JSON.stringify({ id, ...input }),
        });
    },

    /** Delete a BYO auth_config. Cascades INACTIVE on derived connections. */
    async deleteAuthConfig(id: number): Promise<void> {
        await wpFetch<void>('/composio-auth-configs-delete', {
            method: 'POST',
            body: JSON.stringify({ id }),
        });
    },
};

/**
 * Helper: open the OAuth popup and resolve once the connection is real.
 *
 * Note on the close-vs-message race: the callback page fires postMessage
 * THEN window.close()s itself ~300ms later. Reliable in theory, but the
 * 500ms close-poll can observe `popup.closed=true` in the window between
 * the close call and the message event being delivered to our listener,
 * which made the UI flash a "Window closed" error on every successful
 * connect. We give postMessage a grace period after observing the close
 * before settling as failure — if no message arrives within the grace,
 * it's a real abandon.
 *
 * The deeper problem is that postMessage may never arrive AT ALL on a connect
 * that worked, because the popup never reaches our callback page: a user with no
 * account at the provider signs up inside the popup, and several providers end
 * signup in their own product rather than resuming the OAuth handshake —
 * Intercom lands the new workspace in its inbox with an onboarding conversation
 * open. Composio holds live credentials; the popup is simply somewhere else. The
 * user then saw a popup that never closed and, on giving up, an error.
 *
 * So the backend is polled for the whole time the popup is open, and every way
 * the flow can end — success as well as failure — confirms against it first.
 * `scope` must match the connect that was initiated ('site' here, as in
 * SettingsPanel) or the poll asks about the wrong target and never sees the
 * connection.
 */
const POPUP_POSTMESSAGE_GRACE_MS = 1500;

export function openComposioOAuthPopup(
    redirectUrl: string,
    toolkitSlug: string,
    {
        timeoutMs = 10 * 60 * 1000,
        pollMs = 2000,
        scope = 'site',
        signal,
    }: { timeoutMs?: number; pollMs?: number; scope?: 'site' | 'account'; signal?: AbortSignal } = {}
): Promise<{ ok: boolean; slug: string; reason?: string | null; openerFocused?: boolean }> {
    return new Promise((resolve, reject) => {
        const popup = window.open(
            redirectUrl,
            'composio_oauth',
            'width=600,height=720,menubar=no,toolbar=no'
        );
        if (!popup) {
            reject(new Error('Popup blocked. Please allow popups for this site.'));
            return;
        }

        const started = Date.now();
        let settled = false;
        let confirming = false;
        let closeGraceHandle: ReturnType<typeof setTimeout> | null = null;
        let pollHandle: ReturnType<typeof setTimeout> | null = null;

        const isConnected = async () => {
            try {
                return (await composioApi.connectStatus(toolkitSlug, scope)).connected;
            } catch (_) {
                return false; // a failed poll is not a verdict
            }
        };

        /**
         * The backend decides. Every way this flow can end goes through here —
         * success and failure alike — so no route reports a live connection as
         * dead, and every success ends the same way in the popup.
         *
         * `ifNotConnected` is what to settle with when the backend says the
         * connection is not live. It is null for the callback page's own success
         * message: that message is corroborated here, but it is not overruled,
         * because it comes from our origin and is only sent after the backend
         * promoted the connection. Letting a status read that has not caught up
         * manufacture a failure is precisely the bug this helper exists to stop.
         */
        async function settleUnlessConnected(
            ifNotConnected: { slug: string; reason: string | null; openerFocused?: boolean } | null,
        ) {
            if (settled || confirming) return;
            confirming = true;
            const connected = await isConnected();
            confirming = false;
            if (connected || !ifNotConnected) {
                confirmInPopupThenSettle();
                return;
            }
            settle({ ok: false, ...ifNotConnected });
        }

        function onMessage(event: MessageEvent) {
            const data = event.data;
            if (!data || typeof data !== 'object') return;
            if (data.source !== COMPOSIO_OAUTH_SOURCE) return;
            if (data.slug && data.slug !== toolkitSlug) return;
            if (data.ok) {
                // Not taken on trust either — the panel ends on the backend's
                // word wherever it can, and this way a success from the callback
                // page ends the same way as one we worked out ourselves: the
                // popup is told before it goes, rather than yanked shut.
                void settleUnlessConnected(null);
                return;
            }
            // The callback reports failure for a live connection when its state
            // token has expired — confirm before passing that on.
            void settleUnlessConnected({ slug: toolkitSlug, reason: data.reason ?? null });
        }

        function settle(
            result: { ok: boolean; slug: string; reason?: string | null; openerFocused?: boolean },
            { closeDelayMs = 0 }: { closeDelayMs?: number } = {},
        ) {
            if (settled) return;
            settled = true;
            window.removeEventListener('message', onMessage);
            clearInterval(closedPoll);
            clearTimeout(timeoutHandle);
            if (closeGraceHandle) clearTimeout(closeGraceHandle);
            if (pollHandle) clearTimeout(pollHandle);
            if (closeDelayMs > 0) {
                // The confirmation page closes itself; this is the backstop for
                // when navigating to it was refused.
                setTimeout(() => { try { popup?.close(); } catch (_) {} }, closeDelayMs);
            } else {
                try { popup?.close(); } catch (_) {}
            }
            resolve(result);
        }

        /**
         * End the flow in the window the user is actually looking at.
         *
         * When the provider stranded the popup on its own page, that is where the
         * user last was — signing up, naming a workspace. Having it vanish the
         * instant we work out the connection landed reads as a crash, so send it
         * to the backend's confirmation page first: it says "Connected." and
         * closes itself a beat later. Cross-origin navigation of a window we
         * opened is allowed; if COOP severed the handle it is a no-op and the
         * panel still flips to connected on its own.
         */
        function confirmInPopupThenSettle() {
            try {
                const cfg = (window as any).wposConfig ?? (window as any).wpchatNext;
                // apiUrl already ends in /api (see ReactChatPage::localize).
                const apiUrl = cfg?.apiUrl ? String(cfg.apiUrl).replace(/\/+$/, '') : '';
                if (apiUrl && popup && !popup.closed) {
                    popup.location.href =
                        `${apiUrl}/composio/connected?slug=${encodeURIComponent(toolkitSlug)}`;
                }
            } catch (_) { /* severed handle or no apiUrl — just close below */ }
            settle({ ok: true, slug: toolkitSlug, reason: null }, { closeDelayMs: 2500 });
        }

        // Poll while the popup is open, backing off as the flow drags on: a
        // signup takes minutes, the user cannot be hurried, and the later
        // intervals keep this off the backend's rate limiter.
        const delayFor = (elapsedMs: number) => {
            if (elapsedMs < 20_000) return pollMs;
            if (elapsedMs < 90_000) return Math.max(pollMs, 4_000);
            return Math.max(pollMs, 8_000);
        };
        function schedulePoll() {
            pollHandle = setTimeout(async () => {
                if (settled) return;
                if (await isConnected()) {
                    confirmInPopupThenSettle();
                    return;
                }
                if (!settled) schedulePoll();
            }, delayFor(Date.now() - started));
        }
        schedulePoll();

        const closedPoll = setInterval(() => {
            if (popup?.closed && !settled && !closeGraceHandle) {
                // `popup.closed` is NOT a reliable "user closed it" signal:
                // third-party OAuth pages (Google, Calendly) send COOP
                // `same-origin`, which severs our handle the moment the popup
                // navigates there, so `popup.closed` reads true while the
                // popup is still OPEN and the user is signing in.
                //
                // Focus disambiguates: a genuine user-close returns focus to
                // THIS window (document.hasFocus() === true); a COOP-severed
                // popup that's still open keeps focus on itself, so our window
                // stays blurred (false). We pass that hint to the caller,
                // which waits longer on the backend before declaring failure
                // when the popup is (probably) still open.
                const openerFocused =
                    typeof document !== 'undefined' && document.hasFocus();
                // Don't settle immediately — a success postMessage may still
                // be in flight; onMessage above pre-empts this if it arrives.
                closeGraceHandle = setTimeout(() => {
                    void settleUnlessConnected({
                        slug: toolkitSlug, reason: 'Window closed', openerFocused,
                    });
                }, POPUP_POSTMESSAGE_GRACE_MS);
            }
        }, 500);

        const timeoutHandle = setTimeout(() => {
            void settleUnlessConnected({ slug: toolkitSlug, reason: 'Timed out' });
        }, timeoutMs);

        window.addEventListener('message', onMessage);

        // The panel's own Cancel: close the window and settle as if the user
        // shut it, so the caller's cancelled path runs.
        if (signal) {
            const onAbort = () => {
                try { popup?.close(); } catch (_) { /* ignore */ }
                void settleUnlessConnected({ slug: toolkitSlug, reason: 'Window closed', openerFocused: true });
            };
            if (signal.aborted) onAbort();
            else signal.addEventListener('abort', onAbort, { once: true });
        }
    });
}
