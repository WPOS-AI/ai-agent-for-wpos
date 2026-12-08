/**
 * The hosting providers, kept in memory so the Connectors surfaces paint them
 * at once.
 *
 * `/hosting-providers` goes plugin -> backend -> each provider's connection
 * state, and it used to be fetched fresh, from nothing, every time a Connectors
 * surface mounted. So the Composio and first-party rows were there immediately
 * and the hosting rows (Cloudways, DigitalOcean, ...) popped in many seconds
 * later. Same fix the catalog and the connections already have: a module-level
 * stale-while-revalidate cache, filled at boot, read synchronously on mount,
 * revalidated in the background.
 */
import { listHostingProviders, type HostingProvider } from './hostingApi';

let cache: HostingProvider[] | null = null;
let inFlight: Promise<HostingProvider[]> | null = null;

/** Synchronous read: null until the first answer lands. */
export function getCachedHostingProviders(): HostingProvider[] | null {
  return cache;
}

/** Fetch and cache. Concurrent callers share one request. */
export function refreshHostingProviders(): Promise<HostingProvider[]> {
  if (!inFlight) {
    inFlight = listHostingProviders().then(
      (providers) => { cache = providers; inFlight = null; return providers; },
      (err) => { inFlight = null; throw err; },
    );
  }
  return inFlight;
}

/** Boot warm-up: a no-op when full or already in flight; failure is silent. */
export function preloadHostingProviders(): void {
  if (cache || inFlight) return;
  void refreshHostingProviders().catch(() => { /* the surface asks again and reports it */ });
}

/** Test seam. */
export function __resetHostingCache(): void {
  cache = null;
  inFlight = null;
}
