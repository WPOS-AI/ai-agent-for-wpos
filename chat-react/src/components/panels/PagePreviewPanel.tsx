import * as React from 'react';
import { ElementAskPopover } from './ElementAskPopover';
import { usePreview } from '../../context/PreviewContext';
import { usePreviewBridge } from '../../hooks/usePreviewBridge';
import { useChat } from '../../context/ChatContext';
import { useLayout } from '../../context/LayoutContext';
import { useTodosWithSubSteps } from '../../hooks/useTodosWithSubSteps';
import { InspectorOverlay } from './InspectorOverlay';
import { InlineTaskCard } from '../chat/InlineTaskCard';
import { PreviewPanelHeader, type PreviewViewport } from './PreviewPanelHeader';
import { PreviewMaximizeWrapper } from './PreviewMaximizeWrapper';
import { CookingLoader } from './CookingLoader';
import type { PreviewPage } from './PreviewUrlDropdown';
import { useSitePages } from '../../hooks/useSitePages';
import { useSiteWidgets, refreshSiteWidgetsFor } from '../../hooks/useSiteWidgets';
import { useVisualEditFollower } from '../../hooks/useVisualEditFollower';
import { usePreviewSeenBeacon } from '../../hooks/usePreviewSeenBeacon';
import { fitLayoutWidth, documentClipsX } from './previewFit';
import { setPreviewLiveUrl } from '../../utils/previewLiveUrl';
import { reloadFrameInPlace, samePreviewPage, softRefreshFrame, type SoftRefreshResult } from './previewFrameReload';
import { useT } from '../../i18n/react';
import { t as translate } from '../../i18n';
/* Verbatim Figma exports — imported as raw strings so the entire bezel
   (buttons, notch curves, gradient highlights, blur filters) bundles
   into chat.js with no asset-URL resolution hop. The CSS class
   `.ewb-device-frame > svg` in globals.css scales the inner <svg> to
   fill its container.
     • iPhone 16 Plus Dark — node 6125:25355 from frame 6020:17930
     • iPad Flat Silver Vertical — node 6127:25602 from frame 6125:25208 */
import iphoneFrameSvg from '../../icons/device-frames/iphone-16-plus-dark.svg?raw';
import ipadFrameSvg from '../../icons/device-frames/ipad-flat-silver-vertical.svg?raw';
import { frameRaf } from '../../utils/frameRaf';
import { currentSiteTarget, isMemberSeat, openCommunityShare } from '../../utils/communityShare';

type Viewport = PreviewViewport;

/* Hides WordPress's admin bar (and the 32px it reserves) plus the frame's
   scrollbars. Safe to call while the page is still streaming in: it only adds
   one !important stylesheet and drops WP's inline admin-bar style. */
function hidePreviewChrome(doc: Document): void {
  doc.getElementById('admin-bar-inline-css')?.remove();
  if (doc.querySelector('#ewb-hide-adminbar')) return;
  const style = doc.createElement('style');
  style.id = 'ewb-hide-adminbar';
  style.textContent = `
    #wpadminbar { display: none !important; }
    html { margin-top: 0 !important; padding-top: 0 !important; --wp-admin--admin-bar--height: 0px !important; }
    body { margin-top: 0 !important; }
    html.admin-bar, body.admin-bar { margin-top: 0 !important; padding-top: 0 !important; }
    html[style*="margin-top"] { margin-top: 0 !important; }
    html, body { scrollbar-width: none !important; -ms-overflow-style: none !important; }
    html::-webkit-scrollbar, body::-webkit-scrollbar,
    *::-webkit-scrollbar { width: 0 !important; height: 0 !important; display: none !important; }
  `;
  (doc.head || doc.documentElement).appendChild(style);
}

/* How much of the page must have rendered before it is shown while the rest
   still streams in — enough that the reveal isn't a bare skip-link strip. */
const EARLY_REVEAL_MIN_PX = 300;

const VIEWPORT_PX: Record<Viewport, number> = {
  mobile: 375,
  tablet: 768,
  desktop: 1280,
};

// Figma-extracted layout per viewport: top/frame/bottom flex ratios + device-frame styling
// Desktop: node 3:94 (Rectangle 346913122 at y=266 h=480 in 915px content area)
// Mobile:  node 3:242 (Frame 3:390 at y=151 h=709 in 915px content area, 326w, 20px radius, 5px border)
type DeviceKey = 'iphone' | 'ipad';

type ViewportLayout = {
  topRatio: number;
  frameRatio: number;
  bottomRatio: number;
  frameWidth: number | null; // null = fill panel (desktop)
  frameAspect: number | null; // width/height ratio for scaled device frame; null = fill
  border: string;
  borderRadius: number;
  /* When set, the wrapper renders a verbatim device-frame SVG underneath
     the iframe instead of a plain bezel rectangle. The iframe is inset
     to the SVG's screen rect (see DEVICE_FRAMES below). Sources:
       • 'iphone' — Figma 6125:25355 (415×843 viewBox, screen 385×819 @ 15,12)
       • 'ipad'   — Figma 6127:25602 (647×843 viewBox, screen 585.5×781.5 @ 30.7,30.7) */
  device?: DeviceKey | null;
};

type DeviceFrame = {
  svg: string;
  svgW: number;
  svgH: number;
  screenX: number;
  screenY: number;
  screenW: number;
  screenH: number;
  /** Screen corner radius in the SVG's native coordinate space. Scales
   *  with the wrapper at runtime so the iframe clip stays glued to the
   *  bezel's matching rounded corners at any panel width. */
  screenRadius: number;
};

const DEVICE_FRAMES: Record<DeviceKey, DeviceFrame> = {
  iphone: {
    svg: iphoneFrameSvg,
    svgW: 415,
    svgH: 843,
    screenX: 15,
    screenY: 12,
    screenW: 385,
    screenH: 819,
    screenRadius: 52,
  },
  ipad: {
    svg: ipadFrameSvg,
    svgW: 647,
    svgH: 843,
    /* Mask + screen rect live at translate(30.7324, 30.7427) in the SVG;
       inner screen radius derived from the SVG's screen path (rx=11.32). */
    screenX: 30.7324,
    screenY: 30.7427,
    screenW: 585.535,
    screenH: 781.514,
    screenRadius: 11.32,
  },
};

function deviceInset(d: DeviceFrame) {
  return {
    top: `${(d.screenY / d.svgH) * 100}%`,
    right: `${((d.svgW - d.screenX - d.screenW) / d.svgW) * 100}%`,
    bottom: `${((d.svgH - d.screenY - d.screenH) / d.svgH) * 100}%`,
    left: `${(d.screenX / d.svgW) * 100}%`,
  };
}

