import * as React from 'react';
import { tabNeighbour } from '../utils/tabNeighbour';
import { useMemberPermissions } from '../hooks/useMemberPermissions';
import { useChat } from '../context/ChatContext';
import { useLayout, type RightPanelView } from '../context/LayoutContext';
import { SettingsPanel, ConnectorsPanel } from './SettingsPanel';
import { AbilitiesPanel } from './panels/AbilitiesPanel';
import { ReceptionistPanel } from './panels/receptionist/ReceptionistPanel';
import { assistantTabBus } from '../services/assistantTabBus';
import { PlanViewer } from './panels/PlanViewer';
import { ScrapedPagesPanel } from './panels/ScrapedPagesPanel';
import { DesignSystemPreview } from './panels/DesignSystemPreview';
import { SkillsPanel } from './panels/SkillsPanel';
import { SkillsCatalogPanel } from './panels/SkillsCatalogPanel';
import { PlaybookPanel } from './panels/PlaybookPanel';
import { SiteTreePanel } from './panels/SiteTreePanel';
import { CodeViewerPanel } from './panels/CodeViewerPanel';
import {
  hiddenPanelKeys,
  isPanelAvailable,
  allPanelsHidden,
  panelKeyForView,
  PANEL_CAPABILITIES,
  handoffDisabledLabel,
  withheldPanelsAreHidden,
  type PanelKey,
} from '../constants/panelCapabilities';
import { usePanelPreview } from '../hooks/usePanelPreview';
import { SkillViewerPanel } from './panels/SkillViewerPanel';
import { MediaGalleryPanel } from './panels/MediaGalleryPanel';
import { ArtifactPanel } from './panels/ArtifactPanel';
import { DocViewerPanel } from './panels/DocViewerPanel';
import { PagePreviewPanel } from './panels/PagePreviewPanel';
import { WidgetPreviewPanel } from './panels/WidgetPreviewPanel';
import { PreviewPendingPanel } from './panels/PreviewPendingPanel';
import { ExternalEmbedPanel } from './panels/ExternalEmbedPanel';
/* Lazy: the MCP SDK + @mcp-ui/client + ajv/zod behind it are ~900 KB that
   only an MCP-app widget tab uses, so they stay out of the startup bundle. */
const WidgetEmbedPanel = React.lazy(() => import('./panels/WidgetEmbedPanel'));
import { ChunkErrorBoundary } from './ChunkErrorBoundary';
import { SearchTasksView } from './SearchTasksView';
import { SupportPanel } from './panels/SupportPanel';
import { ReportBugModal, subscribeTicketKind, ticketTabTitle } from './modals/ReportBugModal';
import { NewTabLauncher } from './panels/NewTabLauncher';
import { RightPanelTabsBar, type RightPanelTab } from './panels/RightPanelTabsBar';
import { classifyArtifact } from '../utils/workspacePath';
import { useT } from '../i18n/react';
import { t as translate } from '../i18n';

/* Shown instead of Settings/Connectors while handoff mode is active. Explains
   the lock rather than rendering an empty panel, so a client who reaches it by
   a stale tab or an old link understands why — and who to ask. */
function HandoffLockedPanel({ panelKey }: { panelKey?: string }) {
  const cfg = window.wposConfig ?? window.wpchatNext;
  const agency = (cfg as { siteName?: string } | undefined)?.siteName;
  const { t } = useT();

  /* Names the surface rather than saying "Settings are locked" for all ten.
     Any panel can be withheld now, so the old blanket wording was wrong for
     nine of them — a client told "Settings are locked" after clicking Files
     learns nothing and assumes a bug. */
  const label = panelKey ? PANEL_CAPABILITIES[panelKey as PanelKey]?.label : undefined;

  return (
    <div
      className="flex flex-col items-center justify-center"
      style={{ height: '100%', padding: 32, gap: 8, textAlign: 'center' }}
    >
      {/* Same words as the greyed pill and the greyed launcher row, so
          arriving here from either one reads as the same state rather than a
          second, different problem. */}
      <span style={{ fontFamily: 'var(--font-content)', fontSize: 14, color: 'var(--text-primary)' }}>
        {label ? t('shell.rightPanel.lockedTitle', { label, reason: handoffDisabledLabel() }) : handoffDisabledLabel()}
      </span>
      <span style={{ fontFamily: 'var(--font-content)', fontSize: 13, color: 'var(--text-muted)', maxWidth: 320 }}>
        {/* Says who to ask, not why. The reason is the agency's business, and
            guessing at it in the client's UI would be inventing policy. */}
        {t('shell.rightPanel.lockedBody', { agency: agency ? ` (${agency})` : '' })}
      </span>
    </div>
  );
}

/* The view→switch mapping used to live here as a local literal. It now sits
   beside the capability registry (constants/panelCapabilities), because the `/`
   command palette became a fifth way into a withheld panel and needed the same
   answer — and a copy in each place is how the branding panel ended up keyed by
   its tab id and gated by nothing. See panelKeyForView. */

/* ── Fixed right-panel tabs (Preview / Library / Theme) ──
   Shape matches the Figma design (Tabs bar, node 4712:1444). The id of
   each tab maps to a RightPanelView (or null for tabs whose content is
   not yet wired through this panel). */

/* Figma 5291:25432 — the new design keeps a small fixed tab bar (Preview,
 * Code, Library) and moves the rest of the navigation into a NewTabLauncher
 * surfaced via the "+" button. The launcher exposes Settings, Connectors,
 * Design Systems, Skills, Playbook, Site Tree, etc. as category rows.
 *
 * The bar is dynamic: each pill carries an X close button, and closing the
 * last pill auto-spawns a "New tab" stand-in so the bar is never empty.
 */
const TAB_DEFINITIONS: Record<string, RightPanelTab> = {
  preview: { id: 'preview', label: 'Preview', icon: 'monitor' },
  /* The pill keeps id 'library' so internal routing (RightPanelView 'media',
     artifact-preview auto-light, etc.) stays unchanged — only the visible
     label flips to "Files" per the new Figma design. */
  library: { id: 'library', label: 'Files',   icon: 'folder'  },
  /* Launcher-spawned pills — Figma 5364:27104/27114/27121/27142/27146.
     Each pairs a launcher row with its tab pill, using the exact icon
     glyph from the Figma component. Selecting a row from the
     NewTabLauncher auto-adds the matching pill via the view→tab sync
     effect below (fixedTabForView). */
  'branding-kit': { id: 'branding-kit', label: 'Design System', icon: 'palette'    },
  playbook:       { id: 'playbook',     label: 'Playbook',     icon: 'asterisk'   },
  skills:         { id: 'skills',       label: 'Skills',       icon: 'stars'      },
  connectors:     { id: 'connectors',   label: 'Connectors',   icon: 'connectors' },
  abilities:      { id: 'abilities',    label: 'Abilities',    icon: 'abilities'  },
  receptionist:   { id: 'receptionist', label: 'Site Agents', icon: 'receptionist' },
  settings:       { id: 'settings',     label: 'Settings',     icon: 'settings'   },
  'site-tree':    { id: 'site-tree',    label: 'Site tree',    icon: 'git-branch' },
  /* Opened from the left sidebar — each lands as its own right-panel tab. */
  support:        { id: 'support',      label: 'Support',       icon: 'support'   },
  bug:            { id: 'bug',          label: 'Report a Bug',  icon: 'bug'       },
};

/* Catalog keys for the pill labels above. The English `label` stays in
   TAB_DEFINITIONS as the fallback; resolveTabDef swaps in the translation
   when the pill is built, so a language switch relabels the bar. */
