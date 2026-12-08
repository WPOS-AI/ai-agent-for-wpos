/**
 * The Design System's data hook: the WordPress route plus brand-kit.md and
 * tokens.css from the agent's workspace. Each source can be missing or fail
 * without hiding what the others found.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, renderHook, waitFor } from '@testing-library/react';
import type { WorkspaceFileNode } from '../services/api';

const tree: { current: WorkspaceFileNode[]; loading: boolean } = { current: [], loading: false };
vi.mock('./useWorkspaceFiles', () => ({
  useWorkspaceFiles: () => ({ files: tree.current, loading: tree.loading, refresh: async () => {} }),
}));

import { DesignSystemFetchError, POLL_MS, clearDesignSystemCache, fetchWpDesignSystem, findWorkspaceFile, resolveAsset, useDesignSystem } from './useDesignSystem';
import { REST_NS_EWB_V2 } from '../constants/legacyProtocol';

const file = (path: string, size = 10): WorkspaceFileNode => ({ name: path.split('/').pop() as string, type: 'file', path, size });

const WP = {
  site: { name: 'Acme Home', host: 'acme.test', tagline: '', url: 'https://acme.test', logo: null, icon: null },
  colors: [{ slug: 'primary', name: 'Primary', color: '#2f4c3c' }],
  fonts: [], fontSizes: [], typography: [], spacing: [], radius: [], layout: null,
  sources: { colors: 'theme.json' },
};

type Reply = { ok: boolean; status?: number; json?: unknown; text?: string };
let routes: Record<string, Reply | (() => Reply)>;
let calls: string[];

beforeEach(() => {
  clearDesignSystemCache();
  tree.current = [];
  tree.loading = false;
  calls = [];
  routes = {};
  (window as any).wposConfig = { restUrl: `https://acme.test/wp-json/${REST_NS_EWB_V2}`, nonce: 'n0nce', apiUrl: 'https://api.test/api', siteId: 'site1' };
  vi.stubGlobal('fetch', vi.fn(async (url: string) => {
    calls.push(String(url));
    const key = Object.keys(routes).find((k) => String(url).includes(k));
    const reply = key ? routes[key] : { ok: false, status: 404 };
    const r = typeof reply === 'function' ? reply() : reply;
    return { ok: r.ok, status: r.status ?? (r.ok ? 200 : 500), json: async () => r.json, text: async () => r.text ?? '' } as Response;
  }));
});

afterEach(() => {
  vi.unstubAllGlobals();
  delete (window as any).wposConfig;
});

describe('findWorkspaceFile', () => {
  it('finds the shallowest file with that name, case-insensitively, through folders', () => {
    const nodes: WorkspaceFileNode[] = [
      { name: 'build', type: 'directory', path: 'build', children: [file('build/tokens.css')] },
      file('Tokens.css'),
    ];
    expect(findWorkspaceFile(nodes, 'tokens.css')).toBe('Tokens.css');
    expect(findWorkspaceFile(nodes.slice(0, 1), 'tokens.css')).toBe('build/tokens.css');
    expect(findWorkspaceFile(nodes, 'brand-kit.md')).toBeNull();
  });
});

describe('resolveAsset', () => {
  it('passes web URLs, anchors site paths on the origin, serves workspace paths, refuses scripts', () => {
    expect(resolveAsset('brand-kit.md', 'https://cdn.test/a.svg')).toBe('https://cdn.test/a.svg');
    expect(resolveAsset('brand-kit.md', '/wp-content/uploads/a.svg')).toBe(`${window.location.origin}/wp-content/uploads/a.svg`);
    expect(resolveAsset('docs/brand-kit.md', 'logo/a.svg')).toBe('https://api.test/api/upload/serve/site1/docs/logo/a.svg');
    expect(resolveAsset('docs/brand-kit.md', '../logo/a.svg')).toBe('https://api.test/api/upload/serve/site1/logo/a.svg');
    expect(resolveAsset('brand-kit.md', 'javascript:alert(1)')).toBeNull();
    expect(resolveAsset('brand-kit.md', 'data:image/svg+xml,<svg/>')).toBeNull();
  });
});

describe('useDesignSystem', () => {
  it('reads the WordPress route with the nonce and reports ready', async () => {
    routes[`/${REST_NS_EWB_V2}/design-system`] = { ok: true, json: WP };

    const { result } = renderHook(() => useDesignSystem());

    await waitFor(() => expect(result.current.status).toBe('ready'));
    expect(result.current.kit.colors.map((c) => c.color)).toEqual(['#2f4c3c']);
    expect(result.current.error).toBeNull();
    expect(result.current.kit.site.name).toBe('Acme Home');
    expect((fetch as any).mock.calls[0][1].headers['X-WP-Nonce']).toBe('n0nce');
  });

  it('reports the failure and shows no design values from the workspace in their place', async () => {
    routes[`/${REST_NS_EWB_V2}/design-system`] = { ok: false, status: 500 };
    routes['brand-kit.md'] = { ok: true, text: '## Colors\n- Forest (primary): #2F4C3C\n## Logo\n- Primary: logo/p.svg' };
    tree.current = [file('brand-kit.md')];

    const { result } = renderHook(() => useDesignSystem());

    await waitFor(() => expect(result.current.status).toBe('ready'));
    await waitFor(() => expect(result.current.kit.logo.variations).toHaveLength(1));
    expect(result.current.error).toEqual({ kind: 'http', status: 500 });
    expect(result.current.kit.colors).toEqual([]);
    expect(result.current.kit.hasLive).toBe(false);
    expect(result.current.kit.logo.source).toBe('guide');
    expect(result.current.files).toEqual({ brandKitMd: 'brand-kit.md' });
  });

  it('rejects an answer that is not a brand kit', async () => {
    routes[`/${REST_NS_EWB_V2}/design-system`] = { ok: true, json: { nope: true } };
    const { result } = renderHook(() => useDesignSystem());
    await waitFor(() => expect(result.current.status).toBe('ready'));
    expect(result.current.error).toEqual({ kind: 'invalid' });
  });

  it('is an error, not a crash, when the REST URL is not configured', async () => {
    delete (window as any).wposConfig;
    const { result } = renderHook(() => useDesignSystem());
    await waitFor(() => expect(result.current.error).toEqual({ kind: 'config' }));
  });

  it('treats a workspace without the files as the normal state, not an error', async () => {
    routes[`/${REST_NS_EWB_V2}/design-system`] = { ok: true, json: WP };
    const { result } = renderHook(() => useDesignSystem());
    await waitFor(() => expect(result.current.status).toBe('ready'));
    expect(result.current.error).toBeNull();
    expect(calls.some((u) => u.includes('/upload/serve/'))).toBe(false);
  });

  it('survives a workspace file that cannot be fetched', async () => {
    routes[`/${REST_NS_EWB_V2}/design-system`] = { ok: true, json: WP };
    routes['tokens.css'] = { ok: false, status: 404 };
    tree.current = [file('tokens.css')];

    const { result } = renderHook(() => useDesignSystem());

    await waitFor(() => expect(result.current.status).toBe('ready'));
    expect(result.current.kit.sources.colors).toBe('theme.json');
  });

  it('never reads tokens.css: it is not a source for the Design System', async () => {
    routes[`/${REST_NS_EWB_V2}/design-system`] = { ok: true, json: WP };
    routes['tokens.css'] = { ok: true, text: ':root{--color-brand:#112233}' };
    tree.current = [file('tokens.css', 10)];

    const { result } = renderHook(() => useDesignSystem());
    await waitFor(() => expect(result.current.status).toBe('ready'));

    expect(result.current.kit.colors.map((c) => c.color)).toEqual(['#2f4c3c']);
    expect(result.current.kit.sources.colors).toBe('theme.json');
    expect(calls.some((u) => u.includes('tokens.css'))).toBe(false);
  });

  it('re-reads brand-kit.md when the file changes', async () => {
    routes[`/${REST_NS_EWB_V2}/design-system`] = { ok: true, json: WP };
    routes['brand-kit.md'] = { ok: true, text: '## Icons\n- Home' };
    tree.current = [file('brand-kit.md', 10)];

    const { result, rerender } = renderHook(() => useDesignSystem());
    await waitFor(() => expect(result.current.kit.icons.map((i) => i.name)).toEqual(['Home']));

    routes['brand-kit.md'] = { ok: true, text: '## Icons\n- Call' };
    tree.current = [file('brand-kit.md', 11)];
    rerender();
    await waitFor(() => expect(result.current.kit.icons.map((i) => i.name)).toEqual(['Call']));
  });

  it('does not wait for a workspace listing that never arrives', async () => {
    routes[`/${REST_NS_EWB_V2}/design-system`] = { ok: true, json: WP };
    routes['brand-kit.md'] = { ok: true, text: '## Icons\n- Home' };
    tree.loading = true;

    const { result, rerender } = renderHook(() => useDesignSystem());

    await waitFor(() => expect(result.current.status).toBe('ready'));
    expect(result.current.kit.colors[0].color).toBe('#2f4c3c');
    expect(result.current.kit.icons).toEqual([]);

    // The listing arrives later: the guide's icons join the kit.
    tree.loading = false;
    tree.current = [file('brand-kit.md')];
    rerender();
    await waitFor(() => expect(result.current.kit.icons.map((i) => i.name)).toEqual(['Home']));
  });

  it('reload asks WordPress again and clears the error', async () => {
    let n = 0;
    routes[`/${REST_NS_EWB_V2}/design-system`] = () => (n++ === 0 ? { ok: false, status: 503 } : { ok: true, json: WP });
    const { result } = renderHook(() => useDesignSystem());
    await waitFor(() => expect(result.current.error).toEqual({ kind: 'http', status: 503 }));

    act(() => result.current.reload());

    await waitFor(() => expect(result.current.error).toBeNull());
    expect(result.current.kit.colors).toHaveLength(1);
  });
});

describe('fetchWpDesignSystem failures', () => {
  const kind = async (p: Promise<unknown>) => {
    try { await p; } catch (e) { return e instanceof DesignSystemFetchError ? { kind: e.kind, status: e.status } : String(e); }
    return 'resolved';
  };

  it('calls a refused session a permission problem, whatever the status says', async () => {
    routes[`/${REST_NS_EWB_V2}/design-system`] = { ok: false, status: 401 };
    expect(await kind(fetchWpDesignSystem())).toEqual({ kind: 'forbidden', status: 401 });
    routes[`/${REST_NS_EWB_V2}/design-system`] = { ok: false, status: 403 };
    expect(await kind(fetchWpDesignSystem())).toEqual({ kind: 'forbidden', status: 403 });
  });

  it('calls a body that is not JSON an invalid answer (a PHP warning in front of it, say)', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => ({ ok: true, status: 200, json: async () => { throw new SyntaxError('Unexpected token W'); } }) as unknown as Response));
    expect(await kind(fetchWpDesignSystem())).toEqual({ kind: 'invalid', status: undefined });
  });

  it('gives up on a request that never answers, as a timeout rather than an endless wait', async () => {
    vi.stubGlobal('fetch', vi.fn((_url: string, init?: RequestInit) => new Promise((_resolve, reject) => {
      init?.signal?.addEventListener('abort', () => reject(new DOMException('Aborted', 'AbortError')));
    })));
    expect(await kind(fetchWpDesignSystem(30))).toEqual({ kind: 'timeout', status: undefined });
  });

  it('calls a request that fails outright a network problem', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => { throw new TypeError('Failed to fetch'); }));
    expect(await kind(fetchWpDesignSystem())).toEqual({ kind: 'network', status: undefined });
  });

  it('ends the hook in an error state, not "loading", when WordPress never answers', async () => {
    vi.stubGlobal('fetch', vi.fn((_url: string, init?: RequestInit) => new Promise((_resolve, reject) => {
      init?.signal?.addEventListener('abort', () => reject(new DOMException('Aborted', 'AbortError')));
    })));
    vi.useFakeTimers();
    const { result } = renderHook(() => useDesignSystem());
    await act(async () => { await vi.advanceTimersByTimeAsync(46_000); });
    vi.useRealTimers();
    expect(result.current.status).toBe('ready');
    expect(result.current.error).toEqual({ kind: 'timeout' });
  });
});

describe('workspace files the kit will not read', () => {
  it('does not take a file from uploads, dependencies or hidden folders', () => {
    const dir = (name: string, ...children: WorkspaceFileNode[]): WorkspaceFileNode => ({ name, type: 'directory', path: name, children });
    const nodes = [
      dir('uploads', file('uploads/zip-extracted/tokens.css')),
      dir('node_modules', file('node_modules/pkg/tokens.css')),
      dir('.playbook', file('.playbook/tokens.css')),
      dir('design', file('design/tokens.css')),
    ];
    expect(findWorkspaceFile(nodes, 'tokens.css')).toBe('design/tokens.css');
    expect(findWorkspaceFile(nodes.slice(0, 3), 'tokens.css')).toBeNull();
  });

  it('leaves a guide that is too large unread and says so, instead of parsing it', async () => {
    routes[`/${REST_NS_EWB_V2}/design-system`] = { ok: true, json: WP };
    routes['brand-kit.md'] = { ok: true, text: '## Colors\n' + '- X (primary): #111111\n'.repeat(30_000) };
    tree.current = [file('brand-kit.md')];

    const { result } = renderHook(() => useDesignSystem());

    await waitFor(() => expect(result.current.status).toBe('ready'));
    expect(result.current.skipped).toEqual(['brand-kit.md']);
    // the live site still answers
    expect(result.current.kit.colors[0].name).toBe('Primary');
  });
});

describe('useDesignSystem: a change made while the panel is open', () => {
  afterEach(() => vi.useRealTimers());

  it('shows up after the next poll, without reopening and without flashing a loading or error state', async () => {
    routes[`/${REST_NS_EWB_V2}/design-system`] = { ok: true, json: WP };
    const { result } = renderHook(() => useDesignSystem());
    await waitFor(() => expect(result.current.status).toBe('ready'));
    expect(result.current.kit.colors[0].color).toBe('#2f4c3c');

    vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] });
    const seen: string[] = [];
    routes[`/${REST_NS_EWB_V2}/design-system`] = { ok: true, json: { ...WP, colors: [{ slug: 'primary', name: 'Primary', color: '#d4af37' }] } };
    const { result: live } = renderHook(() => { const r = useDesignSystem(); seen.push(`${r.status}/${r.error ? 'error' : 'ok'}`); return r; });
    await act(async () => { await vi.advanceTimersByTimeAsync(10); });
    await waitFor(() => expect(live.current.status).toBe('ready'));
    seen.length = 0; // from here on, only what the poll itself does
    await act(async () => { await vi.advanceTimersByTimeAsync(POLL_MS + 50); });
    await waitFor(() => expect(live.current.kit.colors[0].color).toBe('#d4af37'));
    expect(seen.length).toBeGreaterThan(0);
    expect(new Set(seen)).toEqual(new Set(['ready/ok']));
  });

  it('keeps what is shown when a poll fails, and shows no error for it', async () => {
    routes[`/${REST_NS_EWB_V2}/design-system`] = { ok: true, json: WP };
    vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] });
    const { result } = renderHook(() => useDesignSystem());
    await act(async () => { await vi.advanceTimersByTimeAsync(10); });
    await waitFor(() => expect(result.current.status).toBe('ready'));

    routes[`/${REST_NS_EWB_V2}/design-system`] = { ok: false, status: 503 };
    await act(async () => { await vi.advanceTimersByTimeAsync(POLL_MS + 50); });
    expect(result.current.error).toBeNull();
    expect(result.current.kit.colors[0].color).toBe('#2f4c3c');
  });

  it('does nothing while the tab is hidden', async () => {
    routes[`/${REST_NS_EWB_V2}/design-system`] = { ok: true, json: WP };
    vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] });
    const { result } = renderHook(() => useDesignSystem());
    await act(async () => { await vi.advanceTimersByTimeAsync(10); });
    await waitFor(() => expect(result.current.status).toBe('ready'));
    const before = calls.length;

    const hidden = vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('hidden');
    await act(async () => { await vi.advanceTimersByTimeAsync(POLL_MS * 3); });
    hidden.mockRestore();
    expect(calls.length).toBe(before);
  });
});