/* Tasks-active layout — Figma 161:357: iframe at top, Tasks section below. */
const VIEWPORT_LAYOUT_TASKS: Record<Viewport, ViewportLayout> = {
  desktop: {
    topRatio: 0,
    frameRatio: 479,
    bottomRatio: 0,
    frameWidth: null,
    frameAspect: null,
    border: '0',
    borderRadius: 0,
  },
  mobile: {
    topRatio: 103,
    frameRatio: 709,
    bottomRatio: 103,
    /* Figma frame 6020:17930 lays the iPhone at 409×843 within a 960-wide
       right panel. The downloaded SVG is 415-wide because Figma includes
       the 3px side-button overhang on each side. Use the full SVG width
       so the buttons render without clipping. */
    frameWidth: DEVICE_FRAMES.iphone.svgW,
    frameAspect: DEVICE_FRAMES.iphone.svgW / DEVICE_FRAMES.iphone.svgH,
    border: 'none',
    borderRadius: 0,
    device: 'iphone',
  },
  tablet: {
    topRatio: 103,
    frameRatio: 709,
    bottomRatio: 103,
    /* Figma frame 6125:25208 ("Ipad View") lays the iPad at 647×843 within
       the same 960-wide right panel — flat silver, vertical orientation. */
    frameWidth: DEVICE_FRAMES.ipad.svgW,
    frameAspect: DEVICE_FRAMES.ipad.svgW / DEVICE_FRAMES.ipad.svgH,
    border: 'none',
    borderRadius: 0,
    device: 'ipad',
  },
};

/* Default layout — no tasks: desktop iframe fills the panel edge-to-edge.
   Earlier Figma node 3:94 letterboxed the iframe with 218/217 spacers
   ("breathing room"), but that left big black bands above and below the
   page on the live panel. Mobile/tablet still use the device-frame
   letterbox so the phone/tablet shells stay centered with breathing room. */
const VIEWPORT_LAYOUT_DEFAULT: Record<Viewport, ViewportLayout> = {
  desktop: VIEWPORT_LAYOUT_TASKS.desktop,
  mobile: VIEWPORT_LAYOUT_TASKS.mobile,
  tablet: VIEWPORT_LAYOUT_TASKS.tablet,
};

interface PagePreviewPanelProps {
  url: string;
  title?: string;
  /**
   * Bumped by the chat context to force an iframe remount without mutating
   * the URL — some customer sites PHP-fatal when the preview URL carries
   * unknown query params or fragments under iframe context.
   */
  reloadKey?: number;
  standalone?: boolean;
  /**
   * The chat this preview belongs to (null = Home). A kept-alive preview of a chat that is
   * no longer open still re-renders on context changes, and `currentConversation` would then
   * name the OTHER chat — so its live URL got written under the wrong chat. Omit to follow
   * the open chat.
   */
  ownerId?: string | null;
}

