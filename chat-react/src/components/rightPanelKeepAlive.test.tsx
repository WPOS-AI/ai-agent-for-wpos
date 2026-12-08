/**
 * Pins that switching right-panel tabs does not destroy the panel you leave.
 *
 * The bug this suite guards (Atif, QA: "preview tab open karta hu, doosre tab
 * pe jata hu, wapas preview pe aata hu — preview reload ho jata hai … aur ye
 * masla baaki tabs mein bhi hai"): RightPanel resolved its body to exactly ONE
 * node, so leaving a tab unmounted it. For the preview that meant the <iframe>
 * element was destroyed and rebuilt — a full network reload, losing scroll
 * position, form state and framing — and every other panel lost its own state
 * the same way.
 *
 * The contract now: one mounted instance per tab, kept alive and merely hidden
 * while another tab is on screen, bounded by an LRU so live iframes can't pile
 * up forever. Two invariants are load-bearing and easy to regress:
 *   • the SAME DOM node survives (not just "a panel of the same type"), because
 *     only that proves the iframe was never rebuilt;
 *   • kept panels never change DOM order — React moving an <iframe> in the DOM
 *     reloads it, which would defeat the whole cache.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, render, screen } from '@testing-library/react';

/* ── Panel stubs ──────────────────────────────────────────────────────────
   Every panel RightPanel imports is replaced by a marker that counts its
   mounts, so "did this remount?" is a number rather than a guess. The heavy
   real ones (pdfjs, cherry-markdown, media) never load either. */
const h = vi.hoisted(() => {
  const mounts: Record<string, number> = {};
  const make = async (name: string, opts: { iframe?: boolean } = {}) => {
    const React = await import('react');
    return function Stub() {
      React.useEffect(() => {
        mounts[name] = (mounts[name] ?? 0) + 1;
      }, []);
      return React.createElement(
        'div',
        { 'data-testid': name },
        opts.iframe
          ? React.createElement('iframe', { 'data-testid': `${name}-frame`, title: name })
          : null,
      );
    };
  };

  /* One mutable store behind the mocked contexts, so a test can put the app
     into "a page preview exists" and re-render. */
  const state: Record<string, any> = {
    activeRightPanel: 'activity',
    pagePreview: null,
    widgetPreview: null,
    browserPreview: null,
  };
  const listeners = new Set<() => void>();
  const set = (patch: Record<string, any>) => {
    Object.assign(state, patch);
    listeners.forEach((fn) => fn());
  };

  /* The ticket type picked in the report form drives the bug tab title. */
  const kind = { title: 'Report a Bug', listeners: new Set<() => void>() };

  return { mounts, make, state, listeners, set, kind };
});

vi.mock('@/components/panels/PagePreviewPanel', async () => ({
  PagePreviewPanel: await h.make('page-preview', { iframe: true }),
}));
vi.mock('@/components/panels/MediaGalleryPanel', async () => ({
  MediaGalleryPanel: await h.make('library'),
}));
vi.mock('@/components/panels/PreviewPendingPanel', async () => ({
  PreviewPendingPanel: await h.make('preview-pending'),
}));
vi.mock('@/components/panels/NewTabLauncher', async () => ({
  NewTabLauncher: await h.make('new-tab'),
}));
vi.mock('@/components/SettingsPanel', async () => ({
  SettingsPanel: await h.make('settings'),
  ConnectorsPanel: await h.make('connectors'),
}));
vi.mock('@/components/panels/PlanViewer', async () => ({ PlanViewer: await h.make('plan') }));
vi.mock('@/components/panels/ScrapedPagesPanel', async () => ({ ScrapedPagesPanel: await h.make('scraped') }));
vi.mock('@/components/panels/DesignSystemPreview', async () => ({ DesignSystemPreview: await h.make('branding-kit') }));
vi.mock('@/components/panels/SkillsPanel', async () => ({ SkillsPanel: await h.make('skills-editor') }));
vi.mock('@/components/panels/SkillsCatalogPanel', async () => ({ SkillsCatalogPanel: await h.make('skills') }));
vi.mock('@/components/panels/PlaybookPanel', async () => ({ PlaybookPanel: await h.make('playbook') }));
vi.mock('@/components/panels/SiteTreePanel', async () => ({ SiteTreePanel: await h.make('site-tree') }));
vi.mock('@/components/panels/SkillViewerPanel', async () => ({ SkillViewerPanel: await h.make('skill-viewer') }));
vi.mock('@/components/panels/CodeViewerPanel', async () => ({ CodeViewerPanel: await h.make('code-viewer') }));
vi.mock('@/components/panels/ArtifactPanel', async () => ({ ArtifactPanel: await h.make('artifact') }));
vi.mock('@/components/panels/DocViewerPanel', async () => ({ DocViewerPanel: await h.make('doc-viewer') }));
vi.mock('@/components/panels/WidgetPreviewPanel', async () => ({ WidgetPreviewPanel: await h.make('widget-preview') }));
vi.mock('@/components/panels/ExternalEmbedPanel', async () => ({ ExternalEmbedPanel: await h.make('external-embed') }));
vi.mock('@/components/panels/WidgetEmbedPanel', async () => ({ WidgetEmbedPanel: await h.make('widget-embed') }));
vi.mock('@/components/SearchTasksView', async () => ({ SearchTasksView: await h.make('search') }));
vi.mock('@/components/panels/SupportPanel', async () => ({ SupportPanel: await h.make('support') }));
vi.mock('@/components/modals/ReportBugModal', async () => ({
  ReportBugModal: await h.make('bug'),
  subscribeTicketKind: (fn: () => void) => { h.kind.listeners.add(fn); return () => { h.kind.listeners.delete(fn); }; },
  ticketTabTitle: () => h.kind.title,
}));

