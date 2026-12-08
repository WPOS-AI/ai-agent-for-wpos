import * as React from 'react';
import {
  invalidateComposioConnections,
  refreshComposioConnections,
  type ComposioConnection,
} from '../services/composioApi';
import { t as translate } from '../i18n';

export interface UseComposioConnectOptions {
  /** Backend has no managed config and no BYO auth_config for this toolkit, so
   *  credentials are needed before a connect can start. The Connectors tab
   *  answers this by opening its API-key modal; the composer's picker opens
   *  the same modal, or sends the user to the tab when it cannot.
   *
   *  Return `false` when neither was possible - a cold catalog cache, or a
   *  toolkit the backend hides - and the connect fails out loud instead.
   *  Before this flow moved here, the 404 branch fell through to a throw
   *  whenever the toolkit could not be found, so the user saw an error; a
   *  caller that quietly did nothing turned that into a Connect button that
   *  spun and then sat there. Saying so in the contract keeps the next
   *  caller from rediscovering it. */
  onNeedsSetup: (slug: string) => boolean | void;
  onError: (message: string) => void;
  /** Connection confirmed ACTIVE by the backend. */
  onConnected: (slug: string) => void;
  /** Fresh connections after each poll, for surfaces holding their own copy. */
  onConnectionsChanged?: (connections: ComposioConnection[]) => void;
}

/**
 * The Composio connect flow, in one place.
 *
 * It lived inside SettingsPanel, which meant the composer's connector picker
 * could only hand off to that tab rather than connect. Two copies of an auth
 * flow drift, and a drifted auth flow leaves half-connected accounts, so it
 * moved here instead of being written twice.
 *
 * The shape of it, unchanged:
 *   - ask the backend to connect; a 404 means credentials are needed first
 *   - no redirectUrl means the backend already went ACTIVE from stored BYO
 *     credentials, so there is nothing to authorize and the popup is skipped
 *   - the backend, not the popup, decides success: poll for the ACTIVE row
 *
 * The poll budget is the subtle part. `popup.closed` firing does NOT mean the
 * user gave up: a COOP-severed third-party sign-in (Google, Calendly) reports
 * closed while still open, and focus staying off us is the tell. Erroring on
 * that was the bug this budget exists to avoid, so it waits ~45s in that case
 * and ~2s when the user really did close the window.
 */
export function useComposioConnect(opts: UseComposioConnectOptions) {
  const [pendingSlug, setPendingSlug] = React.useState<string | null>(null);

  /* Held in a ref so a caller passing inline callbacks does not rebuild
     `connect` on every render and restart nothing halfway through a poll. */
  const optsRef = React.useRef(opts);
  optsRef.current = opts;

  /* Aborts the sign-in popup in flight, so "Connecting…" can be cancelled. */
  const abortRef = React.useRef<AbortController | null>(null);
  const cancel = React.useCallback(() => { abortRef.current?.abort(); }, []);

  const connect = React.useCallback(async (slug: string) => {
    setPendingSlug(slug);
    const abort = new AbortController();
    abortRef.current = abort;
    try {
      const { composioApi, openComposioOAuthPopup } = await import('../services/composioApi');
      let redirectUrl: string | null;
      try {
        ({ redirectUrl } = await composioApi.connect(slug, 'site'));
      } catch (err: any) {
        if (err?.status === 404) {
          // Anything but an explicit `false` means the caller has it.
          if (optsRef.current.onNeedsSetup(slug) !== false) return;
          // It does not, so this is a failed connect like any other.
        }
        throw err;
      }

      const result = redirectUrl
        ? await openComposioOAuthPopup(redirectUrl, slug, { signal: abort.signal })
        : { ok: true, slug, reason: null as string | null, openerFocused: undefined };

      const isActive = (conns: ComposioConnection[]) =>
        conns.some((c) => c.toolkitSlug.toLowerCase() === slug.toLowerCase() && c.status === 'ACTIVE');
      const reallyClosedByUser =
        result.reason === 'Window closed' && result.openerFocused === true;

      let connections: ComposioConnection[] = [];
      let backendActive = false;
      const POLL_ATTEMPTS = result.ok ? 3 : (reallyClosedByUser ? 2 : 30);
      const POLL_INTERVAL_MS = reallyClosedByUser || result.ok ? 1000 : 1500;

      for (let attempt = 0; attempt < POLL_ATTEMPTS; attempt++) {
        invalidateComposioConnections();
        connections = await refreshComposioConnections();
        optsRef.current.onConnectionsChanged?.(connections);
        if (isActive(connections)) { backendActive = true; break; }
        // A non-close failure ("Deny", via postMessage) never flips to ACTIVE.
        if (result.reason && result.reason !== 'Window closed' && result.reason !== 'Timed out') break;
        if (attempt < POLL_ATTEMPTS - 1) {
          await new Promise((r) => setTimeout(r, POLL_INTERVAL_MS));
        }
      }

      if (backendActive) {
        optsRef.current.onConnected(slug);
      } else if (!result.ok) {
        const reason = abort.signal.aborted
          ? translate('errors.connector.signInCancelled')
          : (result.reason === 'Window closed' || result.reason === 'Timed out')
          ? translate('errors.connector.windowClosed')
          : (result.reason || translate('errors.connector.connectionFailedDot'));
        optsRef.current.onError(reason);
      }
    } catch (err: any) {
      optsRef.current.onError(err?.message || translate('errors.connector.connectionFailed'));
    } finally {
      abortRef.current = null;
      setPendingSlug(null);
    }
  }, []);

  return { connect, cancel, pendingSlug };
}
