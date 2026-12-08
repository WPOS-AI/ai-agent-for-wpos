/**
 * The shared live Playbook: overlapping refreshes are one request, and a
 * refresh that started before a save never draws over the save's newer answer.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { PlaybookData } from '../types/playbook';

const api = vi.hoisted(() => ({ get: vi.fn() }));
vi.mock('./api', async (importOriginal) => {
  const real = await importOriginal<typeof import('./api')>();
  return { ...real, playbookApi: { ...real.playbookApi, get: api.get } };
});

import { playbookStore } from './playbookStore';

const pb = (site: string) => ({ site } as unknown as PlaybookData);

beforeEach(() => { playbookStore.reset(); api.get.mockReset(); });

describe('playbookStore', () => {
  it('overlapping refreshes share one request and notify subscribers', async () => {
    api.get.mockResolvedValue({ playbook: pb('A') });
    const seen: string[] = [];
    playbookStore.subscribe(() => { const d = playbookStore.get().data; if (d) seen.push(d.site); });
    await Promise.all([playbookStore.refresh(), playbookStore.refresh(), playbookStore.refresh()]);
    expect(api.get).toHaveBeenCalledTimes(1);
    expect(playbookStore.get().data?.site).toBe('A');
    expect(seen).toContain('A');
  });

  it('keeps a recent copy when asked with maxAgeMs', async () => {
    playbookStore.set(pb('A'));
    await playbookStore.refresh({ maxAgeMs: 60_000 });
    expect(api.get).not.toHaveBeenCalled();
  });

  it('a refresh that started before a save does not overwrite the save', async () => {
    let answer!: (v: unknown) => void;
    api.get.mockReturnValue(new Promise(r => { answer = r; }));
    const refreshing = playbookStore.refresh();
    playbookStore.set(pb('saved'));            // the owner saves meanwhile
    answer({ playbook: pb('older') });        // the earlier GET lands last
    await refreshing;
    expect(playbookStore.get().data?.site).toBe('saved');
  });

  it('records a failed refresh and keeps the last copy', async () => {
    playbookStore.set(pb('A'));
    api.get.mockRejectedValue(new Error('offline'));
    await playbookStore.refresh();
    expect(playbookStore.get().data?.site).toBe('A');
    expect(playbookStore.get().error).toBeTruthy();
    expect(playbookStore.get().loading).toBe(false);
  });
});
