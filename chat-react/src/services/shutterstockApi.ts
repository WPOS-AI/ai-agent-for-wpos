/**
 * Shutterstock picker client for the plugin.
 *
 * Talks to the plugin's WP REST forwarders at /wpcursor/v1/shutterstock-*,
 * which proxy to the backend at /api/shutterstock/*. The licence key + site id
 * are injected server-side; the browser never sends them. Auth is the WP nonce.
 *
 * `previewUrl` on a search result is a WATERMARKED thumbnail for the picker
 * grid only. It must never be inserted into a page: the only thing that goes
 * to the agent is the licensed Media Library attachment ID from `importImages`.
 */

export interface ShutterstockResult {
  id: string;
  description: string;
  /** Watermarked preview: browse only, never insert. */
  previewUrl: string;
  aspect?: number | null;
}

export interface ShutterstockSearchResponse {
  page: number;
  totalCount: number;
  results: ShutterstockResult[];
}

export interface ShutterstockImportedItem {
  attachmentId: number;
  url: string;
  title?: string;
  alt?: string;
  shutterstockId?: string;
  licenseId?: string | null;
  licenseType?: string;
}

export interface ShutterstockImportResponse {
  items: ShutterstockImportedItem[];
  failed: { id: string; error: string }[];
}

export type ShutterstockApiError = Error & { status: number; code?: string };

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
    headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': nonce, ...(init.headers || {}) },
  });
  if (!response.ok) {
    let message = `Request failed (${response.status})`;
    let code: string | undefined;
    try {
      const body = await response.json();
      if (body?.error) message = String(body.error);
      else if (body?.message) message = String(body.message);
      if (body?.code) code = String(body.code);
    } catch (_) { /* keep default message */ }
    const err = new Error(message) as ShutterstockApiError;
    err.status = response.status;
    err.code = code;
    throw err;
  }
  return response.json() as Promise<T>;
}

export const shutterstockApi = {
  status(): Promise<{ connected: boolean }> {
    return wpFetch('/shutterstock-status');
  },
  search(query: string, page = 1): Promise<ShutterstockSearchResponse> {
    return wpFetch('/shutterstock-search', { method: 'POST', body: JSON.stringify({ query, page }) });
  },
  importImages(imageIds: string[], query: string): Promise<ShutterstockImportResponse> {
    return wpFetch('/shutterstock-import', { method: 'POST', body: JSON.stringify({ imageIds, query }) });
  },
};
