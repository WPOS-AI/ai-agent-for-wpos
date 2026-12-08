/**
 * A post-edit refresh of the page already on screen must NOT remount the
 * preview iframe. Remounting starts a fresh, empty (white) frame that stays
 * blank until the page paints, and the new document painted WordPress's admin
 * bar until the `load` event pruned it — "preview goes white, then shows the
 * admin bar, then corrects itself" after the agent edited the draft on screen.
 *
 * The contract: a bumped reloadKey on the same URL reloads the SAME <iframe>
 * in place; switching to another page still gets a fresh frame (under the
 * loader); the manual header reload still remounts.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, render, screen } from '@testing-library/react';

const h = vi.hoisted(() => ({
  reloads: [] as string[],
  reloadResult: true,
  soft: null as null | Promise<{ ok: boolean }>,
  softCalls: 0,
}));

vi.mock('./previewFrameReload', async (orig) => {
  const real = await orig<typeof import('./previewFrameReload')>();
  return {
    ...real,
    reloadFrameInPlace: (_frame: HTMLIFrameElement | null, url: string) => {
      h.reloads.push(url);
      return h.reloadResult;
    },
    softRefreshFrame: () => {
      h.softCalls += 1;
      return h.soft;
    },
  };
});

vi.mock('../../context/PreviewContext', () => ({ usePreview: () => ({ inspectorMode: false }) }));
vi.mock('../../hooks/usePreviewBridge', () => ({ usePreviewBridge: () => ({ handleIframeLoad: () => {} }) }));
vi.mock('../../context/ChatContext', () => ({
  useChat: () => ({
    messages: [],
    setPagePreview: () => {},
    setWidgetPreview: () => {},
    isRunActive: false,
    previewRevealing: false,
  }),
}));
vi.mock('../../context/LayoutContext', () => ({
  useLayout: () => ({
    tasksCollapsed: true,
    setTasksCollapsed: () => {},
    setActiveRightPanel: () => {},
    activeRightPanel: 'page-preview',
    rightPanelOpen: true,
    rightPanelCollapsed: false,
  }),
}));
vi.mock('../../hooks/useTodosWithSubSteps', () => ({
  useTodosWithSubSteps: () => ({ currentTodos: [], subStepsByTodo: {} }),
}));
vi.mock('../../hooks/useSitePages', () => ({ useSitePages: () => ({ pages: [] }) }));
vi.mock('../../hooks/useSiteWidgets', () => ({ useSiteWidgets: () => ({ widgets: [] }) }));
vi.mock('../../hooks/useVisualEditFollower', () => ({ useVisualEditFollower: () => ({ handleLoad: () => {} }) }));
vi.mock('./InspectorOverlay', () => ({ InspectorOverlay: () => null }));
vi.mock('./ElementAskPopover', () => ({ ElementAskPopover: () => null }));
vi.mock('../chat/InlineTaskCard', () => ({ InlineTaskCard: () => null }));
vi.mock('./PreviewPanelHeader', () => ({ PreviewPanelHeader: () => null }));
vi.mock('./CookingLoader', () => ({ CookingLoader: () => null }));
vi.mock('./PreviewMaximizeWrapper', () => ({
  PreviewMaximizeWrapper: ({ children }: { children: unknown }) => children,
}));

import { PagePreviewPanel } from './PagePreviewPanel';

const DRAFT = 'https://s.test/?page_id=3';
const OTHER = 'https://s.test/about/';

beforeEach(() => {
  h.reloads = [];
  h.reloadResult = true;
  h.soft = null;
  h.softCalls = 0;
  if (!('ResizeObserver' in window)) {
    (window as unknown as { ResizeObserver: unknown }).ResizeObserver = class {
      observe() {}
      unobserve() {}
      disconnect() {}
    };
  }
});
afterEach(cleanup);

const frame = () => screen.getByTitle('Page preview') as HTMLIFrameElement;

describe('PagePreviewPanel post-edit refresh', () => {
  it('reloads the same iframe in place when reloadKey bumps on the page already shown', () => {
    const { rerender } = render(<PagePreviewPanel url={DRAFT} reloadKey={0} />);
    const before = frame();

    act(() => { rerender(<PagePreviewPanel url={DRAFT} reloadKey={1} />); });

    expect(frame()).toBe(before); // not remounted → no blank white frame
    expect(h.reloads).toEqual([DRAFT]);
  });

  it('falls back to a remount when the frame cannot be reloaded in place', () => {
    h.reloadResult = false;
    const { rerender } = render(<PagePreviewPanel url={DRAFT} reloadKey={0} />);
    const before = frame();

    act(() => { rerender(<PagePreviewPanel url={DRAFT} reloadKey={1} />); });

    expect(frame()).not.toBe(before);
    expect(frame().getAttribute('src')).toBe(DRAFT);
  });

  it('still gives a real page switch a fresh frame', () => {
    const { rerender } = render(<PagePreviewPanel url={OTHER} reloadKey={0} />);
    const before = frame();

    act(() => { rerender(<PagePreviewPanel url={DRAFT} reloadKey={0} />); });

    expect(frame()).not.toBe(before);
    expect(frame().getAttribute('src')).toBe(DRAFT);
    expect(h.reloads).toEqual([]);
  });

  it('does not reload when nothing changed', () => {
    const { rerender } = render(<PagePreviewPanel url={DRAFT} reloadKey={2} />);
    const before = frame();
    act(() => { rerender(<PagePreviewPanel url={DRAFT} reloadKey={2} title="Privacy Policy" />); });
    expect(frame()).toBe(before);
    expect(h.reloads).toEqual([]);
  });

  it('swaps in only what changed when the bridge can, without reloading', async () => {
    h.soft = Promise.resolve({ ok: true });
    const { rerender } = render(<PagePreviewPanel url={DRAFT} reloadKey={0} />);
    const before = frame();
    await act(async () => { rerender(<PagePreviewPanel url={DRAFT} reloadKey={1} />); });
    expect(h.softCalls).toBe(1);
    expect(h.reloads).toEqual([]);
    expect(frame()).toBe(before);
  });

  it('reloads in place when the soft refresh could not be done cleanly', async () => {
    h.soft = Promise.resolve({ ok: false });
    const { rerender } = render(<PagePreviewPanel url={DRAFT} reloadKey={0} />);
    await act(async () => { rerender(<PagePreviewPanel url={DRAFT} reloadKey={1} />); });
    expect(h.softCalls).toBe(1);
    expect(h.reloads).toEqual([DRAFT]);
  });

  it('does not soft-refresh on a real page switch', () => {
    h.soft = Promise.resolve({ ok: true });
    const { rerender } = render(<PagePreviewPanel url={OTHER} reloadKey={0} />);
    act(() => { rerender(<PagePreviewPanel url={DRAFT} reloadKey={0} />); });
    expect(h.softCalls).toBe(0);
  });
});
