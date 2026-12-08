import * as React from 'react';
import type { Message } from '../types';
import {
  classifyVisualEdit,
  getFollowEditsEnabled,
  pickedSelectors,
  FOLLOW_EDITS_EVENT,
  type VisualEdit,
} from '../utils/visualEdits';
import { snapshotFrame, type SoftRefreshResult } from '../components/panels/previewFrameReload';

/**
 * The preview follows the agent's VISUAL edits in place.
 *
 * While a task edits the page that is on screen, the section being changed is
 * outlined inside the preview with a "Working…" badge (inspector-bridge's
 * `ewb-inspector-working`). When the edit lands, only that section is
 * re-fetched and swapped (`ewb-inspector-refresh`) and the badge turns to
 * "Updated". The preview is never navigated, and it is only reloaded when a
 * section can't be swapped cleanly (page-level or site-wide change) — and then
 * with the reader's scroll position put back.
 *
 * Leaves the preview alone entirely for: non-visual tools (see
 * utils/visualEdits), an edit to a page other than the one shown, a failed
 * edit (marker cleared, nothing refreshed), and when the person turned the
 * behaviour off in Preferences.
 */

type ToolLike = { id: string; name: string; input?: Record<string, unknown>; status?: string };

type Phase = 'working' | 'refreshing' | 'done' | 'error';

interface Tracked {
  phase: Phase;
  edit: VisualEdit;
  /** What the marker outlines: the edit's own element, else the elements the
   *  person picked for this request, else nothing (page chip). */
  outline?: string;
}

/** How long a wheel/touch/key inside the preview counts as "reading it" —
 *  during that window a new mark never scrolls the page. */
const READING_GRACE_MS = 8000;
const RELOAD_DEBOUNCE_MS = 600;
/* How long a section refresh may go unanswered before the preview is reloaded
   instead. A bridge that never loaded, or a frame that navigated away, never
   replies — without this the edit simply never showed until a manual refresh. */
export const REFRESH_REPLY_TIMEOUT_MS = 15000;
/* A widget edit whose id isn't in the widget list yet (made this session)
   waits this long for the list to refetch before falling back to a plain
   reload — resolved in time, it gets its outline and in-place swap. */
export const WIDGET_NAME_WAIT_MS = 3000;

export interface VisualEditFollowerOptions {
  iframeRef: React.RefObject<HTMLIFrameElement | null>;
  messages: Message[];
  isRunActive: boolean;
  /** Refresh the preview when a section can't be swapped. May resolve with a
   *  soft refresh's result — ok means only what changed was swapped in and
   *  the frame was NOT reloaded, so no load event follows. */
  reload: () => void | Promise<SoftRefreshResult | null>;
  widgetNameById?: (id: number) => string | undefined;
}

/** The WordPress page id the preview frame shows (body class), or null when
 *  it can't be read (cross-origin, not loaded, an archive). */
export function framePageId(frame: HTMLIFrameElement | null): number | null {
  try {
    const cls = frame?.contentDocument?.body?.className || '';
    const m = /(?:^|\s)(?:page-id|postid|elementor-page)-(\d+)(?:\s|$)/.exec(cls);
    return m ? Number(m[1]) : null;
  } catch {
    return null;
  }
}

export function useFollowEditsEnabled(): boolean {
  const [on, setOn] = React.useState(getFollowEditsEnabled);
  React.useEffect(() => {
    const onChange = (e: Event) => setOn(Boolean((e as CustomEvent).detail));
    window.addEventListener(FOLLOW_EDITS_EVENT, onChange);
    return () => window.removeEventListener(FOLLOW_EDITS_EVENT, onChange);
  }, []);
  return on;
}

