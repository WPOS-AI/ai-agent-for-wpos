import { afterEach, describe, it, expect, vi } from 'vitest';

/**
 * The Composio caches are the ONE store the composer's connector strip and
 * the Connectors tab both read. These pin the three things that make that
 * work: every write tells the subscribers, invalidating keeps the data on
 * screen until fresh data replaces it, and two surfaces asking at once cost
 * one request.
 *
 * The module is re-imported per test so its caches start empty.
 */
async function freshModule() {
  vi.resetModules();
  return import('./composioApi');
}

afterEach(() => { vi.restoreAllMocks(); });

const conns = (status: string) => [{ toolkitSlug: 'calendly', status }] as never;

describe('Composio store', () => {
  it('tells subscribers when connections land, and fills the cache', async () => {
    const api = await freshModule();
    vi.spyOn(api.composioApi, 'listConnections').mockResolvedValue({ connections: conns('ACTIVE') } as never);
    const heard = vi.fn();
    api.subscribeComposio(heard);

    expect(api.getCachedComposioConnections()).toBeNull();
    await api.refreshComposioConnections();

    expect(heard).toHaveBeenCalled();
    expect(api.getCachedComposioConnections()).toEqual(conns('ACTIVE'));
    expect(api.composioConnectionsNeedFetch()).toBe(false);
  });

  it('keeps invalidated connections on screen until fresh ones replace them', async () => {
    /* It used to null them, and anything that re-rendered in the gap before
       the refetch landed drew an empty connected list for a moment; the
       connect poll invalidates on every attempt. */
    const api = await freshModule();
    const list = vi.spyOn(api.composioApi, 'listConnections').mockResolvedValue({ connections: conns('ACTIVE') } as never);
    await api.refreshComposioConnections();

    api.invalidateComposioConnections();
    expect(api.getCachedComposioConnections()).toEqual(conns('ACTIVE'));  // still shown
    expect(api.composioConnectionsNeedFetch()).toBe(true);                 // but due a refetch

    list.mockResolvedValue({ connections: conns('EXPIRED') } as never);
    await api.refreshComposioConnections();
    expect(api.getCachedComposioConnections()).toEqual(conns('EXPIRED'));
    expect(api.composioConnectionsNeedFetch()).toBe(false);
  });

  it('serves both surfaces asking at once with a single request', async () => {
    const api = await freshModule();
    const list = vi.spyOn(api.composioApi, 'listConnections').mockResolvedValue({ connections: conns('ACTIVE') } as never);

    await Promise.all([api.refreshComposioConnections(), api.refreshComposioConnections()]);
    expect(list).toHaveBeenCalledTimes(1);
  });

  it('stops telling a subscriber once it unsubscribes', async () => {
    const api = await freshModule();
    vi.spyOn(api.composioApi, 'listConnections').mockResolvedValue({ connections: conns('ACTIVE') } as never);
    const heard = vi.fn();
    const off = api.subscribeComposio(heard);
    off();
    await api.refreshComposioConnections();
    expect(heard).not.toHaveBeenCalled();
  });
});