const TAB_LABEL_KEYS: Record<string, string> = {
  preview: 'shell.rightPanel.tab.preview',
  library: 'shell.rightPanel.tab.files',
  'branding-kit': 'shell.rightPanel.tab.brandingKit',
  playbook: 'shell.rightPanel.tab.playbook',
  skills: 'shell.rightPanel.tab.skills',
  connectors: 'shell.rightPanel.tab.connectors',
  abilities: 'shell.rightPanel.tab.abilities',
  receptionist: 'shell.rightPanel.tab.receptionist',
  settings: 'shell.rightPanel.tab.settings',
  'site-tree': 'shell.rightPanel.tab.siteTree',
  support: 'shell.rightPanel.tab.support',
  bug: 'shell.rightPanel.tab.reportBug',
};

/* Default-visible pills are only Preview + Files. The Code pill still
 * exists in TAB_DEFINITIONS and gets auto-added when a code artifact
 * streams in (via the useEffect that syncs activeRightPanel → openTabIds),
 * but it isn't shown at rest. */
/* Default tab on first panel open: just the launcher pill. Preview and
 * Files are no longer pre-opened — they appear only when the user picks
 * them from the launcher (or an event auto-routes to them). */
const DEFAULT_OPEN_TABS = ['new-tab-0'];

/* Each "+" click spawns a unique tab id (`new-tab-1`, `new-tab-2`, ...)
 * so multiple launcher pills can coexist like browser tabs. The label
 * stays "New tab" for all of them — the suffix is purely an internal id. */
const isNewTabId = (id: string) => id.startsWith('new-tab');

/* How many tab bodies stay mounted at once (see the keep-alive block in
 * RightPanel). Six covers the realistic working set — Preview, Files, an open
 * doc, a skill, Settings, Connectors — without holding an unbounded number of
 * live iframes in memory. */
const MOUNTED_BODY_LIMIT = 6;
/* Live chat previews kept mounted (one iframe per chat), counted separately from the above. */
const MOUNTED_PREVIEW_LIMIT = Infinity;

/** One kept-alive tab body: which tab slot it belongs to, the element that was
 *  rendered for it, and when that slot was last shown (drives eviction). */
type MountedBody = { slot: string; node: React.ReactNode; usedAt: number };

function resolveTabDef(id: string): RightPanelTab | undefined {
  /* New-tab pill — Figma 5364:27161 ("New tab") pairs it with the
     clapperboard glyph so the launcher pill carries the same affordance
     as the row in the launcher's category list. */
  if (isNewTabId(id)) return { id, label: translate('shell.tabs.newTab'), icon: 'clapperboard' };
  const def = TAB_DEFINITIONS[id];
  return def && TAB_LABEL_KEYS[id] ? { ...def, label: translate(TAB_LABEL_KEYS[id]) } : def;
}

type FixedTabId =
  | 'preview'
  | 'library'
  | 'branding-kit'
  | 'playbook'
  | 'skills'
  | 'connectors'
  | 'abilities'
  | 'receptionist'
  | 'settings'
  | 'site-tree'
  | 'support'
  | 'bug';

/** Map a built-in tab id to the RightPanelView it activates. Preview falls
 *  back to 'activity' — page/widget/artifact previews are routed through
 *  App.tsx (separate panels). */
function viewForFixedTab(id: FixedTabId): RightPanelView {
  switch (id) {
    case 'preview':       return 'activity';
    case 'library':       return 'media';
    case 'branding-kit':  return 'design-system';
    case 'playbook':      return 'playbook';
    case 'skills':        return 'skills';
    case 'connectors':    return 'connectors';
    case 'abilities':     return 'abilities';
    case 'receptionist':  return 'receptionist';
    case 'settings':      return 'settings';
    case 'site-tree':     return 'site-tree';
    case 'support':       return 'support';
    case 'bug':           return 'bug';
  }
}

/** Every fixed tab id, as a runtime list — `slotForTabId` needs to know
 *  which ids `viewForFixedTab` can actually resolve. */
const FIXED_TAB_IDS: readonly FixedTabId[] = [
  'preview', 'library', 'branding-kit', 'playbook', 'skills',
  'connectors', 'abilities', 'receptionist', 'settings', 'site-tree', 'support', 'bug',
];

/** Which keep-alive body slot does this tab id own? Mirrors the `bodySlot`
 *  derivation inside RightPanel, but resolved from the tab id alone so a
 *  CLOSING tab can be evicted from the body cache (by then it is no longer
 *  the active tab, so `bodySlot` no longer describes it).
 *  Returns null for ids that never own a slot. */
/** The "Add an assistant" wizard tab (one at a time), opened from the Site Agents panel. */
const ASSISTANT_TAB_ID = 'assistant:new';

function slotForTabId(id: string): string | null {
  if (id === 'preview' || id === 'library'
    || id.startsWith('doc:') || id.startsWith('skill:')
    || id.startsWith('code:') || id === ASSISTANT_TAB_ID) return id;
  if (isNewTabId(id)) return 'new-tab';
  if (FIXED_TAB_IDS.includes(id as FixedTabId)) return `view:${viewForFixedTab(id as FixedTabId)}`;
  return null;
}

/** Inverse mapping — given the current RightPanelView, which fixed tab
 *  should be highlighted? Returns null when the active view doesn't have
 *  a tab assignment (plan, scraped-pages, ...). */
function fixedTabForView(view: RightPanelView): FixedTabId | null {
  switch (view) {
    // Library still claims the 'artifact-preview' view for type-safety
    // even though it's effectively dead — ChatContext now redirects
    // streamed non-code artifacts (.md / .pdf / .csv / images / text)
    // into the openedDocs tab system (each file opens as its own
    // doc:* pill via openDocFile, same as user-clicking a file in the
    // Files panel). Code/HTML/JSON artifacts are dropped entirely.
    case 'media':
    case 'artifact-preview': return 'library';
    case 'page-preview':
    case 'widget-preview':
    case 'external-embed':
    case 'widget-embed':
    /* 'tasks' is auto-set by ChatContext when a task starts (TodoWrite)
       with no preview source yet. Route it to the Preview pill (#434) so
       expanding the panel mid-task lands on Preview — the PreviewPendingPanel
       cooking-loader above the Tasks drawer — instead of the empty New-tab
       launcher. Once a real page/widget preview lands, activeRightPanel flips
       to page-/widget-preview (also 'preview' here), so the pill stays put and
       only the body swaps from pending → live. */
    case 'tasks':            return 'preview';
    /* Launcher categories — each maps a RightPanelView to its dedicated
       pill so opening any of these from NewTabLauncher auto-adds the
       tab to the bar and lights it up. */
    case 'design-system':    return 'branding-kit';
    case 'playbook':         return 'playbook';
    case 'skills':           return 'skills';
    case 'connectors':       return 'connectors';
    case 'abilities':        return 'abilities';
    case 'receptionist':     return 'receptionist';
    case 'settings':         return 'settings';
    case 'site-tree':        return 'site-tree';
    case 'support':          return 'support';
    case 'bug':              return 'bug';
    // 'new-tab' has no fixed pill — each instance has its own unique
    // 'new-tab-N' id; selectedTabId carries the specific active pill.
    default:                 return null;
  }
}