export function PagePreviewPanel({ url, title, reloadKey, standalone, ownerId }: PagePreviewPanelProps) {
  const iframeRef = React.useRef<HTMLIFrameElement>(null);
  const frameWrapRef = React.useRef<HTMLDivElement>(null);
  /* frameAreaRef observes the centered flex slot the device wrapper sits
     inside. For the iPhone variant we use that size + the SVG aspect ratio
     to compute exact pixel dimensions for the wrapper — CSS aspect-ratio
     is ignored when both width and height are explicit (our case), so
     letting the browser figure it out leaves the SVG pillarboxed inside a
     wrong-aspect box while the iframe stretches the full box and bleeds
     past the bezel. */
  const frameAreaRef = React.useRef<HTMLDivElement>(null);
  const [frameAreaSize, setFrameAreaSize] = React.useState({ w: 0, h: 0 });
  const [viewport, setViewport] = React.useState<Viewport>('desktop');
  const [isUpdating, setIsUpdating] = React.useState(true);
  const [wrapSize, setWrapSize] = React.useState({ w: 0, h: 0 });
  /* Real pixel height of the previewed page's document (desktop width-fit
     preview). Drives the scaled iframe so short pages don't leave a dead
     area and tall pages scroll the panel naturally. null until measured. */
  const [pageContentH, setPageContentH] = React.useState<number | null>(null);
  /* Desktop layout width widened to fit a page that is wider than the 1280
     viewport (see previewFit.ts). null = the plain device viewport. Without
     it such a page rendered cut off at the right edge, unscrollable because
     the preview hides scrollbars. */
  const [fitLayoutW, setFitLayoutW] = React.useState<number | null>(null);
  const fitLayoutWRef = React.useRef<number | null>(null);
  fitLayoutWRef.current = fitLayoutW;
  /* Documents already widened once — widen at most once per document so an
     element anchored to the right edge (it moves out as the page widens)
     can't keep growing the layout on every re-measure. */
  const widenedDocsRef = React.useRef(new WeakSet<Document>());
  const [manualReloadKey, setManualReloadKey] = React.useState(0);
  /* Remount fallback for a same-page refresh that can't reload in place
     (cross-origin frame) — see previewFrameReload.ts. */
  const [remountKey, setRemountKey] = React.useState(0);
  /* A same-page refresh is in flight with no loader over it. While set, the
     readiness poll below prepares the new document (admin bar pruned) as soon
     as it is parsed instead of waiting for the `load` event. */
  const [quietLoadPending, setQuietLoadPending] = React.useState(false);
  const [maximized, setMaximized] = React.useState(false);
  const viewportRef = React.useRef(viewport);
  viewportRef.current = viewport;
  const maximizedRef = React.useRef(maximized);
  maximizedRef.current = maximized;
  /* Live page identity from IN-IFRAME navigation. The `url` prop only changes
     when the user picks a page from the URL-pill dropdown; clicking a link,
     product or nav item INSIDE the preview navigates the iframe without
     touching the prop, which left the tab name stuck on the initially
     selected page (kanban #573). On every iframe load we capture the iframe's
     real location + document title so the header reflects the page the user
     is actually looking at. */
  const [liveNav, setLiveNav] = React.useState<{ url: string; title: string } | null>(null);
  const liveNavUrlRef = React.useRef<string | undefined>(undefined);
  liveNavUrlRef.current = liveNav?.url;
  const { messages, setPagePreview, setWidgetPreview, isRunActive, currentConversation } = useChat();
  const conversationId = ownerId !== undefined ? (ownerId ?? undefined) : currentConversation?.id;
  // Shared with ChatContext's run-completion step (is the edited page on screen?).
  React.useEffect(() => {
    setPreviewLiveUrl(liveNav?.url ?? url, conversationId);
  }, [liveNav, url, conversationId]);
  React.useEffect(() => () => setPreviewLiveUrl(null, conversationId), [conversationId]);
  // "Seen" for the deliverable-feedback timing (kanban: ask only after the
  // user actually looked) -- keyed on `url`, the delivered page, not
  // `currentUrl`, which follows in-iframe navigation to OTHER pages.
  const { watchScroll } = usePreviewSeenBeacon(url);
  const { inspectorMode } = usePreview();
  // Inspect mode switches itself off when the last preview goes away; that
  // lives in usePreviewBridge (shared with the widget preview) so a page to
  // component swap through the picker keeps the mode on.
  /* Suspend the inspector while the popup is open — clicks inside the
     full-preview popup should not pick elements; only clicks on the
     in-panel preview do. */
  const { handleIframeLoad: bridgeOnLoad } = usePreviewBridge(iframeRef, {
    suspendInspector: maximized,
  });
  const { t } = useT();
  const { tasksCollapsed, setTasksCollapsed, setActiveRightPanel, activeRightPanel, rightPanelOpen, rightPanelCollapsed } = useLayout();
  const { currentTodos, subStepsByTodo } = useTodosWithSubSteps(messages, isRunActive);
  const { pages: sitePages } = useSitePages();
  const { widgets: siteWidgets } = useSiteWidgets();
  /* Follow the agent's visual edits in place: outline the section being
     changed, swap just that section when it lands (see useVisualEditFollower).
     The fallback reload is the plain header reload — no navigation. */
  const widgetNameById = React.useCallback(
    (id: number) => {
      const name = siteWidgets.find((w) => w.id === id)?.name;
      /* A widget made after the list loaded: refetch. The new list changes
         this callback, so the follower re-classifies the edit and outlines it. */
      if (!name) refreshSiteWidgetsFor(id);
      return name;
    },
    [siteWidgets],
  );
  /* The page on screen changed on the server. Swap in only what changed
     (softRefreshFrame) — no repaint, no lost scroll, no loader — and run
     `hard` to reload it only when that can't be done cleanly. */
  const refreshShownPage = React.useCallback((hard: () => void): Promise<SoftRefreshResult | null> => {
    const soft = softRefreshFrame(iframeRef.current);
    if (!soft) {
      hard();
      return Promise.resolve(null);
    }
    return soft.then((r) => {
      if (!r.ok) hard();
      return r;
    });
  }, []);
  /* Reload the page ACTUALLY on screen. Remounting the iframe (manualReloadKey)
     reloads the stored URL, which threw away a page the person had clicked
     through to inside the preview — a widget edit on that page bounced them
     back to the page the preview was first pointed at. */
  const reloadLivePage = React.useCallback(() => {
    try {
      const win = iframeRef.current?.contentWindow;
      if (win) {
        quietReloadRef.current = true;
        setQuietLoadPending(true);
        win.location.reload();
        return;
      }
    } catch { /* cross-origin frame — fall back to a remount */ }
    setManualReloadKey((k) => k + 1);
  }, []);
  /* A revert changed the page behind the preview: hard-reload the page on
     screen (no soft swap, which can leave stale styles in place). */
  React.useEffect(() => {
    const onReverted = () => reloadLivePage();
    window.addEventListener('ewb:turn-reverted', onReverted);
    return () => window.removeEventListener('ewb:turn-reverted', onReverted);
  }, [reloadLivePage]);
  const followerReload = React.useCallback(
    () => refreshShownPage(reloadLivePage),
    [refreshShownPage, reloadLivePage],
  );
  /* URL the loader last covered, and whether the current iframe swap is a
     same-page reload (no loader — see the layout effect below). */
  const prevLoaderUrlRef = React.useRef<string | null>(null);
  const quietReloadRef = React.useRef(false);
  const prevReloadKeyRef = React.useRef(reloadKey);
  /* The iframe is remounted only for a real page SWITCH (the loader covers the
     fresh frame's blank start). A refresh of the page already on screen —
     same URL with a bumped reloadKey, or the URL the person already clicked
     through to — keeps the same frame and reloads it in place (layout effect
     below), so it never blanks. Decided here, at render, because the key has
     to be right in the same commit as the new URL. */
  const frameSlotRef = React.useRef<{ url: string; epoch: number }>({ url, epoch: 0 });
  if (frameSlotRef.current.url !== url) {
    const alreadyShown = !!liveNavUrlRef.current && !!url && samePreviewPage(liveNavUrlRef.current, url);
    frameSlotRef.current = { url, epoch: frameSlotRef.current.epoch + (alreadyShown ? 0 : 1) };
  }
  const frameKey = `${frameSlotRef.current.epoch}::${manualReloadKey}::${remountKey}`;
  const { handleLoad: followerOnLoad } = useVisualEditFollower({
    iframeRef,
    messages,
    isRunActive,
    reload: followerReload,
    widgetNameById,
  });
  /* ISS-1189 — no curtain while the agent works: the preview keeps showing the
     page the person had open. ChatContext parks the page a run produces and
     switches to it at completion; that switch is a URL change, so the loader
     covers it only until the new page is ready (isUpdating). A fixed-length
     "reveal" on top of that held "Cooking preview" up for 5s even when the
     page had long since painted. */

  /* User picked a different page from the URL-pill dropdown — swap the
     preview iframe to that URL. The iframe key includes `url`, so the
     iframe remounts with the new src; the useLayoutEffect on
     [url, reloadKey, manualReloadKey] triggers the loader immediately
     so the user has visual feedback during the network wait. */
  const handleSelectPage = React.useCallback((id: string) => {
    /* Components are EWB widgets (`widget:<id>`) — switch the right pane to
       that widget's own render via the shared `ewb_chat_widget_preview`
       endpoint (same path the chat-driven widget preview uses), so picking a
       component from the dropdown shows exactly that widget. */
    if (id.startsWith('widget:')) {
      const wid = id.slice('widget:'.length);
      const w = siteWidgets.find((x) => `widget:${x.id}` === id);
      const base = (((window.wposConfig ?? window.wpchatNext)?.siteUrl) || '')
        .replace(/\/$/, '') + '/wp-admin/admin-ajax.php';
      setWidgetPreview({
        widgetId: Number(wid),
        widgetName: w?.title,
        previewUrl: `${base}?action=ewb_chat_widget_preview&widget_id=${wid}&_t=${Date.now()}`,
      });
      setActiveRightPanel('widget-preview');
      return;
    }
    const target = sitePages.find((p) => p.url === id);
    if (!target) return;
    setPagePreview((prev) => ({
      url: target.url,
      pageId: target.id,
      title: target.title,
      reloadKey: (prev?.reloadKey ?? 0) + 1,
    }));
  }, [sitePages, setPagePreview, siteWidgets, setWidgetPreview, setActiveRightPanel]);

  /* URL-pill page picker (Figma 4880:395) — populated from the live WP REST
     API (`/wp-json/wp/v2/pages` + `/wp-json/wp/v2/posts`). The active row is
     matched by URL so the picker reflects the currently-previewed page. */
  const toPreviewPage = React.useCallback((p: typeof sitePages[number]): PreviewPage => ({
    id: p.url,
    title: p.title,
    lastModified: p.modified ? relativeTime(p.modified) : undefined,
    published: p.status === 'publish',
  }), []);
  const dropdownPages = React.useMemo<PreviewPage[]>(
    () => sitePages.filter((p) => p.type === 'page').map(toPreviewPage),
    [sitePages, toPreviewPage],
  );
  /* Blog Posts tab — same shape, split out by `type` so posts list in their
     own dedicated tab instead of mixing into Pages (kanban #205). */
  const dropdownPosts = React.useMemo<PreviewPage[]>(
    () => sitePages.filter((p) => p.type === 'post').map(toPreviewPage),
    [sitePages, toPreviewPage],
  );
  /* The page the user is actually viewing — the in-iframe navigated URL when
     present, otherwise the prop URL (dropdown selection / tool result). */
  const currentUrl = liveNav?.url || url;
  const dropdownActiveId = React.useMemo(() => {
    const match = sitePages.find((p) => p.url === currentUrl);
    return match?.url;
  }, [sitePages, currentUrl]);
  // Tasks-panel collapse is persisted in LayoutContext so the user's
  // choice survives tab switches (the preview panel unmounts on switch,
  // local state would reset every time). Defaults to open.

  // useLayoutEffect (NOT useEffect) — React commits the loader to the DOM
  // before the browser's next paint, so the freshly-mounted iframe's bg
  // is never visible in the 1-frame gap between iframe mount and loader
  // render. The loader stays up until the iframe `onLoad` handler clears
  // it after the iframe has actually painted (see handleIframeLoad). The
  // 30s force-clear is a sanity net for genuinely broken loads (network
  // error, cross-origin sandboxes that swallow `load`) — real slow page
  // loads stay covered as long as the iframe is still working.
  React.useLayoutEffect(() => {
    /* The cooking loader is for NAVIGATING to another page. A reload of the
       page already shown (an agent edit landing, a run finishing) stays quiet:
       the person keeps seeing the page and the change just appears. */
    /* Also quiet when the new URL is the page the person already clicked
       through to inside the preview — same page on screen, no switch. */
    const alreadyOnScreen = !!liveNavUrlRef.current && !!url && samePreviewPage(liveNavUrlRef.current, url);
    const reloadKeyChanged = prevReloadKeyRef.current !== reloadKey;
    prevReloadKeyRef.current = reloadKey;
    if (prevLoaderUrlRef.current === url || alreadyOnScreen) {
      const urlChanged = prevLoaderUrlRef.current !== url;
      prevLoaderUrlRef.current = url;
      /* The frame is kept (see frameKey): a changed URL navigates it through
         `src`; a bumped reloadKey on the same URL has to refresh it here —
         swapping only what changed when the page is the one on screen, else
         reloading it in place. A header reload (manualReloadKey) still
         remounts through the key. */
      const reloadInPlace = () => {
        quietReloadRef.current = true;
        setQuietLoadPending(true);
        if (!reloadFrameInPlace(iframeRef.current, url)) setRemountKey((k) => k + 1);
      };
      if (urlChanged) {
        quietReloadRef.current = true;
        setQuietLoadPending(true);
      } else if (reloadKeyChanged) {
        const onScreen = !liveNavUrlRef.current || samePreviewPage(liveNavUrlRef.current, url);
        if (onScreen) void refreshShownPage(reloadInPlace);
        else reloadInPlace();
      }
      return;
    }
    prevLoaderUrlRef.current = url;
    quietReloadRef.current = false;
    setIsUpdating(true);
    // New page → discard the previous page's measured height so the iframe
    // re-measures rather than briefly rendering at the old page's size.
    setPageContentH(null);
    // …and its fitted width: the new page is measured from the base viewport.
    setFitLayoutW(null);
    // Drop any in-iframe nav identity from the previous page — the freshly
    // mounted iframe's onLoad re-captures it for the new URL (kanban #573).
    setLiveNav(null);
    const timer = window.setTimeout(() => setIsUpdating(false), 30000);
    return () => window.clearTimeout(timer);
    /* `url` triggers the loader too — picking a page from the dropdown
       shows the cooking-loader immediately so the user has visual
       feedback that the new page is loading. Loader stays up until the
       iframe fires onLoad (real load complete). */
  }, [url, reloadKey, manualReloadKey]);

  const handleViewportChange = React.useCallback((vp: Viewport) => {
    setViewport(vp);
    if (vp === 'mobile' || vp === 'tablet') setTasksCollapsed(true);
  }, []);

  /* Reload the page on screen, not the stored `url` (a remount would send the
     person back to the last page-picker choice). */
  const handleHeaderReload = reloadLivePage;

  // Observe the visible frame wrapper so we can scale iframe's native viewport down into it.
  React.useEffect(() => {
    const el = frameWrapRef.current;
    if (!el) return;
    const ro = new ResizeObserver((entries) => {
      const rect = entries[0]?.contentRect;
      if (rect) setWrapSize({ w: rect.width, h: rect.height });
    });
    ro.observe(el);
    // Seed immediately with current size so first paint already has a scale
    const rect = el.getBoundingClientRect();
    setWrapSize({ w: rect.width, h: rect.height });
    return () => ro.disconnect();
  }, [viewport]);

  /* Observe the frame area (the flex slot that centers the device wrapper).
     iPhone wrapper sizing derives from this so the SVG can paint at its
     exact aspect ratio without depending on CSS aspect-ratio resolution
     against explicit width/height (which the browser drops). */
  React.useEffect(() => {
    const el = frameAreaRef.current;
    if (!el) return;
    const ro = new ResizeObserver((entries) => {
      const rect = entries[0]?.contentRect;
      if (rect) setFrameAreaSize({ w: rect.width, h: rect.height });
    });
    ro.observe(el);
    const rect = el.getBoundingClientRect();
    setFrameAreaSize({ w: rect.width, h: rect.height });
    return () => ro.disconnect();
  }, [viewport]);

  /* Documents already prepared (admin bar pruned, bridge injected, loader
     cleared). The reveal now runs as soon as the page is PARSED — see the
     readiness effect below — and again on the real `load`; this keeps the
     second pass from redoing the work on the same document. */
  const preparedDocsRef = React.useRef(new WeakSet<Document>());

  /* Fit a page that is wider than the desktop viewport (desktop only — the
     maximized popup renders natively, device frames keep their real width). */
  const measureFitWidth = React.useCallback(() => {
    try {
      const d = iframeRef.current?.contentDocument;
      if (!d?.documentElement) return;
      if (viewportRef.current !== 'desktop' || maximizedRef.current) return;
      if (widenedDocsRef.current.has(d)) return;
      const baseW = VIEWPORT_PX.desktop;
      const currentW = fitLayoutWRef.current ?? baseW;
      const next = fitLayoutWidth({
        baseW,
        currentW,
        scrollW: d.documentElement.scrollWidth,
        clientW: d.documentElement.clientWidth,
        clipsX: documentClipsX(d),
      });
      if (next > currentW) {
        widenedDocsRef.current.add(d);
        setFitLayoutW(next);
      }
    } catch { /* cross-origin — keep the base viewport */ }
  }, []);

  /* Back on the plain desktop preview (device switch, popup closed): measure
     again from the base viewport — the page was laid out at another width. */
  React.useEffect(() => {
    setFitLayoutW(null);
    try {
      const d = iframeRef.current?.contentDocument;
      if (d) widenedDocsRef.current.delete(d);
    } catch { /* cross-origin */ }
    if (viewport !== 'desktop' || maximized) return;
    let raf = requestAnimationFrame(() => { raf = requestAnimationFrame(measureFitWidth); });
    return () => cancelAnimationFrame(raf);
  }, [viewport, maximized, measureFitWidth]);

  /* The page has painted — take the loader down. */
  const revealFrame = React.useCallback(() => {
    // Wait until the iframe ITSELF has painted before unmounting the
    // loader — otherwise there's a window after `load` where the document
    // is parsed but no paint has occurred, leaving the iframe's bare bg
    // visible. The iframe's own `contentWindow.requestAnimationFrame`
    // only fires after the iframe completes a frame, so it's the most
    // accurate "first paint" signal we can get same-origin. Falls back
    // to the outer rAF if contentWindow isn't accessible (e.g. cross-
    // origin sandbox).
    const rafSrc = frameRaf(iframeRef.current);
    rafSrc(() => {
      rafSrc(() => {
        /* Re-measure the wrapper / frame area now that the iframe has painted,
           BEFORE clearing the loader. The page is laid out at a fixed 1280px
           width and shrunk to fit purely via `transform: scale(wrapSize.w/1280)`.
           If this first paint happened before the ResizeObserver reported a
           real width, `wrapSize` is still {0,0} and `scale` falls back to 1 —
           the 1280px page renders unscaled and the user sees only its empty
           top-left corner ("blank white page") until a manual refresh remounts
           with a known width. Seeding the real size here makes `scale` correct
           on the very first reveal. (blank-first-load) */
        const wrapEl = frameWrapRef.current;
        if (wrapEl) {
          const r = wrapEl.getBoundingClientRect();
          if (r.width > 0) {
            setWrapSize((prev) => (prev.w === r.width && prev.h === r.height ? prev : { w: r.width, h: r.height }));
          }
        }
        const areaEl = frameAreaRef.current;
        if (areaEl) {
          const r = areaEl.getBoundingClientRect();
          if (r.width > 0) {
            setFrameAreaSize((prev) => (prev.w === r.width && prev.h === r.height ? prev : { w: r.width, h: r.height }));
          }
        }
        setIsUpdating(false);
      });
    });
  }, []);

  /* The page was shown early, while still streaming in; the full preparation
     (bridge, admin-bar passes, nav tracking) still runs once it is parsed. */
  const [awaitingPrepare, setAwaitingPrepare] = React.useState(false);

  const handleIframeLoad = React.useCallback(() => {
    setQuietLoadPending(false);
    setAwaitingPrepare(false);
    watchScroll(iframeRef.current?.contentWindow);
    try {
      const d = iframeRef.current?.contentDocument;
      if (d) {
        if (preparedDocsRef.current.has(d)) return;
        preparedDocsRef.current.add(d);
      }
    } catch { /* cross-origin — fall through to the plain reveal */ }
    revealFrame();
    bridgeOnLoad();
    followerOnLoad();
    // The quiet reload has landed; in-frame navigation from here on is the
    // person's, and gets the loader again.
    quietReloadRef.current = false;
    try {
      const doc = iframeRef.current?.contentDocument;
      if (!doc) return;

      /* Capture the iframe's REAL current location + document title so that
         navigating INSIDE the preview (clicking a link / product / nav item)
         updates the tab name too — not only dropdown selection (kanban #573).
         Same-origin read, guarded; on a cross-origin doc we keep the
         prop-derived label. */
      try {
        const navWin = iframeRef.current?.contentWindow;
        const href = navWin?.location?.href;
        if (href) setLiveNav({ url: href, title: doc.title || '' });
      } catch { /* cross-origin — keep prop-derived label */ }

      /* Measure the page's real document height so the width-fit preview can
         size the iframe to its content (see pageContentH usage). Re-measure a
         couple of times after load to catch late layout (web fonts, images,
         admin-bar removal below all shift the height). */
      const measureContentHeight = () => {
        const d = iframeRef.current?.contentDocument;
        if (!d) return;
        const h = Math.max(
          d.documentElement?.scrollHeight || 0,
          d.body?.scrollHeight || 0,
        );
        if (h > 0) setPageContentH((prev) => (prev === h ? prev : h));
        measureFitWidth();
      };
      measureContentHeight();
      window.setTimeout(measureContentHeight, 350);
      window.setTimeout(measureContentHeight, 900);

      /* WordPress admin-bar suppression for the preview iframe.
       *
       * Three layers, applied on every iframe load AND continuously
       * via a MutationObserver so that an in-iframe front-end menu
       * navigation (which renders a fresh document with the bar
       * back) can't reintroduce the strip:
       *
       *   1. Remove WP's `#admin-bar-inline-css` <style> element.
       *      That style sets `html { margin-top: 32px !important; }`
       *      and an `<= 782px` 46px override. Just hiding `#wpadminbar`
       *      with `display:none` leaves the 32px gap because the
       *      inline rule still wins.
       *   2. Remove the `#wpadminbar` DOM node entirely + drop the
       *      `.admin-bar` class WP adds to <html>/<body>.
       *   3. Inject our own <style> that pins `html { margin-top: 0 }`
       *      and re-hides any late-injected `#wpadminbar` (defense in
       *      depth for theme-injected bars). Also hides scrollbars
       *      (content still scrollable with wheel / touch).
       *
       * The MutationObserver re-runs the prune whenever the doc's
       * <html> children change — covers themes / plugins that insert
       * the bar via JavaScript after DOMContentLoaded. */
      const pruneAdminBar = () => {
        try {
          doc.getElementById('admin-bar-inline-css')?.remove();
          /* Removed on a few timed passes, never from a MutationObserver: an
             observer that mutates the DOM it watches can fight a script that
             re-renders the bar. (The out-of-memory preview crash turned out
             to be a widget's CSS, not this — see the timed passes below.)
             Hiding it with CSS alone left WordPress's reserved 32px showing
             as a white strip above the page. */
          doc.getElementById('wpadminbar')?.remove();
          doc.documentElement.classList.remove('admin-bar', 'wp-toolbar');
          doc.body?.classList.remove('admin-bar');
          // WP often sets `style="margin-top:32px"` inline on <html>;
          // clear that too so the page sits flush at the top edge.
          if (doc.documentElement.style.marginTop) {
            doc.documentElement.style.marginTop = '';
          }
        } catch { /* swallow — fresh-doc race with the observer */ }
      };
      pruneAdminBar();

      hidePreviewChrome(doc);

      /* Stash the observer on the doc so a subsequent load (same
         document path, theoretical edge case) doesn't stack
         observers and leak. Each new iframe load gets a fresh
         document, so the previous observer is GC'd automatically
         with the discarded document. */
      /* No MutationObserver: the !important stylesheet above already hides
         any late-injected bar and pins html's margin, so all that is left is
         a couple of delayed passes for the inline <style>/classes WP adds
         after DOMContentLoaded. A subtree observer that mutates the DOM it
         watches is how the preview froze the whole plugin. */
      window.setTimeout(pruneAdminBar, 400);
      window.setTimeout(pruneAdminBar, 1500);

      /* Re-show the CookingLoader the moment the user navigates inside
         the preview (clicking a nav link, theme menu, Cmd+R inside the
         frame). Without this, the next WP page paints with its admin
         bar visible for a few hundred ms before pruneAdminBar runs on
         the new onLoad — the user sees the WP strip flash. Setting
         isUpdating=true here flips the loader back on; the next onLoad
         runs the prune and then flips it back off. */
      try {
        const win = iframeRef.current?.contentWindow;
        if (win) {
          // Not for a quiet same-page reload: the old frame unloading there
          // is the reload itself, not the person navigating.
          const hideOnUnload = () => { if (!quietReloadRef.current) setIsUpdating(true); };
          win.addEventListener('beforeunload', hideOnUnload);
          win.addEventListener('pagehide', hideOnUnload);
        }
      } catch { /* cross-origin — silent */ }

      if (!doc.querySelector('#ewb-inspector-bridge')) {
        const config = window.wposConfig ?? window.wpchatNext;
        const pluginUrl = config?.pluginUrl || '';
        const script = doc.createElement('script');
        script.id = 'ewb-inspector-bridge';
        // `?v=` busts the browser's HTTP cache on every fresh injection —
        // without it, a plain URL can keep serving a stale cached copy of
        // this script across edits even though the preview iframe itself
        // reloaded (this bit a dev iterating on inspector-bridge.js: the
        // preview kept re-injecting, but the browser silently served the
        // old file instead of refetching it).
        script.src = `${pluginUrl}assets/preview-inspector/inspector-bridge.js?v=${Date.now()}`;
        doc.body.appendChild(script);
      }
    } catch { /* cross-origin — inspector not available */ }
  }, [bridgeOnLoad, followerOnLoad, measureFitWidth, revealFrame, watchScroll]);

  /* "Cooking preview" used to stay up until the iframe's `load` event —
     which waits for EVERY image, font, video and third-party script on the
     page. On a slow host (a local Docker WordPress answers each request in
     6–14s under load) that kept the loader on screen for 30s+ even though
     the page's markup had arrived long before. The page is now revealed as
     soon as its top has rendered — while the rest of the HTML is still
     streaming in, exactly like a normal tab paints a page progressively — and
     prepared once the document is parsed. A big page (180KB of builder
     markup) takes seconds just to arrive; waiting for all of it kept the
     loader up the whole time. `load` still runs handleIframeLoad for anything
     that fires only then, and the prepared-docs guard stops it repeating. */
  React.useEffect(() => {
    /* Also for a quiet same-page refresh: no loader covers it, so the sooner
       the admin bar is pruned the less of it ever paints. */
    if (!isUpdating && !quietLoadPending && !awaitingPrepare) return;
    // Sanity net: a refresh that never lands must not poll forever.
    const giveUp = window.setTimeout(() => {
      setQuietLoadPending(false);
      setAwaitingPrepare(false);
    }, 30000);
    let revealed = false;
    const timer = window.setInterval(() => {
      try {
        const frame = iframeRef.current;
        const doc = frame?.contentDocument;
        const href = frame?.contentWindow?.location?.href;
        if (!doc || !href || href === 'about:blank') return;
        if (preparedDocsRef.current.has(doc)) return; // the page being left
        if (!doc.body || doc.body.childElementCount === 0) return;
        if (doc.readyState === 'loading') {
          // Still streaming: hide the admin bar now, and show the page once
          // enough of it has rendered to be worth looking at.
          hidePreviewChrome(doc);
          if (isUpdating && !revealed && doc.body.scrollHeight >= EARLY_REVEAL_MIN_PX) {
            revealed = true;
            setAwaitingPrepare(true);
            revealFrame();
          }
          return;
        }
        window.clearInterval(timer);
        handleIframeLoad();
      } catch {
        window.clearInterval(timer); // cross-origin: only `load` can tell us
      }
    }, 120);
    return () => {
      window.clearInterval(timer);
      window.clearTimeout(giveUp);
    };
  }, [isUpdating, quietLoadPending, awaitingPrepare, handleIframeLoad, revealFrame]);

  // Resolve the tab label in priority order:
  //   1. sitePages lookup — the most reliable source. When the agent's
  //      tool result returns a page that's set as the WP front page,
  //      `data.title` can come back as the SITE'S title (e.g.
  //      "Site Name – Tagline") instead of the actual page title. The
  //      WP REST `/wp/v2/pages` payload always carries the page's own
  //      title, so prefer that whenever we have a URL match.
  //   2. `title` prop (from pagePreview state / tool result) — used
  //      when sitePages hasn't loaded yet or doesn't have the URL.
  //   3. URL slug fallback — last resort when nothing else is known.
  const tabLabel = React.useMemo(() => {
    // Match on the live (in-iframe navigated) URL first, then the prop URL.
    const match = sitePages.find((p) => p.url === currentUrl)
      ?? sitePages.find((p) => p.url === url);
    if (match?.title) return match.title;
    /* In-iframe navigation to a page NOT in the REST page/post list — e.g. a
       WooCommerce single product (custom post type) — won't match sitePages.
       Fall back to the live <title>, stripped of the trailing " – Site Name"
       suffix WordPress appends, so the tab reads "Beaded Tassel Keychain"
       rather than "Beaded Tassel Keychain – My Store" (kanban #573). */
    if (liveNav?.title) {
      const clean = liveNav.title.split(/\s+[-–—|]\s+/)[0].trim();
      if (clean) return clean;
    }
    if (title) return title;
    try {
      const p = new URL(currentUrl).pathname.replace(/^\/+|\/+$/g, '');
      return p ? p.split('/').pop() || t('preview.page.fallbackPage') : t('preview.page.fallbackHome');
    } catch { return t('preview.page.fallbackPage'); }
  }, [sitePages, currentUrl, url, title, liveNav, t]);

  void standalone;

  return (
    <PreviewMaximizeWrapper
      maximized={maximized}
      onClose={() => setMaximized(false)}
      viewport={viewport}
      onViewportChange={handleViewportChange}
    >
      {/* Header — Figma 4670:493 ("Preview panel"), 50px tall.
          Hidden when maximized: the popup shows only the iframe + cross
          icon per spec. */}
      {!maximized && (
        <PreviewPanelHeader
          title={tabLabel}
          url={currentUrl}
          viewport={viewport}
          onViewportChange={handleViewportChange}
          onReload={handleHeaderReload}
          onMaximize={() => setMaximized((v) => !v)}
          // Community is the workspace owner's: no Share button for a member seat (the dashboard would refuse them).
          onShare={isMemberSeat() ? undefined : () => openCommunityShare({ pageUrl: currentUrl, siteUrl: currentSiteTarget().siteUrl, title: tabLabel })}
          pages={dropdownPages}
          posts={dropdownPosts}
          activePageId={dropdownActiveId}
          onSelectPage={handleSelectPage}
        />
      )}

      {/* Body — iframe area (top) + Tasks section (bottom). */}
      <div className="flex-1 flex flex-col min-h-0">

        {/* IFrame — viewport-specific Figma layout. When maximized, override
          the top/bottom letterbox spacers so the iframe fills the popup. */}
        {(() => {
          const hasTasks = currentTodos.length > 0;
          const baseLayout = (hasTasks ? VIEWPORT_LAYOUT_TASKS : VIEWPORT_LAYOUT_DEFAULT)[viewport];
          const layout = maximized
            ? { ...baseLayout, topRatio: 0, bottomRatio: 0, frameRatio: 1 }
            : baseLayout;
          const isDevice = layout.frameAspect !== null;
          const deviceKey = layout.device ?? null;
          const deviceFrame = deviceKey ? DEVICE_FRAMES[deviceKey] : null;
          const isSvgDevice = !!deviceFrame;
          /* Desktop lays the page out at 1280, or wider when the page itself
             is wider (fitLayoutW) — scale then shrinks the whole page onto the
             panel instead of cutting its right side off. */
          const viewportW = viewport === 'desktop' && !maximized && fitLayoutW
            ? fitLayoutW
            : VIEWPORT_PX[viewport];

          /* SVG-device fitted size — pick the larger axis-bound that still
             keeps the SVG aspect ratio. min() collapses to width-bound
             when the frame area is too narrow, height-bound otherwise.
             Used for both iPhone and iPad — same math, different aspect.
             Maximize popup leaves breathing room around the device per
             Figma 5086:6622: the iPhone is 843 tall in a 1044 popup body
             (807/1044 = 80.7%). Scale the height-bound fit by the same
             factor when maximized so the device doesn't run edge-to-edge. */
          const deviceAspect = deviceFrame
            ? deviceFrame.svgW / deviceFrame.svgH
            : 0;
          const MAXIMIZED_DEVICE_FIT_FACTOR = 0.8;
          const deviceFit = (() => {
            if (!deviceFrame) return { w: 0, h: 0 };
            const aw = frameAreaSize.w;
            const ah = frameAreaSize.h;
            if (aw <= 0 || ah <= 0) return { w: 0, h: 0 };
            const factor = maximized ? MAXIMIZED_DEVICE_FIT_FACTOR : 1;
            const maxW = aw * factor;
            const maxH = ah * factor;
            // Round to whole pixels: a fractional device width rasterizes the
            // bezel SVG at a sub-pixel boundary, which smears its rounded-corner
            // antialiasing into visible grey fringes (worst in the larger
            // maximized popup; the smaller inline preview stays crisp). Integer
            // dimensions keep the corners sharp.
            const w = Math.round(Math.min(maxW, maxH * deviceAspect));
            const h = Math.round(w / deviceAspect);
            return { w, h };
          })();
          const deviceInsetStyle = deviceFrame ? deviceInset(deviceFrame) : null;

          // For plain device variants, wrapSize observes the wrapper itself.
          // For SVG devices, deviceFit (set explicitly on the wrapper) avoids
          // one-frame lag between the area observer firing and the wrapper
          // observer catching up. The iframe sits in only the inner screen
          // rect of the SVG, so derive its measurements from the screen ratio.
          const innerW = deviceFrame
            ? deviceFit.w * (deviceFrame.screenW / deviceFrame.svgW)
            : wrapSize.w;
          const innerH = deviceFrame
            ? deviceFit.h * (deviceFrame.screenH / deviceFrame.svgH)
            : wrapSize.h;
          // Scale the native viewport (e.g. 1280) down to fit the visible inner area
          const scale = innerW > 0 && viewportW > 0 ? innerW / viewportW : 1;
          // Iframe must be tall enough that, after scaling, it covers the inner height
          const iframeHeight = scale > 0 ? innerH / scale : innerH;
          /* Desktop width-fit preview (non-device, not maximized).
             We DELIBERATELY do not size the iframe to the page's full
             content height anymore (kanban #145): an iframe element's CSS
             height IS its layout-viewport height, so sizing it to the whole
             document made `100vh` inside the page resolve to the entire page
             height. A hero with `height:100vh; background-size:cover` then
             grew to the full document height and `cover` blew the background
             image up — the "excessively zoomed-in" hero. The repeated
             post-load height re-measures (see measureContentHeight) inflated
             it further on each pass.
             Instead, render like the fullscreen popup / device frames: keep a
             fixed, screen-sized viewport (iframeHeight) and let the page
             scroll INTERNALLY. `vh` then resolves to a real screen height and
             the hero renders proportionally. The injected CSS already hides
             the iframe scrollbar (see #ewb-hide-adminbar), so there's no
             visible transformed-scrollbar jank. */
          const useScrollWrap = false;
          const naturalH = (useScrollWrap && pageContentH && pageContentH > 0)
            ? pageContentH
            : iframeHeight;
          const scaledH = naturalH * (scale < 1 ? scale : 1);
          // Screen corner radius scales with the fitted wrapper width so the
          // iframe clip stays glued to the SVG's matching rounded corners at
          // any panel width.
          const deviceRadiusPx = deviceFrame && deviceFit.w > 0
            ? (deviceFit.w * deviceFrame.screenRadius) / deviceFrame.svgW
            : (deviceFrame?.screenRadius ?? 0);

          return (
            <div
              className="flex-1 flex flex-col min-h-0"
              style={{
                /* Mobile/tablet viewports letterbox the device frame, so the
                   space above/below/around the frame is visible. Paint it
                   B3.5-DM (var(--surface-canvas)) — matches the SkillsPanel / right-panel
                   surface so the preview reads as part of the same canvas
                   instead of an island of darker var(--bg-panel). Desktop fills the
                   panel edge-to-edge so the color underneath doesn't show,
                   but keep var(--bg-panel) there for the brief moment between the
                   iframe unmount/remount on URL change.
                   When maximized into the full-preview popup (Figma 5086:6622),
                   the popup card already paints its body B5-DM (var(--surface-composer)) —
                   stay transparent so that bg shows through around the
                   device, giving the iPhone/iPad a single uniform popup
                   surface to sit on. */
                backgroundColor: maximized
                  ? 'transparent'
                  : (isDevice ? 'var(--surface-canvas)' : 'var(--bg-panel)'),
              }}
            >
              <div style={{ flex: `${layout.topRatio} 0 0` }} />

              <div
                ref={frameAreaRef}
                className="flex justify-center items-center min-h-0"
                style={{ flex: `${layout.frameRatio} 0 0` }}
              >
                <div
                  ref={frameWrapRef}
                  className="relative"
                  style={{
                    /* SVG device (iPhone/iPad): derive exact fitted dimensions
                       from the observed frame-area size + SVG aspect, so the
                       SVG paints at its true aspect ratio (CSS aspect-ratio
                       is ignored when both width and height resolve to
                       explicit values, which is otherwise our case). */
                    width: isSvgDevice
                      ? deviceFit.w
                      : (isDevice ? layout.frameWidth! : '100%'),
                    maxWidth: '100%',
                    height: isSvgDevice ? deviceFit.h : '100%',
                    maxHeight: '100%',
                    aspectRatio: isDevice && !isSvgDevice ? `${layout.frameAspect}` : undefined,
                    // Bezel: plain-rect device variants paint their bezel via
                    // bg+padding (rounded corner is one solid fill, no AA seam
                    // between border and content). SVG device variants draw
                    // their bezel from the verbatim SVG below, so no padding +
                    // transparent background.
                    padding: isDevice && !isSvgDevice ? 5 : 0,
                    boxSizing: 'border-box',
                    borderRadius: layout.borderRadius,
                    backgroundColor: isSvgDevice ? 'transparent' : (isDevice ? 'var(--surface-canvas)' : 'var(--bg-panel)'),
                  }}
                >
                  {/* Device bezel SVG (iPhone or iPad) — sits behind the
                      iframe clip. Layer ordering relies on DOM order: the
                      SVG is the first child, the iframe clip second (no
                      z-index needed). The SVG includes a placeholder
                      screen fill; the iframe paints over it once mounted,
                      and CookingLoader covers the gap before that. */}
                  {deviceFrame && (
                    <div
                      className="ewb-device-frame absolute inset-0 pointer-events-none"
                      aria-hidden
                      dangerouslySetInnerHTML={{ __html: deviceFrame.svg }}
                    />
                  )}
                  {/* Inner clip — clip-path is more reliable than
                    `overflow:hidden + border-radius` for transformed
                    children (Chromium can leak the iframe's white content
                    past a rounded overflow clip). */}
                  <div
                    className="relative"
                    style={{
                      // SVG device variant: absolute-position the iframe over
                      // the screen rect of the SVG so the bezel surrounds
                      // it exactly. Other variants fill the wrapper inside
                      // the padding-bezel.
                      position: isSvgDevice ? 'absolute' : 'relative',
                      top: isSvgDevice ? deviceInsetStyle!.top : undefined,
                      left: isSvgDevice ? deviceInsetStyle!.left : undefined,
                      right: isSvgDevice ? deviceInsetStyle!.right : undefined,
                      bottom: isSvgDevice ? deviceInsetStyle!.bottom : undefined,
                      width: isSvgDevice ? undefined : '100%',
                      height: isSvgDevice ? undefined : '100%',
                      borderRadius: isSvgDevice
                        ? deviceRadiusPx
                        : (isDevice ? Math.max(0, layout.borderRadius - 5) : 0),
                      clipPath: isSvgDevice
                        ? `inset(0 round ${deviceRadiusPx}px)`
                        : isDevice
                          ? `inset(0 round ${Math.max(0, layout.borderRadius - 5)}px)`
                          : 'none',
                      // Match the CookingLoader bg so the unavoidable tiny
                      // gap between loader unmount and iframe first paint
                      // is visually invisible — same color stays on screen,
                      // user never sees a dark flash before the page renders.
                      backgroundColor: 'var(--surface-canvas)',
                      isolation: 'isolate',
                      // Width-fit desktop: scroll the scaled page vertically;
                      // width already fits exactly so x stays clipped. Other
                      // variants keep the original hard clip.
                      overflow: useScrollWrap ? 'visible' : 'hidden',
                      overflowY: useScrollWrap ? 'auto' : undefined,
                      overflowX: useScrollWrap ? 'hidden' : undefined,
                    }}
                  >
                    {/* Sizing wrapper — for the width-fit desktop case its box
                        equals the SCALED page dimensions so the clip scrolls
                        correctly (transform:scale alone doesn't shrink the
                        layout box). `display:contents` makes it a no-op for the
                        device / maximized variants, keeping their layout and
                        the iframe's element identity unchanged. */}
                    <div style={useScrollWrap ? { width: '100%', height: scaledH, position: 'relative' } : { display: 'contents' }}>
                    <iframe
                      /* Remounted for a real page switch — the loader
                         (triggered by useLayoutEffect on url change) covers
                         the fresh frame's network wait. A refresh of the
                         page already shown keeps this frame and reloads it
                         in place: a fresh frame is blank white until the
                         page paints (see frameKey). */
                      key={frameKey}
                      ref={iframeRef}
                      src={url}
                      title={t('preview.dropdown.pagePreview')}
                      referrerPolicy="no-referrer"
                      /* ph-no-capture: keep the same-origin preview out of
                         PostHog session replay — it is the largest subtree on
                         the page and the customer's site content besides. */
                      className="block ph-no-capture"
                      style={
                        maximized && !isDevice
                          ? {
                            // Fullscreen popup, desktop: let the iframe render
                            // natively at the popup's actual size, no scaling.
                            width: '100%',
                            height: '100%',
                            border: 0,
                            // Default backdrop = white (#fff) so a generated
                            // page with no explicit background color renders
                            // white, not the dark panel shade (issue #131).
                            backgroundColor: '#ffffff',
                          }
                          : useScrollWrap
                            ? {
                              // Width-fit desktop: absolutely positioned inside
                              // the scaled sizing wrapper, sized to the page's
                              // real content height and scaled to fit the panel
                              // width. The wrapper's box carries the scaled
                              // dimensions so the clip scrolls the page correctly.
                              position: 'absolute',
                              top: 0,
                              left: 0,
                              width: viewportW,
                              height: naturalH,
                              border: 0,
                              // White default backdrop for pages with no
                              // explicit background color (issue #131).
                              backgroundColor: '#ffffff',
                              transform: scale < 1 ? `scale(${scale})` : undefined,
                              transformOrigin: 'top left',
                            }
                            : {
                              width: viewportW,
                              height: iframeHeight || '100%',
                              border: 0,
                              // Default backdrop = white (#fff) so a generated
                              // page with no explicit background color renders
                              // white instead of the dark panel shade (issue
                              // #131). The CookingLoader still covers the load,
                              // so this only shows once the page is on screen.
                              backgroundColor: '#ffffff',
                              // Round the iframe element itself so its square
                              // corners cannot poke past the SVG bezel's rounded
                              // screen (the wrapper clip-path leaks for iframes
                              // in Chromium). The iframe box is at viewportW and
                              // transform-scaled by `scale`, so divide the target
                              // screen radius by `scale` to land at deviceRadiusPx
                              // visually.
                              borderRadius: isSvgDevice
                                ? (scale < 1 ? deviceRadiusPx / scale : deviceRadiusPx)
                                : undefined,
                              transform: scale < 1 ? `scale(${scale})` : undefined,
                              transformOrigin: 'top left',
                            }
                      }
                      sandbox="allow-same-origin allow-scripts allow-forms"
                      onLoad={handleIframeLoad}
                    />
                    </div>
                  </div>
                  {/* Keep the loader up until we have a real measured width
                      (innerW > 0). Revealing the iframe while innerW is 0 would
                      paint the 1280px page at its scale=1 fallback — the
                      "blank white top-left crop" first-load bug. Once the
                      ResizeObserver (or the on-load re-measure above) reports a
                      width, scale is correct and the page reveals properly. */}
                  {(isUpdating || innerW <= 0) && (
                    <CookingLoader
                      className="absolute"
                      style={{
                        // Plain device + desktop variants: cover the whole
                        // wrapper. SVG device variants: cover only the
                        // screen rect so the bezel SVG stays visible
                        // underneath while the page loads.
                        top: isSvgDevice ? deviceInsetStyle!.top : 0,
                        left: isSvgDevice ? deviceInsetStyle!.left : 0,
                        right: isSvgDevice ? deviceInsetStyle!.right : 0,
                        bottom: isSvgDevice ? deviceInsetStyle!.bottom : 0,
                        borderRadius: isSvgDevice ? deviceRadiusPx : layout.borderRadius,
                      }}
                    />
                  )}
                </div>
              </div>

              <div style={{ flex: `${layout.bottomRatio} 0 0` }} />
            </div>
          );
        })()}

        {/* On-element ask: opens next to the element the inspector selected.
            Suspended with the inspector while the maximized popup is open. */}

        {/* Tasks panel was moved up to RightPanel so it renders once for
            every tab. Was duplicating with the panel-level Tasks region
            when both were live. */}

        {inspectorMode && !maximized && <ElementAskPopover iframeRef={iframeRef} surface="page-preview" />}
      </div>
    </PreviewMaximizeWrapper>
  );
}

/* Compact relative-time formatter for the dropdown's "last modified" cell.
   Mirrors the Figma mock ("39m ago"). */
function relativeTime(ts: number): string {
  const diff = Math.max(0, Date.now() - ts);
  const m = Math.floor(diff / 60000);
  if (m < 1) return translate('preview.time.justNow');
  if (m < 60) return translate('preview.time.minutesAgo', { n: m });
  const h = Math.floor(m / 60);
  if (h < 24) return translate('preview.time.hoursAgo', { n: h });
  const d = Math.floor(h / 24);
  if (d < 7) return translate('preview.time.daysAgo', { n: d });
  const w = Math.floor(d / 7);
  if (w < 4) return translate('preview.time.weeksAgo', { n: w });
  const mo = Math.floor(d / 30);
  if (mo < 12) return translate('preview.time.monthsAgo', { n: mo });
  return translate('preview.time.yearsAgo', { n: Math.floor(d / 365) });
}
