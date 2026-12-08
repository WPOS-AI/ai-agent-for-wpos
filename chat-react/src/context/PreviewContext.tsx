import { createContext, useContext, useState, useCallback, useRef, useEffect, type ReactNode } from 'react';
import type { ElementInfo } from '../types';
import { useChat } from './ChatContext';

/** Mirrors MAX_SELECTED in inspector-bridge.js — the bridge is the actual
 *  enforcement point (it owns the DOM click handler), this is only for
 *  UI copy ("up to 5 elements") so the two numbers can't drift apart. */
export const SELECTION_LIMIT = 5;

interface PreviewContextValue {
  /** Inspector mode */
  inspectorMode: boolean;
  setInspectorMode: (enabled: boolean) => void;

  /** Currently hovered element in inspector */
  hoveredElement: ElementInfo | null;
  setHoveredElement: (el: ElementInfo | null) => void;

  /** Every element currently selected in inspector — multi-select: each
   *  click in the preview toggles one element in/out (see inspector-bridge.js),
   *  so this always reflects the full picked set, not just the last click. */
  selectedElements: ElementInfo[];
  setSelectedElements: (els: ElementInfo[]) => void;
  /** Deselect one element (by its cssSelector) and tell the preview iframe's
   *  bridge to drop its overlay too, so the highlight and the composer's
   *  chip list never drift apart. */
  removeSelectedElement: (cssSelector: string, pageUrl?: string) => void;
  /** Edit the note on a pick. The bridge owns the text (selectedComments,
   *  inside the iframe), so this updates locally for an immediate redraw
   *  and tells the bridge, whose re-broadcast is the authoritative copy. */
  setElementComment: (cssSelector: string, comment: string, pageUrl?: string) => void;
  /** Clear every selection, in the composer AND the preview overlays. */
  clearSelection: () => void;
  /** Scroll the preview to a pick and outline it (chip clicked in the chat). */
  focusSelectedElement: (cssSelector: string, pageUrl?: string) => void;
  /** Selector to box once the preview has loaded the page it was sent to
   *  (a chip from another page was clicked). Read-and-clear. */
  takePendingFocus: () => string | null;

  /** Timestamp of the last time a click was refused for being past
   *  SELECTION_LIMIT — null until the first refusal. A timestamp (not a
   *  boolean) so a second refusal while a toast from the first is still on
   *  screen is still a distinct, observable change a consumer can re-fire on. */
  selectionLimitHitAt: number | null;
  /** Called by usePreviewBridge when the iframe's bridge refuses a 6th pick. */
  notifySelectionLimitHit: () => void;
  /** The pick whose marker was clicked in the preview, as "pageUrl|cssSelector"
   *  plus a timestamp so clicking the same marker twice still re-fires. */
  activatedPick: { key: string; at: number } | null;
  activatePick: (key: string) => void;


  /** Registered by whichever preview panel currently owns the live iframe,
   *  so context methods (removeSelectedElement/clearSelection) can reach
   *  into it without every caller needing its own iframe ref. Only one
   *  preview is ever the active inspector target at a time. */
  registerInspectorWindow: (win: Window | null) => void;
}

const PreviewContext = createContext<PreviewContextValue | null>(null);

