import { OPEN_RECEPTIONIST_EVENT } from './constants/receptionist';
import { receptionistApi } from './services/receptionistApi';
import { useCallback, useEffect, useRef, useState } from 'react';
import { LayoutProvider, useLayout } from './context/LayoutContext';
import { ChatProvider } from './context/ChatContext';
import { PreviewProvider } from './context/PreviewContext';
import { BugRecorderProvider } from './context/BugRecorderContext';
import { ChatArea } from './components/ChatArea';
import { ConversationsPanel } from './components/ConversationsPanel';
import { RightPanel } from './components/RightPanel';
import { RightPanelToggleChip } from './components/RightPanelToggleChip';
import { PermissionModal } from './components/modals/PermissionModal';
import { ReportBugModal, RecordingOverlay } from './components/modals/ReportBugModal';
import { CreditsExhaustedModal } from './components/modals/CreditsExhaustedModal';
import { ConnectionStatusModal } from './components/modals/ConnectionStatusModal';
import { ConnectScreen } from './components/ConnectScreen';
import { useChat } from './context/ChatContext';
import { useTheme } from './hooks/useTheme';
import { isHandoffLocked } from './utils/handoff';
import {
  hiddenPanelKeys,
  isPanelAvailable,
  allPanelsHidden,
  stopPanelPreview,
} from './constants/panelCapabilities';
import { usePanelPreview } from './hooks/usePanelPreview';
import { warmConnectorCaches } from './services/connectorWarmup';
import { peekCanViewConnectors, peekCanViewHosting } from './hooks/useMemberPermissions';
import { preloadSitePages } from './hooks/useSitePages';
import { preloadSiteWidgets } from './hooks/useSiteWidgets';
import { preloadSiteSnippets } from './hooks/useSiteSnippets';
import { preloadSiteComponents } from './hooks/useSiteComponents';
import { preloadSiteMedia } from './hooks/useSiteMedia';
import { preloadWorkspaceFiles } from './hooks/useWorkspaceFiles';
import './types';
import { OPEN_REFERRALS_EVENT } from './hooks/useOpenReferrals';
import { getDirection, inlineStartPercent } from './utils/direction';
import { useAppDirection } from './hooks/useAppDirection';
import { useT } from './i18n/react';

export default function App() {
  // Re-render the tree when Settings → Language switches the direction live,
  // so values computed in JS (switch knobs, splitter maths) follow it.
  useAppDirection();
  // Check if license activation is needed before initializing chat providers
  const config = window.wposConfig ?? window.wpchatNext;
  const needsLicense = config?.needsLicense === true || config?.needsLicense === '1';

  /* Tab data is loaded LAZILY — each panel's hook self-fetches on first open
     and caches for the session (useWorkspaceFiles / useSiteMedia self-load,
     ConnectorsContent fetches the composio catalog/connections/auth-configs on
     mount, useSettings hydrates the settings snapshot). We deliberately do NOT
     warm them at app boot: that fired media + workspace-files + settings +
     ~6 composio-toolkits pages on every reload even for tabs the user never
     opened. The per-session module caches still prevent the #197 re-fetch loop
     once a tab IS opened. */

  if (needsLicense) {
    return <ConnectScreen />;
  }

  return (
    <LayoutProvider>
      <ChatProvider>
        <PreviewProvider>
          <BugRecorderProvider>
            <AppShell />
          </BugRecorderProvider>
        </PreviewProvider>
      </ChatProvider>
    </LayoutProvider>
  );
}

const SPLIT_STORAGE_KEY = 'wpos:chatWidthPct';
const SPLITTER_WIDTH = 10;
/** Height of the credits + panel-toggle chip row (matches the right-panel tabs bar). The chat column reserves it while the chip overlays the chat. */
const CHIP_ROW_HEIGHT = 50;
// Symmetric 30/70 bounds — chat (and the right panel) stays between 30%
// and 70% of the row. Neither side can collapse below 30%, which keeps
// both columns usable at every drag position.
const MIN_CHAT_PCT = 30;
const MAX_CHAT_PCT = 50;

