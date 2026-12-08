/**
 * Pins how a fresh connection token is asked for.
 *
 * Two details here are load-bearing for the "Time to reconnect" bug:
 *   • the renewed token is patched into the LIVE config, because that object is
 *     what both HTTP calls and the WebSocket handshake read;
 *   • `force` travels in the JSON body, never the query string — `restUrl` is
 *     the `?rest_route=/wpcursor/v1` form on plain-permalink sites, where an
 *     appended `?force=1` would be swallowed into the route value and 404,
 *     leaving the very sites that need the uncached mint unable to get one.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { refreshConnectionToken } from '@/services/api';
import { REST_NS_V1 } from '../constants/legacyProtocol';

const fetchMock = vi.fn();

const respondWith = (token: string) =>
  fetchMock.mockResolvedValue({
    ok: true,
    status: 200,
    json: () => Promise.resolve({ token, cached: false }),
    text: () => Promise.resolve(JSON.stringify({ token, cached: false })),
  } as unknown as Response);

const lastCall = () => fetchMock.mock.calls[fetchMock.mock.calls.length - 1];

beforeEach(() => {
  fetchMock.mockReset();
  vi.stubGlobal('fetch', fetchMock);
  (window as unknown as Record<string, unknown>).wposConfig = {
    restUrl: `http://localhost/?rest_route=/${REST_NS_V1}`,
    nonce: 'nonce-1',
    token: 'stale-token',
  };
});

afterEach(() => {
  vi.unstubAllGlobals();
  delete (window as unknown as Record<string, unknown>).wposConfig;
});

describe('refreshConnectionToken()', () => {
  it('patches the minted token into the live config', async () => {
    respondWith('minted-token');

    await expect(refreshConnectionToken()).resolves.toBe('minted-token');
    expect((window as unknown as Record<string, any>).wposConfig.token).toBe('minted-token');
  });

  it('asks for an uncached mint through the body, leaving the route untouched', async () => {
    respondWith('uncached-token');

    await refreshConnectionToken(true);

    const [url, init] = lastCall();
    expect(url, 'a query string here would corrupt the ?rest_route= form').toBe(
      `http://localhost/?rest_route=/${REST_NS_V1}/token`,
    );
    expect(JSON.parse(init.body as string)).toEqual({ force: true });
  });

  it('sends no body at all when the plain (cache-friendly) mint will do', async () => {
    respondWith('cached-token');

    await refreshConnectionToken();

    expect(lastCall()[1].body, 'an ordinary refresh must stay cacheable').toBeUndefined();
  });

  it('resolves null instead of throwing when the site cannot mint one', async () => {
    fetchMock.mockResolvedValue({
      ok: false,
      status: 403,
      json: () => Promise.resolve({ code: 'wpos_no_license' }),
      text: () => Promise.resolve('{}'),
    } as unknown as Response);

    await expect(refreshConnectionToken(true)).resolves.toBeNull();
  });
});
