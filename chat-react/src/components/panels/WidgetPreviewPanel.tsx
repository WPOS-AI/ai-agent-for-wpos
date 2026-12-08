import * as React from 'react';
import { useChat } from '../../context/ChatContext';
import { ElementAskPopover } from './ElementAskPopover';
import { usePreview } from '../../context/PreviewContext';
import { useLayout } from '../../context/LayoutContext';
import { usePreviewBridge } from '../../hooks/usePreviewBridge';
import { InspectorOverlay } from './InspectorOverlay';
import { InlineTaskCard } from '../chat/InlineTaskCard';
import { useTodosWithSubSteps } from '../../hooks/useTodosWithSubSteps';
import { PreviewPanelHeader, type PreviewViewport } from './PreviewPanelHeader';
import { PreviewMaximizeWrapper } from './PreviewMaximizeWrapper';
import { CookingLoader } from './CookingLoader';
import type { PreviewPage } from './PreviewUrlDropdown';
import { useSitePages } from '../../hooks/useSitePages';
import { useSiteWidgets } from '../../hooks/useSiteWidgets';
import { useT } from '../../i18n/react';
import { t as translate } from '../../i18n';
import { frameRaf } from '../../utils/frameRaf';

type Viewport = PreviewViewport;

const VIEWPORT_PX: Record<Viewport, number> = {
  mobile: 375,
  tablet: 768,
  desktop: 1280,
};

type ViewportLayout = {
  topRatio: number;
  frameRatio: number;
  bottomRatio: number;
  frameWidth: number | null;
  frameAspect: number | null;
  border: string;
  borderRadius: number;
};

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
    frameWidth: 326,
    frameAspect: 326 / 709,
    border: '5px solid var(--border-composer)',
    borderRadius: 20,
  },
  tablet: {
    topRatio: 103,
    frameRatio: 709,
    bottomRatio: 103,
    frameWidth: 500,
    frameAspect: 500 / 709,
    border: '5px solid var(--border-composer)',
    borderRadius: 20,
  },
};

/* Default layout — no tasks: desktop iframe fills the panel edge-to-edge
   instead of being letterboxed with 218/217 spacers. Mobile/tablet keep
   the device-frame letterbox so the phone/tablet shells stay centered. */
const VIEWPORT_LAYOUT_DEFAULT: Record<Viewport, ViewportLayout> = {
  desktop: VIEWPORT_LAYOUT_TASKS.desktop,
  mobile: VIEWPORT_LAYOUT_TASKS.mobile,
  tablet: VIEWPORT_LAYOUT_TASKS.tablet,
};

