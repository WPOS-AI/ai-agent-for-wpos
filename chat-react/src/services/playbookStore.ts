import { useSyncExternalStore } from 'react';
import { playbookApi } from './api';
import type { PlaybookData } from '../types/playbook';

/*
 * One live copy of the Playbook, shared by the Playbook panel and the chat's
 * "Sent to your Playbook" cards.
 *
 * Each used to hold its own: the panel loaded once and kept it, so what the
 * agent proposed only showed after closing and reopening the tab, and a card
 * kept listing suggestions the owner had already confirmed. Now a finished
 * agent turn refreshes this store (the GET is also when the backend takes the
 * agent's drop box in), an open panel redraws from it, and a card lists only
 * what is still waiting.
 *
 * A save's answer is newer than any refresh already in flight, so a refresh
 * that started before the last save is thrown away rather than drawn.
 */

export interface PlaybookStoreState {
  data: PlaybookData | null;
  error: unknown;
  loading: boolean;
  /** When `data` last came from the server (a refresh or a save), ms. */
  updatedAt: number;
}

const INITIAL: PlaybookStoreState = { data: null, error: null, loading: false, updatedAt: 0 };
let state: PlaybookStoreState = INITIAL;
const listeners = new Set<() => void>();
let inflight: Promise<void> | null = null;
let writes = 0; // bumped by every set(); a refresh that saw an older count is stale

function emit(next: Partial<PlaybookStoreState>) {
  state = { ...state, ...next };
  for (const fn of listeners) fn();
}

export const playbookStore = {
  get: (): PlaybookStoreState => state,

  subscribe(fn: () => void): () => void {
    listeners.add(fn);
    return () => { listeners.delete(fn); };
  },

  /** The server's answer to a write: the newest Playbook there is. */
  set(data: PlaybookData) {
    writes++;
    emit({ data, error: null, updatedAt: Date.now() });
  },

  /**
   * Fetch the Playbook. Calls that overlap share one request. With `maxAgeMs`,
   * a copy fetched more recently than that is kept as it is.
   */
  refresh({ maxAgeMs = 0 }: { maxAgeMs?: number } = {}): Promise<void> {
    if (inflight) return inflight;
    if (maxAgeMs && state.data && Date.now() - state.updatedAt < maxAgeMs) return Promise.resolve();
    const startedAt = writes;
    emit({ loading: true });
    inflight = playbookApi.get()
      .then(({ playbook }) => {
        if (writes !== startedAt) return; // a save landed meanwhile; its answer is newer
        emit({ data: playbook, error: null, updatedAt: Date.now() });
      })
      .catch((error) => { emit({ error }); })
      .finally(() => { inflight = null; emit({ loading: false }); });
    return inflight;
  },

  /** Tests only. */
  reset() {
    state = INITIAL;
    inflight = null;
    writes = 0;
    listeners.clear();
  },
};

export function usePlaybookStore(): PlaybookStoreState {
  return useSyncExternalStore(playbookStore.subscribe, playbookStore.get, playbookStore.get);
}