/* Reload-restore signal — when ChatContext persists the active
   conversation id to sessionStorage, a page refresh has a pending
   conversation that will rehydrate via REST. Reading this synchronously
   on mount lets us show the right panel + chat layout in their final
   positions from the FIRST frame, so the user doesn't see a cascading
   reveal (skeleton → right panel slides in → chat input drops to
   bottom → messages paint). */
const RESTORE_KEY = 'wpchat_active_conversation';
function hasPendingRestore(): boolean {
  try {
    return !!sessionStorage.getItem(RESTORE_KEY);
  } catch {
    return false;
  }
}

function readStoredSplit(): number {
  try {
    const raw = localStorage.getItem(SPLIT_STORAGE_KEY);
    if (!raw) return 50;
    const n = Number(raw);
    if (!Number.isFinite(n)) return 50;
    return Math.min(MAX_CHAT_PCT, Math.max(MIN_CHAT_PCT, n));
  } catch { return 50; }
}

function AppShell() {
  const { t } = useT();
  /* Warm the Composio caches once the shell is up.

     Both halves of the connectors list are one backend round trip apiece,
     and nothing was asking for them until the moment somebody opened the
     Connectors tab or the composer's connector strip - so that person paid
     for both, watching three first-party rows and a spinner. The warm-up
     functions were written for exactly this and documented as safe to call
     from boot; they simply were never called. They no-op if the cache is
     already filled or a fetch is in flight, and they swallow failures: the
     surfaces that need the data re-ask and report a real error themselves.

     Behind requestIdleCallback so it never competes with first paint or the
     conversation load, with a timeout so a busy tab still gets it. */
  /* The page list decides what the Preview opens on, so it goes out at once
     rather than at idle — one small request. */
  useEffect(preloadSitePages, []);

  useEffect(() => {
    const warm = () => {
      /* The connector caches: catalog and connections, plus the settings
         snapshot and auth configs the Connectors tab needs and used to fetch
         behind a loader (see services/connectorWarmup.ts). */
      warmConnectorCaches(peekCanViewConnectors(), peekCanViewHosting());
      /* Same story for the site data behind Preview, Site tree and Files:
         each tab fetched it only on its first open, behind "Cooking
         preview". Cached for the session once loaded. */
      preloadSiteWidgets();
      preloadSiteSnippets();
      preloadSiteComponents();
      preloadSiteMedia();
      preloadWorkspaceFiles();
    };
    const idle = (window as any).requestIdleCallback as
      | ((cb: () => void, opts?: { timeout: number }) => number)
      | undefined;
    if (!idle) { const t = window.setTimeout(warm, 1200); return () => window.clearTimeout(t); }
    const handle = idle(warm, { timeout: 3000 });
    return () => (window as any).cancelIdleCallback?.(handle);
  }, []);

  // Always-mounted applier: sets data-theme on <html> from the saved
  // preference (System/Dark/Light) and follows the OS when 'system'. The
  // Settings > Preferences control writes the preference; this instance stays
  // in sync via useTheme's cross-instance events and repaints the app.
  useTheme();
  const {
    setSettingsInitialTab,
    setActiveRightPanel,
    bugReportOpen,
    setBugReportOpen,
    activeRightPanel,
    setSplitterDragging,
    rightPanelCollapsed,
    setRightPanelCollapsed,
  } = useLayout();
  const {
    pendingPermission,
    autoAllowTools,
    messages,
    pagePreview,
    widgetPreview,
    artifactPreview,
    browserPreview,
    conversations,
    licenseInvalid,
  } = useChat();
  /* Drives the banner, and re-renders the shell so the toggle chip below
     re-evaluates allPanelsHidden() when preview starts or stops. */
  const previewingPanels = usePanelPreview();

  /* Resizable split — chat (left) vs right panel. Width stored as a % of
     the row's offsetWidth so it adapts to window resizes. Persisted to
     localStorage so the user's choice survives reloads. */
  const splitRowRef = useRef<HTMLDivElement>(null);
  const [chatWidthPct, setChatWidthPct] = useState<number>(readStoredSplit);
  const [isDragging, setIsDragging] = useState(false);
  // Live width of the split row, used to render the right panel's inner
  // content at a FIXED pixel width (its expanded size) so it doesn't reflow
  // / cross responsive breakpoints while the collapse/expand width animates.
  const [rowWidth, setRowWidth] = useState(0);
  useEffect(() => {
    const row = splitRowRef.current;
    if (!row) return;
    const ro = new ResizeObserver(([entry]) => {
      setRowWidth(entry.contentRect.width);
    });
    ro.observe(row);
    return () => ro.disconnect();
  }, []);

  /* ── Ctrl/Cmd+A → select all text in the RIGHT PANEL ──
     The panel's text views (Plan, Docs, Skills, code, …) render in the normal
     DOM. A native Ctrl+A fired while the chat composer is focused selects that
     field only; fired on the document it grabs the WHOLE page (chat + panel).
     Neither lets the user copy just the panel. So: when the pointer is over the
     right panel and the user isn't typing in a field, scope select-all to JUST
     the panel's contents, in one keystroke.
     NOTE: the Preview tab is a (same-origin) <iframe>; browsers forbid a parent
     selection from crossing an iframe boundary, so its rendered page can't be
     included here — click inside the preview first to select within it. */
  const rightPanelHoverRef = useRef(false);
  useEffect(() => {
    const onKeyDown = (e: KeyboardEvent) => {
      const selectAll = (e.ctrlKey || e.metaKey) && !e.altKey && (e.key === 'a' || e.key === 'A');
      if (!selectAll || !rightPanelHoverRef.current) return;
      // Typing in a field (chat composer, a panel input) → leave the browser's
      // native "select this field's text" behaviour untouched.
      const active = document.activeElement as HTMLElement | null;
      if (active && (active.tagName === 'INPUT' || active.tagName === 'TEXTAREA' || active.isContentEditable)) return;
      const panel = document.querySelector('[data-panel="right"]');
      const sel = window.getSelection();
      if (!panel || !sel) return;
      const range = document.createRange();
      range.selectNodeContents(panel);
      sel.removeAllRanges();
      sel.addRange(range);
      e.preventDefault();
    };
    document.addEventListener('keydown', onKeyDown);
    return () => document.removeEventListener('keydown', onKeyDown);
  }, []);

  const onSplitterPointerDown = useCallback((e: React.PointerEvent<HTMLDivElement>) => {
    e.preventDefault();
    const row = splitRowRef.current;
    if (!row) return;
    const handle = e.currentTarget;
    // Pointer capture is critical: the right panel often contains a preview
    // iframe (PagePreviewPanel / WidgetPreviewPanel / BrowserPreview). Without
    // capture, the iframe swallows pointer events the moment the cursor
    // crosses over it during a drag — so dragging "into" the panel stops
    // working partway. Capturing the pointer on the splitter keeps every
    // event routed to this handler regardless of what's under the cursor.
    try { handle.setPointerCapture(e.pointerId); } catch { /* ignore */ }
    setIsDragging(true);
    setSplitterDragging(true);
    document.body.style.cursor = 'col-resize';
    document.body.style.userSelect = 'none';

    const onMove = (ev: PointerEvent) => {
      const rect = row.getBoundingClientRect();
      if (rect.width <= 0) return;
      // The chat column is the inline-START one: left in LTR, right in RTL.
      const pct = inlineStartPercent(ev.clientX, rect, getDirection(row));
      const clamped = Math.min(MAX_CHAT_PCT, Math.max(MIN_CHAT_PCT, pct));
      setChatWidthPct(clamped);
    };
    const onUp = (ev: PointerEvent) => {
      setIsDragging(false);
      setSplitterDragging(false);
      document.body.style.cursor = '';
      document.body.style.userSelect = '';
      try { handle.releasePointerCapture(ev.pointerId); } catch { /* ignore */ }
      handle.removeEventListener('pointermove', onMove);
      handle.removeEventListener('pointerup', onUp);
      handle.removeEventListener('pointercancel', onUp);
      try { localStorage.setItem(SPLIT_STORAGE_KEY, String(chatWidthPctRef.current)); } catch { /* ignore */ }
    };
    handle.addEventListener('pointermove', onMove);
    handle.addEventListener('pointerup', onUp);
    handle.addEventListener('pointercancel', onUp);
  }, []);

  // Keep latest value in a ref for the pointerup persistence (closures
  // capture the value at mousedown time otherwise).
  const chatWidthPctRef = useRef(chatWidthPct);
  useEffect(() => { chatWidthPctRef.current = chatWidthPct; }, [chatWidthPct]);

  // Double-click resets to a 50/50 split.
  const onSplitterDoubleClick = useCallback(() => {
    setChatWidthPct(50);
    try { localStorage.setItem(SPLIT_STORAGE_KEY, '50'); } catch { /* ignore */ }
  }, []);

  /* Hide the right panel ONLY for true first-time users — no messages in
     the current chat AND no past conversations in the history AND no
     preview/artifact open AND no view explicitly active. The moment any
     of those exist, the panel is shown so returning users with data see
     the full layout immediately. */
  const hasMessages = messages.length > 0;
  const hasHistory = (conversations?.length ?? 0) > 0;
  const hasPreview = !!(pagePreview || widgetPreview || artifactPreview || browserPreview);
  const hasActiveView = activeRightPanel !== 'activity' && activeRightPanel !== null;
  /* Captured once at mount; cleared the moment real state arrives. While
     pending, the right panel renders in its final position so reload
     doesn't cause a slide-in flash. */
  const pendingRestoreRef = useRef<boolean>(hasPendingRestore());
  if (pendingRestoreRef.current && (hasMessages || hasHistory)) {
    pendingRestoreRef.current = false;
  }
  // `hasContent` = there's something to show in the right panel.
  // `panelMounted` keeps the panel in the DOM while collapsed so the
  // collapse/expand can ANIMATE its width to/from 0 (instead of an abrupt
  // unmount). `panelVisible` is the actual open state (content + not
  // collapsed) and drives the width + the splitter.
  const hasContent =
    hasMessages || hasHistory || hasPreview || hasActiveView || pendingRestoreRef.current;
  /* Explicit open intent for the first-time / empty screen. With no chat
     content, `hasContent` is false so the panel can't mount — clicking the
     top-right toggle would do nothing. This flag lets the user open the panel
     (showing the Activity view: usage / credits / agent) even before any
     messages exist. Once true, the normal collapse toggle takes over. */
  const [emptyPanelOpened, setEmptyPanelOpened] = useState(false);
  const panelMounted = hasContent || emptyPanelOpened;
  const panelVisible = panelMounted && !rightPanelCollapsed;
  /* Single context-aware toggle for the always-mounted chat-area chip.
     - Panel visible  → collapse it.
     - Panel hidden   → open it (mark the empty panel opened so it can mount
                        even with no chat content yet, and clear any collapse).
     One handler for both directions because the chip is the single, persistent
     credits+toggle control (see the render note below on why it never
     unmounts). */
  const toggleRightPanelOpen = useCallback(() => {
    if (panelVisible) {
      setRightPanelCollapsed(true);
    } else {
      setEmptyPanelOpened(true);
      setRightPanelCollapsed(false);
    }
  }, [panelVisible, setRightPanelCollapsed]);
  // Width animates on collapse/expand, but NOT while dragging the splitter
  // (dragging must track the pointer 1:1) — a transition there would lag.
  const widthTransition = isDragging ? 'none' : 'width 160ms cubic-bezier(0.22, 1, 0.36, 1)';

  // Phase 9 — deep-link parser. AdminMenu::renderSettings redirects the
  // legacy ?page=wpos-settings URL to ?page=wpos&settings=<tab>,
  // so any visit that lands here with a `settings` query param should open
  // the Settings panel pre-routed to the right sub-tab. After the sidebar
  // removal, Settings lives in the right-panel tabs bar — we route via
  // setActiveRightPanel('settings') instead of the old openSingletonTab.
  /* "View" on a `New reply on: …` notification (ChatContext ticket_response
     handler) fires this event. Reveal the right panel — uncollapsed and
     mounted even on the empty screen — and route it to Support. The ticket
     itself is focused via ticketFocusBus by the notification handler, so
     SupportPanel opens that thread and scrolls to the new reply. */
  useEffect(() => {
    const openSupport = () => {
      setEmptyPanelOpened(true);
      setRightPanelCollapsed(false);
      setActiveRightPanel('support');
    };
    window.addEventListener('open-support-tab', openSupport);
    return () => window.removeEventListener('open-support-tab', openSupport);
  }, [setActiveRightPanel, setRightPanelCollapsed]);

  /* The left-rail "Site Agents" item and the wp-admin menu entry
     (?panel=receptionist) open the receptionist panel, revealed the same way
     as Support: mounted and uncollapsed even on the empty screen. */
  useEffect(() => {
    const openReceptionist = () => {
      setEmptyPanelOpened(true);
      setRightPanelCollapsed(false);
      setActiveRightPanel('receptionist');
    };
    window.addEventListener(OPEN_RECEPTIONIST_EVENT, openReceptionist);
    const params = new URLSearchParams(window.location.search);
    if (params.get('panel') === 'receptionist') {
      params.delete('panel');
      // &agent=<id> (e.g. "Manage on site" in the agency dashboard) opens that assistant.
      const agent = params.get('agent');
      if (agent && /^agent_[0-9a-f-]{36}$/.test(agent)) receptionistApi.select(agent);
      params.delete('agent');
      const next = params.toString();
      window.history.replaceState(null, '', window.location.pathname + (next ? `?${next}` : '') + window.location.hash);
      openReceptionist();
    }
    return () => window.removeEventListener(OPEN_RECEPTIONIST_EVENT, openReceptionist);
  }, [setActiveRightPanel, setRightPanelCollapsed]);

  /* The left-rail referral card and the out-of-credits "Get 5,000 credits"
     action fire this (useOpenReferrals). Same reveal as Support above: the
     right panel is not even mounted on the empty screen, so setting the
     active panel alone would do nothing visible. */
  useEffect(() => {
    const openReferrals = () => {
      setSettingsInitialTab('referrals');
      setEmptyPanelOpened(true);
      setRightPanelCollapsed(false);
      setActiveRightPanel('settings');
    };
    window.addEventListener(OPEN_REFERRALS_EVENT, openReferrals);
    return () => window.removeEventListener(OPEN_REFERRALS_EVENT, openReferrals);
  }, [setActiveRightPanel, setRightPanelCollapsed, setSettingsInitialTab]);

  const deepLinkHandledRef = useRef(false);
  useEffect(() => {
    if (deepLinkHandledRef.current) return;
    try {
      const params = new URLSearchParams(window.location.search);
      const settingsParam = params.get('settings');
      if (!settingsParam) return;
      deepLinkHandledRef.current = true;

      /* Swallow a deep link to a surface this handover withholds — otherwise
         ?settings=account is a URL a client can simply type to walk around
         every gate in the UI.

         `handoff` is refused whenever a handover is live, switch or no switch:
         that tab holds the panel toggles and the Disable form, so granting
         Settings must never amount to granting the client the ability to lift
         the handover. Connectors follows its own switch; everything else
         follows Settings. */
      const hidden = hiddenPanelKeys();
      const deepLinkBlocked =
        (settingsParam === 'handoff' && isHandoffLocked())
        || (settingsParam === 'connectors' && !isPanelAvailable('connectors', hidden))
        || (settingsParam !== 'handoff'
            && settingsParam !== 'connectors'
            && !isPanelAvailable('settings', hidden));

      if (deepLinkBlocked) {
        params.delete('settings');
        params.delete('tab');
        const stripped = params.toString();
        window.history.replaceState(
          null,
          '',
          window.location.pathname + (stripped ? `?${stripped}` : '') + window.location.hash,
        );
        return;
      }

      const allowed = ['preferences', 'connectors', 'handoff', 'account', 'usage', 'agents', 'referrals'] as const;
      const tab = (allowed as readonly string[]).includes(settingsParam)
        ? (settingsParam as (typeof allowed)[number])
        : 'preferences';
      /* Connectors graduated to its own right-panel view, so it no
         longer lives as a Settings sub-tab. Route `?settings=connectors`
         deep-links straight to that standalone view instead of opening
         Settings → (now-missing) Connectors tab. */
      if (tab === 'connectors') {
        setActiveRightPanel('connectors');
      } else {
        setSettingsInitialTab(tab);
        setActiveRightPanel('settings');
      }
      // A deep link names the panel to show, so show it even if the
      // owner left the right panel collapsed last time.
      setEmptyPanelOpened(true);
      setRightPanelCollapsed(false);

      // Clean the param from the URL so a refresh doesn't re-route forever.
      params.delete('settings');
      params.delete('tab');
      const next = params.toString();
      const cleanUrl = window.location.pathname + (next ? `?${next}` : '') + window.location.hash;
      window.history.replaceState(null, '', cleanUrl);
    } catch {
      // Ignore — deep-link is best-effort.
    }
  }, [setActiveRightPanel, setSettingsInitialTab, setRightPanelCollapsed]);

  /* License stopped working at runtime (WS auth rejected — revoked / site
     removed / token invalid). Drop straight to the LicenseOnboarding screen so
     the user can revalidate, instead of leaving them in a dead, unauthenticated
     UI. Placed after all hooks above so the hook order stays stable. */
  if (licenseInvalid) {
    return <ConnectScreen />;
  }

  return (
    <div
      id="ewb-app-shell"
      className="relative flex h-full w-full overflow-hidden bg-[var(--surface-canvas)]"
      /* Reserve the banner's height instead of letting it overlay: it spans
         the full shell, so an overlay would sit on top of the conversations
         sidebar's own header. Zero when not previewing, so the normal layout
         is untouched. */
      style={previewingPanels ? { paddingTop: 34 } : undefined}
    >
      {/* Chat preview — the agency is looking at its own chat as the client
          will see it. Deliberately at shell level, above both columns: the
          Settings panel is itself one of the surfaces a handover can withhold,
          so a way out that lived inside it would vanish in exactly the preview
          that most needs one. */}
      {previewingPanels && (
        <div
          role="status"
          className="absolute inset-x-0 top-0 flex items-center justify-center"
          style={{
            zIndex: 60,
            height: 34,
            gap: 12,
            backgroundColor: 'var(--preview-banner-bg)',
            color: '#fff',
            fontFamily: 'var(--font-content)',
            fontSize: 12,
          }}
        >
          <span>{t('shell.app.previewBanner')}</span>
          <button
            type="button"
            onClick={stopPanelPreview}
            style={{
              background: 'rgba(255,255,255,0.16)',
              border: '1px solid rgba(255,255,255,0.34)',
              borderRadius: 6,
              color: '#fff',
              cursor: 'pointer',
              fontFamily: 'inherit',
              fontSize: 12,
              padding: '2px 10px',
            }}
          >
            {t('shell.app.exitPreview')}
          </button>
        </div>
      )}

      {/* Leftmost: slim sidebar — New chat + conversation history + context
          ring/bar at the bottom. Mounts itself in expanded (312px) or
          collapsed (58px) mode based on LayoutContext.conversationsOpen,
          and clamps its own width via --conversations-width. The
          overflow-hidden wrapper lets fixed-positioned tooltips inside the
          panel anchor off this element's right edge (see SidebarTooltip). */}
      <div className="shrink-0 h-full overflow-hidden">
        <ConversationsPanel />
      </div>

      {/* Right section: chat area (welcome screen / message list + input)
          plus the existing chat/right-panel splitter. */}
      <div id="ewb-right-section" className="relative flex-1 min-w-0 flex flex-col h-full">
        <div ref={splitRowRef} className="relative flex-1 min-h-0 flex overflow-hidden">
          <div
            className="min-w-0 flex flex-col overflow-hidden"
            style={{
              width: panelVisible ? `${chatWidthPct}%` : '100%',
              flexShrink: 0,
              flexGrow: 0,
              transition: widthTransition,
              /* Chat content width is the STABLE default --chat-content-max
                 (globals.css), centered. We deliberately do NOT pin it to the
                 live column width: an earlier version computed it from
                 rowWidth × split%, which made the messages/input (a) stay stuck
                 at the narrow width after dragging the splitter left and then
                 collapsing the panel, and (b) jump/reflow whenever the left
                 conversations panel toggled (that changes rowWidth). A fixed
                 max-width keeps the column the same readable width in every
                 panel/drag state — it just gains more whitespace around it as
                 the available space grows. (browserExpanded still narrows it to
                 724px via ChatArea's child --chat-content-max override.)

                 When the right panel is COLLAPSED the chat area goes full-width,
                 which let the 948px column stretch wide and feel disproportionate.
                 Narrow --chat-content-max in that state so the message list AND
                 the input (both consume this var) shrink together and stay edge-
                 aligned, just with more whitespace around them. */
              ...(!panelVisible ? { '--chat-content-max': '768px' } : {}),
              /* The credits + toggle chip below is an overlay (it must stay mounted across collapse/expand). With the panel open it sits over
                 the panel's own tabs bar; with the panel collapsed it sits over THIS column, where a long line scrolling to the top ran
                 underneath the credits count and was covered by it. Reserve the chip's own 50px row here, so chat text never goes under it. */
              ...(!panelVisible && !allPanelsHidden() ? { paddingTop: CHIP_ROW_HEIGHT, boxSizing: 'border-box' } : {}),
            } as React.CSSProperties}
          >
            <ChatArea />
          </div>

          {/* Right panel — hidden for first-time users with no chat
             history, no preview, no artifact. Stays mounted while collapsed
             (width animates to 0) so the collapse/expand toggle slides
             smoothly instead of snapping. */}
          {panelMounted && (
            <div
              data-panel="right"
              className="min-w-0 h-full bg-[var(--bg-panel)] overflow-hidden"
              /* Track pointer presence so Ctrl/Cmd+A scopes select-all to this
                 panel only when the user is actually looking at it (see the
                 keydown effect above). */
              onMouseEnter={() => { rightPanelHoverRef.current = true; }}
              onMouseLeave={() => { rightPanelHoverRef.current = false; }}
              style={{
                width: panelVisible ? `${100 - chatWidthPct}%` : '0%',
                flexShrink: 0,
                flexGrow: 0,
                transition: widthTransition,
                position: 'relative',
                /* The 1px left border lives on RightPanel itself, which
                   also shifts to G0-DM while the splitter is being
                   dragged (via LayoutContext.splitterDragging). */
              }}
            >
              {/* Inner is pinned to the panel's EXPANDED pixel width and
                  anchored right, so the animating outer just clips/reveals it
                  — RightPanel never reflows or re-breakpoints mid-animation. */}
              <div
                style={{
                  position: 'absolute',
                  top: 0,
                  insetInlineEnd: 0,
                  height: '100%',
                  width: rowWidth > 0 ? Math.round((rowWidth * (100 - chatWidthPct)) / 100) : '100%',
                }}
              >
                <RightPanel />
              </div>
            </div>
          )}

          {/* Splitter — absolute-positioned overlay at the seam between
             the chat column and the right panel. By NOT participating in
             the flex layout, it doesn't push the chat column inward, so
             the chat input keeps its full 20px breathing room from the
             right-panel left border. The hit zone is SPLITTER_WIDTH px
             wide centered on the seam (5px each side). */}
          {panelVisible && (
            <div
              role="separator"
              aria-orientation="vertical"
              aria-label={t('shell.app.resizeChatPanel')}
              onPointerDown={onSplitterPointerDown}
              onDoubleClick={onSplitterDoubleClick}
              style={{
                position: 'absolute',
                top: 0,
                bottom: 0,
                insetInlineStart: `calc(${chatWidthPct}% - ${SPLITTER_WIDTH / 2}px)`,
                width: SPLITTER_WIDTH,
                zIndex: 10,
                cursor: 'col-resize',
                background: 'transparent',
                touchAction: 'none',
                userSelect: 'none',
              }}
            />
          )}

          {/* Credits + panel-toggle chip — the SINGLE, always-mounted copy.
              Anchored to the split ROW's right edge (which never moves), NOT
              the animating chat column. The 50px height / 20px-right / 1px
              transparent-border geometry mirrors the right-panel tabs bar, so
              when the panel is open this chip sits pixel-exactly over the bar's
              credit slot (which is kept purely to reserve that width). Because
              this element NEVER unmounts across collapse/expand, there is no
              chip↔bar handoff to flicker — the earlier blink came from mounting
              one credit element while unmounting another. zIndex 20 keeps it
              above the panel so it's the visible/clickable copy in every
              state. */}
          <div
            style={{
              position: 'absolute',
              top: 0,
              insetInlineEnd: 0,
              height: CHIP_ROW_HEIGHT,
              display: 'flex',
              alignItems: 'center',
              justifyContent: 'flex-end',
              /* Figma 5268:24481 — the credits+toggle group (6686:3702) sits
                 12px from the panel's right edge (group right x=1908 in a panel
                 ending at 1920), matching the bar's 12px left padding. */
              paddingInlineEnd: 12,
              boxSizing: 'border-box',
              borderBottom: '1px solid transparent',
              zIndex: 20,
            }}
          >
            {/* With every panel withheld there is nothing behind this chip —
                RightPanel renders null — so offering it would be a control
                that opens an empty column. Chat-only handover. */}
            {!allPanelsHidden() && (
              <RightPanelToggleChip onToggle={toggleRightPanelOpen} expanded={panelVisible} />
            )}
          </div>
        </div>
      </div>

      {/* Permission Modal — suppressed once "Allow all" is on so subsequent
          requests are auto-approved silently (no modal flash/re-appear). The
          auto-approve effect in ChatContext still answers each request to the
          backend. */}
      {pendingPermission && (pendingPermission.gate || !autoAllowTools) && <PermissionModal />}

      {/* Report a Bug modal — driven by the Bug tab in RightPanelTabsBar.
         Mounted here at the app root so it overlays the whole UI regardless
         of which panel/tab is active. */}
      {bugReportOpen && <ReportBugModal onClose={() => setBugReportOpen(false)} />}

      {/* Credits-exhausted modal — blurs the chat and offers "Buy credits"
          whenever the account hits zero credits. Self-contained (reads credits
          from ChatContext); renders nothing until exhausted. */}
      <CreditsExhaustedModal />

      {/* Connection-status modal — frosted dialog shown when the WebSocket
          drops (reload while the server is down, restart, or hard disconnect).
          Self-contained; auto-closes on reconnect, defers to the credits modal. */}
      <ConnectionStatusModal />

      {/* Global screen-recording indicator — stays visible across every tab so
          the capture keeps running while the user navigates to reproduce the
          bug, and the Stop control is always reachable. */}
      <RecordingOverlay />
    </div>
  );
}

