/**
 * Hosting providers (Kinsta, WP Engine, …) for the Connectors tab.
 *
 * Talks to the plugin's own REST routes (src/Chat/HostingApi.php), which
 * forward to the backend with the site's licence key. The connections are the
 * WORKSPACE's — the same rows the WPOS dashboard shows — so connecting here or
 * there is the same act. Keys are write-only: nothing returned carries one.
 *
 * Auth is by WP nonce (X-WP-Nonce), same as every other plugin-REST call.
 */

export interface HostingField {
    name: string;
    label: string;
    secret: boolean;
    optional?: boolean;
    help: string | null;
}

export interface HostingProvider {
    id: string;
    label: string;
    docsUrl: string;
    /** OAuth sign-in is available alongside the API key. */
    oauth?: boolean;
    fields: HostingField[];
    tools: { name: string; capability: string; risk: 'read' | 'write' | 'destructive'; destructive: boolean }[];
    connection: { label: string | null; status: 'connected' | 'expired' | string; connectedAt: string; updatedAt?: string; lastVerifiedAt?: string } | null;
}

function getWpConfig() {
    const cfg = (window as any).wposConfig ?? (window as any).wpchatNext;
    if (!cfg?.restUrl || !cfg?.nonce) {
        throw new Error('Plugin REST config missing (restUrl / nonce)');
    }
    return { base: String(cfg.restUrl).replace(/\/+$/, ''), nonce: String(cfg.nonce) };
}

async function wpFetch<T>(path: string, init: RequestInit = {}): Promise<T> {
    const { base, nonce } = getWpConfig();
    const response = await fetch(`${base}${path}`, {
        credentials: 'same-origin',
        ...init,
        headers: {
            'Content-Type': 'application/json',
            'X-WP-Nonce': nonce,
            ...(init.headers || {}),
        },
    });
    let body: any = null;
    try { body = await response.json(); } catch (_) { /* empty or non-JSON */ }
    if (!response.ok) {
        const err = new Error(body?.error || body?.message || `Request failed (${response.status})`) as Error & { status: number };
        err.status = response.status;
        throw err;
    }
    return body as T;
}

export async function listHostingProviders(): Promise<HostingProvider[]> {
    const data = await wpFetch<{ providers?: HostingProvider[] }>('/hosting-providers');
    return data?.providers || [];
}

export async function connectHostingProvider(provider: string, credentials: Record<string, string>): Promise<void> {
    await wpFetch('/hosting-connect', { method: 'POST', body: JSON.stringify({ provider, credentials }) });
}

/** The provider's consent URL, to open in a popup; the backend finishes the exchange on its own callback. */
export async function startHostingOAuth(provider: string): Promise<string> {
    const data = await wpFetch<{ url?: string }>('/hosting-oauth-start', { method: 'POST', body: JSON.stringify({ provider }) });
    if (!data?.url) throw new Error('No sign-in URL returned');
    return data.url;
}

export async function disconnectHostingProvider(provider: string): Promise<void> {
    await wpFetch('/hosting-disconnect', { method: 'POST', body: JSON.stringify({ provider }) });
}

/** Brand favicon domain per provider — the same marks the dashboard shows. */
export const HOSTING_DOMAINS: Record<string, string> = {
    kinsta: 'kinsta.com',
    wpengine: 'wpengine.com',
    rocketnet: 'rocket.net',
    cloudways: 'cloudways.com',
    pressable: 'pressable.com',
    hostinger: 'hostinger.com',
    hostingcom: 'hosting.com',
    instawp: 'instawp.com',
    wpcloud: 'wp.cloud',
    digitalocean: 'digitalocean.com',
    godaddy: 'godaddy.com',
};

/** "Sites, staging, backups, cache, logs" — what a provider's tools cover. */
export function hostingToolSummary(tools: HostingProvider['tools']): string {
    const verbs = new Set<string>();
    for (const t of tools) {
        if (/site|environment|install|app/.test(t.name)) verbs.add('Sites');
        if (/server|droplet|reboot/.test(t.name)) verbs.add('servers');
        if (t.name.includes('staging')) verbs.add('staging');
        if (/backup|snapshot/.test(t.name)) verbs.add('backups');
        if (t.name.includes('cache')) verbs.add('cache');
        if (t.name.includes('log')) verbs.add('logs');
        if (t.name.includes('php')) verbs.add('PHP');
        if (/dns|domain/.test(t.name)) verbs.add('domains & DNS');
    }
    const list = [...verbs];
    if (list.length && list[0] !== 'Sites') list[0] = list[0].charAt(0).toUpperCase() + list[0].slice(1);
    return list.join(', ');
}
