import * as React from 'react';
import { useChat } from '../../context/ChatContext';
import { useLayout } from '../../context/LayoutContext';
import { useTodosWithSubSteps } from '../../hooks/useTodosWithSubSteps';
import { useSitePages } from '../../hooks/useSitePages';
import { useSiteWidgets } from '../../hooks/useSiteWidgets';
import { InlineTaskCard } from '../chat/InlineTaskCard';
import { CookingLoader } from './CookingLoader';
import { PreviewPanelHeader, type PreviewViewport } from './PreviewPanelHeader';
import type { PreviewPage } from './PreviewUrlDropdown';
import { isComponentId } from '../../utils/previewRegionIsolation';
import { lastPreviewUrl } from '../../utils/previewLiveUrl';
import { useT } from '../../i18n/react';
import { t as translate } from '../../i18n';

/**
 * Preview-tab fallback shown when no `pagePreview` / `widgetPreview` /
 * `browserPreview` source is set yet. Mirrors `PagePreviewPanel`'s split
 * layout (iframe area on top, tasks section below at 47.65%) so the panel
 * doesn't visually jump when a real preview lands.
 *
 * ISS-1189 — this panel never reports agent activity. It only answers "what
 * should the user be looking at when nothing is open?", in order:
 *   1. still fetching the site's pages   → CookingLoader
 *   2. a page exists (on a fresh WP install that's the WordPress sample page,
 *      the only page there)              → auto-select it
 *   3. only posts exist                  → auto-select the newest post
 *   4. the fetch failed                  → "Couldn't load this site's pages"
 *   5. nothing at all                    → "No page found" empty state
 *
 * 4 and 5 are separate on purpose. useSitePages swallows a failed request into
 * an empty list, so a site whose REST API is unreachable used to be told "No
 * page found — No posts found on this site either", which is a claim about
 * their content and was not true (review, Atif).
 */
function EmptyState({ title, detail }: { title: string; detail: string }) {
  return (
    <div
      className="flex-1 min-h-0 flex flex-col items-center justify-center px-6"
      style={{ backgroundColor: 'var(--surface-canvas)' }}
    >
      <span
        aria-hidden
        style={{
          width: 56,
          height: 56,
          borderRadius: 12,
          backgroundColor: 'var(--bg-elevated)',
          border: '1px solid var(--border-composer)',
          display: 'inline-flex',
          alignItems: 'center',
          justifyContent: 'center',
          color: '#6C8DA8',
          marginBottom: 18,
        }}
      >
        <svg width="28" height="28" viewBox="0 0 20 20" fill="none">
          <path
            d="M6.66626 17.5H13.3329M9.99959 14.1667V17.5M5.66626 14.1667H14.3329C15.7331 14.1667 16.4331 14.1667 16.9679 13.8942C17.4383 13.6545 17.8208 13.272 18.0605 12.8016C18.3329 12.2669 18.3329 11.5668 18.3329 10.1667V6.5C18.3329 5.09987 18.3329 4.3998 18.0605 3.86502C17.8208 3.39462 17.4383 3.01217 16.9679 2.77249C16.4331 2.5 15.7331 2.5 14.3329 2.5H5.66626C4.26613 2.5 3.56607 2.5 3.03129 2.77249C2.56088 3.01217 2.17843 3.39462 1.93874 3.86502C1.66626 4.3998 1.66626 5.09987 1.66626 6.5V10.1667C1.66626 11.5668 1.66626 12.2669 1.93874 12.8016C2.17843 13.272 2.56088 13.6545 3.03129 13.8942C3.56607 14.1667 4.26613 14.1667 5.66626 14.1667Z"
            stroke="currentColor"
            strokeWidth="1.3"
            strokeLinecap="round"
            strokeLinejoin="round"
          />
        </svg>
      </span>
      <p
        style={{
          fontFamily: 'Geist, Inter Tight, ui-sans-serif, system-ui',
          fontWeight: 500,
          fontSize: 15,
          lineHeight: '20px',
          color: 'var(--text-muted)',
          margin: 0,
          textAlign: 'center',
        }}
      >
        {title}
      </p>
      <p
        style={{
          fontFamily: 'Geist, Inter Tight, ui-sans-serif, system-ui',
          fontWeight: 400,
          fontSize: 12,
          lineHeight: '16px',
          color: '#797979',
          margin: '6px 0 0',
          textAlign: 'center',
        }}
      >
        {detail}
      </p>
    </div>
  );
}