/* The tab bar is replaced by plain buttons so a test can click a pill the same
   way a user does — through the real onTabClick the panel wires up. */
vi.mock('@/components/panels/RightPanelTabsBar', async () => {
  const React = await import('react');
  return {
    RightPanelTabsBar: ({ tabs, activeId, onTabClick, onTabClose }: any) =>
      React.createElement(
        'div',
        { 'data-testid': 'tabs-bar' },
        tabs.flatMap((t: any) => [
          React.createElement(
            'button',
            {
              key: t.id,
              'data-testid': `tab-${t.id}`,
              'data-active': t.id === activeId ? 'true' : 'false',
              onClick: () => onTabClick(t.id),
            },
            t.label,
          ),
          /* The real bar renders an X per pill; mirroring it here lets a
             test close a tab through the same onTabClose the panel wires. */
          React.createElement(
            'button',
            {
              key: `${t.id}-close`,
              'data-testid': `close-${t.id}`,
              onClick: () => onTabClose?.(t.id),
            },
            '×',
          ),
        ]),
      ),
  };
});

/* Contexts: a tiny external store the tests can drive, subscribed to so a
   setActiveRightPanel() from inside the panel actually re-renders it. */
const useStoreSubscription = (React: typeof import('react')) => {
  const [, force] = React.useReducer((n: number) => n + 1, 0);
  React.useEffect(() => {
    h.listeners.add(force);
    return () => {
      h.listeners.delete(force);
    };
  }, []);
};

vi.mock('@/context/LayoutContext', async () => {
  const React = await import('react');
  return {
    useLayout: () => {
      useStoreSubscription(React);
      return {
        activeRightPanel: h.state.activeRightPanel,
        setActiveRightPanel: (view: string) => h.set({ activeRightPanel: view }),
        setRightPanelOpen: () => {},
        settingsInitialTab: null,
        setSettingsInitialTab: () => {},
        previewMode: null,
        splitterDragging: false,
      };
    },
  };
});

vi.mock('@/context/ChatContext', async () => {
  const React = await import('react');
  return {
    useChat: () => {
      useStoreSubscription(React);
      return {
        credits: null,
        usage: null,
        currentAgent: null,
        artifactPreview: null,
        closeArtifactPreview: () => {},
        pagePreview: h.state.pagePreview,
        widgetPreview: h.state.widgetPreview,
        browserPreview: h.state.browserPreview,
        openedDocs: [],
        activeDocId: null,
        closeDocFile: () => {},
        openedCode: [],
        activeCodeId: null,
        closeCodeTab: () => {},
        setActiveCodeId: () => {},
        openedSkills: [],
        activeSkillId: null,
        closeSkillTab: () => {},
        setActiveSkillId: () => {},
        setActiveDocId: () => {},
      };
    },
  };
});

import { RightPanel } from '@/components/RightPanel';

const clickTab = (id: string) =>
  act(() => {
    screen.getByTestId(`tab-${id}`).click();
  });

const closeTab = (id: string) =>
  act(() => {
    screen.getByTestId(`close-${id}`).click();
  });

const routeTo = (view: string) =>
  act(() => {
    h.set({ activeRightPanel: view });
  });

