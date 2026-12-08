import { createContext, useContext, useState, useCallback, type ReactNode } from 'react';

export type RightPanelView =
  | 'activity'
  | 'settings'
  | 'media'
  | 'design-system'
  | 'scraped-pages'
  | 'plan'
  | 'tasks'
  | 'widget-preview'
  | 'page-preview'
  | 'artifact-preview'
  | 'code-files'
  | 'search'
  | 'connectors'
  | 'abilities'
  | 'receptionist'
  | 'skills'
  | 'playbook'
  | 'site-tree'
  | 'support'
  | 'bug'
  | 'external-embed'
  | 'widget-embed'
  | 'new-tab'
  | null;

/* External-URL preview surface. Populated by ChatContext's tool_result handler
 * when an MCP tool that returns a renderable URL fires (currently only Jotform's
 * display_form, but the registry in ChatContext is keyed by tool name so adding
 * another consumer is one line). The Preview panel switches to 'external-embed'
 * and renders the URL in a sandboxed iframe.
 */
export interface ExternalEmbed {
  /** Fully-qualified URL to embed. Must be a public URL — we don't tunnel auth. */
  url: string;
  /** Display title shown in the panel header (e.g., the form name). */
  title: string;
  /** Short source key for the header chip — e.g. 'jotform'. */
  source: string;
  /** ms timestamp; bump to force iframe reload on the same URL. */
  openedAt: number;
}

/**
 * MCP-UI widget embed payload — the "Path B" surface. Populated by
 * ChatContext's tool_result handler when an MCP tool result carries
 * `_meta.ui.resourceUri`. WidgetEmbedPanel uses this to spin up an SDK
 * Client + WsRelayTransport, re-call the tool to get a fresh CallToolResult
 * (with the per-call _meta.token the widget needs), and hand both off to
 * `<AppRenderer>` from @mcp-ui/client.
 *
 * We re-call rather than carry the original result through the WS because
 * the chat protocol only ships the tool's text content to the frontend —
 * not the full structuredContent + _meta. Re-calling display_form is safe
 * (readOnlyHint + idempotentHint per Jotform's tool schema). For future
 * non-idempotent widget tools (create_form etc.) we'd need a different
 * pathway that ships the full result via the chat WS.
 */
export interface WidgetEmbed {
  /** Registry key matching mcpRelayService.RELAY_SERVERS on the backend. */
  serverId: string;
  /** Fully-prefixed MCP tool id from chat — e.g. mcp__jotform__display_form. */
  fullToolName: string;
  /** Local tool name on the upstream MCP server — e.g. display_form. */
  toolName: string;
  /** The arguments the agent originally passed. */
  toolInput: Record<string, unknown>;
  /** Display title shown in the panel header. */
  title: string;
  /** Short source key for the header chip — e.g. 'jotform'. */
  source: string;
  /** CSP from the tool's _meta.ui.csp, passed to the sandbox proxy as ?csp=. */
  csp: Record<string, string[]> | null;
  /** ms timestamp; bump to force re-init on the same widget. */
  openedAt: number;
}

export type PreviewMode = 'browser' | 'page' | null;

/* ── Tab system ── */
export type TabType = 'home' | 'conversation' | 'settings' | 'code' | 'search' | 'connectors' | 'library' | 'support';

export interface Tab {
  id: string;
  type: TabType;
  label: string;
  /** Only set for conversation tabs */
  conversationId?: string;
}

const HOME_TAB: Tab = { id: 'home', type: 'home', label: 'Home' };

let tabCounter = 0;
function nextTabId(type: TabType): string {
  return `${type}-${++tabCounter}`;
}

/**
 * Layout state.
 * Default: 2-column (chat + right panel).
 * Conversations panel is an overlay toggled by hamburger.
 */