export function PreviewPendingPanel() {
  const { messages, setPagePreview, setWidgetPreview, isRunActive, currentConversation, isLoadingMessages } = useChat();
  /* tasksCollapsed lives in LayoutContext so it survives tab switches
     (this panel unmounts when the user navigates away). */
  const { setActiveRightPanel, tasksCollapsed, setTasksCollapsed } = useLayout();
  const { currentTodos, subStepsByTodo } = useTodosWithSubSteps(messages, isRunActive);
  const { pages: sitePages, loading: pagesLoading, error: pagesError } = useSitePages();
  const { widgets: siteWidgets } = useSiteWidgets();
  const [viewport, setViewport] = React.useState<PreviewViewport>('desktop');
  const { t } = useT();

  /* Mirror PagePreviewPanel's dropdown wiring so the user can pick a page
     even when there's no preview loaded yet — clicking a row sets the
     pagePreview in chat context, which then routes the right panel to
     PagePreviewPanel and starts the iframe load. */
  const dropdownPages = React.useMemo<PreviewPage[]>(() => {
    return sitePages.map((p) => ({
      id: p.url,
      title: p.title,
      lastModified: p.modified ? relativeTimeShort(p.modified) : undefined,
      published: p.status === 'publish',
    }));
  }, [sitePages]);

  const handleSelectPage = React.useCallback(
    (id: string) => {
      /* Two-step swap, both fired in the same handler so React batches
         them into one render:
           1. Set the pagePreview source → so PagePreviewPanel has a URL
              to load when it mounts.
           2. Flip activeRightPanel to 'page-preview' → so the right-panel
              body switches from this empty-state PreviewPendingPanel to
              PagePreviewPanel immediately (the bug before was that only
              step 1 fired; the body stayed on PreviewPendingPanel until
              the user clicked the Preview tab again to re-route). */
      /* Components are EWB widgets (`widget:<id>`) — switch the right pane to
         that widget's render via the shared `ewb_chat_widget_preview` endpoint,
         same as PagePreviewPanel's picker. */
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
      if (isComponentId(id)) {
        /* Legacy tpl:/block: components have no page URL — load the home page
           and carry a `component` marker; PagePreviewPanel isolates the region
           on load. */
        const cfg = window.wposConfig ?? window.wpchatNext;
        const homeUrl = (cfg?.siteUrl || '').replace(/\/$/, '');
        if (!homeUrl) return;
        setPagePreview((prev) => ({
          url: homeUrl,
          component: { id },
          reloadKey: (prev?.reloadKey ?? 0) + 1,
        }));
        setActiveRightPanel('page-preview');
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
    },
    [sitePages, setPagePreview, setActiveRightPanel, siteWidgets, setWidgetPreview],
  );

  /* Fallback page to show when the panel has no preview source (ISS-1189).
     `sitePages` is sorted by `modified` DESC inside useSitePages, so the first
     entry is the freshest. Pages win over posts: on a stock WordPress install
     the only page is the sample page, which is exactly what should show. */
  const fallbackPage = React.useMemo(
    () => sitePages.find((p) => p.type === 'page') ?? sitePages[0],
    [sitePages],
  );

  /* Auto-select it once per mount (`autoSelectedRef` prevents a re-fire after
     the user explicitly closes/clears the preview while this panel is still
     alive). Runs whether or not the agent is busy: nothing is open here, so
     there is no preview to disturb, and a real page beats a spinner. A page
     the run itself creates never lands here — ChatContext parks it and reveals
     it at completion, so the user isn't shown an empty shell mid-build. */
  const autoSelectedRef = React.useRef(false);
  /* Head start: the page this site's preview showed last time starts loading
     right away, instead of after the page-list request decides what to show
     (a waterfall that added a full REST round trip to "Cooking preview"). */
  React.useEffect(() => {
    if (autoSelectedRef.current || isLoadingMessages) return;
    const last = lastPreviewUrl(currentConversation?.id);
    if (!last) return;
    autoSelectedRef.current = true;
    setPagePreview((prev) => ({ url: last, component: null, reloadKey: (prev?.reloadKey ?? 0) + 1 }));
    setActiveRightPanel('page-preview');
  }, [setPagePreview, setActiveRightPanel, currentConversation?.id, isLoadingMessages]);
  React.useEffect(() => {
    if (autoSelectedRef.current || isLoadingMessages) return;
    if (!fallbackPage) return;
    autoSelectedRef.current = true;
    handleSelectPage(fallbackPage.url);
  }, [fallbackPage, handleSelectPage, isLoadingMessages]);

  return (
    <div className="flex flex-col h-full" style={{ backgroundColor: 'var(--surface-canvas)' }}>
      <PreviewPanelHeader
        title={t('preview.title')}
        url=""
        viewport={viewport}
        onViewportChange={setViewport}
        onReload={() => { }}
        onMaximize={() => { }}
        pages={dropdownPages}
        activePageId={undefined}
        onSelectPage={handleSelectPage}
      />
      <div className="flex-1 flex flex-col min-h-0">
        {/* Loader ONLY while the page list is still being fetched — never as an
            "agent is working" signal (ISS-1189). Once the list lands we either
            auto-select a page above (this panel is replaced by the real
            preview) or, on a site with no pages and no posts, say so plainly. */}
        {pagesLoading || fallbackPage ? (
          <CookingLoader className="flex-1 min-h-0" />
        ) : pagesError ? (
          <EmptyState
            title={t('preview.pending.loadFailed')}
            detail={t('preview.pending.loadFailedDetail')}
          />
        ) : (
          <EmptyState
            title={t('preview.pending.noPage')}
            detail={t('preview.pending.noPosts')}
          />
        )}

        {/* Tasks panel moved up to RightPanel — was duplicating with the
            panel-level Tasks region. */}
      </div>
    </div>
  );
}

/* Compact relative-time formatter (matches the one in PagePreviewPanel —
 * intentionally local so PreviewPendingPanel doesn't have to import a util
 * just for the dropdown's "last modified" cell). */
function relativeTimeShort(ts: number): string {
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