export function RightPanel() {
  const { t } = useT();
  // The "bug" tab title follows the ticket type picked in the form.
  const bugTabTitle = React.useSyncExternalStore(subscribeTicketKind, ticketTabTitle);
  const {
    credits,
    usage,
    currentAgent,
    currentConversation,
    artifactPreview,
    closeArtifactPreview,
    pagePreview,
    widgetPreview,
    browserPreview,
    openedDocs,
    activeDocId,
    closeDocFile,
    openedCode,
    activeCodeId,
    closeCodeTab,
    setActiveCodeId,
    openedSkills,
    activeSkillId,
    closeSkillTab,
    setActiveSkillId,
    setActiveDocId,
    previewOwnerId,
  } = useChat();
  /* The chat the preview state on screen belongs to. It flips WITH that state, a render
     before `currentConversation` does on a chat switch — so keying the preview's
     keep-alive slot and panel by it keeps a chat's iframe from ever being handed the
     chat-being-opened's page (which remounted it and showed "Cooking preview" on return). */
  const previewSlotId = previewOwnerId === undefined ? (currentConversation?.id ?? 'home') : (previewOwnerId ?? 'home');
  const {
    activeRightPanel,
    setActiveRightPanel,
    setRightPanelOpen,
    settingsInitialTab,
    setSettingsInitialTab,
    previewMode,
    splitterDragging,
    rightPanelCollapsed,
  } = useLayout();

  const closePanel = () => {
    setActiveRightPanel('activity');
    setRightPanelOpen(false);
    setSettingsInitialTab(null);
  };

  // (Settings + Connectors are rendered inside the body switch below so
  // the tabs bar stays visible above them — see the `case 'settings'` and
  // `case 'connectors'` entries.)

  /* ── Tab visibility ──
     Figma 5291:25432 — the bar starts with Preview / Code / Library and is
     fully dynamic from then on. The user can close any pill via its X; if
     the bar empties, a fresh "New tab" pill is auto-spawned so the chrome
     is never blank. The "+" button always spawns a new unique "New tab"
     pill (browser-tab style) — clicking + N times produces N distinct
     pills the user can stack and close independently. */
  const [openTabIds, setOpenTabIds] = React.useState<string[]>(DEFAULT_OPEN_TABS);
  /* The tab bar belongs to the chat it was opened in: switching chats stashes
     this chat's tabs and restores the other chat's (a chat never seen starts
     with just a fresh "New tab"), so a tab opened in chat 1 never shows in
     chat 2. In memory only, like the preview stash. */
  const viewedChatId = currentConversation?.id ?? null;
  const tabsByChatRef = React.useRef(new Map<string, { tabs: string[]; selected: string }>());
  const liveSelectedTabRef = React.useRef<string>('new-tab-0');
  const liveOpenTabsRef = React.useRef(openTabIds);
  liveOpenTabsRef.current = openTabIds;
  const tabsOwnerRef = React.useRef<string | null>(viewedChatId);
  React.useEffect(() => {
    const prev = tabsOwnerRef.current;
    if (prev === viewedChatId) return;
    if (prev) tabsByChatRef.current.set(prev, { tabs: liveOpenTabsRef.current, selected: liveSelectedTabRef.current });
    tabsOwnerRef.current = viewedChatId;
    const saved = viewedChatId ? tabsByChatRef.current.get(viewedChatId) : undefined;
    /* A new, unsaved chat getting its first id (prev === null, nothing saved for
       the id) is the SAME chat: keep the tabs opened in it instead of resetting. */
    if (!saved && prev === null && viewedChatId) return;
    setOpenTabIds(saved?.tabs ?? DEFAULT_OPEN_TABS);
    setSelectedTabId(saved?.selected ?? 'new-tab-0');
  }, [viewedChatId]);
  const newTabCounterRef = React.useRef(0);
  const spawnNewTabId = React.useCallback(() => {
    newTabCounterRef.current += 1;
    return `new-tab-${newTabCounterRef.current}`;
  }, []);
  /* Real (fixed) open tabs first; the "New tab" launcher pills are held
     back and appended LAST — after the doc/skill tabs below — so a freshly
     spawned new-tab always lands at the far right, just before the "+"
     button. Without this split the new-tab pill (which lives inside
     openTabIds) rendered ahead of the doc/skill tabs that are push()ed in
     afterwards, so "+" appeared to insert the new tab *before* already-open
     file tabs ([Skills] → [New tab] → [File1.pdf]) instead of after them. */
  /* Panels this handover withholds. Read once per render rather than per tab:
     off-handoff it is empty, which makes every check below a no-op.

     Keyed on `previewing` because Chat preview is the one thing that changes
     it without a reload — without the dep the tab strip would keep painting
     the admin's own set after preview started. */
  const previewing = usePanelPreview();
  const hiddenPanels = React.useMemo(() => hiddenPanelKeys(), [previewing]);
  /* Client → the pill is deleted. An unlocked agency admin withholds nothing
     from themselves, so hiddenPanels is empty for them and the filter below is
     a no-op. See withheldPanelsAreHidden. */
  const hideWithheld = React.useMemo(() => withheldPanelsAreHidden(), [previewing]);

  /* Live member grants. The connectors trio is the only one that owns a whole
     right-panel tab, so it is the only one that has to be able to take a pill
     away while somebody is looking at it. */
  const memberPerms = useMemberPermissions();
  const connectorsRevoked = memberPerms.canViewConnectors === '0';


  const tabs: RightPanelTab[] = openTabIds
    .filter((id) => !isNewTabId(id))
    /* REVOKED MEANS GONE, not greyed. The withheld-panel rule just below keeps
       a pill and makes it inert, on the argument that a silently shorter bar
       looks like a bug to the agency admin who set the switch. That argument
       does not transfer: a handoff switch is the AGENCY hiding something from
       their client, and this is the OWNER withdrawing a permission from a
       member - the person looking at the pill is the one it was taken from, and
       an inert pill offering connectors they may no longer see is worse than no
       pill. It comes straight back if the owner switches it on again. */
    .filter((id) => !(id === 'connectors' && connectorsRevoked))
    .filter((id) => !hideWithheld || isPanelAvailable(id, hiddenPanels))
    .map(resolveTabDef)
    .map((t) => (t && t.id === 'bug' ? { ...t, label: bugTabTitle } : t))
    .filter((t): t is RightPanelTab => !!t)
    /* Whatever survived the filter above and is still withheld belongs to the
       agency, so it keeps its pill and goes grey and inert instead. A silently
       shorter bar is indistinguishable from a bug to the person who set the
       switch; the pill is what says a switch did this. The tab body, the
       launcher row and the capability list sent with each prompt remain the
       enforcement either way. */
    .map((t) =>
      isPanelAvailable(t.id, hiddenPanels)
        ? t
        : { ...t, disabled: true, disabledReason: handoffDisabledLabel() }
    );
  const newTabPills: RightPanelTab[] = openTabIds
    .filter((id) => isNewTabId(id))
    .map(resolveTabDef)
    .filter((t): t is RightPanelTab => !!t);

  /* ── Active tab ──
     Default to 'preview' so the Preview pill is highlighted on first
     render and the body shows the PreviewPendingPanel (clean default
     state). The auto-routing below still re-points to Code/Library
     when an artifact or preview event implies one. */
  /* Default selection = launcher pill so the panel opens onto the
     NewTabLauncher, matching the new "open as new tab" default request. */
  const [selectedTabId, setSelectedTabId] = React.useState<string>('new-tab-0');
  liveSelectedTabRef.current = selectedTabId;
  /* "Add an assistant" wizard tab — opened by the Site Agents panel, closed by its X or after Go live. */
  const [assistantTabOpen, setAssistantTabOpen] = React.useState(false);
  const [assistantTabActive, setAssistantTabActive] = React.useState(false);
  React.useEffect(() => {
    const offOpen = assistantTabBus.onOpen(() => { setAssistantTabOpen(true); setAssistantTabActive(true); setRightPanelOpen(true); });
    const offClose = assistantTabBus.onClose(() => { setAssistantTabOpen(false); setAssistantTabActive(false); });
    return () => { offOpen(); offClose(); };
  }, [setRightPanelOpen]);
  const browserHasContent = !!browserPreview && previewMode === 'browser';
  /* CLOSING THE CONNECTORS TAB WHEN THE GRANT GOES.
   *
   * Three things have to move together, and this sits BELOW selectedTabId
   * deliberately: it needs that setter, and an earlier position put the effect
   * above the declaration - which is why the pill was appearing without being
   * selected. That was the "New Tab opens but is not active" report.
   *
   *   activeRightPanel  what the BODY renders. Moved first, because the sync
   *                     effect below turns the active view back into a pill:
   *                     leave it on 'connectors' and the tab is recreated the
   *                     instant it is removed.
   *   openTabIds        the pill itself.
   *   selectedTabId     which pill reads as CURRENT. Without it the launcher
   *                     is in the bar but nothing is highlighted, so the panel
   *                     looks half-closed.
   *
   * Deliberately NOT routed through onTabClose: that handler carries a dozen
   * special cases - docs, skills, code files, the library two-stage close -
   * none of which apply to a fixed tab, and reaching it would mean either
   * duplicating it or refactoring a long-lived handler under a permission
   * change. This does the one thing needed and leaves it alone.
   */
  React.useEffect(() => {
    if (!connectorsRevoked) return;
    /* The guard is what makes `openTabIds` safe as a dependency: once the tab
       is gone this returns immediately, so the effect cannot chase its own
       write round again. */
    if (!openTabIds.includes('connectors')) return;

    if (activeRightPanel === 'connectors') setActiveRightPanel('new-tab');

    const remaining = openTabIds.filter((id) => id !== 'connectors');
    /* The bar must never read as empty - the same rule the close handler
       follows when the last real pill goes. */
    const next = remaining.length === 0 ? [spawnNewTabId()] : remaining;
    setOpenTabIds(next);

    /* ONLY IF CONNECTORS WAS THE PILL THEY WERE ON.
     *
     * The tab can be open in the bar while the user is looking at something
     * else entirely - Preview, Files, a doc. Moving the selection
     * unconditionally would yank them off whatever they were reading because a
     * background tab closed, which is a worse interruption than the thing this
     * is fixing.
     *
     * Land on a launcher pill if there is one, otherwise the first surviving
     * tab. Computed out here rather than inside a setOpenTabIds updater: a
     * state updater must be pure, and React may invoke it twice in StrictMode -
     * which would mint a second launcher id and select the one that lost. */
    if (selectedTabId === 'connectors') {
      const landing = next.find(isNewTabId) ?? next[0];
      if (landing) setSelectedTabId(landing);
    }
  }, [connectorsRevoked, activeRightPanel, openTabIds, selectedTabId, setActiveRightPanel]);


  /* Sync openTabIds with the active view:
       - When the target view maps to a fixed pill (e.g. 'media' → Library,
         'page-preview' → Preview), ensure that pill is in the bar.
       - Any "New tab" pills always sort to the END — real tabs first,
         launcher pills last. So picking a category from a new-tab pushes
         the real tab in front of it. Code-classified artifacts auto-route
         to the Code pill instead of Library so .css/.html/.js/.php files
         pop the Code tab open as they stream in. */
  /* Code-only artifacts (.php / .css / .js / .ts / .tsx / .html / .json
     etc.) are intentionally SUPPRESSED — they don't auto-open any tab
     and don't render in the panel. Only non-code artifacts (markdown,
     PDF, CSV, images, plain text) follow the normal auto-route to
     Library. The Code tab itself has been removed; this flag is kept
     only so the routing logic below can short-circuit on code kinds. */
  const isCodeArtifact = (() => {
    if (!artifactPreview) return false;
    const { kind } = classifyArtifact(artifactPreview.path, artifactPreview.mimeType);
    return kind === 'code' || kind === 'html';
  })();

  React.useEffect(() => {
    setOpenTabIds((prev) => {
      /* Code artifacts are suppressed — leave the tab bar untouched
         when one arrives. The active tab stays whatever the user was
         already on (Preview, launcher, etc.) so a streaming .php /
         .json never hijacks the panel. */
      if (activeRightPanel === 'artifact-preview' && isCodeArtifact) {
        return prev;
      }
      /* A closed panel adds no tabs: a chat the user has not opened the right
         panel in stays clean. Opening it re-runs this and adds the active view. */
      if (rightPanelCollapsed) return prev;
      const targetId = fixedTabForView(activeRightPanel);
      const realTabs = prev.filter((id) => !isNewTabId(id));
      const newTabs = prev.filter((id) => isNewTabId(id));
      if (targetId && !realTabs.includes(targetId)) {
        realTabs.push(targetId);
      }
      const next = [...realTabs, ...newTabs];
      if (next.length === prev.length && next.every((id, i) => id === prev[i])) {
        return prev;
      }
      return next;
    });
  }, [activeRightPanel, isCodeArtifact, rightPanelCollapsed]);

  /* Independent doc tabs — each `openedDoc` from ChatContext appends its
     own pill labeled with the file name. Opening multiple docs creates
     multiple tabs; closing one doesn't affect the others. The Code tab
     (artifactPreview) is untouched. */
  for (const doc of openedDocs) {
    // Each media type gets its own glyph — PDFs, images, videos, audio,
    // and everything else (text/markdown/binary) fall back to the plain
    // document icon — so the doc tabs show the correct file-type icon
    // at a glance (#476, extended to cover Files-panel media opens).
    const icon: RightPanelTab['icon'] =
      /\.pdf$/i.test(doc.name) ? 'file-pdf' :
        /\.(png|jpe?g|gif|webp|svg|bmp|avif|ico)$/i.test(doc.name) ? 'file-image' :
          /\.(mp4|webm|ogv?|mov|m4v)$/i.test(doc.name) ? 'file-video' :
            /\.(mp3|wav|ogg|m4a|flac|aac)$/i.test(doc.name) ? 'file-audio' :
              'file';
    tabs.push({ id: `doc:${doc.id}`, label: doc.name, icon });
  }

  /* Independent skill detail tabs — one pill per opened skill (Figma
     5721:2208 "Content skills" tab variant). The pill carries the
     skill's on-disk name as its label and uses the stars glyph that
     identifies the Skills feature elsewhere in the right panel. */
  for (const sk of openedSkills) {
    tabs.push({ id: `skill:${sk.id}`, label: sk.name, icon: 'stars' });
  }

  if (assistantTabOpen) {
    tabs.push({ id: ASSISTANT_TAB_ID, label: t('receptionist.agents.new'), icon: 'receptionist' });
  }

  /* Independent code-file tabs — one pill per file opened from the Files
     panel's Code category, labelled with the file name and carrying the
     `</>` glyph so a code tab is distinguishable from a doc tab at a
     glance. */
  for (const cf of openedCode) {
    tabs.push({ id: `code:${cf.id}`, label: cf.file.name, icon: 'code' });
  }

  /* Launcher pills go on the very end — after every real / doc / skill tab
     — so the "+ New tab" always reads as the last open tab, immediately
     before the "+" button (browser/editor convention). */
  for (const pill of newTabPills) {
    tabs.push(pill);
  }

  const fixedTabFromView = (() => {
    /* Code artifacts are suppressed — they don't claim any tab. Force
       the resolver to "no tab" when the active view is a code artifact
       preview, so the user's current pill (launcher / Preview / Files)
       stays selected instead of being yanked to a Code tab that no
       longer exists. */
    if (activeRightPanel === 'artifact-preview' && isCodeArtifact) return null;
    return fixedTabForView(activeRightPanel);
  })();
  /* If a doc tab is active (user just opened a doc or clicked a doc
     pill), prefer it over the routed fixed tab so the user lands on
     their doc instead of bouncing back to media.
     When the user explicitly clicked into the New-tab launcher
     (activeRightPanel === 'new-tab'), respect that — without this
     branch, the `browserHasContent` fallback below force-routes back
     to the Preview tab the moment the agent has a browser preview,
     so clicking a "+ New tab" pill would snap to PagePreviewPanel
     instead of the launcher. */
  const activeTabId: string = assistantTabActive
    ? ASSISTANT_TAB_ID
    : activeCodeId
    ? `code:${activeCodeId}`
    : activeSkillId
    ? `skill:${activeSkillId}`
    : activeDocId
      ? `doc:${activeDocId}`
      : activeRightPanel === 'new-tab'
        ? selectedTabId
        : (fixedTabFromView ?? (browserHasContent ? 'preview' : selectedTabId));

  const handleTabClick = (id: string) => {
    setSelectedTabId(id);
    setAssistantTabActive(id === ASSISTANT_TAB_ID);
    /* Switching to any non-doc tab clears activeDocId so the computed
       `activeTabId` below stops sticking to the doc. Without this,
       clicking Preview / Files / Code while a doc was active would bounce
       right back to the doc because `activeTabId = activeDocId ? ...`
       overrides everything else. */
    if (!id.startsWith('doc:')) {
      setActiveDocId(null);
    }
    if (!id.startsWith('skill:')) {
      setActiveSkillId(null);
    }
    /* Same reason as the doc/skill clears above: `activeTabId` checks
       activeCodeId FIRST, so leaving it set would bounce the user straight
       back to the code file they were reading. */
    if (!id.startsWith('code:')) {
      setActiveCodeId(null);
    }
    if (id === 'preview') {
      // Prefer page over widget when both happen to be set — page-preview
      // is the more recently observed event in our streams.
      if (pagePreview)        setActiveRightPanel('page-preview');
      else if (widgetPreview) setActiveRightPanel('widget-preview');
      else                    setActiveRightPanel('activity');
      return;
    }
    if (id === 'library') {
      /* Library click: route back to media gallery. Even if a doc is
         currently open in its own 'doc' pill, clicking Files should
         drop the user into the gallery view (not the open document). */
      setActiveRightPanel('media');
      return;
    }
    if (id.startsWith('doc:')) {
      /* Doc pill click — select this doc as the active one. The body
         render branch below picks it up by id. */
      setActiveDocId(id.slice(4));
      return;
    }
    if (id.startsWith('skill:')) {
      /* Skill detail pill click — select this skill as the active one.
         The body render branch picks it up by id and mounts a
         SkillViewerPanel scoped to that skill name. */
      setActiveSkillId(id.slice(6));
      return;
    }
    if (id === ASSISTANT_TAB_ID) return; // the wizard tab renders itself once assistantTabActive is set
    if (id.startsWith('code:')) {
      /* Code-file pill click — select this file as the active one. */
      setActiveCodeId(id.slice(5));
      return;
    }
    if (isNewTabId(id)) {
      setActiveRightPanel('new-tab');
      return;
    }
    setActiveRightPanel(viewForFixedTab(id as FixedTabId));
  };

  /* ── Body switch ──
     Library tab is body-driven by the tab itself (not activeRightPanel) so
     that selecting Library always shows the gallery when no file is open,
     even if activeRightPanel has drifted to 'activity' or another view. */
  const body: React.ReactNode = (() => {
    if (activeTabId === 'library') {
      /* Library ALWAYS shows the Files gallery now — the open artifact
         lives in its own dedicated 'doc' tab. This makes "Files" act as
         a clean inbox even while a doc is open in the next pill. */
      return <MediaGalleryPanel />;
    }
    if (activeTabId.startsWith('doc:')) {
      /* Doc tab — render the matching openedDoc via the dedicated
         DocViewerPanel. NOT ArtifactPanel — docs have their own viewer
         so opening them never touches the artifactPreview state used by
         the Code tab. */
      const docId = activeTabId.slice(4);
      const doc = openedDocs.find((d) => d.id === docId);
      return doc
        ? <DocViewerPanel path={doc.path} name={doc.name} />
        : <MediaGalleryPanel />;
    }
    if (activeTabId.startsWith('code:')) {
      /* Code-file tab — render the matching openedCode entry. Keyed by tab
         id so switching between two code tabs remounts the editor with the
         new file rather than reusing the previous one's model. */
      const codeId = activeTabId.slice(5);
      const cf = openedCode.find((c) => c.id === codeId);
      return cf ? <CodeViewerPanel key={cf.id} tabId={cf.id} file={cf.file} /> : <MediaGalleryPanel />;
    }
    if (activeTabId === ASSISTANT_TAB_ID) {
      return <ReceptionistPanel mode="new" />;
    }
    if (activeTabId.startsWith('skill:')) {
      /* Skill detail tab — render the matching openedSkill via the
         SkillViewerPanel. Falls back to the catalog if the id is stale
         (e.g. tab was closed mid-render). */
      const skillId = activeTabId.slice(6);
      const skill = openedSkills.find((s) => s.id === skillId);
      /* `key={skill.id}` is REQUIRED, not cosmetic: without it React reuses the
         same SkillViewerPanel instance across skill tabs (same type + position),
         so its internal editor state (selectedFile / fileData / edit-mode draft)
         leaks between skills. That made editing a duplicate also mutate the
         original — a duplicate gets its own tab id, so keying by it forces a
         fresh mount per skill and isolates each one's edit state. */
      return skill
        ? <SkillViewerPanel key={skill.id} name={skill.name} />
        : <SkillsCatalogPanel />;
    }
    if (activeTabId === 'preview') {
      /* Preview tab — live page/widget previews only. Streamed
         artifacts go to the doc-tab system instead (each file opens
         as its own doc:* pill); the Preview tab stays dedicated to
         the rendered page experience. */
      /* When the flow explicitly targeted the widget preview — e.g. a widget
         was just created — show it even if a stale `pagePreview` still lingers
         in state. Without this, the `pagePreview` branch below would win and
         keep rendering the old page, so a newly created widget never appears. */
      if (activeRightPanel === 'widget-preview' && widgetPreview) {
        return <WidgetPreviewPanel />;
      }
      if (pagePreview) {
        /* key on the URL so a newly-created/opened page gets a FRESH panel
           mount instead of reusing the previous page's instance — otherwise
           the 2nd page created in a session inherited page 1's internal
           preview state and rendered a blank white screen (#568). */
        return <PagePreviewPanel key={`${previewSlotId}:${pagePreview.url}`} ownerId={previewSlotId === 'home' ? null : previewSlotId} url={pagePreview.url} title={pagePreview.title} reloadKey={pagePreview.reloadKey} standalone />;
      }
      if (widgetPreview) {
        return <WidgetPreviewPanel />;
      }
      return <PreviewPendingPanel key={previewSlotId} />;
    }
    if (isNewTabId(activeTabId)) {
      /* Launcher pill — body is the NewTabLauncher regardless of what
         activeRightPanel happens to be (e.g. on first mount it might
         still be 'activity'). The tab itself is the source of truth. */
      return (
        <NewTabLauncher
          openTabIds={openTabIds}
          onSelect={(view) => {
            const targetTab = fixedTabForView(view);
            setOpenTabIds((prev) => {
              const withoutNewTabs = prev.filter((id) => !isNewTabId(id));
              if (targetTab && !withoutNewTabs.includes(targetTab)) {
                withoutNewTabs.push(targetTab);
              }
              return withoutNewTabs;
            });
            if (targetTab) setSelectedTabId(targetTab);
            setActiveRightPanel(view);
          }}
        />
      );
    }
    /* One gate for every withheld surface, ahead of the switch.
       The launcher, the tab pills, universal search and the ?settings= deep
       link are all gated already; this catches what none of them can — a
       streamed artifact routing the panel somewhere, a focus bus, a tab
       restored from a previous session, or a call site added later. Without
       it each of those is a way back into a panel the agency switched off. */
    const governingPanel = panelKeyForView(activeRightPanel);
    if (governingPanel && !isPanelAvailable(governingPanel, hiddenPanels)) {
      return <HandoffLockedPanel panelKey={governingPanel} />;
    }

    switch (activeRightPanel) {
      case 'plan':           return <PlanViewer />;
      case 'scraped-pages':  return <ScrapedPagesPanel />;
      case 'design-system':  return <DesignSystemPreview />;
      case 'media':          return <MediaGalleryPanel />;
      case 'search':         return <SearchTasksView />;
      case 'support':        return <SupportPanel />;
      case 'bug':            return <ReportBugModal inline onClose={() => setActiveRightPanel('support')} />;
      /* Settings and Connectors are governed by their own switches, like the
         other eight — see the panelKeyForView gate above, which has already
         refused them if the agency withheld them.

         They used to carry a second, blanket `isHandoffLocked()` check here as
         well. That predates the per-panel switches, and once those shipped it
         was not a backstop but an override: it fired for ANY client behind a
         handover, so an agency who deliberately turned Connectors ON still got
         "they have turned this off". The switch governed nothing.

         Both still start OFF by default (HANDOFF_PANELS_OFF_BY_DEFAULT in
         Security.php), so nothing is exposed that was not exposed before
         unless an agency explicitly grants it. The one thing a Settings grant
         must still never carry is the Handoff tab itself; that is gated inside
         SettingsPanel, where the tab lives. */
      case 'settings':
        return <SettingsPanel onClose={closePanel} initialTab={(settingsInitialTab as any) ?? undefined} />;
      case 'connectors':
        return <ConnectorsPanel />;
      /* Abilities: what the site's plugins can do through the WordPress
         Abilities API, grouped by plugin, with the owner's switches. Has its
         own handoff switch — see panelCapabilities. */
      case 'abilities':
        return <AbilitiesPanel />;
      /* The site's visitor-facing AI agents (Site Agents). */
      case 'receptionist':
        return <ReceptionistPanel />;
      /* Skills uses the catalog
         panel (Figma 5717:1860) fed by skillsApi.list(). Dev's
         editor-style SkillsPanel is still in the codebase and can be
         re-routed here later (or to a separate tab) when the
         create/edit/duplicate UI is wanted. */
      case 'skills':         return <SkillsCatalogPanel />;
      case 'playbook':       return <PlaybookPanel />;
      case 'site-tree':      return <SiteTreePanel />;
      case 'new-tab':        return (
        <NewTabLauncher
          openTabIds={openTabIds}
          onSelect={(view) => {
            /* Replace the active new-tab pill with the chosen fixed tab.
               Picking from the launcher should leave the bar with only
               real tabs — the launcher's job is done the moment a row
               is clicked. */
            const targetTab = fixedTabForView(view);
            setOpenTabIds((prev) => {
              const withoutNewTabs = prev.filter((id) => !isNewTabId(id));
              if (targetTab && !withoutNewTabs.includes(targetTab)) {
                withoutNewTabs.push(targetTab);
              }
              return withoutNewTabs;
            });
            if (targetTab) setSelectedTabId(targetTab);
            setActiveRightPanel(view);
          }}
        />
      );
      // 'tasks' is auto-set by ChatContext when TodoWrite fires without a
       // preview source. Use the same iframe-loader + tasks split layout as
       // the post-tab-switch fallback so the two states look identical
       // (first-load vs. user-clicked-Preview-after-Library).
       case 'tasks':          return <PreviewPendingPanel />;
      case 'artifact-preview':
        return artifactPreview ? <ArtifactPanel file={artifactPreview} /> : <MediaGalleryPanel />;
      case 'page-preview':
        return pagePreview
          ? <PagePreviewPanel key={`${previewSlotId}:${pagePreview.url}`} ownerId={previewSlotId === 'home' ? null : previewSlotId} url={pagePreview.url} title={pagePreview.title} reloadKey={pagePreview.reloadKey} standalone />
          : <PreviewPendingPanel key={previewSlotId} />;
      case 'widget-preview':
        return widgetPreview ? <WidgetPreviewPanel key={previewSlotId} /> : <PreviewPendingPanel key={previewSlotId} />;
      case 'external-embed':
        return <ExternalEmbedPanel />;
      case 'widget-embed':
        return (
          <ChunkErrorBoundary label={t('shell.rightPanel.theWidget')}>
            <React.Suspense fallback={<div className="flex flex-1 items-center justify-center text-[13px] text-[var(--text-muted)]">{t('shell.rightPanel.loadingWidget')}</div>}>
              <WidgetEmbedPanel />
            </React.Suspense>
          </ChunkErrorBoundary>
        );
      // Default (activity) state:
      //   - If the user clicked Preview but nothing's loaded yet, fall
      //     back to the same loader + tasks split used while a real
      //     preview is fetching.
      //   - Otherwise — no tab selected on first render, or some
      //     launcher-routed view that hasn't fired yet — render an empty
      //     body so the panel reads as "tabs only" per Figma 5291:25432.
      default:
        if (activeTabId === 'preview') return <PreviewPendingPanel />;
        if (activeTabId === '')        return <div />;
        return <ActivityBody usage={usage} currentAgent={currentAgent} />;
    }
  })();

  /* ── Keep-alive: one live instance per tab ──
     The body above resolves to exactly ONE node, so switching tabs used to
     unmount the panel you were on. For an iframe panel that is a full reload:
     open Preview, click Files, click Preview → the page re-fetches from
     scratch, losing its scroll position, its form state and its device/zoom
     framing (and the CookingLoader replays over it). Every other panel paid
     the same tax in its own currency — gallery scroll, a half-written
     Settings field, an expanded Connectors row.

     So each tab keeps its own mounted instance, and switching only changes
     which one is VISIBLE. Cached nodes are the same element objects across
     renders, so React bails out of re-rendering the hidden ones entirely.

     `visibility: hidden` rather than `display: none` on purpose: hidden
     panels keep their box, so the ResizeObservers the preview panels use for
     scaling never see a 0×0 blip and re-measure on the way back in. The stack
     is a single grid cell rather than absolute positioning so that no new
     containing block appears — the Tasks drawer resolves its `bottom: 0` and
     `maxHeight: 35%` against the panel column, and must keep doing so. */
  const bodySlot: string =
    /* The preview is per chat: its own slot, so switching chats keeps each
       chat's live iframe mounted instead of reloading it ("Cooking preview")
       when you come back. */
    activeTabId === 'preview'
      ? `preview@${previewSlotId}`
      : activeTabId === 'library'
      || activeTabId.startsWith('doc:')
      || activeTabId.startsWith('skill:')
      || activeTabId.startsWith('code:')
      || activeTabId === ASSISTANT_TAB_ID
      ? activeTabId
      : isNewTabId(activeTabId)
        ? 'new-tab'
        /* Everything the switch resolves by VIEW (settings, connectors, plan,
           search, …) gets a slot per view, so two views that happen to share a
           pill can't evict each other's instance. */
        : `view:${activeRightPanel}`;

  const mountedBodiesRef = React.useRef<MountedBody[]>([]);
  const bodyUseCounterRef = React.useRef(0);
  /* Closing a tab must also DROP its kept-alive body. The cache above only
     evicts by LRU once it's full, so a closed tab's DOM used to survive the
     close with all its internal state intact — Site tree kept the page the
     user had opened, iframe and all. Removing the pill hid it, and closing
     the whole right panel hid it, but reopening either brought the same
     instance straight back; only a full page reload (which resets this ref)
     ever cleared it. Eviction here makes a reopened tab mount fresh. */
  const viewedChatSlotId = previewSlotId;
  const dropMountedBody = React.useCallback((slot: string) => {
    const kept = mountedBodiesRef.current;
    const key = slot === 'preview' ? `preview@${viewedChatSlotId}` : slot;
    const i = kept.findIndex((entry) => entry.slot === key);
    if (i !== -1) kept.splice(i, 1);
  }, [viewedChatSlotId]);
  // A file, skill or code tab that opens while the wizard is in front (the agent wrote or opened something) must show:
  // the wizard tab has priority over those in the tab selection, so it steps aside when one of them becomes active.
  React.useEffect(() => {
    if (activeDocId || activeSkillId || activeCodeId) setAssistantTabActive(false);
  }, [activeDocId, activeSkillId, activeCodeId]);
  // The wizard closes itself (X, or after Go live): forget its kept-alive form so the next "+ New assistant" starts clean.
  React.useEffect(() => assistantTabBus.onClose(() => dropMountedBody(ASSISTANT_TAB_ID)), [dropMountedBody]);
  const mountedBodies = ((): MountedBody[] => {
    const kept = mountedBodiesRef.current;
    const usedAt = ++bodyUseCounterRef.current;
    const existing = kept.findIndex((entry) => entry.slot === bodySlot);
    /* Always refresh the ACTIVE slot with this render's node — only the
       hidden ones are frozen. Note the array order never changes for a slot
       that is already in it: re-ordering keyed children would make React move
       the DOM nodes, and moving an <iframe> in the DOM reloads it, which is
       the very thing this cache exists to prevent. */
    if (existing === -1) kept.push({ slot: bodySlot, node: body, usedAt });
    else kept[existing] = { slot: bodySlot, node: body, usedAt };
    /* Bounded: a live iframe per tab is not free, so the least recently shown
       panel is dropped once the cache is full. Re-opening it costs exactly
       what every tab switch used to cost. */
    /* Chat previews are counted apart from the other tabs: they used to share one
       budget of six, so a handful of chat switches evicted an earlier chat's live
       iframe and coming back to it reloaded under "Cooking preview". */
    const isPreviewSlot = (s: string) => s.startsWith('preview@');
    const evictStalest = (inGroup: (s: string) => boolean) => {
      let stalest = -1;
      for (let i = 0; i < kept.length; i++) {
        if (!inGroup(kept[i].slot)) continue;
        if (stalest === -1 || kept[i].usedAt < kept[stalest].usedAt) stalest = i;
      }
      if (stalest !== -1) kept.splice(stalest, 1);
    };
    while (kept.filter((e) => isPreviewSlot(e.slot)).length > MOUNTED_PREVIEW_LIMIT) evictStalest(isPreviewSlot);
    while (kept.filter((e) => !isPreviewSlot(e.slot)).length > MOUNTED_BODY_LIMIT) evictStalest((s) => !isPreviewSlot(s));
    return kept;
  })();

  const creditsLabel = credits ? credits.credits.toLocaleString() : undefined;

  /* Every panel withheld — the "chat only, no side panel" handover.
     Render nothing at all rather than a column of empty chrome: a tab bar with
     no tabs and a body with no content is worse than an absent panel, because
     it invites the client to keep clicking at it. AppShell's chip reads the
     same helper, so there is nothing left to open it with either. */
  if (allPanelsHidden(hiddenPanels)) {
    return null;
  }

  return (
    // 1px left border runs the full panel height so the seam between the
    // chat column and the right panel never breaks. Was previously set
    // per-section on RightPanelTabsBar + PreviewPanelHeader, which left
    // body areas (iframe canvas, tasks region, pending-loader) without it.
    <div
      className="flex flex-col h-full"
      style={{
        /* Positioning context for the bottom-docked Tasks DRAWER, which is
           absolutely positioned (left/right/bottom 0) and overlays the body
           when expanded — so expanding it slides UP over the preview instead
           of reflowing/shrinking it. `maxHeight: 35%` on the drawer also
           resolves against this column. */
        position: 'relative',
        /* Left border lives on the panel itself so it's part of the
           component (not stitched together from the App wrapper). While
           the user is actively dragging the splitter (signalled via
           LayoutContext.splitterDragging), the color shifts to G0-DM
           (var(--text-placeholder)) so the active seam is obvious without the harsh
           blue accent. */
        borderInlineStart: `1px solid ${splitterDragging ? 'var(--text-placeholder)' : 'var(--border-composer)'}`,
        transition: 'border-color 120ms',
        /* Figma 5291:25432 — right-panel body bg is B3-DM (var(--surface-canvas)). The
           tabs bar already paints its own var(--surface-canvas); this carries that color
           through the entire panel surface below the bar so the launcher
           and any other body view sit on the same canvas. */
        backgroundColor: 'var(--surface-canvas)',
      }}
    >
      {/* "+" is suppressed while a new-tab launcher pill is already open
         (clicking + when a launcher exists would just churn the launcher
         id, so the button has no useful action). It becomes available
         again as soon as the launcher is closed or converted to a real
         tab. */}
      <RightPanelTabsBar
        tabs={tabs}
        activeId={activeTabId}
        onTabClick={handleTabClick}
        credits={creditsLabel}
        /* Drag-to-reorder (kanban #615): the bar hands back the real tabs in
           their new order; new-tab launcher pills stay appended after them. */
        onReorder={(orderedIds) => {
          setOpenTabIds((prev) => {
            // The bar reorders the FULL tab list, so `orderedIds` ALREADY
            // contains the new-tab launcher pills. Re-appending prev's new-tab
            // ids on top of that duplicated them — duplicate ids collide on
            // React keys (dead, unclickable/uncloseable pills) and COMPOUND on
            // every drag event, spawning endless junk tabs (#620). Strip the
            // new-tab ids out of the incoming order, then append the UNIQUE
            // launcher ids once so they stay last.
            const newTabIds = [...new Set(prev.filter((id) => isNewTabId(id)))];
            const realOrdered = orderedIds.filter((id) => !isNewTabId(id));
            return [...realOrdered, ...newTabIds];
          });
        }}
        /* Allow closing a new-tab launcher pill only when at least one
           real tab is also open. If the launcher is the only pill we
           hide its X — the bar must never read as empty (any close that
           would empty the bar auto-respawns a launcher anyway, see the
           onTabClose handler below). */
        allowNewTabClose={tabs.some((t) => !isNewTabId(t.id))}
        onTabClose={(closedId) => {
          /* Where to land if the ACTIVE tab is the one closing: its right
             neighbour, or its left when it was last (Chrome's rule), read
             off the bar exactly as displayed. It used to be the first tab
             whatever was closed. Computed before anything is removed. */
          const landOn = closedId === activeTabId ? tabNeighbour(tabs, closedId) : undefined;

          /* Drop the closing tab's kept-alive body FIRST, so whatever it
             had mounted (Site tree's opened page + its live iframe, a
             gallery, a settings form) is gone for good rather than being
             restored the next time the tab — or the whole right panel —
             is reopened.
             Two exceptions:
               • the Library two-stage close below KEEPS the pill (it only
                 clears the artifact), so its body must stay mounted;
               • several launcher pills share the single 'new-tab' slot, so
                 it's only evicted when the last of them closes. */
          const libraryKeepsPill = closedId === 'library' && !!artifactPreview && !isCodeArtifact;
          const lastNewTab = !isNewTabId(closedId)
            || openTabIds.filter(isNewTabId).length <= 1;
          if (!libraryKeepsPill && lastNewTab) {
            const closingSlot = slotForTabId(closedId);
            if (closingSlot) dropMountedBody(closingSlot);
          }

          /* Closing the Code tab → bounce to the Files (Library) tab so
             the user can keep browsing more files. The Code pill is
             removed; if Library isn't already in the bar it's added so
             there's somewhere to land. Any open code artifact is also
             cleared since its host tab is going away. */
          if (closedId === 'code') {
            if (artifactPreview && isCodeArtifact) closeArtifactPreview();
            setOpenTabIds((prev) => {
              const realTabs = prev.filter((id) => !isNewTabId(id) && id !== 'code');
              const newTabs = prev.filter((id) => isNewTabId(id));
              if (!realTabs.includes('library')) realTabs.push('library');
              return [...realTabs, ...newTabs];
            });
            setSelectedTabId('library');
            setActiveRightPanel('media');
            setRightPanelOpen(true);
            return;
          }

          /* Closing a doc pill — remove just that doc from openedDocs.
             Other doc tabs and the artifactPreview/Code tab are
             unaffected. activeDocId moves to the next remaining doc, or
             null if none — handled inside closeDocFile. */
          if (closedId.startsWith('doc:')) {
            closeDocFile(closedId.slice(4));
            if (landOn) handleTabClick(landOn);
            return;
          }

          /* Closing a skill detail pill — remove just that skill from
             openedSkills. activeSkillId moves to the next remaining
             skill, or null if none (handled inside closeSkillTab). */
          if (closedId === ASSISTANT_TAB_ID) {
            setAssistantTabOpen(false);
            setAssistantTabActive(false);
            if (landOn) handleTabClick(landOn);
            return;
          }

          if (closedId.startsWith('skill:')) {
            closeSkillTab(closedId.slice(6));
            if (landOn) handleTabClick(landOn);
            return;
          }

          /* Closing a code-file pill — remove just that file from
             openedCode. activeCodeId moves to the next remaining file, or
             null if none (handled inside closeCodeTab). */
          if (closedId.startsWith('code:')) {
            closeCodeTab(closedId.slice(5));
            if (landOn) handleTabClick(landOn);
            return;
          }

          /* Closing Library while a non-code artifact is open keeps the
             pill but drops the artifact — same "first X clears artifact,
             second X removes the tab" two-stage close. */
          if (closedId === 'library' && artifactPreview && !isCodeArtifact) {
            closeArtifactPreview();
            setActiveRightPanel('media');
            setRightPanelOpen(true);
            return;
          }

          /* Closing a new-tab pill: remove it. If that empties the bar,
             auto-spawn a fresh new-tab pill so the launcher stays the
             default landing surface — the user explicitly asked for the
             bar to never read as empty, with the launcher as the
             always-available fallback. */
          if (isNewTabId(closedId)) {
            const filtered = openTabIds.filter((id) => id !== closedId);
            const remaining = filtered.length === 0 ? [spawnNewTabId()] : filtered;
            setOpenTabIds(remaining);
            /* A neighbour first. Doc, skill and code pills are not in
               openTabIds, so an "empty" openTabIds can still leave them on
               the bar; only when this was the last pill of any kind does the
               freshly spawned launcher become the place to go. */
            if (landOn) handleTabClick(landOn);
            else if (filtered.length === 0 && tabs.length <= 1) handleTabClick(remaining[0]);
            return;
          }

          /* Real-tab close path — remove the pill; if that empties the
             bar, auto-spawn a fresh "New tab" pill so the chrome isn't
             blank (the original behavior the user asked for). */
          const remaining = openTabIds.filter((id) => id !== closedId);
          const nextOpen = remaining.length === 0 ? [spawnNewTabId()] : remaining;
          setOpenTabIds(nextOpen);

          /* Closing the active pill lands on its neighbour, as above; closing
             the last pill of all lands on the auto-spawned launcher. Closing
             an inactive pill leaves the user where they are. */
          if (landOn) handleTabClick(landOn);
          else if (remaining.length === 0 && tabs.length <= 1) handleTabClick(nextOpen[0]);
        }}
        onAddTab={tabs.some((t) => isNewTabId(t.id))
          ? undefined
          : () => {
              /* "+" always collapses to a single "New tab" pill at the end
                 of the bar. Any existing new-tab pills are removed first,
                 then a fresh one is appended after the real tabs — matches
                 the "all tabs closed → single new-tab" behavior so the new
                 tab always lands at the last position predictably. */
              const newId = spawnNewTabId();
              setOpenTabIds((prev) => [
                ...prev.filter((id) => !isNewTabId(id)),
                newId,
              ]);
              setSelectedTabId(newId);
              /* Clear any active doc/skill — same as handleTabClick. Without
                 this, the `activeTabId` resolver (which checks activeDocId /
                 activeSkillId BEFORE the 'new-tab' branch) keeps the open doc
                 active, so the freshly spawned tab never displays — it stays
                 stuck on the doc. */
              setActiveDocId(null);
              setActiveSkillId(null);
              setActiveCodeId(null);
              setAssistantTabActive(false);
              setActiveRightPanel('new-tab');
              setRightPanelOpen(true);
            }}
      />
      {/* Body wrapper clips instead of scrolling: every panel below is `h-full`
          and owns its own internal scroll (launcher list, Settings, etc.), and
          the preview panels scale their iframe to fit. With `overflow-y-auto`
          here, shrinking the preview (when the in-flow Tasks panel expands)
          briefly overflowed and flashed a body-level scrollbar over the iframe
          — `overflow-hidden` lets the preview re-scale cleanly with no scrollbar. */}
      <div
        className="flex-1 min-h-0 overflow-hidden"
        /* Single-cell grid: every kept panel occupies the same cell, so they
           stack without absolute positioning (see the keep-alive note above).
           minmax(0, 1fr) pins the cell to the container instead of letting a
           tall panel grow the row. */
        style={{
          display: 'grid',
          gridTemplateColumns: 'minmax(0, 1fr)',
          gridTemplateRows: 'minmax(0, 1fr)',
        }}
      >
        {mountedBodies.map(({ slot, node }) => {
          const isActive = slot === bodySlot;
          return (
            <div
              key={slot}
              aria-hidden={isActive ? undefined : true}
              /* `ewb-rp-slot` carries the belt-and-braces rule in chat.css:
                 while this wrapper is aria-hidden, EVERY descendant is forced
                 back to `visibility: inherit`. CSS `visibility: visible` on a
                 child overrides a hidden ancestor, so any panel that set it to
                 mean "not hidden by my own state" kept painting over the tab
                 actually on screen. The offenders are fixed at the source; this
                 stops the next one from silently doing it again. */
              className="ewb-rp-slot h-full w-full min-h-0 overflow-hidden"
              style={{
                gridArea: '1 / 1',
                visibility: isActive ? undefined : 'hidden',
                pointerEvents: isActive ? undefined : 'none',
              }}
            >
              {node}
            </div>
          );
        })}
      </div>

    </div>
  );
}