export function PreviewProvider({ children }: { children: ReactNode }) {
  const [inspectorMode, setInspectorMode] = useState(false);
  const [hoveredElement, setHoveredElement] = useState<ElementInfo | null>(null);
  const [selectedElements, setSelectedElements] = useState<ElementInfo[]>([]);
  const [selectionLimitHitAt, setSelectionLimitHitAt] = useState<number | null>(null);
  const inspectorWindowRef = useRef<Window | null>(null);

  /* Inspector state is per chat, like the preview itself: switching chats
     stashes this chat's inspector mode + picks and restores the other
     chat's (a chat never seen before starts with the inspector off and no
     picks). Mirrors previewStashRef in ChatContext. */
  const { currentConversation } = useChat();
  const viewedId = currentConversation?.id ?? null;
  const inspectorStashRef = useRef(new Map<string, { mode: boolean; picks: ElementInfo[] }>());
  const liveInspectorRef = useRef({ mode: false, picks: [] as ElementInfo[] });
  liveInspectorRef.current = { mode: inspectorMode, picks: selectedElements };
  const inspectorOwnerRef = useRef<string | null>(viewedId);
  useEffect(() => {
    const prev = inspectorOwnerRef.current;
    if (prev === viewedId) return;
    if (prev) inspectorStashRef.current.set(prev, { mode: liveInspectorRef.current.mode, picks: liveInspectorRef.current.picks });
    inspectorOwnerRef.current = viewedId;
    const saved = viewedId ? inspectorStashRef.current.get(viewedId) : undefined;
    // A new chat getting its first id is the same chat: keep its inspector state.
    if (!saved && prev === null && viewedId) return;
    setInspectorMode(saved?.mode ?? false);
    setSelectedElements(saved?.picks ?? []);
    setHoveredElement(null);
  }, [viewedId]);

  const [activatedPick, setActivatedPick] = useState<{ key: string; at: number } | null>(null);
  const activatePick = useCallback((key: string) => { setActivatedPick({ key, at: Date.now() }); }, []);

  const notifySelectionLimitHit = useCallback(() => {
    setSelectionLimitHitAt(Date.now());
  }, []);

  const registerInspectorWindow = useCallback((win: Window | null) => {
    inspectorWindowRef.current = win;
  }, []);

  /* Picks are kept per page (see usePreviewBridge): the same selector can be
     picked on two pages, so a pick is (pageUrl, cssSelector). The bridge only
     holds the picks of the page it is on, so it is told only when the pick
     belongs there — a deselect for another page's selector would knock out
     this page's pick of the same element. */
  const isOnInspectorPage = (pageUrl?: string) => {
    if (!pageUrl) return true;
    try {
      const href = inspectorWindowRef.current?.location.href;
      return !href || href.split('#')[0] === pageUrl;
    } catch { return true; }
  };
  const samePick = (el: ElementInfo, cssSelector: string, pageUrl?: string) => (
    el.cssSelector === cssSelector && (!pageUrl || !el.pageUrl || el.pageUrl === pageUrl)
  );

  const removeSelectedElement = useCallback((cssSelector: string, pageUrl?: string) => {
    setSelectedElements((prev) => prev.filter((el) => !samePick(el, cssSelector, pageUrl)));
    if (!isOnInspectorPage(pageUrl)) return;
    try {
      inspectorWindowRef.current?.postMessage(
        { type: 'ewb-inspector-deselect', data: { cssSelector } },
        '*',
      );
    } catch (_) { /* iframe torn down mid-message — nothing to reach */ }
  }, []);

  const setElementComment = useCallback((cssSelector: string, comment: string, pageUrl?: string) => {
    setSelectedElements((prev) => prev.map((el) => (
      samePick(el, cssSelector, pageUrl) ? { ...el, comment } : el
    )));
    if (!isOnInspectorPage(pageUrl)) return;
    try {
      inspectorWindowRef.current?.postMessage(
        { type: 'ewb-inspector-set-comment', data: { cssSelector, comment } },
        '*',
      );
    } catch (_) { /* iframe torn down mid-message — nothing to reach */ }
  }, []);

  const pendingFocusRef = useRef<string | null>(null);
  const takePendingFocus = useCallback(() => {
    const sel = pendingFocusRef.current;
    pendingFocusRef.current = null;
    return sel;
  }, []);

  const focusSelectedElement = useCallback((cssSelector: string, pageUrl?: string) => {
    if (!isOnInspectorPage(pageUrl)) {
      // Picked on another page: take the preview there first; the bridge
      // hook boxes it once that page has loaded and its picks are restored.
      // Armed only when a navigation is actually issued: with no inspector
      // window (e.g. the maximized popup suspends it) it would otherwise box
      // whatever matches on the next unrelated page load.
      const win = inspectorWindowRef.current;
      if (!win || !pageUrl) return;
      pendingFocusRef.current = cssSelector;
      try {
        win.location.href = pageUrl;
      } catch (_) { pendingFocusRef.current = null; }
      return;
    }
    try {
      inspectorWindowRef.current?.postMessage(
        { type: 'ewb-inspector-focus', data: { cssSelector } },
        '*',
      );
    } catch (_) { /* iframe torn down mid-message — nothing to reach */ }
  }, []);

  const clearSelection = useCallback(() => {
    setSelectedElements([]);
    setHoveredElement(null);
    try {
      inspectorWindowRef.current?.postMessage({ type: 'ewb-inspector-clear' }, '*');
    } catch (_) { /* iframe torn down mid-message — nothing to reach */ }
  }, []);

  return (
    <PreviewContext.Provider
      value={{
        inspectorMode,
        setInspectorMode,
        hoveredElement,
        setHoveredElement,
        selectedElements,
        setSelectedElements,
        removeSelectedElement,
        setElementComment,
        clearSelection,
        focusSelectedElement,
        takePendingFocus,
        selectionLimitHitAt,
        notifySelectionLimitHit,
        activatedPick,
        activatePick,
        registerInspectorWindow,
      }}
    >
      {children}
    </PreviewContext.Provider>
  );
}

export function usePreview() {
  const ctx = useContext(PreviewContext);
  if (!ctx) throw new Error('usePreview must be used within PreviewProvider');
  return ctx;
}