/** Mount the panel with the Preview and Files pills already in the bar — the
 *  bar starts as a lone launcher pill, and each pill appears only once a view
 *  routes to it (or the user picks it from the launcher). */
const renderWithPreviewAndFiles = () => {
  const result = render(<RightPanel />);
  routeTo('page-preview');
  routeTo('media');
  return result;
};

/** The wrapper the keep-alive cache puts around each kept panel. */
const slotOf = (testId: string): HTMLElement => {
  const panel = screen.getByTestId(testId);
  return panel.parentElement as HTMLElement;
};

const isVisible = (testId: string) => slotOf(testId).style.visibility !== 'hidden';

beforeEach(() => {
  for (const key of Object.keys(h.mounts)) delete h.mounts[key];
  h.state.activeRightPanel = 'activity';
  h.state.pagePreview = { url: 'https://site.test/pricing', title: 'Pricing', reloadKey: 0 };
  h.state.widgetPreview = null;
  h.state.browserPreview = null;
  h.kind.title = 'Report a Bug';
  (window as unknown as Record<string, unknown>).wposConfig = { siteName: 'Test site' };
});

afterEach(() => {
  /* This config runs without vitest globals, so RTL's auto-cleanup never
     registers — without this every test would query a DOM still holding the
     previous test's panel. */
  cleanup();
  delete (window as unknown as Record<string, unknown>).wposConfig;
});

describe('leaving a tab and coming back', () => {
  it('keeps the very same preview iframe alive instead of reloading it', () => {
    renderWithPreviewAndFiles();

    clickTab('preview');
    const frame = screen.getByTestId('page-preview-frame');
    expect(h.mounts['page-preview'], 'the preview mounts once').toBe(1);

    clickTab('library');
    expect(screen.getByTestId('page-preview-frame'), 'the iframe is the SAME element, not a rebuilt one').toBe(frame);
    expect(isVisible('page-preview'), 'but it is hidden while Files is on screen').toBe(false);
    expect(isVisible('library')).toBe(true);

    clickTab('preview');
    expect(screen.getByTestId('page-preview-frame')).toBe(frame);
    expect(h.mounts['page-preview'], 'coming back must not remount — that is the reload').toBe(1);
    expect(isVisible('page-preview')).toBe(true);
    expect(isVisible('library'), 'and Files is the one hidden now').toBe(false);
  });

  it('holds the other tabs too, not just the preview', () => {
    renderWithPreviewAndFiles();

    clickTab('library');
    const library = screen.getByTestId('library');
    clickTab('preview');
    clickTab('library');

    expect(screen.getByTestId('library'), 'Files keeps its scroll position, filters and selection').toBe(library);
    expect(h.mounts['library']).toBe(1);
  });

  it('never reorders the kept panels — a moved iframe reloads', () => {
    renderWithPreviewAndFiles();

    clickTab('preview');
    clickTab('library');
    const orderAfterFirstPass = Array.from(
      slotOf('page-preview').parentElement!.children,
    ).map((el) => el.querySelector('[data-testid]')?.getAttribute('data-testid'));

    clickTab('preview');
    clickTab('library');
    clickTab('preview');

    const orderNow = Array.from(slotOf('page-preview').parentElement!.children).map((el) =>
      el.querySelector('[data-testid]')?.getAttribute('data-testid'),
    );
    expect(orderNow, 'switching tabs must not shuffle the DOM').toEqual(orderAfterFirstPass);
  });
});

describe('the cache is bounded', () => {
  it('drops the least recently shown panel once six are held', () => {
    render(<RightPanel />);

    /* Six distinct non-preview tabs, Files (media) first — so it is the stalest.
       Chat previews are counted apart (one per chat, never evicted), so the
       Preview opened first neither counts toward the six nor gets dropped. */
    routeTo('page-preview');
    routeTo('media');
    routeTo('settings');
    routeTo('connectors');
    routeTo('playbook');
    routeTo('site-tree');
    routeTo('skills');

    expect(screen.queryByTestId('library'), 'all six are still alive').not.toBeNull();

    routeTo('bug');

    expect(screen.queryByTestId('library'), 'the stalest panel is evicted, not the newest').toBeNull();
    expect(screen.queryByTestId('skills')).not.toBeNull();
    expect(screen.queryByTestId('page-preview'), 'a chat preview is never evicted by the tab limit').not.toBeNull();
  });
});