export function WidgetPreviewPanel() {
  const { widgetPreview, messages, setWidgetPreview, setPagePreview, isRunActive } = useChat();
  const { currentTodos, subStepsByTodo } = useTodosWithSubSteps(messages, isRunActive);
  const { pages: sitePages } = useSitePages();
  const { widgets: siteWidgets } = useSiteWidgets();
  const { t } = useT();

  /* Pages + Blog Posts dropdown lists — live WP REST data (same hook as
     PagePreviewPanel), split by `type` so posts get their own tab. */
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
  const dropdownPosts = React.useMemo<PreviewPage[]>(
    () => sitePages.filter((p) => p.type === 'post').map(toPreviewPage),
    [sitePages, toPreviewPage],
  );
  // Tasks-panel collapse is persisted in LayoutContext so the user's
  // choice survives tab switches.
  const { inspectorMode } = usePreview();
  // Inspect mode switches itself off when the last preview goes away (shared
  // rule in usePreviewBridge), so a component to page swap keeps it on.
  const {
    setActiveRightPanel,
    setRightPanelOpen,
    tasksCollapsed,
    setTasksCollapsed,
  } = useLayout();

  /* Preview-picker selection. Components (`widget:<id>`) swap the current
     widget render in place; page rows hand off to the page preview. Keeps the
     dropdown fully functional from the widget panel too, not just the page one. */
  const handleSelectPage = React.useCallback((id: string) => {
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
      return;
    }
    const target = sitePages.find((p) => p.url === id);
    if (!target) return;
    setPagePreview((prev) => ({
      url: target.url,
      pageId: target.id,
      title: target.title,
      component: null,
      reloadKey: (prev?.reloadKey ?? 0) + 1,
    }));
    setActiveRightPanel('page-preview');
  }, [siteWidgets, sitePages, setWidgetPreview, setPagePreview, setActiveRightPanel]);
  const iframeRef = React.useRef<HTMLIFrameElement>(null);
  const frameWrapRef = React.useRef<HTMLDivElement>(null);
  const [viewport, setViewport] = React.useState<Viewport>('desktop');
  const [isUpdating, setIsUpdating] = React.useState(true);
  const [wrapSize, setWrapSize] = React.useState({ w: 0, h: 0 });
  const [manualReloadKey, setManualReloadKey] = React.useState(0);
  const [maximized, setMaximized] = React.useState(false);
  /* Suspend the inspector while the popup is open — clicks inside the
     full-preview popup should not pick elements; only clicks on the
     in-panel preview do. */
  const { handleIframeLoad: bridgeOnLoad } = usePreviewBridge(iframeRef, {
    suspendInspector: maximized,
  });

  const previewUrl = widgetPreview?.previewUrl ?? '';
  const iframeKey = `${previewUrl}-${manualReloadKey}`;

  /* ISS-1189 — same rule as PagePreviewPanel: no curtain while the agent
     works. The completion refresh bumps previewUrl, so the loader covers it
     only until the widget has loaded — no fixed-length reveal on top. */

  // useLayoutEffect (NOT useEffect) — commits the loader to the DOM
  // before the browser's next paint. The loader stays up until the
  // iframe `onLoad` handler clears it after actual paint (see
  // handleIframeLoad). 30s force-clear is a sanity net for broken
  // loads (network error, cross-origin sandboxes that swallow `load`)
  // — real slow page loads stay covered while the iframe is working.
  React.useLayoutEffect(() => {
    if (!previewUrl) return;
    setIsUpdating(true);
    const timer = window.setTimeout(() => setIsUpdating(false), 30000);
    return () => window.clearTimeout(timer);
  }, [iframeKey, previewUrl]);

  // Observe the visible frame wrapper so we can scale iframe's native viewport down into it.
  React.useEffect(() => {
    const el = frameWrapRef.current;
    if (!el) return;
    const ro = new ResizeObserver((entries) => {
      const rect = entries[0]?.contentRect;
      if (rect) setWrapSize({ w: rect.width, h: rect.height });
    });
    ro.observe(el);
    const rect = el.getBoundingClientRect();
    setWrapSize({ w: rect.width, h: rect.height });
    return () => ro.disconnect();
  }, [viewport, previewUrl]);

  /* The widget render page paints its empty space dark (#171717, kanban
     #147), which is right for the dark theme and wrong for light: black bands
     above and below a component in a light Command Center. The document is
     same-origin, so the parent restates the body background to the CC canvas
     colour after each load and again whenever the theme flips. */
  const applyPreviewBackground = React.useCallback(() => {
    try {
      const doc = iframeRef.current?.contentDocument;
      if (!doc?.body) return;
      const canvas = getComputedStyle(document.documentElement).getPropertyValue('--surface-canvas').trim();
      if (canvas) doc.body.style.background = canvas;
    } catch { /* cross-origin — leave the page's own background */ }
  }, []);
  React.useEffect(() => {
    const mo = new MutationObserver(applyPreviewBackground);
    mo.observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });
    return () => mo.disconnect();
  }, [applyPreviewBackground]);

  /* Opened mid-task, the widget may not be saved yet, so the render URL answers
     404 / an error document. Keep the loader up and retry a few times rather
     than painting the error; after the cap, show whatever is there. */
  const notFoundRetriesRef = React.useRef(0);
  React.useEffect(() => { notFoundRetriesRef.current = 0; }, [previewUrl]);

  const handleIframeLoad = React.useCallback(() => {
    try {
      const d = iframeRef.current?.contentDocument;
      const missing = !!d && (d.body?.classList.contains('error404') || /page not found|not found/i.test(d.title || ''));
      if (missing && notFoundRetriesRef.current < 8) {
        notFoundRetriesRef.current += 1;
        window.setTimeout(() => setManualReloadKey((k) => k + 1), 2000);
        return;
      }
    } catch { /* cross-origin — can't inspect */ }
    applyPreviewBackground();
    // Wait until the iframe ITSELF has painted before unmounting the
    // loader. The iframe's own `contentWindow.requestAnimationFrame` only
    // fires after the iframe completes a paint frame, so it's the most
    // accurate "first paint" signal we can get same-origin. Falls back
    // to the outer rAF if contentWindow isn't accessible (cross-origin
    // sandboxes etc).
    const rafSrc = frameRaf(iframeRef.current);
    rafSrc(() => {
      rafSrc(() => {
        setIsUpdating(false);
      });
    });
    bridgeOnLoad();
    try {
      const doc = iframeRef.current?.contentDocument;
      if (!doc) return;

      /* Full WP admin-bar suppression — mirrors PagePreviewPanel:
           1. Delete `#admin-bar-inline-css` (the `html{margin-top:32px}`
              inline-stylesheet that beats normal CSS via `!important`).
           2. Remove `#wpadminbar` + drop `.admin-bar` / `.wp-toolbar`
              classes + clear any inline marginTop on <html>.
           3. Inject defensive CSS in case a plugin/theme re-injects.
         A MutationObserver re-runs the prune on later DOM mutations
         so a late JS-injected bar can't reappear. */
      const pruneAdminBar = () => {
        try {
          doc.getElementById('admin-bar-inline-css')?.remove();
          doc.getElementById('wpadminbar')?.remove();
          doc.documentElement.classList.remove('admin-bar', 'wp-toolbar');
          doc.body?.classList.remove('admin-bar');
          if (doc.documentElement.style.marginTop) {
            doc.documentElement.style.marginTop = '';
          }
        } catch { /* fresh-doc race — swallow */ }
      };
      pruneAdminBar();

      if (!doc.querySelector('#ewb-hide-adminbar')) {
        const style = doc.createElement('style');
        style.id = 'ewb-hide-adminbar';
        style.textContent = `
          #wpadminbar { display: none !important; }
          html { margin-top: 0 !important; padding-top: 0 !important; }
          html.admin-bar, body.admin-bar { margin-top: 0 !important; padding-top: 0 !important; }
          html[style*="margin-top"] { margin-top: 0 !important; }
          html, body { scrollbar-width: none !important; -ms-overflow-style: none !important; }
          html::-webkit-scrollbar, body::-webkit-scrollbar,
          *::-webkit-scrollbar { width: 0 !important; height: 0 !important; display: none !important; }
        `;
        (doc.head || doc.documentElement).appendChild(style);
      }

      const docTyped = doc as Document & { __ewbAdminBarObs?: MutationObserver };
      if (!docTyped.__ewbAdminBarObs) {
        const obs = new MutationObserver(() => pruneAdminBar());
        obs.observe(doc.documentElement, { childList: true, subtree: true });
        docTyped.__ewbAdminBarObs = obs;
      }

      /* Re-show the loader on in-iframe navigation so the next WP page
         doesn't flash its admin bar before pruneAdminBar can run on
         the new onLoad. */
      try {
        const win = iframeRef.current?.contentWindow;
        if (win) {
          const hideOnUnload = () => setIsUpdating(true);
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
        // see PagePreviewPanel's matching injection for why this matters.
        script.src = `${pluginUrl}assets/preview-inspector/inspector-bridge.js?v=${Date.now()}`;
        doc.body.appendChild(script);
      }
    } catch { /* cross-origin — inspector not available */ }
  }, [bridgeOnLoad, applyPreviewBackground]);

  const triggerReload = () => setManualReloadKey((k) => k + 1);

  const handleClose = () => {
    setActiveRightPanel('activity');
    setRightPanelOpen(false);
  };

  if (!widgetPreview) {
    return (
      <div className="flex flex-col items-center justify-center h-full text-[var(--text-dim)] text-[13px] px-6 text-center">
        <p>{t('preview.widget.empty')}</p>
        <p className="mt-1 text-[11px]">{t('preview.widget.emptyHint')}</p>
      </div>
    );
  }

  const tabLabel =
    widgetPreview.widgetName ||
    widgetPreview.widgetTitle ||
    t('preview.widget.fallbackName', { id: widgetPreview.widgetId });

  const handleViewportChange = (vp: Viewport) => {
    setViewport(vp);
    if (vp === 'mobile' || vp === 'tablet') setTasksCollapsed(true);
  };

  return (
    <PreviewMaximizeWrapper maximized={maximized} onClose={() => setMaximized(false)}>
      {/* Header — Figma 4670:493 ("Preview panel"), 50px tall.
          Hidden when maximized: the popup shows only the iframe + cross
          icon per spec. */}
      {!maximized && (
        <PreviewPanelHeader
          title={tabLabel}
          url={previewUrl}
          viewport={viewport}
          onViewportChange={handleViewportChange}
          onReload={triggerReload}
          onMaximize={() => setMaximized((v) => !v)}
          pages={dropdownPages}
          posts={dropdownPosts}
          onSelectPage={handleSelectPage}
          /* Tell the dropdown the active item is THIS component so it opens on
             the Components tab (not Pages) — no manual tab switch needed. */
          activePageId={widgetPreview ? `widget:${widgetPreview.widgetId}` : undefined}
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
        const viewportW = VIEWPORT_PX[viewport];

        // wrapSize is the content-box; under our global `box-sizing:
        // border-box` the border is already excluded. Don't subtract it again.
        const innerW = wrapSize.w;
        const innerH = wrapSize.h;
        const scale = innerW > 0 && viewportW > 0 ? innerW / viewportW : 1;
        const iframeHeight = scale > 0 ? innerH / scale : innerH;

        return (
          <div
            className="flex-1 flex flex-col min-h-0"
            style={{
              /* Mobile/tablet viewports letterbox the device frame, so the
                 space around the frame is visible. Paint it B3.5-DM
                 (var(--surface-canvas)) — matches the SkillsPanel / right-panel surface
                 so the preview reads as part of the same canvas. Desktop
                 fills edge-to-edge so the underlying color rarely shows;
                 keep the original B1_5-DM token there. */
              backgroundColor: isDevice ? 'var(--surface-canvas)' : 'var(--bg-panel)',
            }}
          >
            <div style={{ flex: `${layout.topRatio} 0 0` }} />

            <div
              className="flex justify-center items-center min-h-0"
              style={{ flex: `${layout.frameRatio} 0 0` }}
            >
              <div
                ref={frameWrapRef}
                className="relative"
                style={{
                  width: isDevice ? layout.frameWidth! : '100%',
                  maxWidth: '100%',
                  height: '100%',
                  maxHeight: '100%',
                  aspectRatio: isDevice ? `${layout.frameAspect}` : undefined,
                  padding: isDevice ? 5 : 0,
                  boxSizing: 'border-box',
                  borderRadius: layout.borderRadius,
                  backgroundColor: isDevice ? 'var(--surface-canvas)' : 'var(--bg-panel)',
                }}
              >
                {/* Inner clip — see PagePreviewPanel for the rationale. */}
                <div
                  className="relative w-full h-full"
                  style={{
                    borderRadius: isDevice ? Math.max(0, layout.borderRadius - 5) : 0,
                    clipPath: isDevice
                      ? `inset(0 round ${Math.max(0, layout.borderRadius - 5)}px)`
                      : 'none',
                    // Match the CookingLoader bg so the tiny gap between
                    // loader unmount and iframe first paint is visually
                    // invisible — no dark flash before the page renders.
                    backgroundColor: 'var(--surface-canvas)',
                    isolation: 'isolate',
                    overflow: 'hidden',
                  }}
                >
                  <iframe
                    key={iframeKey}
                    ref={iframeRef}
                    src={previewUrl}
                    title={t('preview.iframeTitle', { name: widgetPreview.widgetName || t('preview.widget.label') })}
                    className="block"
                    style={
                      maximized && !isDevice
                        ? {
                            // Fullscreen popup, desktop: let the iframe render
                            // natively at the popup's actual size, no scaling.
                            width: '100%',
                            height: '100%',
                            border: 0,
                            backgroundColor: 'var(--bg-panel)',
                          }
                        : {
                            width: viewportW,
                            height: iframeHeight || '100%',
                            border: 0,
                            // Match the CookingLoader bg (and inner clip)
                            // so the iframe's own element bg never paints
                            // a different shade in the tiny gap between
                            // loader unmount and first paint.
                            backgroundColor: 'var(--surface-canvas)',
                            transform: scale < 1 ? `scale(${scale})` : undefined,
                            transformOrigin: 'top left',
                          }
                    }
                    sandbox="allow-same-origin allow-scripts allow-forms"
                    onLoad={handleIframeLoad}
                  />
                </div>
                {/* Loader stays mounted and fades out so it overlaps the
                    iframe's first paint — prevents a flash of the iframe's
                    var(--bg-panel) bg between loader and rendered page. */}
                <CookingLoader
                  className="absolute inset-0"
                  style={{
                    borderRadius: layout.borderRadius,
                    opacity: isUpdating ? 1 : 0,
                    transition: 'opacity 300ms ease',
                    pointerEvents: isUpdating ? 'auto' : 'none',
                  }}
                />
              </div>
            </div>

            <div style={{ flex: `${layout.bottomRatio} 0 0` }} />
          </div>
        );
      })()}

      {inspectorMode && <InspectorOverlay />}

      {/* Ali Sher's on-element ask card, driven by this branch's
          multi-selector: it anchors on the newest pick and sends a
          reference block for every selected element. */}
      {inspectorMode && !maximized && <ElementAskPopover iframeRef={iframeRef} surface="widget-preview" />}

      {/* The on-element ask card, same as the page preview: a selected
          element opens the card next to it inside this iframe's visible box.
          The composer chip flow is gone for both surfaces (Ali, 27 Aug 2026). */}

      {/* Tasks panel moved up to RightPanel — was duplicating with the
          panel-level Tasks region. */}

      </div>
    </PreviewMaximizeWrapper>
  );
}

function relativeTime(ts: number): string {
  const diff = Math.max(0, Date.now() - ts);
  const m = Math.floor(diff / 60000);
  if (m < 1)    return translate('preview.time.justNow');
  if (m < 60)   return translate('preview.time.minutesAgo', { n: m });
  const h = Math.floor(m / 60);
  if (h < 24)   return translate('preview.time.hoursAgo', { n: h });
  const d = Math.floor(h / 24);
  if (d < 7)    return translate('preview.time.daysAgo', { n: d });
  const w = Math.floor(d / 7);
  if (w < 4)    return translate('preview.time.weeksAgo', { n: w });
  const mo = Math.floor(d / 30);
  if (mo < 12)  return translate('preview.time.monthsAgo', { n: mo });
  return translate('preview.time.yearsAgo', { n: Math.floor(d / 365) });
}