interface LayoutState {
  conversationsOpen: boolean;
  rightPanelOpen: boolean;
  /** User-controlled collapse of the ENTIRE right panel. When true the
   *  right-panel column is hidden even when there's content to show, and
   *  the chat column expands to full width. Toggled by the top-right
   *  credits-chip panel button. Session-only — starts collapsed on every
   *  load and is NOT persisted across reloads. */
  rightPanelCollapsed: boolean;
  toggleRightPanelCollapsed: () => void;
  /** Direct (session-only) setter — used to AUTO-EXPAND the panel when the
   *  agent pushes a preview (page/widget) so it opens without a manual
   *  expand. Pass false to reveal the panel. */
  setRightPanelCollapsed: (collapsed: boolean) => void;
  activeRightPanel: RightPanelView;
  previewMode: PreviewMode;
  showPreview: boolean;
  externalEmbed: ExternalEmbed | null;
  setExternalEmbed: (embed: ExternalEmbed | null) => void;
  widgetEmbed: WidgetEmbed | null;
  setWidgetEmbed: (embed: WidgetEmbed | null) => void;
  libraryOpen: boolean;
  codeViewOpen: boolean;
  browserExpanded: boolean;
  searchOpen: boolean;
  settingsInitialTab: string | null;
  /** Drives the global Report-a-Bug modal. Set by clicking the Bug tab in
   *  RightPanelTabsBar. The modal itself is mounted from App.tsx so it
   *  overlays the whole app and survives tab switches. */
  bugReportOpen: boolean;
  /** Persisted collapse state for the right-panel Tasks section, shared
   *  across PagePreviewPanel / WidgetPreviewPanel / PreviewPendingPanel
   *  so the user's choice survives tab switches (the panels unmount on
   *  switch, so component-local state would reset every time). This is the
   *  SINGLE source of truth for the Tasks notch: it starts collapsed, the
   *  user's open/close choice sticks across tab switches, and the ONLY
   *  thing that auto-opens it is brand-new task creation (RightPanel calls
   *  setTasksCollapsed(false) when a never-seen todo appears — issue #215). */
  tasksCollapsed: boolean;
  /** True while the user is actively dragging the chat ↔ right-panel
   *  splitter. RightPanel reads this to flip its left border to the
   *  blue accent during drag. Owned by AppShell; flipped in
   *  onSplitterPointerDown / pointerup. */
  splitterDragging: boolean;
  setSplitterDragging: (dragging: boolean) => void;
  toggleConversations: () => void;
  toggleRightPanel: () => void;
  setConversationsOpen: (open: boolean) => void;
  setRightPanelOpen: (open: boolean) => void;
  setActiveRightPanel: (panel: RightPanelView) => void;
  setPreviewMode: (mode: PreviewMode) => void;
  togglePreview: () => void;
  setLibraryOpen: (open: boolean) => void;
  setCodeViewOpen: (open: boolean) => void;
  setBrowserExpanded: (expanded: boolean) => void;
  toggleBrowserExpanded: () => void;
  setSearchOpen: (open: boolean) => void;
  setSettingsInitialTab: (tab: string | null) => void;
  setBugReportOpen: (open: boolean) => void;
  setTasksCollapsed: (collapsed: boolean) => void;
  /* Tab state */
  tabs: Tab[];
  activeTabId: string;
  addTab: (type: TabType, label: string, conversationId?: string) => string;
  removeTab: (tabId: string) => void;
  setActiveTab: (tabId: string) => void;
  /** Open a singleton tab (settings/code/search/connectors/library) — reuses existing or creates new */
  openSingletonTab: (type: TabType) => void;
  /** Open a conversation tab — reuses existing tab for same conversationId or creates new */
  openConversationTab: (conversationId: string, title: string) => void;
  /** Update label on an existing tab (e.g. when conversation title changes) */
  updateTabLabel: (tabId: string, label: string) => void;
}

const LayoutContext = createContext<LayoutState | null>(null);

