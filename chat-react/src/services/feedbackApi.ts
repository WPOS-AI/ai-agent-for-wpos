/**
 * Deliverable-feedback client for the plugin.
 *
 * Talks to the plugin's WP REST forwarders at /wpcursor/v1/feedback-*, which
 * proxy to the backend at /api/feedback/*. The licence key + site id are
 * injected server-side; the browser never sends them. Auth is the WP nonce.
 */

export type FeedbackDeliverableType = 'page' | 'landing_page' | 'site' | 'redesign' | 'content_batch';

export interface FeedbackPrompt {
  deliverableId: string;
  type: FeedbackDeliverableType;
  title: string;
  url: string | null;
  /** 1-based: 1 = first ask, 2+ = follow-ups. */
  promptNumber: number;
  maxPrompts: number;
  previousRating: number | null;
  previousComment: string | null;
  /** On follow-ups: what changed since the last rating. */
  changeSummary: string | null;
}

export interface FeedbackRespondResponse {
  ok: boolean;
  status: 'satisfied' | 'pending' | 'gave_up';
  nextPromptAt: string | null;
}

export type FeedbackApiError = Error & { status: number; code?: string };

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
    const err = new Error(message) as FeedbackApiError;
    err.status = response.status;
    err.code = code;
    throw err;
  }
  return response.json() as Promise<T>;
}

export const feedbackApi = {
  pending(): Promise<{ prompt: FeedbackPrompt | null }> {
    return wpFetch('/feedback-pending');
  },
  respond(deliverableId: string, rating: number, comment?: string): Promise<FeedbackRespondResponse> {
    const trimmed = (comment || '').trim();
    return wpFetch('/feedback-respond', {
      method: 'POST',
      body: JSON.stringify({ deliverableId, rating, ...(trimmed ? { comment: trimmed.slice(0, 2000) } : {}) }),
    });
  },
  dismiss(deliverableId: string): Promise<{ ok: boolean }> {
    return wpFetch('/feedback-dismiss', { method: 'POST', body: JSON.stringify({ deliverableId }) });
  },
  optOut(): Promise<{ ok: boolean }> {
    return wpFetch('/feedback-opt-out', { method: 'POST', body: JSON.stringify({}) });
  },
  /**
   * The view beacon: the user actually looked at a delivered page. By
   * deliverableId when known, else by its URL. If the deliverable was
   * already settled (nothing has gone wrong since delivery), the backend
   * asks right here -- `prompt` carries that ask, same shape as `pending()`.
   */
  seen(target: { deliverableId?: string; url?: string }): Promise<{ ok: boolean; seen: boolean; prompt: FeedbackPrompt | null }> {
    return wpFetch('/feedback-seen', { method: 'POST', body: JSON.stringify(target) });
  },
};