export function useVisualEditFollower({
  iframeRef,
  messages,
  isRunActive,
  reload,
  widgetNameById,
}: VisualEditFollowerOptions) {
  const enabled = useFollowEditsEnabled();
  const trackedRef = React.useRef(new Map<string, Tracked>());
  /* Edits that had already finished when the panel mounted (or the behaviour
     was switched on) belong to the past — seeded as done so opening the
     preview mid-session never replays them as a burst of refreshes. */
  const seededRef = React.useRef(false);
  const lastInteractRef = React.useRef(0);
  const reloadTimerRef = React.useRef<number | null>(null);
  const savedScrollRef = React.useRef<number | null>(null);
  const reloadRef = React.useRef(reload);
  reloadRef.current = reload;
  /* Edits that landed through a fallback reload. The reload wipes the frame's
     marks, so without this the person never saw that anything was done —
     handleLoad paints their "updated" badge on the fresh page. */
  const doneAfterReloadRef = React.useRef(new Map<string, Tracked>());
  const nameWaitRef = React.useRef(new Set<string>());
  /* Pages this run's edits name. A run building page X also syncs widgets and
     snippets that name no page at all; while the person reads page Y, those
     must not reload Y — they were for X. Reset when a run starts. */
  const runPagesRef = React.useRef(new Set<number>());

  const post = React.useCallback((type: string, data: Record<string, unknown>) => {
    try {
      iframeRef.current?.contentWindow?.postMessage({ type, data }, '*');
    } catch { /* frame torn down between renders */ }
  }, [iframeRef]);

  /* What a refresh brought in: say so, on the element or the page. */
  const paintDoneAfterRefresh = React.useCallback(() => {
    for (const [key, t] of doneAfterReloadRef.current) {
      post('ewb-inspector-working', {
        key, state: 'done', selector: t.outline ?? t.edit.selector, pageId: t.edit.pageId, label: t.edit.label,
      });
    }
    doneAfterReloadRef.current.clear();
  }, [post]);

  /* Fallback refresh, coalesced so a burst of page-level edits refreshes once.
     The panel swaps in only what changed when it can (soft refresh — nothing
     reloads, scroll stays put); for a real reload the reader's scroll
     position is saved for handleLoad to restore. */
  const scheduleReload = React.useCallback(() => {
    if (reloadTimerRef.current) window.clearTimeout(reloadTimerRef.current);
    reloadTimerRef.current = window.setTimeout(() => {
      reloadTimerRef.current = null;
      try {
        savedScrollRef.current = iframeRef.current?.contentWindow?.scrollY ?? null;
      } catch { savedScrollRef.current = null; }
      /* The run is working on other pages and this one is not among them:
         nothing it did is on screen, so leave the reader's page alone. */
      const shown = framePageId(iframeRef.current);
      if (runPagesRef.current.size && shown !== null && !runPagesRef.current.has(shown)) {
        doneAfterReloadRef.current.clear();
        return;
      }
      const res = reloadRef.current();
      if (!res) return;
      void res.then((r) => {
        if (!r?.ok) return; // reloaded after all — handleLoad takes it from here
        savedScrollRef.current = null;
        // The bridge already outlined what really changed; don't stack a
        // second, vaguer mark on top.
        if (r.marked) doneAfterReloadRef.current.clear();
        else paintDoneAfterRefresh();
      });
    }, RELOAD_DEBOUNCE_MS);
  }, [iframeRef, paintDoneAfterRefresh]);

  const markWorking = React.useCallback((key: string, edit: VisualEdit, outline?: string) => {
    const reading = Date.now() - lastInteractRef.current < READING_GRACE_MS;
    post('ewb-inspector-working', {
      key,
      state: 'working',
      selector: outline,
      pageId: edit.pageId,
      label: edit.label,
      scroll: !reading,
    });
  }, [post]);

  // Drive marks from the live tool stream.
  React.useEffect(() => {
    if (!enabled) { seededRef.current = false; return; }
    const tracked = trackedRef.current;
    const seeding = !seededRef.current;
    seededRef.current = true;
    // The elements picked for the request this turn answers.
    let picked = '';
    for (const m of messages) {
      if (m.role === 'user') {
        picked = pickedSelectors(m.content).join(', ');
        continue;
      }
      if (m.role !== 'assistant' || m.restored) continue;
      for (const raw of (m.tools ?? []) as unknown as ToolLike[]) {
        if (!raw?.id || !raw.name) continue;
        const edit = classifyVisualEdit(raw.name, raw.input, widgetNameById);
        if (!edit) continue;
        if (!seeding && edit.pageId) runPagesRef.current.add(edit.pageId);
        const outline = (edit.scope !== 'global' && picked) ? picked : edit.selector;
        const prev = tracked.get(raw.id);
        const status = raw.status ?? 'running';
        if (seeding && !prev && status !== 'running' && status !== 'pending') {
          tracked.set(raw.id, { phase: 'done', edit });
          continue;
        }

        if (status === 'running' || status === 'pending') {
          if (edit.scope === 'global') continue; // nothing on the page to point at
          // Input streams in: re-mark when the target resolves more precisely.
          if (!prev || (prev.phase === 'working' && prev.outline !== outline)) {
            tracked.set(raw.id, { phase: 'working', edit, outline });
            markWorking(raw.id, edit, outline);
          }
          continue;
        }

        if (status === 'error') {
          if (prev?.phase !== 'error') {
            tracked.set(raw.id, { phase: 'error', edit });
            post('ewb-inspector-working', { key: raw.id, state: 'error' });
          }
          continue;
        }

        if (status === 'success' && (!prev || prev.phase === 'working')) {
          if (edit.scope === 'global' && edit.widgetId !== undefined && !prev) {
            // Name still resolving: give the widget list a moment to catch up.
            if (!nameWaitRef.current.has(raw.id)) {
              nameWaitRef.current.add(raw.id);
              const key = raw.id;
              window.setTimeout(() => {
                if (trackedRef.current.has(key)) return; // resolved and handled
                const t: Tracked = { phase: 'done', edit };
                trackedRef.current.set(key, t);
                doneAfterReloadRef.current.set(key, t);
                scheduleReload();
              }, WIDGET_NAME_WAIT_MS);
            }
            continue;
          }
          tracked.set(raw.id, { phase: 'refreshing', edit, outline: prev?.outline ?? outline });
          if (edit.scope === 'global') {
            scheduleReload();
            const t: Tracked = { phase: 'done', edit, outline: prev?.outline };
            tracked.set(raw.id, t);
            doneAfterReloadRef.current.set(raw.id, t);
          } else {
            post('ewb-inspector-refresh', {
              key: raw.id,
              selector: edit.selector,
              swapSelector: edit.swapSelector,
              pageId: edit.pageId,
              global: false,
            });
            const key = raw.id;
            window.setTimeout(() => {
              const t = trackedRef.current.get(key);
              if (!t || t.phase !== 'refreshing') return;
              t.phase = 'done';
              post('ewb-inspector-working', { key, state: 'clear' });
              doneAfterReloadRef.current.set(key, t);
              scheduleReload();
            }, REFRESH_REPLY_TIMEOUT_MS);
          }
        }
      }
    }
  }, [messages, enabled, widgetNameById, markWorking, post, scheduleReload]);

  // Replies from the bridge: a swapped section → "Updated"; anything that
  // couldn't be swapped on THIS page → reload; another page → leave it be.
  React.useEffect(() => {
    const onMessage = (e: MessageEvent) => {
      if (!e.data || e.data.type !== 'ewb-inspector-refreshed') return;
      if (iframeRef.current && e.source !== iframeRef.current.contentWindow) return;
      const d = e.data.data as { key?: string; ok?: boolean; reason?: string } | undefined;
      const key = d?.key;
      if (!key) return;
      const t = trackedRef.current.get(key);
      if (!t || t.phase !== 'refreshing') return;
      t.phase = 'done';
      if (d.ok) {
        post('ewb-inspector-working', { key, state: 'done', selector: t.outline, pageId: t.edit.pageId, label: t.edit.label });
        return;
      }
      post('ewb-inspector-working', { key, state: 'clear' });
      if (d.reason !== 'other-page') {
        doneAfterReloadRef.current.set(key, t);
        scheduleReload();
      }
    };
    window.addEventListener('message', onMessage);
    return () => window.removeEventListener('message', onMessage);
  }, [iframeRef, post, scheduleReload]);

  /* A run is starting: have the bridge keep the page's server render as it is
     NOW, before any edit lands. A refresh later compares against it and swaps
     in only the elements that differ, instead of reloading the page. */
  const isRunActiveRef = React.useRef(isRunActive);
  isRunActiveRef.current = isRunActive;
  React.useEffect(() => {
    if (isRunActive) {
      runPagesRef.current.clear();
      snapshotFrame(iframeRef.current);
    }
  }, [isRunActive, iframeRef]);

  /* Run over (finished, stopped or failed): never leave a working outline up.
     Switching to the page the run edited is ChatContext's run-completion step
     (resolveCompletionPage) — one owner, so it can't race a reload there. */
  React.useEffect(() => {
    if (isRunActive) return;
    post('ewb-inspector-working', { key: '*', state: 'clear-all' });
    for (const [, t] of trackedRef.current) {
      if (t.phase === 'working') t.phase = 'error';
    }
  }, [isRunActive, post]);

  // Turned off mid-run: take down whatever is showing.
  React.useEffect(() => {
    if (!enabled) post('ewb-inspector-working', { key: '*', state: 'clear-all' });
  }, [enabled, post]);

  React.useEffect(() => () => {
    if (reloadTimerRef.current) window.clearTimeout(reloadTimerRef.current);
  }, []);

  /** Call from the iframe's onLoad: restores scroll after a fallback reload,
   *  watches for the person reading the preview, and re-draws marks for edits
   *  still in flight (a reload drops them). */
  const handleLoad = React.useCallback(() => {
    const win = iframeRef.current?.contentWindow;
    if (!win) return;
    // A page loaded mid-run needs its baseline too (the bridge is injected
    // on load, so give it a beat).
    if (isRunActiveRef.current) window.setTimeout(() => snapshotFrame(iframeRef.current), 350);
    const saved = savedScrollRef.current;
    savedScrollRef.current = null;
    try {
      const touch = () => { lastInteractRef.current = Date.now(); };
      win.addEventListener('wheel', touch, { passive: true });
      win.addEventListener('touchstart', touch, { passive: true });
      win.addEventListener('keydown', touch);
      if (saved != null) win.scrollTo(0, saved);
    } catch { /* cross-origin frame — nothing to restore or watch */ }
    if (!enabled) return;
    // The bridge is injected on load and needs a beat to initialise.
    window.setTimeout(() => {
      for (const [key, t] of trackedRef.current) {
        if (t.phase === 'working') markWorking(key, t.edit, t.outline);
      }
      paintDoneAfterRefresh();
    }, 350);
  }, [iframeRef, enabled, markWorking, paintDoneAfterRefresh]);

  return { handleLoad };
}
