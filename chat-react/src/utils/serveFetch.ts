/**
 * serveFetch — a small client-side gate in front of the artifact serve
 * endpoint (`<WPOS API host>/upload/serve/...`) and other workspace reads.
 *
 * Opening the Files → Docs folder used to fire a burst of serve/preview
 * requests (one text/PDF fetch per visible doc, each with its own retry
 * loop). On a backend with rate limiting that tripped HTTP 429 "Too many
 * requests", which cascaded into previews failing and the list clearing
 * (#197). This module fixes that at the source:
 *
 *   1. Concurrency cap — at most MAX_CONCURRENT serve requests are in flight
 *      at once; the rest queue. A folder of 50 docs no longer fans out into
 *      50 simultaneous requests.
 *   2. 429 / 5xx backoff — transient rate-limit / server errors retry with
 *      exponential backoff, honouring a `Retry-After` header when present,
 *      instead of failing hard.
 *   3. In-flight dedup (serveText) — identical concurrent reads of the same
 *      URL share a single network request, so repeated renders / re-hovers
 *      don't multiply traffic.
 *
 * The concurrency slot is held across the backoff sleep on purpose: a request
 * that's being rate-limited should keep its slot (and keep total pressure
 * low) rather than free it for yet another request to pile on.
 */

const MAX_CONCURRENT = 4;

let active = 0;
const waiters: Array<() => void> = [];

function acquire(): Promise<void> {
  if (active < MAX_CONCURRENT) {
    active++;
    return Promise.resolve();
  }
  return new Promise<void>((resolve) => {
    waiters.push(() => {
      active++;
      resolve();
    });
  });
}

function release(): void {
  active = Math.max(0, active - 1);
  const next = waiters.shift();
  if (next) next();
}

function sleep(ms: number, signal?: AbortSignal): Promise<void> {
  return new Promise<void>((resolve, reject) => {
    if (signal?.aborted) {
      reject(new DOMException('Aborted', 'AbortError'));
      return;
    }
    const id = window.setTimeout(() => {
      signal?.removeEventListener('abort', onAbort);
      resolve();
    }, ms);
    const onAbort = () => {
      window.clearTimeout(id);
      reject(new DOMException('Aborted', 'AbortError'));
    };
    signal?.addEventListener('abort', onAbort, { once: true });
  });
}

export interface ServeFetchOpts {
  /** Total attempts before giving up (default 4). */
  maxAttempts?: number;
  /** Abort signal — checked before each attempt and passed to fetch. */
  signal?: AbortSignal;
}

const DEFAULT_ATTEMPTS = 4;

/**
 * fetch() through the serve gate: concurrency-limited, with retry on 429 and
 * 5xx using exponential backoff (250ms, 500ms, 1000ms …), honouring a numeric
 * `Retry-After` header when the server sends one. Resolves with the final
 * Response (which may still be non-ok after the last attempt — callers decide
 * how to surface that); rejects only on a network/abort error.
 */
export async function serveFetch(
  url: string,
  init: RequestInit = {},
  opts: ServeFetchOpts = {},
): Promise<Response> {
  const maxAttempts = opts.maxAttempts ?? DEFAULT_ATTEMPTS;
  const signal = opts.signal ?? init.signal ?? undefined;

  await acquire();
  try {
    for (let attempt = 1; ; attempt++) {
      if (signal?.aborted) throw new DOMException('Aborted', 'AbortError');
      const res = await fetch(url, { ...init, signal });
      const retryable = res.status === 429 || (res.status >= 500 && res.status < 600);
      if (retryable && attempt < maxAttempts) {
        const retryAfter = Number(res.headers.get('Retry-After'));
        const retryAfterMs = Number.isFinite(retryAfter) && retryAfter > 0 ? retryAfter * 1000 : 0;
        const backoff = 250 * 2 ** (attempt - 1);
        await sleep(Math.max(retryAfterMs, backoff), signal);
        continue;
      }
      return res;
    }
  } finally {
    release();
  }
}

const textInflight = new Map<string, Promise<string>>();

/**
 * Read a serve URL as text, deduplicating identical concurrent reads so a
 * folder that renders the same file in several places (row + hover preview)
 * issues one request. The shared request is NOT aborted when a single caller
 * unmounts — preview bodies are small and another caller may still want it;
 * the unmounting caller just stops listening via its own `signal`.
 */
export async function serveText(url: string, signal?: AbortSignal): Promise<string> {
  let shared = textInflight.get(url);
  if (!shared) {
    shared = (async () => {
      const res = await serveFetch(url, { credentials: 'omit', cache: 'no-store' });
      if (!res.ok) throw new Error(`status ${res.status}`);
      return res.text();
    })();
    textInflight.set(url, shared);
    shared.catch(() => {}).finally(() => {
      // Only clear if we're still the current entry (a later read may have
      // replaced it after this one settled).
      if (textInflight.get(url) === shared) textInflight.delete(url);
    });
  }

  if (!signal) return shared;

  // Let the caller bail out on its own abort without disturbing the shared
  // request that other live consumers may still be awaiting.
  return new Promise<string>((resolve, reject) => {
    const onAbort = () => reject(new DOMException('Aborted', 'AbortError'));
    if (signal.aborted) {
      onAbort();
      return;
    }
    signal.addEventListener('abort', onAbort, { once: true });
    shared!.then(
      (text) => {
        signal.removeEventListener('abort', onAbort);
        resolve(text);
      },
      (err) => {
        signal.removeEventListener('abort', onAbort);
        reject(err);
      },
    );
  });
}

/**
 * Run an arbitrary async task inside the same concurrency limiter — used for
 * pdf.js `getDocument()` loads, which fetch the URL internally (outside our
 * fetch wrapper) but should still count against the serve budget so a grid of
 * PDF previews doesn't bypass the cap.
 */
export async function runServeTask<T>(task: () => Promise<T>): Promise<T> {
  await acquire();
  try {
    return await task();
  } finally {
    release();
  }
}
