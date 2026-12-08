import { useEffect, useCallback, useRef, type RefObject } from 'react';
import type { ElementInfo } from '../types';
import { usePreview } from '../context/PreviewContext';
import { pickPage, UNKNOWN_PAGE_KEY } from '../utils/pickPage';

interface BridgeOptions {
  /** When true, force-disable the inspector even if `inspectorMode` is on
   *  (e.g. while the maximized preview popup is open — clicks inside the
   *  popup should not pick elements). */
  suspendInspector?: boolean;
}

/**
 * Hook managing postMessage communication with the inspector bridge
 * injected into a preview iframe.
 */
export function usePreviewBridge(
  iframeRef: RefObject<HTMLIFrameElement | null>,
  options?: BridgeOptions,
) {
  const {
    inspectorMode,
    selectedElements,
    setHoveredElement,
    setSelectedElements,
    notifySelectionLimitHit,
    registerInspectorWindow,
    activatePick,
    takePendingFocus,
  } = usePreview();

  const suspendInspector = options?.suspendInspector ?? false;
  const effectiveInspector = inspectorMode && !suspendInspector;
  // Read inside the message listener below, which (like the rest of this
  // hook) only re-subscribes when iframeRef/the PreviewContext setters
  // change — not on every inspectorMode toggle — so a plain closure over
  // `effectiveInspector` would answer a 'ready' message with whatever it was
  // on the listener's last (re-)registration, not the current value.
  const effectiveInspectorRef = useRef(effectiveInspector);
  effectiveInspectorRef.current = effectiveInspector;

  /* The bridge lives in the page, so it only ever knows the picks made on the
     page it is on — a new page starts it empty. Its broadcasts therefore
     replace only THIS page's picks; picks from other pages (and their notes)
     are kept. Read through a ref so the listener isn't re-bound per pick. */
  const selectedRef = useRef(selectedElements);
  selectedRef.current = selectedElements;
  const currentPageUrl = useCallback((): string | undefined => {
    try {
      const href = iframeRef.current?.contentWindow?.location.href;
      if (href && !/\/wp-admin\/|admin-ajax\.php|\/wp-json\//.test(href)) return href.split('#')[0];
    } catch { /* cross-origin frame — no page to record */ }
    return undefined;
  }, [iframeRef]);
  /* The page a pick belongs to, for the per-page merge and the 5-pick cap.
     Never undefined: a wp-admin/REST page gets no pageUrl (see above) and a
     cross-origin frame can't be read, and treating "no page" as "replace
     everything" wiped the earlier pages' picks (#468 review). Falls back to
     the raw href, then to the page the bridge itself reported. */
  const lastBridgePageRef = useRef<string | undefined>(undefined);
  const currentPageKey = useCallback((): string => {
    const url = currentPageUrl();
    if (url) return url;
    try {
      const href = iframeRef.current?.contentWindow?.location.href;
      if (href) return href.split('#')[0];
    } catch { /* cross-origin frame — use what the bridge reported */ }
    return lastBridgePageRef.current || UNKNOWN_PAGE_KEY;
  }, [iframeRef, currentPageUrl]);

  // Listen for messages from the iframe
  useEffect(() => {
    function handleMessage(e: MessageEvent) {
      if (!e.data || typeof e.data.type !== 'string') return;
      // Only accept messages from our iframe
      if (iframeRef.current && e.source !== iframeRef.current.contentWindow) return;

      switch (e.data.type) {
        case 'ewb-inspector-ready':
          /* A fresh page's bridge (every navigation gets a brand-new
             document and a brand-new script instance) just finished
             initializing and is listening for the first time. Answering
             here — rather than only on the fixed delay in handleIframeLoad
             below — closes the race that used to leave the inspector
             silently inert after the preview moved to another page: the
             script is NEVER browser-cached (see the `?v=` cache-buster that
             injects it), so a slow fetch could still be loading when the old
             300ms guess fired its one-shot enable. `enable()` is idempotent,
             so this and handleIframeLoad's delayed send can't double-fire
             anything if both land. */
          /* Also hands back this page's picks, numbers and any pending
             focus — see syncFreshPage below. */
          if (iframeRef.current?.contentWindow) syncFreshPageRef.current(iframeRef.current.contentWindow);
          break;
        case 'ewb-inspector-hover':
          setHoveredElement(e.data.data as ElementInfo | null);
          break;
        case 'ewb-inspector-select':
          // The bridge always sends the FULL current selection (multi-select
          // toggle happens inside the iframe, not here).
          {
            /* Stamp the page each element was picked on, so a request sent
               after the person moved the preview to another page still names
               the right one ("page: …" in the Element Reference) and the
               preview returns there when the task completes. */
            if (typeof e.data.page === 'string' && e.data.page) lastBridgePageRef.current = e.data.page.split('#')[0];
            const pageUrl = currentPageUrl();
            const pageKey = currentPageKey();
            const picked = ((e.data.data as ElementInfo[] | null) ?? [])
              .map((el) => ({ ...el, pageKey, ...(el.pageUrl || !pageUrl ? {} : { pageUrl }) }));
            // Keep the order picks were made in, across pages, so the numbers
            // run on (1-3 on one page, 4-5 on the next) instead of restarting.
            const elsewhere = (el: ElementInfo) => !!pickPage(el) && pickPage(el) !== pageKey;
            const bySel = new Map(picked.map((el) => [el.cssSelector, el]));
            const kept = selectedRef.current
              .filter((el) => elsewhere(el) || bySel.has(el.cssSelector))
              .map((el) => (elsewhere(el) ? el : bySel.get(el.cssSelector)!));
            const known = new Set(kept.filter((el) => !elsewhere(el)).map((el) => el.cssSelector));
            setSelectedElements([...kept, ...picked.filter((el) => !known.has(el.cssSelector))]);
          }
          break;
        case 'ewb-inspector-pin-click': {
          const sel = e.data.data?.cssSelector;
          if (typeof sel === 'string') {
            const pageKey = currentPageKey();
            const match = selectedRef.current.find((el) => el.cssSelector === sel && (!pickPage(el) || pickPage(el) === pageKey));
            activatePick(`${match?.pageUrl || ''}|${sel}`);
          }
          break;
        }
        case 'ewb-inspector-limit':
          // The bridge refused a click past its cap (MAX_SELECTED) — surface
          // it so the composer can tell the user why nothing happened.
          notifySelectionLimitHit();
          break;
      }
    }

    window.addEventListener('message', handleMessage);
    return () => window.removeEventListener('message', handleMessage);
  }, [iframeRef, currentPageUrl, currentPageKey, setHoveredElement, setSelectedElements, notifySelectionLimitHit, activatePick]);

  /* Register this iframe as the one PreviewContext should message when a chip
     is removed or the selection is cleared from the composer.

     NOT gated on the inspector being switched ON, which is the bug it used to
     have. Picks deliberately outlive the inspector — disable() in the bridge
     keeps them, so that a run of elements can be gathered and then the picker
     turned off while the message is written. But the registration was tied to
     `effectiveInspector`, so the moment the picker went off the composer lost
     its handle on the iframe: removing a chip filtered it out of the chat and
     posted `ewb-inspector-deselect` into nothing, leaving the pin standing on
     the page and the numbering on the two sides disagreeing.

     `suspendInspector` is still respected, because that is the half of
     `effectiveInspector` that was actually doing the work the comment claimed:
     it marks a background preview while the maximized popup owns the screen,
     and registering that one would let it eat messages meant for the active
     one. Being switched off is not being the wrong window. */
  useEffect(() => {
    if (suspendInspector) return;
    registerInspectorWindow(iframeRef.current?.contentWindow ?? null);
    return () => registerInspectorWindow(null);
  }, [suspendInspector, iframeRef, registerInspectorWindow]);

  // Send enable/disable to iframe when the *effective* inspector state
  // changes — toggling `suspendInspector` flips it just like toggling
  // `inspectorMode`, so the bridge inside the iframe stops capturing clicks
  // while the popup is open.
  useEffect(() => {
    const iframe = iframeRef.current;
    if (!iframe?.contentWindow) return;

    iframe.contentWindow.postMessage(
      { type: effectiveInspector ? 'ewb-inspector-enable' : 'ewb-inspector-disable' },
      '*',
    );
  }, [effectiveInspector, iframeRef]);

  // Tell the bridge how many picks live on other pages, so its 5-pick cap
  // counts the whole selection rather than letting every page add 5 more.
  const otherPagesCount = (() => {
    const pageKey = currentPageKey();
    return selectedElements.filter((el) => pickPage(el) && pickPage(el) !== pageKey).length;
  })();
  useEffect(() => {
    try {
      iframeRef.current?.contentWindow?.postMessage(
        { type: 'ewb-inspector-external-count', data: { count: otherPagesCount } },
        '*',
      );
    } catch { /* iframe torn down */ }
  }, [otherPagesCount, iframeRef]);

  // Each pin shows its place in the whole selection, not just this page's.
  const numbersFor = useCallback((all: ElementInfo[], pageKey: string) => {
    const numbers: Record<string, number> = {};
    all.forEach((el, i) => { if (!pickPage(el) || pickPage(el) === pageKey) numbers[el.cssSelector] = i + 1; });
    return numbers;
  }, []);
  useEffect(() => {
    try {
      iframeRef.current?.contentWindow?.postMessage(
        { type: 'ewb-inspector-numbers', data: { numbers: numbersFor(selectedElements, currentPageKey()) } },
        '*',
      );
    } catch { /* iframe torn down */ }
  }, [selectedElements, iframeRef, numbersFor, currentPageKey]);

  // A new page in the iframe starts a fresh bridge: re-send the inspector
  // state, and hand back the picks made on this page earlier so their pins
  // (and notes) come back instead of silently vanishing from the page.
  // Run on the bridge's own "ready" (the reliable signal) and again on the
  // iframe load timer as a backup for an older bundled bridge. Every message
  // is idempotent: restore skips picks it already has, focus is taken once.
  const syncFreshPage = (win: Window) => {
      const pageKey = currentPageKey();
      const here = selectedRef.current.filter((el) => pickPage(el) === pageKey);
      win.postMessage({
        type: 'ewb-inspector-external-count',
        data: { count: selectedRef.current.length - here.length },
      }, '*');
      if (here.length) {
        win.postMessage({
          type: 'ewb-inspector-restore',
          data: here.map((el) => ({ cssSelector: el.cssSelector, comment: el.comment || '' })),
        }, '*');
      }
      win.postMessage({ type: 'ewb-inspector-numbers', data: { numbers: numbersFor(selectedRef.current, pageKey) } }, '*');
      if (effectiveInspectorRef.current) win.postMessage({ type: 'ewb-inspector-enable' }, '*');
      const focus = takePendingFocus();
      if (focus) win.postMessage({ type: 'ewb-inspector-focus', data: { cssSelector: focus } }, '*');
  };
  const syncFreshPageRef = useRef(syncFreshPage);
  syncFreshPageRef.current = syncFreshPage;

  const handleIframeLoad = useCallback(() => {
    const iframe = iframeRef.current;
    if (!iframe?.contentWindow) return;
    setTimeout(() => {
      if (iframe.contentWindow) syncFreshPageRef.current(iframe.contentWindow);
    }, 300);
  }, [iframeRef]);

  return { handleIframeLoad };
}
