import * as React from 'react';
import {
  subscribeComposio,
  getCachedComposioCatalog,
  getCachedComposioConnections,
  getCachedComposioAuthConfigs,
  type ComposioToolkit,
  type ComposioConnection,
  type ComposioAuthConfig,
} from '../services/composioApi';
import type { ConnectorItem } from '../components/SettingsPanel';

/**
 * The connector state the composer's Use connector strip and the Connectors
 * tab both show, read from ONE place.
 *
 * Each surface used to copy it into its own React state. A connect made in the
 * strip left the tab on its old copy (and the reverse), and the tab re-fetched
 * and re-drew its skeleton on every open even when the data was already here.
 * These read the shared caches live, so whichever surface loaded or changed
 * something, the other sees it, and nothing already loaded is loaded again.
 *
 * `null` means never loaded, as distinct from loaded and empty.
 */
export function useComposioCatalog(): ComposioToolkit[] | null {
  return React.useSyncExternalStore(subscribeComposio, getCachedComposioCatalog);
}

export function useComposioConnections(): ComposioConnection[] | null {
  return React.useSyncExternalStore(subscribeComposio, getCachedComposioConnections);
}

export function useComposioAuthConfigs(): ComposioAuthConfig[] | null {
  return React.useSyncExternalStore(subscribeComposio, getCachedComposioAuthConfigs);
}

/* ── First-party statuses (Figma, Google Stitch, WooCommerce) ─────────────
   These come from the settings snapshot rather than Composio, and the two
   surfaces each kept their own record of them too. One record now: whoever
   learns a status (a fresh snapshot, or a card reporting a connect) writes it
   here and both surfaces repaint. */
type Status = ConnectorItem['status'];
export type FirstPartyStatuses = Record<string, Status>;

let _statuses: FirstPartyStatuses | null = null;
const _statusListeners = new Set<() => void>();
function emitStatuses(): void {
  for (const fn of _statusListeners) {
    try { fn(); } catch { /* keep the other subscribers alive */ }
  }
}
function subscribeStatuses(fn: () => void): () => void {
  _statusListeners.add(fn);
  return () => { _statusListeners.delete(fn); };
}
const EMPTY: FirstPartyStatuses = {};
const getStatuses = (): FirstPartyStatuses => _statuses ?? EMPTY;

/** Replace the whole record, from a fresh settings snapshot. */
export function setFirstPartyStatuses(next: FirstPartyStatuses): void {
  _statuses = next;
  emitStatuses();
}

/** One connector's status changed (a card finished connecting or disconnecting). */
export function patchFirstPartyStatus(name: string, status: Status): void {
  _statuses = { ...(_statuses ?? {}), [name]: status };
  emitStatuses();
}

/**
 * The shared first-party statuses. `seed` fills the record the first time
 * anyone asks, from whatever snapshot is already cached, so the first paint
 * is right without waiting on a fetch; it is ignored once the record exists.
 */
export function useFirstPartyStatuses(seed: () => FirstPartyStatuses): FirstPartyStatuses {
  if (_statuses === null) _statuses = seed();
  return React.useSyncExternalStore(subscribeStatuses, getStatuses);
}

/** Test seam: forget the shared record between cases. */
export function __resetFirstPartyStatuses(): void {
  _statuses = null;
}
