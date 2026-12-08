/**
 * Pins the chat side of "Preview follows the agent's visual edits": which
 * tool calls reach the preview bridge, when the preview is reloaded, and —
 * as much — when it is left completely alone.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, renderHook } from '@testing-library/react';
import type { Message } from '../types';
import { REFRESH_REPLY_TIMEOUT_MS, WIDGET_NAME_WAIT_MS, useVisualEditFollower } from './useVisualEditFollower';
import { setFollowEditsEnabled } from '../utils/visualEdits';

type Tool = { id: string; name: string; input?: Record<string, unknown>; status: string };

const msg = (tools: Tool[], extra: Partial<Message> = {}): Message =>
  ({ id: 'm1', role: 'assistant', content: '', timestamp: 0, tools, ...extra } as unknown as Message);

const last = <T,>(a: T[]): T | undefined => a[a.length - 1];

const REMOVE = 'mcp__wp-mcp__remove_element';
const UPDATE_PAGE = 'mcp__wp-mcp__update_page';
const SNIPPET = 'mcp__ewb-snippets__toggle_snippet';

function setup(initial: Message[], isRunActive = true, bodyClass?: string) {
  const posted: Array<{ type: string; data: Record<string, unknown> }> = [];
  // Baseline snapshots only READ the page, so they are kept apart from what
  // the follower does to the preview.
  const snapshots: number[] = [];
  const frameWin = {
    postMessage: (m: { type: string; data: Record<string, unknown> }) => {
      if (m.type === 'ewb-inspector-snapshot') snapshots.push(Date.now());
      else posted.push(m);
    },
  };
  const contentDocument = bodyClass ? { body: { className: bodyClass } } : undefined;
  const iframeRef = { current: { contentWindow: frameWin, contentDocument } as unknown as HTMLIFrameElement };
  const reload = vi.fn();
  const hook = renderHook(
    (p: { messages: Message[]; isRunActive: boolean; widgetNameById?: (id: number) => string | undefined }) =>
      useVisualEditFollower({ iframeRef, messages: p.messages, isRunActive: p.isRunActive, reload, widgetNameById: p.widgetNameById }),
    { initialProps: { messages: initial, isRunActive } as { messages: Message[]; isRunActive: boolean; widgetNameById?: (id: number) => string | undefined } },
  );
  const types = () => posted.map((p) => `${p.type}:${String(p.data.state ?? p.data.key)}`);
  const bridgeReply = (data: Record<string, unknown>) =>
    act(() => {
      window.dispatchEvent(new MessageEvent('message', {
        data: { type: 'ewb-inspector-refreshed', data },
        source: frameWin as unknown as Window,
      }));
    });
  return { hook, posted, types, reload, bridgeReply, snapshots };
}

beforeEach(() => { vi.useFakeTimers(); });
afterEach(() => { vi.useRealTimers(); localStorage.clear(); });

describe('useVisualEditFollower', () => {
  it('marks the section while working, swaps it on success, and shows Updated', async () => {
    const { hook, posted, types, reload, bridgeReply } = setup([msg([])]);
    const running = { id: 't1', name: REMOVE, input: { page_id: 5, element_id: 'abc' }, status: 'running' };

    hook.rerender({ messages: [msg([running])], isRunActive: true });
    expect(last(posted)).toMatchObject({
      type: 'ewb-inspector-working',
      data: { key: 't1', state: 'working', selector: '[data-id="abc"]', pageId: 5 },
    });

    hook.rerender({ messages: [msg([{ ...running, status: 'success' }])], isRunActive: true });
    expect(last(posted)).toMatchObject({ type: 'ewb-inspector-refresh', data: { key: 't1', selector: '[data-id="abc"]' } });

    await bridgeReply({ key: 't1', ok: true });
    expect(last(types())).toBe('ewb-inspector-working:done');
    vi.advanceTimersByTime(2000);
    expect(reload, 'a swapped section needs no reload').not.toHaveBeenCalled();
  });

  it('falls back to one reload when the section cannot be swapped', async () => {
    const t = { id: 't2', name: REMOVE, input: { page_id: 5, element_id: 'abc' }, status: 'running' };
    const { hook, reload, bridgeReply } = setup([msg([])]);
    hook.rerender({ messages: [msg([t])], isRunActive: true });
    hook.rerender({ messages: [msg([{ ...t, status: 'success' }])], isRunActive: true });
    await bridgeReply({ key: 't2', ok: false, reason: 'count-changed' });
    vi.advanceTimersByTime(700);
    expect(reload).toHaveBeenCalledTimes(1);
  });

  it('does not touch the preview when the edit was to another page', async () => {
    const t = { id: 't3', name: REMOVE, input: { page_id: 77, element_id: 'abc' }, status: 'running' };
    const { hook, reload, bridgeReply } = setup([msg([])]);
    hook.rerender({ messages: [msg([t])], isRunActive: true });
    hook.rerender({ messages: [msg([{ ...t, status: 'success' }])], isRunActive: true });
    await bridgeReply({ key: 't3', ok: false, reason: 'other-page' });
    vi.advanceTimersByTime(700);
    expect(reload).not.toHaveBeenCalled();
  });

  it('clears the marker and does not refresh when the edit fails', () => {
    const t = { id: 't4', name: REMOVE, input: { page_id: 5, element_id: 'abc' }, status: 'running' };
    const { hook, types, reload } = setup([msg([])]);
    hook.rerender({ messages: [msg([t])], isRunActive: true });
    hook.rerender({ messages: [msg([{ ...t, status: 'error' }])], isRunActive: true });
    expect(last(types())).toBe('ewb-inspector-working:error');
    expect(types()).not.toContain('ewb-inspector-refresh:t4');
    vi.advanceTimersByTime(700);
    expect(reload).not.toHaveBeenCalled();
  });

  it('ignores snippets and other non-visual tools entirely', () => {
    const t = { id: 's1', name: SNIPPET, input: { id: 3 }, status: 'running' };
    const { hook, posted, reload } = setup([msg([])]);
    hook.rerender({ messages: [msg([t])], isRunActive: true });
    hook.rerender({ messages: [msg([{ ...t, status: 'success' }])], isRunActive: true });
    expect(posted.filter((p) => p.data.key === 's1')).toHaveLength(0);
    vi.advanceTimersByTime(700);
    expect(reload).not.toHaveBeenCalled();
  });

  it('does not replay edits that had finished before the preview opened', () => {
    const done = { id: 'old', name: REMOVE, input: { page_id: 5, element_id: 'abc' }, status: 'success' };
    const { posted } = setup([msg([done])]);
    expect(posted.filter((p) => p.data.key === 'old')).toHaveLength(0);
  });

  it('takes every working marker down when the run ends', () => {
    const t = { id: 't5', name: REMOVE, input: { page_id: 5, element_id: 'abc' }, status: 'running' };
    const { hook, types } = setup([msg([])]);
    hook.rerender({ messages: [msg([t])], isRunActive: true });
    hook.rerender({ messages: [msg([t])], isRunActive: false });
    expect(last(types())).toBe('ewb-inspector-working:clear-all');
  });

  it('outlines the element the person picked when the edit names none, and swaps the page document', () => {
    const user = {
      id: 'u1', role: 'user', timestamp: 0,
      content: 'make this blue\n\n[Element Reference]\nselector: section.hero > h1\ntag: h1',
    } as unknown as Message;
    const t = { id: 'p1', name: UPDATE_PAGE, input: { page_id: 5, content: '<p/>' }, status: 'running' };
    const { hook, posted } = setup([user, msg([])]);
    hook.rerender({ messages: [user, msg([t])], isRunActive: true });
    expect(last(posted)).toMatchObject({
      type: 'ewb-inspector-working',
      data: { key: 'p1', state: 'working', selector: 'section.hero > h1', pageId: 5 },
    });
    hook.rerender({ messages: [user, msg([{ ...t, status: 'success' }])], isRunActive: true });
    expect(last(posted)).toMatchObject({
      type: 'ewb-inspector-refresh',
      data: { key: 'p1', selector: undefined, swapSelector: '[data-elementor-id="5"]', pageId: 5 },
    });
  });

  it('does nothing while the person has the behaviour turned off', () => {
    setFollowEditsEnabled(false);
    const t = { id: 't6', name: REMOVE, input: { page_id: 5, element_id: 'abc' }, status: 'running' };
    const { hook, posted } = setup([msg([])]);
    hook.rerender({ messages: [msg([t])], isRunActive: true });
    expect(posted.filter((p) => p.data.key === 't6')).toHaveLength(0);
  });

  it('outlines the picked element during sync_snippets, then reloads once', async () => {
    const user = { id: 'u1', role: 'user', content: 'make it purple\n[Element Reference]\nselector: .hero h1', timestamp: 0 } as unknown as Message;
    const t = { id: 's1', name: 'mcp__ewb-snippets__sync_snippets', input: {}, status: 'running' };
    const { hook, posted, reload, bridgeReply } = setup([user, msg([])]);
    hook.rerender({ messages: [user, msg([t])], isRunActive: true });
    expect(last(posted)).toMatchObject({ type: 'ewb-inspector-working', data: { key: 's1', state: 'working', selector: '.hero h1' } });

    hook.rerender({ messages: [user, msg([{ ...t, status: 'success' }])], isRunActive: true });
    expect(last(posted)).toMatchObject({ type: 'ewb-inspector-refresh', data: { key: 's1' } });
    await bridgeReply({ key: 's1', ok: false, reason: 'page-level' });
    vi.advanceTimersByTime(700);
    expect(reload).toHaveBeenCalledTimes(1);
  });

  it('does not reload the page being read while the run builds a different page', async () => {
    // The run is building page 42; the person is reading page 9.
    const build = { id: 'p1', name: UPDATE_PAGE, input: { page_id: 42, content: '<p>x</p>' }, status: 'running' };
    const sync = { id: 's3', name: 'mcp__ewb-widgets-core__sync_widgets', input: {}, status: 'running' };
    const { hook, reload, bridgeReply } = setup([msg([])], true, 'page page-id-9');
    hook.rerender({ messages: [msg([build])], isRunActive: true });
    hook.rerender({ messages: [msg([{ ...build, status: 'success' }, sync])], isRunActive: true });
    await bridgeReply({ key: 'p1', ok: false, reason: 'other-page' });
    hook.rerender({ messages: [msg([{ ...build, status: 'success' }, { ...sync, status: 'success' }])], isRunActive: true });
    await bridgeReply({ key: 's3', ok: false, reason: 'page-level' });
    vi.advanceTimersByTime(REFRESH_REPLY_TIMEOUT_MS + 1000);
    expect(reload).not.toHaveBeenCalled();
  });

  it('still reloads the page being read when the run is editing that page', async () => {
    const sync = { id: 's4', name: 'mcp__ewb-snippets__sync_snippets', input: {}, status: 'running' };
    const edit = { id: 'p2', name: UPDATE_PAGE, input: { page_id: 9, content: '<p>x</p>' }, status: 'success' };
    const { hook, reload, bridgeReply } = setup([msg([])], true, 'page page-id-9');
    hook.rerender({ messages: [msg([edit, sync])], isRunActive: true });
    hook.rerender({ messages: [msg([edit, { ...sync, status: 'success' }])], isRunActive: true });
    await bridgeReply({ key: 's4', ok: false, reason: 'page-level' });
    vi.advanceTimersByTime(700);
    expect(reload).toHaveBeenCalled();
  });

  it('ignores a dry-run sync', () => {
    const t = { id: 's2', name: 'mcp__ewb-widgets-core__sync_widgets', input: { dry_run: true }, status: 'running' };
    const { hook, posted } = setup([msg([])]);
    hook.rerender({ messages: [msg([t])], isRunActive: true });
    hook.rerender({ messages: [msg([{ ...t, status: 'success' }])], isRunActive: true });
    expect(posted).toHaveLength(0);
  });

  it('reloads when the preview never answers a refresh', () => {
    const t = { id: 't9', name: REMOVE, input: { page_id: 5, element_id: 'abc' }, status: 'running' };
    const { hook, reload } = setup([msg([])]);
    hook.rerender({ messages: [msg([t])], isRunActive: true });
    hook.rerender({ messages: [msg([{ ...t, status: 'success' }])], isRunActive: true });
    vi.advanceTimersByTime(REFRESH_REPLY_TIMEOUT_MS - 1);
    expect(reload).not.toHaveBeenCalled();
    vi.advanceTimersByTime(1 + 700);
    expect(reload).toHaveBeenCalledTimes(1);
  });

  it('does not reload after the timeout when the preview already answered', async () => {
    const t = { id: 't10', name: REMOVE, input: { page_id: 5, element_id: 'abc' }, status: 'running' };
    const { hook, reload, bridgeReply } = setup([msg([])]);
    hook.rerender({ messages: [msg([t])], isRunActive: true });
    hook.rerender({ messages: [msg([{ ...t, status: 'success' }])], isRunActive: true });
    await bridgeReply({ key: 't10', ok: true });
    vi.advanceTimersByTime(REFRESH_REPLY_TIMEOUT_MS + 1000);
    expect(reload).not.toHaveBeenCalled();
  });
});

describe('useVisualEditFollower — widgets made this session, and edits that land by reload', () => {
  const EDIT = 'mcp__ewb-widgets__replace_in_widget_template';

  it('waits for the widget list to learn a new widget, then outlines and swaps it', async () => {
    const t = { id: 'w1', name: EDIT, input: { widget_id: 45 }, status: 'running' };
    const { hook, posted, reload, bridgeReply } = setup([msg([])]);
    const unknown = () => undefined;
    hook.rerender({ messages: [msg([t])], isRunActive: true, widgetNameById: unknown });
    hook.rerender({ messages: [msg([{ ...t, status: 'success' }])], isRunActive: true, widgetNameById: unknown });
    expect(reload).not.toHaveBeenCalled();

    // The refetched list arrives: a new lookup callback re-runs the follower.
    hook.rerender({ messages: [msg([{ ...t, status: 'success' }])], isRunActive: true, widgetNameById: (id) => (id === 45 ? 'spud_simple' : undefined) });
    expect(last(posted)).toMatchObject({ type: 'ewb-inspector-refresh', data: { key: 'w1', selector: expect.stringContaining('wp-block-wpcursor-ewb-spud-simple') } });
    await bridgeReply({ key: 'w1', ok: true });
    expect(last(posted)).toMatchObject({ type: 'ewb-inspector-working', data: { key: 'w1', state: 'done', label: 'spud_simple' } });
    vi.advanceTimersByTime(WIDGET_NAME_WAIT_MS + 1000);
    expect(reload).not.toHaveBeenCalled();
  });

  it('reloads once when the widget never resolves, and says it was updated after the reload', () => {
    const t = { id: 'w2', name: EDIT, input: { widget_id: 999 }, status: 'success' };
    const { hook, posted, reload } = setup([msg([])]);
    hook.rerender({ messages: [msg([t])], isRunActive: true, widgetNameById: () => undefined });
    vi.advanceTimersByTime(WIDGET_NAME_WAIT_MS + 700);
    expect(reload).toHaveBeenCalledTimes(1);

    act(() => { hook.result.current.handleLoad(); });
    vi.advanceTimersByTime(400);
    expect(last(posted)).toMatchObject({ type: 'ewb-inspector-working', data: { key: 'w2', state: 'done' } });
  });

  it('shows Updated on the section after a fallback reload, not nothing', async () => {
    const t = { id: 'w3', name: REMOVE, input: { page_id: 5, element_id: 'abc' }, status: 'running' };
    const { hook, posted, reload, bridgeReply } = setup([msg([])]);
    hook.rerender({ messages: [msg([t])], isRunActive: true });
    hook.rerender({ messages: [msg([{ ...t, status: 'success' }])], isRunActive: true });
    await bridgeReply({ key: 'w3', ok: false, reason: 'count-changed' });
    vi.advanceTimersByTime(700);
    expect(reload).toHaveBeenCalledTimes(1);

    act(() => { hook.result.current.handleLoad(); });
    vi.advanceTimersByTime(400);
    expect(last(posted)).toMatchObject({ type: 'ewb-inspector-working', data: { key: 'w3', state: 'done', selector: '[data-id="abc"]' } });
  });

  it('asks the preview for a baseline snapshot when a run starts', () => {
    const { hook, snapshots } = setup([msg([])], false);
    expect(snapshots).toHaveLength(0);
    hook.rerender({ messages: [msg([])], isRunActive: true });
    expect(snapshots).toHaveLength(1);
  });

  it('a soft refresh that swapped what changed needs no reload and no load event', async () => {
    const t = { id: 's1', name: REMOVE, input: { page_id: 5, element_id: 'abc' }, status: 'running' };
    const { hook, posted, reload, bridgeReply } = setup([msg([])]);
    reload.mockReturnValue(Promise.resolve({ ok: true, swapped: 1, marked: false }));
    hook.rerender({ messages: [msg([t])], isRunActive: true });
    hook.rerender({ messages: [msg([{ ...t, status: 'success' }])], isRunActive: true });
    await bridgeReply({ key: 's1', ok: false, reason: 'count-changed' });
    await act(async () => { vi.advanceTimersByTime(700); });
    expect(reload).toHaveBeenCalledTimes(1);
    // Updated is shown straight away — no reload means no handleLoad.
    expect(last(posted)).toMatchObject({ type: 'ewb-inspector-working', data: { key: 's1', state: 'done', selector: '[data-id="abc"]' } });
  });

  it('leaves the Updated mark to the bridge when it outlined what changed itself', async () => {
    const t = { id: 's2', name: 'mcp__ewb-themes__update_theme_css', input: {}, status: 'success' };
    const { hook, posted, reload } = setup([msg([])]);
    reload.mockReturnValue(Promise.resolve({ ok: true, swapped: 2, marked: true }));
    hook.rerender({ messages: [msg([t])], isRunActive: true });
    await act(async () => { vi.advanceTimersByTime(700); });
    expect(reload).toHaveBeenCalledTimes(1);
    act(() => { hook.result.current.handleLoad(); });
    vi.advanceTimersByTime(400);
    expect(posted.filter((p) => p.data.state === 'done')).toHaveLength(0);
  });
});
