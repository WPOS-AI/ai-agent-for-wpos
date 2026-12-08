/**
 * The Site tree pre-loads every page's widget list. Firing them all at once
 * (one WordPress boot each) starved the first page preview of connections, so
 * the background prefetch runs a few at a time and an opened page jumps it.
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import { REST_NS_EWB_V2 } from '../constants/legacyProtocol';

afterEach(() => {
  vi.unstubAllGlobals();
  vi.resetModules();
});

async function load() {
  (window as unknown as { wposConfig: unknown }).wposConfig = {
    restUrl: `https://s.test/wp-json/${REST_NS_EWB_V2}/`,
    nonce: 'n',
  };
  const resolvers: Array<() => void> = [];
  const urls: string[] = [];
  vi.stubGlobal('fetch', vi.fn((url: string) => {
    urls.push(url);
    return new Promise((resolve) => {
      resolvers.push(() => resolve(new Response(JSON.stringify({ widgets: [] }))));
    });
  }));
  const mod = await import('./useWidgetsForPage');
  return { mod, urls, resolvers };
}

const flush = () => new Promise((r) => setTimeout(r, 0));

describe('prefetchPageWidgets', () => {
  it('fetches a few pages at a time, not every page at once', async () => {
    const { mod, urls, resolvers } = await load();
    mod.prefetchPageWidgets([1, 2, 3, 4, 5, 6, 7, 8]);
    expect(urls).toHaveLength(3);

    resolvers.shift()!();
    await flush();
    expect(urls).toHaveLength(4);
  });

  it('lets a page the person opens skip the queue', async () => {
    const { mod, urls } = await load();
    mod.prefetchPageWidgets([1, 2, 3, 4, 5, 6]);
    mod.ensurePageWidgetsLoaded(6);
    expect(urls).toHaveLength(4);
    expect(urls[3]).toContain('/pages/6/widgets');
  });
});

describe('invalidatePageWidgets', () => {
  it('makes the next ensure re-read a page the agent may have changed', async () => {
    const { mod, urls, resolvers } = await load();
    mod.ensurePageWidgetsLoaded(1);
    resolvers.shift()!();
    await flush();
    mod.ensurePageWidgetsLoaded(1);
    expect(urls).toHaveLength(1);

    mod.invalidatePageWidgets();
    mod.ensurePageWidgetsLoaded(1);
    expect(urls).toHaveLength(2);
  });
});