export function LayoutProvider({ children }: { children: ReactNode }) {
  /* Left conversations sidebar starts COLLAPSED by default so the
     workspace opens with maximum room for the chat + right panel.
     User can re-open it from the rail toggle at any time; the choice
     is local-only per page-load (no localStorage persistence yet). */
  const [conversationsOpen, setConversationsOpen] = useState(false);
  const [rightPanelOpen, setRightPanelOpen] = useState(false);
  /* Right panel starts CLOSED (collapsed) on every fresh page load and the
     open/closed choice is intentionally NOT persisted across reloads — a
     reload always returns to the default (closed) position. Runtime events
     (e.g. a pushed widget/page preview) may auto-expand it for the current
     session, but that intent is discarded on the next load. */
  const [rightPanelCollapsed, setRightPanelCollapsedRaw] = useState<boolean>(true);
  const setRightPanelCollapsed = useCallback((v: boolean) => {
    setRightPanelCollapsedRaw(v);
  }, []);
  const [activeRightPanel, setActiveRightPanel] = useState<RightPanelView>('activity');
  const [previewMode, setPreviewMode] = useState<PreviewMode>(null);
  const [showPreview, setShowPreview] = useState(false);
  const [libraryOpen, setLibraryOpen] = useState(false);
  const [codeViewOpen, setCodeViewOpen] = useState(false);
  const [browserExpanded, setBrowserExpanded] = useState(false);
  const [searchOpen, setSearchOpen] = useState(false);
  const [settingsInitialTab, setSettingsInitialTab] = useState<string | null>(null);
  const [bugReportOpen, setBugReportOpen] = useState(false);
  /* Tasks notch starts COLLAPSED. It only opens when the user expands it,
     or when RightPanel auto-opens it on brand-new task creation. Tab
     switches never change it — the user's choice persists (issue #215). */
  const [tasksCollapsed, setTasksCollapsedRaw] = useState(true);
  const [splitterDragging, setSplitterDragging] = useState(false);
  const [externalEmbed, setExternalEmbed] = useState<ExternalEmbed | null>(null);
  const [widgetEmbed, setWidgetEmbed] = useState<WidgetEmbed | null>(null);
  /* Direct setter — the chevron click, the mobile/tablet auto-collapse,
     and RightPanel's new-task auto-open all write straight to the single
     persisted value. No derived "default" rule layered on top, so the
     written value is exactly what the user sees on every tab. */
  const setTasksCollapsed = useCallback((v: boolean) => {
    setTasksCollapsedRaw(v);
  }, []);

  /* ── Tab state ── */
  const [tabs, setTabs] = useState<Tab[]>([HOME_TAB]);
  const [activeTabId, setActiveTabIdRaw] = useState<string>(HOME_TAB.id);

  const toggleConversations = useCallback(() => {
    setConversationsOpen((prev) => !prev);
  }, []);

  const toggleRightPanel = useCallback(() => {
    setRightPanelOpen((prev) => !prev);
  }, []);

  const toggleRightPanelCollapsed = useCallback(() => {
    setRightPanelCollapsedRaw((prev) => !prev);
  }, []);

  const togglePreview = useCallback(() => {
    setShowPreview((prev) => !prev);
  }, []);

  const toggleBrowserExpanded = useCallback(() => {
    setBrowserExpanded((prev) => !prev);
  }, []);

  const setActiveTab = useCallback((tabId: string) => {
    setActiveTabIdRaw(tabId);
  }, []);

  const addTab = useCallback((type: TabType, label: string, conversationId?: string): string => {
    const id = nextTabId(type);
    const newTab: Tab = { id, type, label, conversationId };
    setTabs((prev) => [...prev, newTab]);
    setActiveTabIdRaw(id);
    return id;
  }, []);

  const removeTab = useCallback((tabId: string) => {
    // Never remove the home tab
    if (tabId === HOME_TAB.id) return;
    setTabs((prev) => {
      const idx = prev.findIndex((t) => t.id === tabId);
      if (idx === -1) return prev;
      const next = prev.filter((t) => t.id !== tabId);
      // If closing the active tab, activate the nearest neighbor (prefer left)
      setActiveTabIdRaw((currentActive) => {
        if (currentActive !== tabId) return currentActive;
        const newIdx = Math.min(idx, next.length - 1);
        return next[newIdx]?.id ?? HOME_TAB.id;
      });
      return next;
    });
  }, []);

  const openSingletonTab = useCallback((type: TabType) => {
    // Singleton types: only one of each can exist
    setTabs((prev) => {
      const existing = prev.find((t) => t.type === type);
      if (existing) {
        setActiveTabIdRaw(existing.id);
        return prev;
      }
      // Label derived from type
      const labels: Record<string, string> = {
        settings: 'Settings',
        code: 'Code',
        search: 'Search',
        connectors: 'Connectors',
        library: 'Library',
        support: 'Support',
      };
      const id = nextTabId(type);
      const newTab: Tab = { id, type, label: labels[type] || type };
      setActiveTabIdRaw(id);
      return [...prev, newTab];
    });
  }, []);

  const openConversationTab = useCallback((conversationId: string, title: string) => {
    setTabs((prev) => {
      const existing = prev.find((t) => t.type === 'conversation' && t.conversationId === conversationId);
      if (existing) {
        setActiveTabIdRaw(existing.id);
        return prev;
      }
      const id = nextTabId('conversation');
      const newTab: Tab = { id, type: 'conversation', label: title, conversationId };
      setActiveTabIdRaw(id);
      return [...prev, newTab];
    });
  }, []);

  const updateTabLabel = useCallback((tabId: string, label: string) => {
    setTabs((prev) => prev.map((t) => (t.id === tabId ? { ...t, label } : t)));
  }, []);

  return (
    <LayoutContext.Provider
      value={{
        conversationsOpen,
        rightPanelOpen,
        rightPanelCollapsed,
        toggleRightPanelCollapsed,
        setRightPanelCollapsed,
        activeRightPanel,
        previewMode,
        showPreview,
        libraryOpen,
        codeViewOpen,
        browserExpanded,
        toggleConversations,
        toggleRightPanel,
        setConversationsOpen,
        setRightPanelOpen,
        setActiveRightPanel,
        setPreviewMode,
        togglePreview,
        setLibraryOpen,
        setCodeViewOpen,
        setBrowserExpanded,
        toggleBrowserExpanded,
        searchOpen,
        setSearchOpen,
        settingsInitialTab,
        setSettingsInitialTab,
        bugReportOpen,
        setBugReportOpen,
        tasksCollapsed,
        splitterDragging,
        setSplitterDragging,
        externalEmbed,
        setExternalEmbed,
        widgetEmbed,
        setWidgetEmbed,
        setTasksCollapsed,
        tabs,
        activeTabId,
        addTab,
        removeTab,
        setActiveTab,
        openSingletonTab,
        openConversationTab,
        updateTabLabel,
      }}
    >
      {children}
    </LayoutContext.Provider>
  );
}

/** Like useLayout, but null outside a LayoutProvider (isolated component tests). */
export function useOptionalLayout(): LayoutState | null {
  return useContext(LayoutContext);
}

export function useLayout(): LayoutState {
  const ctx = useContext(LayoutContext);
  if (!ctx) throw new Error('useLayout must be used within LayoutProvider');
  return ctx;
}