/* ─────────────────────────── Bodies ─────────────────────────── */

/** Default body — current usage / credits / agent details. */
function ActivityBody(_: {
  usage: ReturnType<typeof useChat>['usage'];
  currentAgent: ReturnType<typeof useChat>['currentAgent'];
}) {
  const { t } = useT();
  /* The Usage panel (model/cost/tokens) was removed per design. When the
     Preview tab has nothing to show (no page, widget, browser, or artifact
     preview), surface a plain empty state instead of leaving the panel
     blank — the user said "show any text if not preview". */
  return (
    <div className="flex flex-col items-center justify-center text-center px-6 py-16 gap-1">
      <p
        style={{
          fontFamily: 'Geist, Inter Tight, ui-sans-serif, system-ui',
          fontWeight: 500,
          fontSize: 14,
          lineHeight: '20px',
          color: 'var(--text-muted)',
        }}
      >
        {t('shell.rightPanel.noPreview')}
      </p>
      <p
        style={{
          fontFamily: 'Geist, Inter Tight, ui-sans-serif, system-ui',
          fontWeight: 400,
          fontSize: 12,
          lineHeight: '18px',
          color: 'var(--text-placeholder)',
        }}
      >
        {t('shell.rightPanel.noPreviewHint')}
      </p>
    </div>
  );
}