/* The counterpart to keep-alive: the cache must let go when the user
   actually CLOSES a tab. It used to hold on until the LRU pushed the entry
   out or the browser reloaded, so Site tree came back still showing the page
   the user had opened in it — reopening the tab, or reopening the whole
   right panel, restored the old instance and its live iframe. */
describe('closing a tab', () => {
  it('drops its kept body so reopening mounts a fresh one', () => {
    render(<RightPanel />);
    routeTo('site-tree');

    const opened = screen.getByTestId('site-tree');
    expect(h.mounts['site-tree']).toBe(1);

    closeTab('site-tree');
    expect(screen.queryByTestId('site-tree'), 'the closed panel is gone, not merely hidden').toBeNull();

    routeTo('site-tree');
    expect(screen.getByTestId('site-tree'), 'reopening must not restore the old instance').not.toBe(opened);
    expect(h.mounts['site-tree'], 'it mounts again from scratch').toBe(2);
  });

  it('leaves the tabs the user did not close alone', () => {
    renderWithPreviewAndFiles();

    clickTab('preview');
    const frame = screen.getByTestId('page-preview-frame');
    clickTab('library');
    const library = screen.getByTestId('library');

    closeTab('preview');

    expect(screen.getByTestId('library'), 'Files keeps its live instance').toBe(library);
    expect(h.mounts['library']).toBe(1);
    expect(screen.queryByTestId('page-preview-frame'), 'only the closed tab went away').not.toBe(frame);
  });
});

describe('the hidden panels', () => {
  /* CSS `visibility: visible` on a descendant overrides a hidden ancestor, so
     a panel that set it to mean "not hidden by my own state" kept painting
     over the tab actually on screen — Site tree's page preview floated across
     the launcher, the Preview header's search pill landed on Site tree's
     search row.

     This suite stubs every panel, so a rendered-DOM assertion here would
     inspect the stubs and pass no matter what the real panels do. The check
     that actually bites is on the source: panels must leave the property
     unset (inherit) when they mean "shown", never hard-set 'visible'. */
  it('no panel hard-sets visibility:visible, which escapes a hidden slot', () => {
    /* Vite's glob — the sources arrive as strings, so this needs no node
       typings (the app tsconfig has none). */
    const sources = import.meta.glob<string>(
      ['./**/*.tsx', '!./**/*.test.tsx'],
      { query: '?raw', eager: true, import: 'default' },
    );

    /* Catches the plain form (visibility: 'visible'), the imperative one
       (style.visibility = 'visible') and — the one that actually shipped —
       the ternary (visibility: ready ? 'visible' : 'hidden'). Requiring the
       `:`/`=` right after the property name keeps `visibilityState !==
       'visible'` and `style.visibility !== 'hidden'` out of the net. */
    const offender = /visibility\s*[:=][^;\n]*['"]visible['"]/;
    const hits = Object.entries(sources)
      .filter(([, code]) => offender.test(code))
      .map(([path]) => path);

    expect(hits, "use undefined/'' so the property inherits from the hidden slot").toEqual([]);
  });

  it('are inert — hidden from assistive tech and unclickable', () => {
    renderWithPreviewAndFiles();

    clickTab('preview');
    clickTab('library');

    const hidden = slotOf('page-preview');
    expect(hidden.getAttribute('aria-hidden')).toBe('true');
    expect(hidden.style.pointerEvents).toBe('none');
    expect(slotOf('library').getAttribute('aria-hidden'), 'the visible one is not').toBeNull();
  });
});

describe('a preview that has genuinely changed', () => {
  it('is rebuilt rather than served stale from the cache', () => {
    render(<RightPanel />);
    routeTo('page-preview');

    const first = screen.getByTestId('page-preview-frame');

    // The agent created a different page — same tab, different content.
    act(() => {
      h.set({ pagePreview: { url: 'https://site.test/about', title: 'About', reloadKey: 0 } });
    });

    expect(screen.getByTestId('page-preview-frame'), 'a new URL must load a new iframe').not.toBe(first);
    expect(h.mounts['page-preview']).toBe(2);
  });
});

describe('the report tab title', () => {
  it('follows the ticket type picked in the form', () => {
    render(<RightPanel />);
    routeTo('bug');
    expect(screen.getByTestId('tab-bug').textContent).toBe('Report a Bug');
    act(() => {
      h.kind.title = 'Request a feature';
      h.kind.listeners.forEach((fn) => fn());
    });
    expect(screen.getByTestId('tab-bug').textContent).toBe('Request a feature');
  });
});
