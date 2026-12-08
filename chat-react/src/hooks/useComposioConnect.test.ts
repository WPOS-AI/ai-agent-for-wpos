import { afterEach, beforeEach, describe, it, expect, vi } from 'vitest';
import { renderHook, act } from '@testing-library/react';
import { useComposioConnect } from './useComposioConnect';

/**
 * The Composio connect flow, which moved here out of a hundred-line handler
 * inside SettingsPanel so the composer's picker could run it too.
 *
 * What is pinned is the part that is easy to get wrong and impossible to see:
 * the poll budget. `popup.closed` firing does NOT mean the user gave up. A
 * COOP-severed third-party sign-in reports closed while still open, and focus
 * staying off us is the only tell. Erroring on that was the original bug, so
 * the budget waits ~45s there and ~2s when the user really did close it.
 */
const state = {
  connect: vi.fn(),
  popup: vi.fn(),
  connections: [] as { toolkitSlug: string; status: string }[],
  refreshCalls: 0,
};

vi.mock('../services/composioApi', () => ({
  composioApi: { connect: (...a: unknown[]) => state.connect(...a) },
  openComposioOAuthPopup: (...a: unknown[]) => state.popup(...a),
  invalidateComposioConnections: () => {},
  refreshComposioConnections: async () => { state.refreshCalls += 1; return state.connections; },
}));

const ACTIVE = [{ toolkitSlug: 'calendly', status: 'ACTIVE' }];

function setup(over: Partial<Parameters<typeof useComposioConnect>[0]> = {}) {
  const onNeedsSetup = vi.fn(() => undefined as boolean | void);
  const onError = vi.fn();
  const onConnected = vi.fn();
  const onConnectionsChanged = vi.fn();
  const { result } = renderHook(() =>
    useComposioConnect({ onNeedsSetup, onError, onConnected, onConnectionsChanged, ...over }));
  return { result, onNeedsSetup, onError, onConnected, onConnectionsChanged };
}

beforeEach(() => {
  state.connect = vi.fn(async () => ({ redirectUrl: 'https://auth.test/go' }));
  state.popup = vi.fn(async () => ({ ok: true, slug: 'calendly', reason: null, openerFocused: undefined }));
  state.connections = [];
  state.refreshCalls = 0;
});
afterEach(() => { vi.useRealTimers(); vi.clearAllMocks(); });

/* The flow sleeps between polls. Real timers would make the 30-attempt case a
   45-second test, so time is driven by hand. */
async function runConnect(result: { current: { connect: (s: string) => Promise<void> } }) {
  vi.useFakeTimers();
  let done = false;
  await act(async () => {
    const p = result.current.connect('calendly').then(() => { done = true; });
    // Generous enough to outlast the longest budget (30 x 1500ms).
    await vi.advanceTimersByTimeAsync(60_000);
    await p;
  });
  return done;
}

describe('useComposioConnect', () => {
  it('hands a 404 to the caller and stops there', async () => {
    state.connect = vi.fn(async () => { throw Object.assign(new Error('setup_required'), { status: 404 }); });
    const { result, onNeedsSetup, onError } = setup();
    await act(async () => { await result.current.connect('calendly'); });

    expect(onNeedsSetup).toHaveBeenCalledWith('calendly');
    expect(state.popup).not.toHaveBeenCalled();
    /* The caller opened its modal, so nothing failed. */
    expect(onError).not.toHaveBeenCalled();
  });

  it('reports the failure when the caller cannot open anything', async () => {
    /* The regression this contract exists for: before the flow moved here the
       404 branch fell through to a throw whenever no toolkit matched, so the
       user saw an error. A caller that quietly did nothing turned that into a
       Connect button that spun and then sat there. */
    state.connect = vi.fn(async () => { throw Object.assign(new Error('setup_required'), { status: 404 }); });
    const { result, onError } = setup({ onNeedsSetup: () => false });
    await act(async () => { await result.current.connect('calendly'); });

    expect(onError).toHaveBeenCalledWith('setup_required');
  });

  it('skips the popup when the backend connected from stored credentials', async () => {
    /* No redirectUrl means an API-key toolkit went ACTIVE server-side. There is
       nothing to authorize, so opening a window would be theatre. */
    state.connect = vi.fn(async () => ({ redirectUrl: null }));
    state.connections = ACTIVE;
    const { result, onConnected } = setup();
    await act(async () => { await result.current.connect('calendly'); });

    expect(state.popup).not.toHaveBeenCalled();
    expect(onConnected).toHaveBeenCalledWith('calendly');
  });

  it('confirms against the backend, not the popup', async () => {
    state.connections = ACTIVE;
    const { result, onConnected, onConnectionsChanged } = setup();
    await runConnect(result);

    expect(onConnected).toHaveBeenCalledWith('calendly');
    expect(onConnectionsChanged).toHaveBeenCalledWith(ACTIVE);
  });

  it('gives up quickly when the user really did close the window', async () => {
    /* Focus came back to us, so the close was genuine: two polls, then say so. */
    state.popup = vi.fn(async () => ({ ok: false, slug: 'calendly', reason: 'Window closed', openerFocused: true }));
    const { result, onError } = setup();
    await runConnect(result);

    expect(state.refreshCalls).toBe(2);
    expect(onError).toHaveBeenCalledWith('Connection window closed.');
  });

  it('keeps waiting when "closed" was COOP lying about a sign-in still in progress', async () => {
    /* Same reason string, focus still away: the window is alive behind a
       third-party login, so the budget stretches to ~45s instead of ~2s. */
    state.popup = vi.fn(async () => ({ ok: false, slug: 'calendly', reason: 'Window closed', openerFocused: false }));
    const { result } = setup();
    await runConnect(result);

    expect(state.refreshCalls).toBe(30);
  });

  it('stops on a refusal, which will never turn into a connection', async () => {
    state.popup = vi.fn(async () => ({ ok: false, slug: 'calendly', reason: 'Deny', openerFocused: true }));
    const { result, onError } = setup();
    await runConnect(result);

    expect(state.refreshCalls).toBe(1);
    expect(onError).toHaveBeenCalledWith('Deny');
  });

  it('believes the backend over a refusal that still produced a connection', async () => {
    /* The popup said no, the ACTIVE row says yes. The row wins. */
    state.popup = vi.fn(async () => ({ ok: false, slug: 'calendly', reason: 'Deny', openerFocused: true }));
    state.connections = ACTIVE;
    const { result, onConnected, onError } = setup();
    await runConnect(result);

    expect(onConnected).toHaveBeenCalledWith('calendly');
    expect(onError).not.toHaveBeenCalled();
  });

  it('clears the pending slug however the attempt ends', async () => {
    state.connect = vi.fn(async () => { throw new Error('network down'); });
    const { result, onError } = setup();
    await act(async () => { await result.current.connect('calendly'); });

    expect(result.current.pendingSlug).toBeNull();
    expect(onError).toHaveBeenCalledWith('network down');
  });
});
