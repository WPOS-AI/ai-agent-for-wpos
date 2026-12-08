import * as React from 'react';
import { applyAppDirection, appDirection, inlineX, portalRoot, wordpressDirection } from '../utils/direction';
import type { TextDirectionPreference } from '../types/settings';
import { getLanguage, setLanguage } from '../i18n';
import { effectiveDirection, matchLanguage } from '../i18n/languages';
import { useT } from '../i18n/react';
import { setAnalyticsEnabled } from '../utils/analytics';
import { t as translate } from '../i18n';
import { LanguagePicker } from './settings/LanguagePicker';
import { dashboardUrl, dashboardHost } from '../utils/dashboardUrl';
import { ConfirmDialog } from './modals/ConfirmDialog';
import { useComposioConnect } from '../hooks/useComposioConnect';
import { useFreePlanConnectorLock } from '../hooks/useFreePlanConnectorLock';
import { useConnectorDisconnect } from '../hooks/useConnectorDisconnect';
import { useFirstRunPreference } from '../hooks/useFirstRunPreference';
import {
  useComposioCatalog,
  useComposioConnections,
  useComposioAuthConfigs,
  useFirstPartyStatuses,
  setFirstPartyStatuses,
  patchFirstPartyStatus,
} from '../hooks/useConnectorStore';
import { createPortal } from 'react-dom';
import { connectorMatches, connectorSearchRank } from './connectorSearch';
import { useMemberPermissions } from '../hooks/useMemberPermissions';
import {
  Blocks, Globe, BookOpen, Palette, LayoutGrid, FileText,
  ImageIcon, Code2, Search, Database, Sparkles, Monitor,
  Gauge, PenTool, HardHat, BrainCircuit, Telescope, Globe2,
  X, ArrowUpRight, Eye, EyeOff, Copy, Check,
  RefreshCw, MoveRight, ShieldCheck, Trash2,
} from 'lucide-react';
import type { HandoffState, HandoffPatchInput } from '../types/settings';
import {
  PANEL_CAPABILITIES,
  PANEL_KEYS,
  hiddenSubPermissionKeys,
  type PanelKey,
  type SubPermissionKey,
} from '../constants/panelCapabilities';
import { usePanelPreview } from '../hooks/usePanelPreview';
import { HandoffPermissions } from './settings/HandoffPermissions';
import { useSubPermission } from '../hooks/useSubPermission';

/* Verbatim Figma SVG icons for the Connectors tab — node 5506:1733.
   Paths are unedited from Figma export, retargeted to currentColor so
   the parent text color drives the stroke. */
function IconFilterLines() {
  /* Figma 5639:24807 filter-lines, 16×16 */
  return (
    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden>
      <path d="M4 8H12M2 4H14M6 12H10" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}
function IconLink02() {
  /* Figma 5625:24552 link-02, 15×15 */
  return (
    <svg width="15" height="15" viewBox="0 0 15 15" fill="none" aria-hidden>
      <path d="M5.625 10.625H4.375C2.64911 10.625 1.25 9.22589 1.25 7.5C1.25 5.77411 2.64911 4.375 4.375 4.375H5.625M9.375 10.625H10.625C12.3509 10.625 13.75 9.22589 13.75 7.5C13.75 5.77411 12.3509 4.375 10.625 4.375H9.375M4.375 7.5L10.625 7.5" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}
function IconLinkBroken01() {
  /* Figma 5642:24823 link-broken-01, 15×15 */
  return (
    <svg width="15" height="15" viewBox="0 0 15 15" fill="none" aria-hidden>
      <path d="M5.625 2.5V1.25M9.375 12.5V13.75M2.5 5.625H1.25M12.5 9.375H13.75M3.07138 3.07138L2.1875 2.1875M11.9286 11.9286L12.8125 12.8125M7.5 11.0355L6.17417 12.3614C5.19786 13.3377 3.61495 13.3377 2.63864 12.3614C1.66233 11.385 1.66233 9.80214 2.63864 8.82582L3.96447 7.5M11.0355 7.5L12.3614 6.17417C13.3377 5.19786 13.3377 3.61495 12.3614 2.63864C11.385 1.66233 9.80214 1.66233 8.82582 2.63864L7.5 3.96447" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

/* Intercom brand mark — Composio's public catalog `logo_url` for the
   `intercom` toolkit serves a lighter/outdated blue variant that doesn't
   match Intercom's actual dark-navy fingerprint mark. Bundled inline so the
   Connectors row shows the correct brand icon regardless of what the catalog
   API returns. The account dashboard (user-app) renders this same mark for
   Intercom so both surfaces match — see ConnectorsClient's IntercomIcon. */
function IconIntercomBrand() {
  return (
    <div
      className="flex items-center justify-center shrink-0"
      /* Brand mark: white bars need a dark chip in BOTH themes (Intercom's own
         badge is white-on-black); a themeable surface turned it invisible in
         light. #242424 == the dark --surface-hover, so dark is unchanged. */
      /* Intercom's navy, #1F2533, the tile the account dashboard draws: this
         was #242424, a grey, so the mark differed between the two. Fixed, not
         a theme token: white on navy reads in both themes. */
      style={{ width: 35, height: 35, borderRadius: 6, backgroundColor: '#1F2533' }}
    >
      <svg width="19" height="19" viewBox="0 0 20 20" fill="none" aria-hidden>
        <rect x="0" y="3.5" width="2.6" height="13" rx="1.3" fill="#fff" />
        <rect x="4.5" y="1.5" width="2.6" height="17" rx="1.3" fill="#fff" />
        <rect x="9" y="0.5" width="2.6" height="19" rx="1.3" fill="#fff" />
        <rect x="13.5" y="1.5" width="2.6" height="17" rx="1.3" fill="#fff" />
        <rect x="18" y="3.5" width="2.6" height="13" rx="1.3" fill="#fff" />
      </svg>
    </div>
  );
}

/* Per-slug icon overrides for toolkits where Composio's catalog logo_url
   doesn't match their actual current brand mark. Keyed by normalized
   (lowercase) slug. Checked before logoUrl in ComposioToolkitIconStatic. */
const COMPOSIO_ICON_OVERRIDES: Record<string, () => React.ReactElement> = {
  intercom: IconIntercomBrand,
};
import { useChat } from '../context/ChatContext';
import { isCodexChoice } from '../utils/modelHandshake';
import { useSettings } from '../hooks/useSettings';
import { getWebSocketService } from '../services/websocket';
import { useTheme } from '../hooks/useTheme';
import { cn } from '../utils/cn';
import { connectorBlurb } from '../utils/connectorBlurbs';
import { handoffPrereqMessage } from '../utils/handoffPrereq';
import { isHandoffLocked } from '../utils/handoff';
// Follow-edits toggle is hidden from Preferences (always on by default).
// import { setFollowEditsEnabled } from '../utils/visualEdits';
// import { useFollowEditsEnabled } from '../hooks/useVisualEditFollower';
import { ComposioSetupModal } from './modals/ComposioSetupModal';
import { HostingConnectorRows, useHostingEntries, type HostingEntry } from './settings/HostingConnectors';
import { CookingLoader } from './panels/CookingLoader';
import {
  isConnectorHiddenByFlag,
  getCachedComposioCatalog,
  getCachedComposioConnections,
  getCachedComposioAuthConfigs,
  composioConnectionsNeedFetch,
  refreshComposioConnections,
  refreshComposioAuthConfigs,
  invalidateComposioConnections,
  invalidateComposioAuthConfigs,
} from '../services/composioApi';
import {
  getCachedSettingsSnapshot,
  refreshSettingsSnapshot,
  invalidateSettingsSnapshot,
} from '../services/settingsApi';
import { connectorFocusBus, type ConnectorFocusTarget } from '../services/connectorFocusBus';
import { seoEngineApi, privacyApi, type SeoEngineState } from '../services/api';
import {
  SettingsCard,
  SettingsRowTitle,
  SettingsRow,
  SettingsSegmented,
  SettingsStatusBadge,
  SettingsInputBox,
} from './settings/primitives';
import { NativeWidgetsSection } from './settings/NativeWidgetsSection';
import { ReferralsContent } from './settings/ReferralsContent';
import { McpConnectContent, mcpConnectUrl } from './settings/McpConnectContent';
import { canSeeReferrals } from '../constants/referral';
import { API_HOST, LEGACY_ID_WORD, MCP_SERVER_ACF, TOOL_DIVI_LIST_WIDGETS } from '../constants/legacyProtocol';

/**
 * Settings panel — two-column layout: vertical nav (left) + content (right).
 * Figma node 1795:7783 (Settings > Preferences).
 */

interface SettingsPanelProps {
  onClose: () => void;
  initialTab?: SettingsTab;
}

/* `connectors` stays on the SettingsTab union because the Settings page
   still accepts it as a valid `initialTab` (legacy deep-links like
   `?settings=connectors` from App.tsx redirect through here). It just
   isn't rendered as a top-nav tab anymore — Connectors has its own
   right-panel view, so showing it again here was a duplicate entry. */
type SettingsTab = 'preferences' | 'connectors' | 'handoff' | 'account' | 'usage' | 'agents' | 'referrals' | 'mcpConnect';

const TABS: { id: SettingsTab; labelKey: string }[] = [
  { id: 'preferences', labelKey: 'settings.panel.tabs.preferences' },
  { id: 'account', labelKey: 'settings.panel.tabs.account' },
  { id: 'usage', labelKey: 'settings.panel.tabs.usage' },
  { id: 'referrals', labelKey: 'settings.panel.tabs.referrals' },
  // Free edition only (wposConfig.mcpConnect): connect Claude / ChatGPT / Cursor via the hosted MCP.
  { id: 'mcpConnect', labelKey: 'settings.panel.tabs.mcpConnect' },
  { id: 'handoff', labelKey: 'settings.panel.tabs.handoff' },
];

export function SettingsPanel({ onClose, initialTab }: SettingsPanelProps) {
  const { usage } = useChat();
  const { t: tr } = useT();
  /* `connectors` is no longer rendered as a Settings sub-tab — it has
     its own right-panel view. Any caller that still hands us
     `initialTab='connectors'` (legacy deep-links, callers that haven't
     migrated yet) silently falls back to 'preferences' so the page
     doesn't open with no visible tab highlighted. */
  /* The Handoff tab is the handover's own controls — the panel switches and
     the Disable form. Granting a client the Settings panel must never hand
     them that, which is what the switch's own subtitle promises ("The Handoff
     tab stays locked either way").

     This used to be free: the whole Settings panel was refused to anyone
     behind a handover, so the tab could not be reached. Now that Settings is
     a switch an agency can turn ON for a client, the tab needs its own gate —
     otherwise the one grant that is supposed to expose preferences and usage
     also exposes the controls that would let the client lift the handover. */
  /* TWO REASONS THE HANDOFF TAB CAN BE ABSENT, and they are different facts.
     `isHandoffLocked` is about this BROWSER — somebody behind a handover must
     not reach the controls that lift it. The grant is about this MEMBER: the
     workspace owner decides who may hand sites over at all, and the dashboard
     withholds the same switch from its own site menu. Either one hides the tab;
     only the second survives the handover being lifted.

     Unknown counts as allowed — '' on a cold start, and absent entirely on a
     backend that predates the field — so the panel keeps its old behaviour
     rather than vanishing while a licence response is still in flight. */
  /* LIVE, not read once at render. These came from wp_localize_script, which
     only changes on a page load - so an owner who switched Handoff off watched
     the operator keep the tab until they happened to reload. The hook seeds
     from that same config so the first paint is unchanged, then keeps it
     current. Presentation only either way: the routes refuse on their own. */
  const memberPerms = useMemberPermissions();
  const canHandoff = memberPerms.canHandoff !== '0';
  const handoffTabLocked = isHandoffLocked() || !canHandoff;
  /* Referrals is the OWNER's invite link — rewards land in the account that
     pays. canSeeReferrals hides it from members and from anyone behind a
     handover (a client must not be handed the agency's link). */
  const referralsHidden = !canSeeReferrals(memberPerms);
  /* "AI clients" exists only where the build offers the hosted MCP (the free
     edition sets wposConfig.mcpConnect). Withheld behind a handover like the
     Handoff tab: it is about connecting the account's own AI apps. */
  const mcpConnectHidden = !mcpConnectUrl() || isHandoffLocked();
  /* The agency's per-tab sub-permissions (Handoff → Settings → …). Empty for
     anyone not behind the handover, so this only ever narrows a client. */
  const previewing = usePanelPreview();
  const hiddenSubs = React.useMemo(() => hiddenSubPermissionKeys(), [previewing]);
  const tabWithheld = (t: SettingsTab) =>
    hiddenSubs.includes(`settings.${t}` as SubPermissionKey);
  const visibleTabs = React.useMemo(
    () => TABS.filter((t) => {
      if (handoffTabLocked && t.id === 'handoff') return false;
      if (referralsHidden && t.id === 'referrals') return false;
      if (mcpConnectHidden && t.id === 'mcpConnect') return false;
      if (tabWithheld(t.id)) return false;
      return true;
    }),
    // eslint-disable-next-line react-hooks/exhaustive-deps
    [handoffTabLocked, referralsHidden, mcpConnectHidden, hiddenSubs]
  );

  const normalize = (t: SettingsTab | undefined): SettingsTab => {
    /* Fall back to the first tab still on offer, not blindly 'preferences' —
       the agency may have withheld Preferences itself. */
    const fallback = visibleTabs[0]?.id ?? 'preferences';
    // Keep legacy AI Agents deep links on a visible tab while access UI is hidden.
    if (t === 'agents') return fallback;
    if (t === 'connectors' || !t) return tabWithheld('preferences') ? fallback : 'preferences';
    /* Covers the deep link as well as the nav: ?settings=handoff is a URL
       anyone can type. */
    if (t === 'handoff' && handoffTabLocked) return fallback;
    if (t === 'referrals' && referralsHidden) return fallback;
    if (t === 'mcpConnect' && mcpConnectHidden) return fallback;
    if (tabWithheld(t)) return fallback;
    return t;
  };
  const [activeTab, setActiveTab] = React.useState<SettingsTab>(normalize(initialTab));

  // Sync tab when initialTab prop changes
  React.useEffect(() => {
    if (initialTab) setActiveTab(normalize(initialTab));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [initialTab]);

  /* ── Context window data — uses sessionTotals (same source as status bar) ── */
  const totalTokens = usage?.sessionTotals?.totalInputTokens || 0;

  const contextPct = React.useMemo(() => {
    if (!usage?.contextWindow || !totalTokens) return 0;
    return Math.min(100, Math.round((totalTokens / usage.contextWindow) * 100));
  }, [usage?.contextWindow, totalTokens]);

  const contextWindowSize = usage?.contextWindow || 0;


  return (
    <div className="flex flex-col h-full select-none overflow-y-auto settings-overlay-scroll" style={{ scrollbarGutter: 'stable' }}>
      {/* ── Content container ──
          Fills the right-panel column width. It previously capped at a fixed
          1022px and centered (`margin: 0 auto`), which left big empty margins
          on BOTH sides once the panel was dragged wider than 1022px. Using the
          full column width keeps the cards flush with the panel at any size. */}
      <div style={{ width: '100%', padding: '0 24px', boxSizing: 'border-box' }}>
        {/* ── Stacked layout: horizontal nav row on top + content below.
            Parent flips to flex-col so the nav stretches across the
            available width and the content flows under it. The "Settings"
            title was removed; keep a 40px top gap so the nav isn't flush
            against the panel's top edge. */}
        <div className="flex flex-col" style={{ marginTop: 40, gap: 24 }}>
          {/* Horizontal nav — flex row of semantic <button> items. Active
              item carries a subtle B4-DM pill with a 1px B6-DM border and
              bright G3-DM text; inactive items sit on transparent bg with
              dim text (#6E6E73) and brighten on hover via
              `.ewb-settings-nav-item:hover` in globals.css. `data-styled`
              opts out of WP admin's button reset. */}
          <nav
            className="shrink-0 flex"
            /* Single row — tabs never wrap onto a second line (Handoff used to
               drop below). Narrow panels scroll the row horizontally instead.
               overflowX makes this a clip box, so padding 4 / margin -4 leaves
               room for the 2px + 2px-offset focus ring without moving layout. */
            style={{ gap: 4, flexWrap: 'nowrap', overflowX: 'auto', scrollbarWidth: 'none', padding: 4, margin: -4 }}
            aria-label={tr('settings.panel.navAriaLabel')}
          >
            {visibleTabs.map((tab) => {
              const active = activeTab === tab.id;
              return (
                <button
                  key={tab.id}
                  type="button"
                  data-styled
                  onClick={() => setActiveTab(tab.id)}
                  aria-current={active ? 'page' : undefined}
                  className={cn(
                    'cursor-pointer',
                    'ewb-settings-nav-btn',
                    !active && 'ewb-settings-nav-item',
                  )}
                  style={{
                    display: 'flex',
                    alignItems: 'center',
                    justifyContent: 'center',
                    /* No fixed width — each pill hugs its label with
                       14px L/R padding so the bar reads as a chip rack. */
                    height: 36,
                    borderRadius: 8,
                    padding: '0 14px',
                    whiteSpace: 'nowrap',
                    backgroundColor: active ? 'var(--border-composer)' : 'transparent',
                    border: `1px solid ${active ? 'var(--border-composer)' : 'transparent'}`,
                    // Read by .ewb-settings-nav-btn:focus/:active in globals.css —
                    // the global `button:focus { border-color: inherit !important }`
                    // reset (added to kill WP admin's blue focus glow) would
                    // otherwise blow away this border-color on click and inherit
                    // the ambient (light) text color instead, flashing a white ring.
                    ['--ewb-tab-border' as any]: active ? 'var(--border-composer)' : 'transparent',
                    boxSizing: 'border-box',
                    flexShrink: 0,
                    transition:
                      'background-color 140ms ease, border-color 140ms ease, color 140ms ease',
                  }}
                >
                  <span
                    style={{
                      fontFamily: 'Geist, Inter Tight, ui-sans-serif, system-ui',
                      fontSize: 15,
                      lineHeight: '20px',
                      fontWeight: 500,
                      color: active ? 'var(--text-muted)' : '#6E6E73',
                      whiteSpace: 'nowrap',
                      transition: 'color 140ms ease',
                    }}
                  >
                    {tr(tab.labelKey)}
                  </span>
                </button>
              );
            })}
          </nav>

          {/* Content area — original Figma width 736; switched to
              flex:1 with min-width:0 so it shrinks gracefully when the
              right-panel column is narrower than 736+186+gap. */}
          <div style={{ flex: 1, minWidth: 0 }}>
            {activeTab === 'preferences' && !tabWithheld('preferences') && (
              <PreferencesContent
                totalTokens={totalTokens}
                contextWindowSize={contextWindowSize}
                contextPct={contextPct}
              />
            )}
            {/* onClose so Chat preview can dismiss Settings on its way in —
                Settings is one of the panels a handover can withhold. */}
            {activeTab === 'handoff' && !handoffTabLocked && <HandoffContent onClose={onClose} />}
            {activeTab === 'account' && !tabWithheld('account') && <AccountContent />}
            {/* Connectors graduated to its own right-panel view; the
                Settings → Connectors sub-tab was removed. ConnectorsPanel
                (this file's named export) is what RightPanel mounts now. */}
            {activeTab === 'usage' && !tabWithheld('usage') && <UsageContent />}
            {activeTab === 'referrals' && !referralsHidden && !tabWithheld('referrals') && <ReferralsContent />}
            {activeTab === 'mcpConnect' && !mcpConnectHidden && !tabWithheld('mcpConnect') && <McpConnectContent />}
          </div>
        </div>
      </div>

      {/* Bottom padding for scroll */}
      <div className="shrink-0" style={{ height: 100 }} />
    </div>
  );
}


/* ── Preferences Tab Content ───────────────────────────────────── */
/* Figma node 1694:1567 — all spacing calculated from metadata    */

export function PreferencesContent({
  totalTokens,
  contextWindowSize,
  contextPct,
}: {
  totalTokens: number;
  contextWindowSize: number;
  contextPct: number;
}) {
  const { defaultModel, setDefaultModel, defaultModelReady, autoPlan, setAutoPlan, autoAllowTools, setAutoAllowTools, autoAllowGated, setAutoAllowGated, clearContext, compactConversation, isCompacting } = useChat();
  const { enabled: firstRunEnabled, setEnabled: setFirstRunEnabled } = useFirstRunPreference();
  const settings = useSettings();
  const { preference: themePreference, setPreference: setThemePreference } = useTheme();
  const [cleared, setCleared] = React.useState(false);
  const [confirmClear, setConfirmClear] = React.useState(false);
  // const followEdits = useFollowEditsEnabled(); — toggle hidden, see below

  // Map model to UI mode names. 'quick' (haiku) was sunset 2026-05-05 — see
  // ChatInput.tsx for the rationale. Stale model='haiku' values fall through
  // to 'balanced' here so the segmented control still highlights something
  // sensible while the backend silently rewrites the request to 'sonnet'.
  // Frontier (Fable 5) removed 2026-06-13: a saved 'fable'/'fable-1m'
  // preference falls through to the Expert tier here, matching the backend
  // downgrade and the ChatContext migration on read.
  // This is the ACCOUNT default for new chats, not the current chat's picker:
  // changing it must never move the open chat to another model.
  const defaultMode = defaultModel === 'opus' ? 'expert' : 'balanced';
  const defaultIsCodex = defaultModel !== null && isCodexChoice(defaultModel);
  const handleModeChange = (mode: 'expert' | 'balanced') => {
    setDefaultModel(mode === 'expert' ? 'opus' : 'sonnet');
  };

  // Server-backed prefs — null while loading, never blocks UI render.
  const preferredEditor = settings.data?.preferred_editor ?? 'gutenberg';
  // Opt-in: unknown (still loading) reads as off.
  const analyticsEnabled = settings.data?.analytics_enabled ?? false;
  // Undefined = an older PHP without the setting: hide the row.
  const removeDataOnUninstall = settings.data?.remove_data_on_uninstall;
  const indexNowEnabled = settings.data?.seo_indexnow_enabled;
  // Undefined = an older PHP without the setting: hide the row.
  const svgUploadsEnabled = settings.data?.svg_uploads_enabled;
  // QA ST-04: Elementor can't be picked while it isn't active. Unknown (an
  // older PHP snapshot without the flag) leaves both options open.
  const elementorMissing = settings.data?.elementor_active === false;

  const handleEditorChange = (next: 'gutenberg' | 'elementor') => {
    if (preferredEditor === next || !settings.data) return;
    // Once WP has persisted it, push it to the backend over the socket:
    // the setup_mcp_for_site handshake stores it on the site and restarts the
    // agent (deferred if a turn is streaming), so the very next message uses
    // the new builder — no reload. update() rolls the UI back on failure.
    settings.update({ preferred_editor: next }).then(
      () => {
        try {
          const ws = getWebSocketService();
          ws.setPreferredEditor(next);
          ws.refreshMcpForConnector();
        } catch { /* socket not up yet — the connect handshake sends it */ }
      },
      () => {},
    );
  };
  const handleAnalyticsChange = (v: boolean) => {
    if (analyticsEnabled === v || !settings.data) return;
    // Off means off now, before the save lands: browser capture, the backend relay,
    // bug reports and early errors all stop. On waits for the save, so a failed save
    // never leaves capture running against a stored OFF; then it takes effect at
    // once too (no reload). A failed save puts the toggle back (useSettings) and
    // the capture state with it.
    if (!v) setAnalyticsEnabled(false);
    settings.update({ analytics_enabled: v }).then(
      () => { if (v) setAnalyticsEnabled(true); },
      () => { if (!v) setAnalyticsEnabled(true); },
    );
  };

  const handleRemoveDataChange = (v: boolean) => {
    if (removeDataOnUninstall === v || !settings.data) return;
    // update() rolls the toggle back if the save fails.
    settings.update({ remove_data_on_uninstall: v }).catch(() => {});
  };

  const handleIndexNowChange = (v: boolean) => {
    if (indexNowEnabled === v || !settings.data) return;
    settings.update({ seo_indexnow_enabled: v }).catch(() => {});
  };

  const handleSvgUploadsChange = (v: boolean) => {
    if (svgUploadsEnabled === v || !settings.data) return;
    // update() rolls the toggle back if the save fails.
    settings.update({ svg_uploads_enabled: v }).catch(() => {});
  };

  // Settings → Language and Layout direction, both per user and both applied
  // at once (no reload), put back if the save fails. The WordPress language is
  // never touched. 'auto' language = the WordPress user locale; 'auto'
  // direction = the selected language's direction (see effectiveDirection).
  //
  // Both work before the settings snapshot arrives (GET /settings can take
  // seconds while it probes connectors): the page config already carries the
  // saved choices, and saving needs no snapshot. Requiring one made the
  // picker show "Auto" for a user who had chosen French and silently ignore
  // clicks until the snapshot landed. The local pick shows at once.
  const { t } = useT();
  const cfg = window.wposConfig ?? window.wpchatNext;
  const [pickedDirection, setPickedDirection] = React.useState<TextDirectionPreference | null>(null);
  const [pickedLanguage, setPickedLanguage] = React.useState<string | null>(null);
  const directionPreference: TextDirectionPreference = pickedDirection ?? settings.data?.text_direction ?? cfg?.textDirectionPreference ?? 'auto';
  const languagePreference = pickedLanguage ?? settings.data?.ui_language ?? cfg?.uiLanguagePreference ?? 'auto';
  const wpDirection = settings.data?.wp_text_direction ?? wordpressDirection();
  const wpLocale = settings.data?.wp_locale ?? cfg?.wpLocale ?? 'en';
  const autoDirection = effectiveDirection('auto', languagePreference, wpDirection);
  const handleDirectionChange = (next: TextDirectionPreference) => {
    if (directionPreference === next) return;
    const before = { pick: pickedDirection, dir: appDirection() };
    setPickedDirection(next);
    applyAppDirection(effectiveDirection(next, languagePreference, wpDirection));
    settings.update({ text_direction: next }).catch(() => {
      setPickedDirection(before.pick);
      applyAppDirection(before.dir);
    });
  };
  const handleLanguageChange = (next: string) => {
    if (languagePreference === next) return;
    const before = { pick: pickedLanguage, lang: getLanguage(), dir: appDirection() };
    const lang = next === 'auto' ? (matchLanguage(wpLocale)?.code ?? 'en') : next;
    setPickedLanguage(next);
    void setLanguage(lang);
    applyAppDirection(effectiveDirection(directionPreference, next, wpDirection));
    settings.update({ ui_language: next }).then(
      () => {
        // The backend learns the language on the next site handshake.
        try { getWebSocketService().setUiLanguage(lang); } catch { /* socket not up yet */ }
      },
      () => { setPickedLanguage(before.pick); void setLanguage(before.lang); applyAppDirection(before.dir); },
    );
  };

  return (
    /* V1 card-row list — mirrors the Connectors tab. 10px between
       cards matches the ConnectorRow stack rhythm; each card sits on
       its own 1px var(--border-composer) border and lifts on hover. */
    <div className="flex flex-col" style={{ gap: 10 }}>
      <SettingsCard>
        <SettingsRowTitle title={t('settings.preferences.appearance.title')} subtitle={t('settings.preferences.appearance.subtitle')} />
        <SettingsSegmented
          ariaLabel={t('settings.preferences.appearance.title')}
          options={[
            { id: 'system', label: t('settings.preferences.appearance.system') },
            { id: 'dark', label: t('settings.preferences.appearance.dark') },
            { id: 'light', label: t('settings.preferences.appearance.light') },
          ] as const}
          value={themePreference}
          onChange={setThemePreference}
        />
      </SettingsCard>

      <SettingsCard>
        <SettingsRowTitle title={t('settings.language.title')} subtitle={t('settings.language.subtitle')} />
        <LanguagePicker value={languagePreference} wordpressLocale={wpLocale} onChange={handleLanguageChange} />
      </SettingsCard>

      <SettingsCard>
        <SettingsRowTitle
          title={t('settings.direction.title')}
          subtitle={t('settings.direction.subtitle', { dir: autoDirection.toUpperCase() })}
        />
        <SettingsSegmented
          ariaLabel={t('settings.direction.title')}
          options={[
            { id: 'auto', label: t('settings.direction.auto') },
            { id: 'ltr', label: t('settings.direction.ltr') },
            { id: 'rtl', label: t('settings.direction.rtl') },
          ] as const}
          value={directionPreference}
          onChange={handleDirectionChange}
        />
      </SettingsCard>

      <SettingsCard>
        <SettingsRowTitle title={t('settings.preferences.defaultMode.title')} subtitle={defaultIsCodex ? t('settings.preferences.defaultMode.codexSubtitle') : t('settings.preferences.defaultMode.subtitle')} />
        {/* Before the handshake `defaultModel` is the Claude fallback — showing
            the Expert/Balanced selector would flash Claude on a Codex workspace. */}
        {!defaultModelReady ? <span aria-busy="true" style={{ opacity: 0.5 }}>{t('common.loading')}</span>
          : defaultIsCodex ? <span>Codex</span>
          : defaultModel === null ? <span>{t('settings.preferences.defaultMode.unavailable')}</span>
          : <SettingsSegmented
              options={[
                { id: 'expert', label: t('settings.preferences.defaultMode.expert') },
                { id: 'balanced', label: t('settings.preferences.defaultMode.balanced') },
              ] as const}
              value={defaultMode}
              onChange={handleModeChange}
            />}
      </SettingsCard>

      <SettingsRow title={t('settings.preferences.autoPlan.title')} subtitle={t('settings.preferences.autoPlan.subtitle')}>
        <Toggle checked={autoPlan} onChange={setAutoPlan} label={t('settings.preferences.autoPlan.title')} />
      </SettingsRow>

      {/* The same flag "Allow all" on a permission prompt turns on, so it can be
          turned back off. Gated requests (msg.gate) still always ask. */}
      <SettingsRow title={t('settings.preferences.autoApprove.title')} subtitle={t('settings.preferences.autoApprove.subtitle')}>
        <Toggle checked={autoAllowTools} onChange={setAutoAllowTools} label={t('settings.preferences.autoApprove.title')} />
      </SettingsRow>

      {autoAllowTools && <SettingsRow title={t('settings.preferences.autoApproveGated.title')} subtitle={t('settings.preferences.autoApproveGated.subtitle')}>
        <Toggle checked={autoAllowGated} onChange={setAutoAllowGated} label={t('settings.preferences.autoApproveGated.title')} />
      </SettingsRow>}

      <SettingsRow title={t('settings.preferences.firstRun.title')} subtitle={t('settings.preferences.firstRun.subtitle')}>
        <Toggle checked={firstRunEnabled} onChange={setFirstRunEnabled} label={t('settings.preferences.firstRun.title')} />
      </SettingsRow>

      {/* Hidden: "Follow edits in Preview" is always on (its default — see
          getFollowEditsEnabled). Kept commented for easy restore.
      <SettingsRow
        title="Follow edits in Preview"
        subtitle="Outline the section the agent is changing and refresh just that section when it's done"
      >
        <Toggle checked={followEdits} onChange={setFollowEditsEnabled} label="Follow edits in Preview" />
      </SettingsRow> */}

      {/* Context window — stack card. Title block at top, token bar
          below, action buttons under that. Same chrome as a row card,
          just taller because the contents flow vertically. */}
      <SettingsCard layout="stack">
        <SettingsRowTitle title={t('settings.preferences.context.title')} subtitle={t('settings.preferences.context.subtitle')} />
        <div
          className="flex items-center justify-between"
          style={{
            marginTop: 14,
            height: 40,
            padding: '0 14px',
            borderRadius: 8,
            backgroundColor: 'var(--surface-composer)',
            border: '1px solid var(--border-composer)',
          }}
        >
          <span style={{ fontFamily: 'var(--font-content)', fontSize: 13 }}>
            <span className="font-semibold" style={{ color: 'var(--text-body)' }}>
              {totalTokens.toLocaleString()}
            </span>
            <span className="font-medium" style={{ color: 'var(--G1-DM)' }}>
              {' '}{t('settings.preferences.context.tokensOf', { total: contextWindowSize.toLocaleString() })}
            </span>
          </span>
          <span
            className="font-semibold"
            style={{ fontFamily: 'var(--font-content)', fontSize: 13, color: 'var(--text-body)' }}
          >
            {contextPct}%
          </span>
        </div>
        <div className="flex items-center" style={{ marginTop: 12, gap: 8 }}>
          {/* QA ST-02: this starts a fresh task; it does not wipe the open
              task's history (that stays, and stays billable, if reopened).
              Say so before doing it rather than reading "Cleared". */}
          <ActionButton
            label={cleared ? t('settings.preferences.context.startedFresh') : t('settings.preferences.context.clear')}
            onClick={() => setConfirmClear(true)}
          />
          {confirmClear && (
            <ConfirmDialog
              title={t('settings.preferences.context.confirmTitle')}
              message={t('settings.preferences.context.confirmMessage')}
              confirmLabel={t('settings.preferences.context.confirmLabel')}
              onConfirm={() => { setConfirmClear(false); clearContext(); setCleared(true); setTimeout(() => setCleared(false), 1500); }}
              onCancel={() => setConfirmClear(false)}
            />
          )}
          <ActionButton
            label={isCompacting ? t('settings.preferences.context.compacting') : t('settings.preferences.context.compact')}
            onClick={() => { if (!isCompacting) compactConversation(); }}
            disabled={isCompacting}
          />
        </div>
      </SettingsCard>

      <SettingsCard>
        <SettingsRowTitle
          title={t('settings.preferences.builder.title')}
          subtitle={elementorMissing
            ? t('settings.preferences.builder.elementorMissing')
            : t('settings.preferences.builder.subtitle')}
        />
        <SettingsSegmented
          ariaLabel={t('settings.preferences.builder.title')}
          options={[
            { id: 'gutenberg', label: 'Gutenberg' },
            elementorMissing
              ? { id: 'elementor', label: 'Elementor', disabled: true, hint: t('settings.preferences.builder.elementorHint') }
              : { id: 'elementor', label: 'Elementor' },
          ]}
          value={elementorMissing ? 'gutenberg' : (preferredEditor as 'gutenberg' | 'elementor')}
          onChange={handleEditorChange}
          width={220}
        />
      </SettingsCard>

      {/* Atomic (native V4) widgets are full-only: in the free edition their REST route is absent. */}
      {(window as any).wposConfig?.features?.atomic_widgets !== false && <NativeWidgetsSection />}

      <SettingsRow
        title={t('settings.preferences.analytics.title')}
        subtitle={t('settings.preferences.analytics.subtitle')}
      >
        <Toggle checked={analyticsEnabled} onChange={handleAnalyticsChange} label={t('settings.preferences.analytics.title')} />
      </SettingsRow>

      {svgUploadsEnabled !== undefined && (
        <SettingsRow
          title={t('settings.preferences.svgUploads.title')}
          subtitle={t('settings.preferences.svgUploads.subtitle')}
        >
          <Toggle checked={svgUploadsEnabled} onChange={handleSvgUploadsChange} label={t('settings.preferences.svgUploads.title')} />
        </SettingsRow>
      )}

      <UserListPrivacyRow />

      {indexNowEnabled !== undefined && (
        <SettingsRow
          title={t('settings.preferences.indexNow.title')}
          subtitle={t('settings.preferences.indexNow.subtitle')}
        >
          <Toggle checked={indexNowEnabled} onChange={handleIndexNowChange} label={t('settings.preferences.indexNow.title')} />
        </SettingsRow>
      )}

      {removeDataOnUninstall !== undefined && (
        <SettingsRow
          title={t('settings.preferences.removeData.title')}
          subtitle={t('settings.preferences.removeData.subtitle')}
        >
          <Toggle checked={removeDataOnUninstall} onChange={handleRemoveDataChange} label={t('settings.preferences.removeData.title')} />
        </SettingsRow>
      )}

      <AgentSeoEngineSection />
    </div>
  );
}

/* ── Keep user list private (PG-095) ──────────────────────────────
   Site-wide switch on wpcursor-ewb/v2/privacy, off by default. Hidden
   until the GET answers (an older plugin, or a user who may not manage
   options, never sees it). Rolled back if the save fails, with the reason
   (the POST goes through the licence and domain-lock gate; the GET does not). */
export function UserListPrivacyRow() {
  const { t } = useT();
  const { pushNotification } = useChat();
  const [on, setOn] = React.useState<boolean | null>(null);
  const [busy, setBusy] = React.useState(false);

  React.useEffect(() => {
    let alive = true;
    privacyApi.get()
      .then((p) => { if (alive && typeof p?.hide_user_list === 'boolean') setOn(p.hide_user_list); })
      .catch(() => {});
    return () => { alive = false; };
  }, []);

  if (on === null) return null;

  const handleChange = async (v: boolean) => {
    if (busy || v === on) return;
    const prev = on;
    setOn(v);
    setBusy(true);
    try {
      const next = await privacyApi.setHideUserList(v);
      if (typeof next?.hide_user_list === 'boolean') setOn(next.hide_user_list);
    } catch (e: unknown) {
      setOn(prev);
      const reason = e instanceof Error && e.message ? e.message : '';
      pushNotification({
        id: 'privacy-save-failed',
        type: 'error',
        message: reason
          ? t('settings.preferences.hideUserList.saveFailed', { reason })
          : t('settings.preferences.hideUserList.saveFailedGeneric'),
      });
    } finally {
      setBusy(false);
    }
  };

  return (
    <SettingsRow
      title={t('settings.preferences.hideUserList.title')}
      subtitle={t('settings.preferences.hideUserList.subtitle')}
    >
      <Toggle checked={on} onChange={handleChange} label={t('settings.preferences.hideUserList.title')} />
    </SettingsRow>
  );
}

/* ── AgentSEO Engine section — enable/roll back the SEO engine ──────
   Moved here from the standalone wp-admin Settings → AgentSEO Engine
   page (src/Seo/SeoEngineAdmin.php), which drove the same
   wpcursor-ewb/v2 `/seo/engine` REST route via a raw admin-post form. */
function AgentSeoEngineSection() {
  const { t } = useT();
  const [state, setState] = React.useState<SeoEngineState | null>(null);
  const [loading, setLoading] = React.useState(true);
  const [busy, setBusy] = React.useState(false);
  const [feedback, setFeedback] = React.useState<{ kind: 'ok' | 'err'; msg: string } | null>(null);

  const load = React.useCallback(async () => {
    try {
      const next = await seoEngineApi.get();
      setState(next);
    } catch (e: any) {
      setFeedback({ kind: 'err', msg: e?.message || translate('settings.seoEngine.loadFailed') });
    } finally {
      setLoading(false);
    }
  }, []);

  React.useEffect(() => {
    void load();
  }, [load]);

  const flash = (kind: 'ok' | 'err', msg: string) => {
    setFeedback({ kind, msg });
    window.setTimeout(() => setFeedback(null), 3000);
  };

  const handleEnable = async () => {
    if (busy) return;
    setBusy(true);
    try {
      // Guarded orchestration (fresh-install shortcut, else shadow → migrate →
      // verify parity → canary) — a raw setState('agentseo') 409s on any site
      // with existing SEO data since the parity gate starts unready.
      const result = await seoEngineApi.guidedEnable();
      await load();
      flash(result.renders_head ? 'ok' : 'err', result.message);
    } catch (e: any) {
      flash('err', e?.message || t('settings.seoEngine.enableFailed'));
    } finally {
      setBusy(false);
    }
  };

  const handleRollback = async () => {
    if (busy) return;
    setBusy(true);
    try {
      await seoEngineApi.setState('legacy');
      await load();
      flash('ok', t('settings.seoEngine.rolledBack'));
    } catch (e: any) {
      flash('err', e?.message || t('settings.seoEngine.rollbackFailed'));
    } finally {
      setBusy(false);
    }
  };

  // The engine is "on" when it renders the head — the backend reports that as
  // state === 'wpos_seo' / renders_head === true. (It never returns 'agentseo';
  // that string is only a legacy input alias.)
  const isOn = state?.renders_head ?? false;

  const stateLabel = loading
    ? t('common.loading')
    : busy
      ? t('settings.seoEngine.working')
      : isOn
        ? t('settings.seoEngine.stateRendering')
        : state?.state === 'shadow'
          ? t('settings.seoEngine.stateShadow')
          : t('settings.seoEngine.stateLegacy');

  const handleToggle = (next: boolean) => {
    if (busy || loading) return;
    if (next) void handleEnable();
    else void handleRollback();
  };

  return (
    <SettingsCard layout="stack">
      <div className="flex items-start justify-between" style={{ gap: 16 }}>
        <SettingsRowTitle
          title={t('settings.seoEngine.title')}
          subtitle={t('settings.seoEngine.subtitle')}
        />
        <Toggle checked={isOn} onChange={handleToggle} label={t('settings.seoEngine.title')} />
      </div>

      <div style={{ marginTop: 12 }}>
        <SettingsStatusBadge on={isOn} label={stateLabel} />
      </div>

      {feedback && (
        <p
          style={{
            marginTop: 10,
            fontFamily: 'var(--font-content)',
            fontSize: 13,
            color: feedback.kind === 'ok' ? 'var(--accent-green)' : 'var(--danger-strong)',
          }}
        >
          {feedback.msg}
        </p>
      )}
    </SettingsCard>
  );
}

/* The Enable refusal, worded for exactly what is missing — see
   utils/handoffPrereq. It lives there rather than here because exporting a
   plain function from this file would break Fast Refresh for every component
   in it. */

/* Panel switches temporarily withheld from the Handoff tab.
 *
 * Hidden from the LIST only — the keys stay in PANEL_CAPABILITIES, so anything
 * already stored against them keeps gating the panel exactly as before. Pulling
 * them out of the registry instead would quietly un-hide a surface an agency had
 * already switched off, because hiddenPanelKeys() drops keys it doesn't know.
 *
 * Remove the entries here to bring the switches back. */
const HIDDEN_PANEL_SWITCHES: PanelKey[] = [];

const VISIBLE_PANEL_KEYS = PANEL_KEYS.filter((k) => !HIDDEN_PANEL_SWITCHES.includes(k));

/* ── Handoff Tab Content ───────────────────────────────────────── */
/* Figma nodes 2415:3308 (Off) and 2415:3043 (On)                  */
/* Layout: horizontal rows matching Preferences pattern             */

type HandoffViewState = {
  loading: boolean;
  mode: 'off' | 'on';
  /* Mode is 'on' AND we are only seeing this panel because the handoff
     password was entered. The site stays handed over to the client. */
  unlocked: boolean;
  agencyName: string;
  showWidgets: boolean;
  showSnippets: boolean;
  showChat: boolean;
  logoUrl: string;
  primaryColor: string;
  hasPassword: boolean;
  /** Per-panel visibility, resolved by the server. */
  panels: Record<string, boolean>;
  /** Redacted destination for reset links; '' when the site has none. */
  recoveryEmailMasked: string;
};

/**
 * Server snapshot → view state. Every mutation (get/enable/disable/patch)
 * returns the same snapshot shape, so they all funnel through here rather than
 * repeating the mapping and risking one call site drifting out of sync.
 */
/**
 * Which control a message belongs to, so it can render beside that control.
 * 'general' is for whole-tab failures (the initial load) that belong to no
 * single field.
 */
type FeedbackScope = 'enable' | 'disable' | 'password' | 'lock' | 'branding' | 'panels' | 'general';

function toHandoffView(s: HandoffState): HandoffViewState {
  return {
    loading: false,
    mode: s.mode ? 'on' : 'off',
    unlocked: Boolean(s.unlocked),
    agencyName: s.agency_name,
    showWidgets: s.show_widgets,
    showSnippets: s.show_snippets,
    showChat: s.show_chat,
    logoUrl: s.logo_url ?? '',
    primaryColor: s.primary_color ?? '',
    hasPassword: s.has_password,
    /* An older PHP build omits the map entirely. Falling back to "everything
       visible" keeps this tab usable against it rather than drawing ten
       switches that all read off and would withhold every panel on first
       save. */
    panels: s.panels ?? {},
    recoveryEmailMasked: s.recovery_email_masked ?? '',
  };
}

export function HandoffContent({ onClose }: { onClose: () => void }) {
  const { t } = useT();
  const [state, setState] = React.useState<HandoffViewState>({
    loading: true,
    mode: 'off',
    unlocked: false,
    agencyName: '',
    showWidgets: true,
    showSnippets: true,
    showChat: false,
    logoUrl: '',
    primaryColor: '',
    hasPassword: false,
    panels: {},
    recoveryEmailMasked: '',
  });

  // Form fields (independent of server state — typed by user only).
  const [enablePassword, setEnablePassword] = React.useState('');
  const [enableConfirm, setEnableConfirm] = React.useState('');
  const [disablePassword, setDisablePassword] = React.useState('');
  const [editAgency, setEditAgency] = React.useState('');
  const [editLogo, setEditLogo] = React.useState('');
  const [editColor, setEditColor] = React.useState('');
  /* `pending` = which mode change (enable/disable/lock) is in flight — it drives
     the button labels. `saving` = an individual field is being persisted.
     Keeping them apart is what stops a colour change from reading as
     "Enabling…".

     The label keys on the ACTION, not on a boolean plus the current mode: a
     successful enable flips `mode` to 'on' while the request is still treated
     as in flight (until the reload), and a boolean made the button read
     "Enabling…" → "Disabling…" mid-transition (and the reverse on disable). */
  const [pending, setPending] = React.useState<'enable' | 'disable' | 'lock' | null>(null);
  const busy = pending !== null;
  const [saving, setSaving] = React.useState(false);

  /* One feedback slot, tagged with the control it belongs to.
     Scoping is what lets the message sit directly above the field that caused
     it instead of at the top of the tab: with a single untagged string, every
     card that rendered it would show the same text, so the only safe place was
     far away from the thing you just pressed. Matches the AgentSEO card's
     inline treatment — green for success, #ff7262 for failure. */
  const [feedback, setFeedback] = React.useState<
    { kind: 'ok' | 'err'; msg: string; scope: FeedbackScope } | null
  >(null);

  /* The settings panel is an overlay: an inline error under the Enable button
     is gone the moment it is closed, and the thing that has to be fixed lives
     on another tab of that same overlay. Raising it on the chat's notification
     strip — the one directly above the composer — leaves the instruction on
     screen after the panel is dismissed, which is when the agency actually goes
     looking for the fields. Single-slot by design (see pushNotification), so
     pressing Enable twice replaces the banner rather than stacking it.

     This is now the ONLY place the missing-prerequisite message appears. It
     used to be raised inline as well, which put the same red sentence twice on
     one screen — once under the Handoff password heading, once above the
     composer — and reading as two complaints about two different things. */
  const { pushNotification } = useChat();
  const announcePrereq = React.useCallback((message: string) => {
    pushNotification({
      id: 'handoff-prereq',
      type: 'error',
      message,
      dismissible: true,
    });
  }, [pushNotification]);

  const fail = (scope: FeedbackScope, msg: string) => setFeedback({ kind: 'err', msg, scope });
  const clearFeedback = () => setFeedback(null);
  /* Success clears itself; failure does not. A message you need to act on
     should not vanish while you are still reading it. */
  const succeed = (scope: FeedbackScope, msg: string) => {
    setFeedback({ kind: 'ok', msg, scope });
    window.setTimeout(
      () => setFeedback((f) => (f?.kind === 'ok' && f.scope === scope ? null : f)),
      2400
    );
  };

  /** Renders the message only for the control it was raised against. */
  const Feedback = ({ scope }: { scope: FeedbackScope }) =>
    feedback && feedback.scope === scope ? (
      <p
        style={{
          marginTop: 10,
          marginBottom: 0,
          fontFamily: 'var(--font-content)',
          fontSize: 13,
          lineHeight: 1.45,
          color: feedback.kind === 'ok' ? 'var(--accent-green)' : 'var(--danger-strong)',
        }}
      >
        {feedback.msg}
      </p>
    ) : null;
  /* Only meaningful when a password is already stored: false = re-enable with
     the existing one, true = the user chose to replace it. */
  const [changingPassword, setChangingPassword] = React.useState(false);

  /* The password typed on THIS page load, kept so it can be read back and
     copied straight after being set.

     Deliberately nothing more than a React state: the stored password is a
     one-way bcrypt hash (Security::setHandoffPassword → wp_hash_password), so
     the server cannot return it and this is the only moment it exists in
     readable form. Writing a recoverable copy anywhere would turn a hashed
     credential into a retrievable one for the sake of a copy button — so it
     lives here, dies on reload, and the card says so. */
  const [justSetPassword, setJustSetPassword] = React.useState('');
  /* Logo upload progress. Separate from `busy` (see below) so the enable button
     never narrates an upload. */
  const [uploadingLogo, setUploadingLogo] = React.useState(false);
  const logoFileInput = React.useRef<HTMLInputElement>(null);

  // Hydrate from server on mount + on focus revalidation event.
  const refresh = React.useCallback(async () => {
    try {
      const { settingsApi } = await import('../services/settingsApi');
      const s = await settingsApi.handoff.get();
      setState(toHandoffView(s));
      setEditAgency(s.agency_name);
      setEditLogo(s.logo_url ?? '');
      setEditColor(s.primary_color ?? '');
    } catch (e: any) {
      fail('general', e?.message || translate('settings.handoff.loadFailed'));
      setState((prev) => ({ ...prev, loading: false }));
    }
  }, []);

  React.useEffect(() => {
    void refresh();
    const handler = () => void refresh();
    window.addEventListener('wpos:settings-updated', handler);
    return () => window.removeEventListener('wpos:settings-updated', handler);
  }, [refresh]);

  /* Landed here from the reset screen after setting a new password — the WP-side
     equivalent of the dashboard's /password-updated page. PHP has already saved
     it and opened an unlock session, so there is nothing left to do but confirm
     it happened. The flag is stripped from the URL so a refresh doesn't
     re-announce a change that is already done. */
  React.useEffect(() => {
    const params = new URLSearchParams(window.location.search);
    if (params.get('handoff_password_updated') !== '1') return;

    /* Scoped to the password card, so the confirmation appears where the
       change happened. Left to persist rather than auto-clearing: the reader
       arrived from an email, not from pressing the button a second ago.

       Only reachable when the reset was done by someone who already held an
       unlock session — the reset itself does not grant one, so it normally
       lands on the lock screen instead. Hence no claim about access here. */
    setFeedback({
      kind: 'ok',
      scope: 'password',
      msg: translate('settings.handoff.passwordUpdatedFromReset'),
    });

    params.delete('handoff_password_updated');
    const qs = params.toString();
    window.history.replaceState({}, '', `${window.location.pathname}${qs ? `?${qs}` : ''}`);
  }, []);

  /* Upload straight from the OS file dialog into the WP media library — no
     library browser in between. The <input type="file"> below is hidden and
     driven by the visible button, since a bare file input can't be styled to
     match the rest of the panel. */
  const handleLogoFile = async (file: File | undefined) => {
    if (!file) return;
    clearFeedback();
    setUploadingLogo(true);
    try {
      const { uploadToMediaLibrary } = await import('../services/wpMediaUpload');
      const uploaded = await uploadToMediaLibrary(file);
      setEditLogo(uploaded.url);
      /* Save immediately. The URL field commits on blur, but nothing here is
         focused, so without this the upload would look applied while never
         reaching the server. */
      await handlePatchFlags({ logo_url: uploaded.url });
    } catch (e: any) {
      fail('branding', e?.message || t('settings.handoff.uploadFailed'));
    } finally {
      setUploadingLogo(false);
      /* Reset the input so re-picking the SAME file still fires onChange —
         the browser suppresses it when the value is unchanged. */
      if (logoFileInput.current) logoFileInput.current.value = '';
    }
  };

  const handleEnable = async () => {
    if (busy) return;
    clearFeedback();

    /* Re-enabling after a previous handoff: the password hash survives disable,
       so a stored password is always reused — rotating it is the separate
       Handoff password card, which is only active while handoff is on. A
       password is collected here only on first-time setup, when the server
       has none and would refuse the enable without one. */
    const settingPassword = !state.hasPassword || enablePassword !== '' || enableConfirm !== '';

    /* Both prerequisites are weighed together rather than one gate after the
       other. Checked in sequence, a form with neither filled reported only the
       name, and the password was a second refusal waiting behind the first —
       two round trips through the UI to learn about two empty fields.

       An agency name is a prerequisite, not decoration: it is the only thing
       the lock screen can say about who took the site over, and without it the
       client meets an unexplained password prompt on their own dashboard. The
       server enforces the same rule (SettingsApi::enableHandoff → 400
       wpos_handoff_agency_required); checking here is what lets the message
       arrive before the round trip, and reach the chat as well.

       Banner only — no fail() — so the message lands in one place. See
       announcePrereq. */
    const missingName = editAgency.trim() === '';
    const missingPassword = settingPassword && enablePassword === '';
    if (missingName || missingPassword) {
      announcePrereq(handoffPrereqMessage(missingName, missingPassword));
      return;
    }

    if (settingPassword) {
      if (enablePassword.length < 6) {
        fail('enable', t('settings.handoff.passwordTooShort'));
        return;
      }
      if (enablePassword !== enableConfirm) {
        fail('enable', t('settings.handoff.passwordMismatch'));
        return;
      }
    }

    setPending('enable');
    try {
      const { settingsApi } = await import('../services/settingsApi');
      const next = await settingsApi.handoff.enable({
        // Omitted entirely when reusing — the server keeps the existing hash
        // rather than being handed a blank it would have to interpret.
        ...(settingPassword ? { password: enablePassword } : {}),
        agency_name: editAgency,
        show_widgets: state.showWidgets,
        show_snippets: state.showSnippets,
        show_chat: state.showChat,
        logo_url: editLogo,
        primary_color: editColor,
      });
      setState(toHandoffView(next));
      /* Only when this enable actually set one — a re-enable reuses the stored
         hash, and there is no plaintext to show for a password chosen on some
         earlier page load. */
      if (settingPassword) setJustSetPassword(enablePassword);
      setEnablePassword('');
      setEnableConfirm('');
      succeed('enable', t('settings.handoff.enabled'));
      window.dispatchEvent(new Event('wpos:settings-updated'));

      /* Hard-reload onto the handoff screen (?page=wpos-settings).
         Enabling handoff invalidates the page we are standing on: PHP has
         already flipped wpos_handoff_mode, so the admin menu, the
         handoffMode flag in window.wposConfig and the Settings/Connectors
         lockout are all computed from a now-stale page load. Staying put
         leaves an open Settings panel the REST layer will 409 every write on.
         Reloading to the settings slug rebuilds all of it and lands on the
         "Disable Handoff Mode" screen — the one surface that still applies.
         Delayed just past the success message so the confirmation is visible first. */
      const cfg = window.wposConfig ?? window.wpchatNext;
      const target = `${cfg?.adminUrl || '/wp-admin/'}admin.php?page=wpos-settings`;
      window.setTimeout(() => { window.location.href = target; }, 600);
      /* `busy` is deliberately left set on this path so the button stays
         disabled for the ~600ms until navigation starts — a second click
         would POST /handoff/enable again and take the 409 "already in
         handoff" branch. Hence setPending(null) in catch instead of finally:
         a finally block runs on the success return too and would re-arm it. */
    } catch (e: any) {
      fail('enable', e?.message || t('settings.handoff.enableFailed'));
      setPending(null);
    }
  };

  /* Symmetric with handleEnable: the password is only collected when the
     server will actually demand it. In an unlock session it won't — it was
     typed on the lock screen to get here — so this is a plain button, the
     same way enabling reuses a stored password instead of re-asking. The
     password branch survives for the locked case (an older PHP build, or a
     client admin poking the route), where it is the whole security boundary. */
  const handleDisable = async () => {
    if (busy) return;
    clearFeedback();
    if (!state.unlocked && disablePassword === '') {
      fail('disable', t('settings.handoff.passwordRequired'));
      return;
    }
    setPending('disable');
    try {
      const { settingsApi } = await import('../services/settingsApi');
      const next = await settingsApi.handoff.disable(state.unlocked ? undefined : disablePassword);
      setState(toHandoffView(next));
      setDisablePassword('');
      succeed('disable', t('settings.handoff.disabled'));
      window.dispatchEvent(new Event('wpos:settings-updated'));

      /* Reload, for the same reason enabling does — this page was rendered for
         a handed-over site and PHP has just stopped agreeing with it.

         The admin menu (which submenus exist at all), the handoffMode flag in
         window.wposConfig, the partner logo and accent colour injected at
         :root, and the Settings/Connectors lockout are ALL computed server-side
         at page load. Patching React state alone left the client sitting in a
         locked-down shell — no Chat, no SEO, agency branding still painted —
         with the only way out being a manual refresh nobody was told to do.

         reload(), not a fixed URL: unlike enabling, there is no one screen this
         has to land on. Whatever surface the operator disabled from is still
         valid, and it comes back as the full product. */
      window.setTimeout(() => { window.location.reload(); }, 600);
      /* `busy` deliberately stays set until the reload — same reasoning as
         handleEnable: a second click would POST /handoff/disable again, and on
         a locked caller that spends another password attempt. So setPending(null)
         lives in catch, not finally, which would re-arm it on success too. */
    } catch (e: any) {
      fail('disable', e?.message || t('settings.handoff.incorrectPassword'));
      setPending(null);
    }
  };

  /* Rotate the password mid-handover. Same two-field shape as the enable form
     — a password you can't see is worth confirming — and it never asks for the
     current one, since holding the unlock session already proved it. */
  const handleSetPassword = async () => {
    if (busy || saving) return;
    clearFeedback();
    if (enablePassword.length < 6) {
      fail('password', t('settings.handoff.passwordTooShort'));
      return;
    }
    if (enablePassword !== enableConfirm) {
      fail('password', t('settings.handoff.passwordMismatch'));
      return;
    }
    setSaving(true);
    try {
      const { settingsApi } = await import('../services/settingsApi');
      const next = await settingsApi.handoff.setPassword(enablePassword);
      setState(toHandoffView(next));
      setJustSetPassword(enablePassword);
      setEnablePassword('');
      setEnableConfirm('');
      setChangingPassword(false);
      succeed('password', t('settings.handoff.passwordUpdated'));
    } catch (e: any) {
      fail('password', e?.message || t('settings.handoff.passwordUpdateFailed'));
    } finally {
      setSaving(false);
    }
  };

  /* Give up the unlock session and drop back to the client-facing lock screen.
     Handoff mode itself is untouched, so no password is asked for — you are
     surrendering access, not claiming it. The reload is not optional: PHP has
     just re-locked this user, so the admin menu, the chat surface and half the
     REST routes this page is standing on no longer apply to them. */
  const handleLock = async () => {
    if (busy) return;
    clearFeedback();
    setPending('lock');
    try {
      const { settingsApi } = await import('../services/settingsApi');
      await settingsApi.handoff.lock();
      const cfg = window.wposConfig ?? window.wpchatNext;
      window.location.href = `${cfg?.adminUrl || '/wp-admin/'}admin.php?page=wpos-settings`;
    } catch (e: any) {
      fail('lock', e?.message || t('settings.handoff.lockFailed'));
      setPending(null);
    }
  };

  /* Whether the handover's configuration fields accept edits: handoff off, or
     handoff on with a live unlock session. Mirrors patchHandoff's server-side
     `isHandoffMode()` guard, so the UI never offers a write the server refuses.
     Used for both the field gate and which cards render. */
  const canEditConfig = state.mode === 'off' || state.unlocked;

  /* Update flag/agency without changing mode (allowed whenever canEditConfig —
     server enforces). Tracked by `saving`, NOT `busy`: `busy` drives the enable/disable
     button LABEL, so routing field saves through it made the button announce
     "Enabling…" every time a colour, toggle or logo changed — narrating an
     action the user hadn't asked for. The two are now separate: `busy` means
     "the mode is being changed", `saving` means "a field is being persisted".
     Both still gate the buttons, so nothing can be enabled mid-save. */
  const handlePatchFlags = async (patch: HandoffPatchInput) => {
    /* Writable when handoff is off, or when it is on and we hold an unlock
       session — mirrors patchHandoff's `isHandoffMode()` guard server-side.
       Gating on `mode === 'on'` alone made every field inert during the exact
       session the agency uses to adjust them. */
    if (busy || saving || !canEditConfig) return;
    setSaving(true);
    clearFeedback();
    try {
      const { settingsApi } = await import('../services/settingsApi');
      const next = await settingsApi.handoff.update(patch);
      setState(toHandoffView(next));
      // The server silently drops a malformed colour (it only stores strict
      // hex). Re-sync the input from the response so the field can't sit there
      // showing a value that was never saved.
      if (patch.primary_color !== undefined) setEditColor(next.primary_color ?? '');
      if (patch.logo_url !== undefined) setEditLogo(next.logo_url ?? '');
      window.dispatchEvent(new Event('wpos:settings-updated'));
    } catch (e: any) {
      fail('branding', e?.message || t('settings.handoff.updateFailed'));
    } finally {
      setSaving(false);
    }
  };

  /* The permission switches' own save. Not handlePatchFlags: that one drops a
     call while another is in flight (its `saving` guard), and the switches
     flip instantly and queue their patches — see HandoffPermissions — so a
     dropped call would leave a switch drawn in a state that was never saved.
     The queue already keeps these one at a time. */
  const handlePatchPanels = React.useCallback(async (panels: Record<string, boolean>) => {
    if (!canEditConfig) return;
    clearFeedback();
    try {
      const { settingsApi } = await import('../services/settingsApi');
      const next = await settingsApi.handoff.update({ panels });
      setState(toHandoffView(next));
      window.dispatchEvent(new Event('wpos:settings-updated'));
    } catch (e: any) {
      fail('panels', e?.message || translate('settings.handoff.updateFailed'));
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [canEditConfig]);

  const [whatHappensOpen, setWhatHappensOpen] = React.useState(true);
  const inputCls = 'w-full bg-transparent outline-none border-none';
  const inputStyle = {
    fontFamily: 'var(--font-content)',
    color: 'var(--text-body)',
    fontSize: 13,
  } as const;

  if (state.loading) {
    return <CookingLoader caption={t('settings.handoff.loadingCaption')} style={{ backgroundColor: 'transparent', width: '100%', minHeight: 320 }} />;
  }

  return (
    <div className="flex flex-col" style={{ gap: 10 }}>
      {/* ── Handoff mode: status, agency name, password, Enable/Disable ──
          One card, top to bottom: the handoff header, then the agency name,
          then the password, then the action. Enabling requires the name and
          the password, so they sit together with the button that checks them. */}
      <SettingsCard layout="stack">
        <div className="flex items-center" style={{ width: '100%' }}>
          <SettingsRowTitle
            title={t('settings.handoff.mode.title')}
            subtitle={
              state.mode === 'on'
                ? state.unlocked
                  ? t('settings.handoff.mode.onUnlocked')
                  : t('settings.handoff.mode.onLocked', { host: dashboardHost() })
                : state.hasPassword
                  ? t('settings.handoff.mode.offReenable')
                  : t('settings.handoff.mode.offFirstTime')
            }
          />
          <div className="shrink-0" style={{ marginInlineStart: 16 }}>
            <SettingsStatusBadge
              on={state.mode === 'on'}
              label={state.mode === 'on' ? t('settings.handoff.status.on') : t('settings.handoff.status.off')}
            />
          </div>
        </div>

        {!state.loading && canEditConfig && (
          <div style={{ marginTop: 16 }}>
            <SettingsRowTitle title={t('settings.handoff.agency.title')} subtitle={t('settings.handoff.agency.subtitle')} />
            <div
              className="flex items-center"
              style={{
                marginTop: 8,
                height: 40,
                padding: '0 14px',
                borderRadius: 8,
                backgroundColor: 'var(--surface-composer)',
                border: '1px solid var(--border-composer)',
              }}
            >
              <input
                type="text"
                value={editAgency}
                onChange={(e) => setEditAgency(e.target.value)}
                onBlur={() => {
                  if (editAgency !== state.agencyName) {
                    void handlePatchFlags({ agency_name: editAgency });
                  }
                }}
                placeholder={t('settings.handoff.agency.placeholder')}
                className={inputCls}
                style={inputStyle}
              />
            </div>
          </div>
        )}

        {/* Enable/disable/password failures — a too-short password, a
            mismatched confirmation, a wrong disable password, a server refusal. */}
        <Feedback scope="enable" />
        <Feedback scope="disable" />
        <Feedback scope="password" />

        {/* Password — part of this card, under the agency name. First-time
            setup needs one (the server refuses an enable without a hash on
            file). Once one exists it is reused, and "Set a new password"
            replaces it: on the next enable while off, or immediately while on
            in an unlock session (the server refuses a rotation from a locked
            caller). */}
        {(() => {
          const firstTime = state.mode === 'off' && !state.hasPassword;
          const canRotate = (state.mode === 'off' && state.hasPassword) || (state.mode === 'on' && state.unlocked);
          if (!firstTime && !canRotate) return null;
          const cancelChange = () => {
            setChangingPassword(false);
            setEnablePassword('');
            setEnableConfirm('');
            clearFeedback();
          };
          const showFields = firstTime || changingPassword;
          return (
            <div style={{ marginTop: 16 }}>
              <SettingsRowTitle
                title={t('settings.handoff.password.title')}
                subtitle={
                  firstTime
                    ? t('settings.handoff.password.firstTime')
                    : changingPassword
                      ? state.mode === 'on'
                        ? t('settings.handoff.password.replacesNow')
                        : t('settings.handoff.password.nextEnable')
                      : justSetPassword
                        ? t('settings.handoff.password.copyNow')
                        : state.recoveryEmailMasked
                          ? t('settings.handoff.password.isSetWithRecovery', { email: state.recoveryEmailMasked })
                          : t('settings.handoff.password.isSet')
                }
              />
              {justSetPassword && !changingPassword && (
                <SecretField value={justSetPassword} label={t('settings.handoff.password.secretLabel')} />
              )}
              {showFields ? (
                <>
                  <PasswordField
                    value={enablePassword}
                    onChange={setEnablePassword}
                    placeholder={firstTime ? t('settings.handoff.password.firstPlaceholder') : t('settings.handoff.password.newPlaceholder')}
                    autoComplete="new-password"
                  />
                  <PasswordField
                    value={enableConfirm}
                    onChange={setEnableConfirm}
                    onEnter={() => void (state.mode === 'on' ? handleSetPassword() : handleEnable())}
                    placeholder={t('settings.handoff.password.confirmPlaceholder')}
                    autoComplete="new-password"
                    marginTop={10}
                  />
                  {!firstTime && (
                    <div className="flex items-center" style={{ marginTop: 10, gap: 12 }}>
                      {state.mode === 'on' && (
                        <ActionButton
                          label={saving ? t('common.saving') : t('settings.handoff.password.save')}
                          onClick={handleSetPassword}
                          disabled={saving || busy}
                        />
                      )}
                      <button
                        type="button"
                        onClick={cancelChange}
                        style={{
                          background: 'transparent',
                          border: 'none',
                          padding: 0,
                          color: 'var(--text-muted)',
                          fontFamily: 'var(--font-content)',
                          fontSize: 12,
                          cursor: 'pointer',
                          textDecoration: 'underline',
                        }}
                      >
                        {t('common.cancel')}
                      </button>
                    </div>
                  )}
                </>
              ) : null /* "Set a new password" sits in the action row below,
                          beside Enable/Disable, rather than on a line of its own. */}
            </div>
          );
        })()}

        {/* No password in an unlock session: it was already entered on the
            lock screen to reach this panel at all. */}
        {state.mode === 'on' && !state.unlocked && (
          <PasswordField
            value={disablePassword}
            onChange={setDisablePassword}
            onEnter={() => void handleDisable()}
            placeholder={t('settings.handoff.password.disablePlaceholder')}
          />
        )}

        {!state.loading && (
          <div className="flex items-center flex-wrap" style={{ marginTop: 14, gap: 16 }}>
            {state.mode === 'off' ? (
              <ActionButton
                label={pending === 'enable' ? t('settings.handoff.enabling') : t('settings.handoff.enable')}
                onClick={handleEnable}
                /* Deliberately NOT gated on the prerequisites. A greyed-out
                   button with a standing hint beside it told the agency the
                   rule before they had done anything wrong, and gave them
                   nothing to press when they had. Clicking with a missing name
                   or password raises the error on the chat strip above the
                   composer (see announcePrereq), which survives closing this
                   overlay. handleEnable is the guard, and the server repeats it.

                   Still gated on the in-flight writes: enabling mid-patch
                   would race the save. */
                disabled={busy || saving || uploadingLogo}
              />
            ) : (
              <ActionButton
                label={pending === 'disable' ? t('settings.handoff.disabling') : t('settings.handoff.disable')}
                onClick={handleDisable}
                /* Same gate as Enable: the fields below are live during an
                   unlock session, so a disable fired mid-save would race the
                   patch and the write would land against a lifted handover. */
                disabled={busy || saving || uploadingLogo}
              />
            )}
            {/* Same condition the password block uses for "can rotate": a
                password exists and this session may change it. */}
            {((state.mode === 'off' && state.hasPassword) || (state.mode === 'on' && state.unlocked))
              && !changingPassword && (
              <button
                type="button"
                onClick={() => setChangingPassword(true)}
                style={{
                  background: 'transparent',
                  border: 'none',
                  padding: 0,
                  color: 'var(--text-body)',
                  fontFamily: 'var(--font-content)',
                  fontSize: 13,
                  cursor: 'pointer',
                  textDecoration: 'underline',
                }}
              >
                {t('settings.handoff.password.setNew')}
              </button>
            )}
          </div>
        )}
      </SettingsCard>

      {/* Reaching this tab at all while mode is ON means the password was
          entered — say so plainly. Without it the panel reads as "handoff is
          broken, I can still see everything", when in fact the client is still
          looking at the lock screen. */}
      {!state.loading && state.mode === 'on' && state.unlocked && (
        <SettingsCard layout="stack">
          <SettingsRowTitle
            title={t('settings.handoff.unlocked.title')}
            subtitle={t('settings.handoff.unlocked.subtitle')}
          />
          <Feedback scope="lock" />

          <div className="flex" style={{ marginTop: 14 }}>
            <ActionButton
              label={pending === 'lock' ? t('settings.handoff.unlocked.locking') : t('settings.handoff.unlocked.lockAgain')}
              onClick={handleLock}
              /* Locking ends the session that authorises the edits below, so
                 it waits on any in-flight field save too. */
              disabled={busy || saving || uploadingLogo}
            />
          </div>
        </SettingsCard>
      )}

      {/* Whole-tab failures only (e.g. the initial load). Everything raised by
          a specific control renders inside that control's card instead — see
          the <Feedback scope=…/> calls below. */}
      {feedback?.scope === 'general' && (
        <p
          style={{
            color: feedback.kind === 'ok' ? 'var(--accent-green)' : 'var(--danger-strong)',
            fontFamily: 'var(--font-content)',
            fontSize: 13,
            padding: '0 4px',
          }}
        >
          {feedback.msg}
        </p>
      )}

      {/* ── Handover configuration ──
          One set of controls for both states rather than an editable form when
          off and a read-only recap when on. In an unlock session you hold the
          handoff password, so you are the agency — there is no reason to make
          you lift the whole handover just to fix a typo'd name or swap a logo.
          What changes between the two states is the action button below (Enable
          vs Disable), not the fields. */}
      {!state.loading && canEditConfig && (
        <>
          <SettingsRow title={t('settings.handoff.widgets.title')} subtitle={t('settings.handoff.widgets.subtitle')}>
            <Toggle
              checked={state.showWidgets}
              label={t('settings.handoff.widgets.title')}
              onChange={(v) => void handlePatchFlags({ show_widgets: v })}
            />
          </SettingsRow>

          <SettingsRow title={t('settings.handoff.snippets.title')} subtitle={t('settings.handoff.snippets.subtitle')}>
            <Toggle
              checked={state.showSnippets}
              label={t('settings.handoff.snippets.title')}
              onChange={(v) => void handlePatchFlags({ show_snippets: v })}
            />
          </SettingsRow>

          {/* ── Show chat, and the panel access it governs ──
              One card, because they are one decision taken in two steps. The
              panel switches are meaningless with chat hidden — there is no
              panel to reach — so they were previously a sibling card carrying
              an "Applies when Show chat is on" caveat, which asked the reader
              to hold the dependency in their head. They are now literally
              inside it and appear only when chat is on.

              With Show chat off the client cannot reach chat at all without
              the handoff password, which is what makes the children moot
              rather than merely inactive.

              Turning a panel off also stops the agent doing that work in chat;
              see PANEL_CAPABILITIES. Without that the client just asks for
              whatever the panel would have done. */}
          <SettingsCard layout="stack">
            {/* One heading and one paragraph for the whole card, not two. The
                panel list used to carry its own "Chat panel access" title and
                subtitle, which put two headings inside one card and made it
                look like two cards that had lost their divider. The dependency
                is the point — the switches ARE what "show chat" grants — so the
                second half of the sentence appears only once there is a list
                below it to describe. */}
            <div className="flex items-center" style={{ width: '100%' }}>
              <SettingsRowTitle
                title={t('settings.handoff.chat.title')}
                subtitle={
                  state.showChat
                    ? t('settings.handoff.chat.subtitleWithPanels')
                    : t('settings.handoff.chat.subtitle')
                }
              />
              <div className="shrink-0" style={{ marginInlineStart: 16 }}>
                <Toggle
                  checked={state.showChat}
                  label={t('settings.handoff.chat.title')}
                  onChange={(v) => void handlePatchFlags({ show_chat: v })}
                />
              </div>
            </div>

            {state.showChat && (
              <>
                {/* Child option list, flush with the heading above rather than
                    indented under it. Each SettingsRow draws its own border, so
                    a 12px inset left every row's edge hanging inside the card's
                    text column — visibly out of line with the heading, the
                    subtitle and every other card on the tab. The gap stays:
                    without it the bordered rows butt into one slab. */}
                <div style={{ marginTop: 14 }}>
                  <HandoffPermissions
                    keys={VISIBLE_PANEL_KEYS}
                    panels={state.panels}
                    onPatch={handlePatchPanels}
                  />
                </div>
              </>
            )}

            <Feedback scope="panels" />
          </SettingsCard>

          {/* ── Chat preview — withheld for now ──
              The simulated preview exists because the switches above bite only
              for someone behind the handover: an unlocked agency admin keeps
              the full product (see hiddenPanelKeys), so setting a switch here
              visibly does nothing to the session you set it from. This button
              is the way to see what it did without locking yourself out.

              Still off only because the block below is unreviewed UI, not
              because it conflicts with anything. Machinery is intact
              (startPanelPreview / usePanelPreview / hiddenPanelKeys honour
              preview) — uncommenting this is all it takes to bring it back.

          <SettingsCard layout="stack">
            <SettingsRowTitle
              title="Chat preview"
              subtitle="See the chat as the client will, using the switches above. Nothing is saved and a reload ends it."
            />
            <div style={{ marginTop: 14, marginInlineStart: -12 }}>
              <ActionButton
                label="Preview client view"
                onClick={() => {
                  startPanelPreview(PANEL_KEYS.filter((k) => state.panels[k] === false));
                  onClose();
                }}
              />
            </div>
          </SettingsCard>
          */}

          <SettingsCard layout="stack">
            <SettingsRowTitle title={t('settings.handoff.logo.title')} subtitle={t('settings.handoff.logo.subtitle')} />
            {/* Two ways in, one stored value: upload a file, or paste a link to
                one hosted elsewhere (a CDN, the agency's own site). The upload
                goes straight from the file dialog into the WP media library and
                drops the resulting URL into the field below. */}
            <input
              ref={logoFileInput}
              type="file"
              accept="image/*"
              onChange={(e) => void handleLogoFile(e.target.files?.[0])}
              style={{ display: 'none' }}
            />
            {/* Same chip + underlined-secondary pairing as "Save password" and
                "Enable handoff mode" below. Was a 40px outlined box, which read
                as another input rather than the action it is.

                No negative margin: a -12 offset here lined the chip's LABEL up
                with the card's text, which pushed the chip's own edge 12px left
                of the URL field directly beneath it. Two stacked controls with
                misaligned left edges read as a layout bug long before anyone
                notices the label is flush with the heading. */}
            {/* Preview tile FIRST, always drawn: with it appearing only once a
                logo existed, the row reflowed on upload and the 32px tile sat
                between a 27px chip and a text link, three heights on one line.
                Now the tile holds the row's left edge (flush with the heading
                and the URL field below), and the actions centre against it. */}
            <div className="flex items-center" style={{ marginTop: 14, gap: 12 }}>
              <span
                className="flex items-center justify-center shrink-0"
                style={{
                  /* Same 32px as the Upload button beside it, so the row is
                     one height rather than a tile towering over a chip. */
                  width: 32,
                  height: 32,
                  borderRadius: 8,
                  border: editLogo ? '1px solid var(--border-composer)' : '1px dashed var(--border-composer)',
                  backgroundColor: 'var(--surface-composer)',
                  overflow: 'hidden',
                  color: 'var(--text-dim)',
                }}
              >
                {/* Preview doubles as feedback that the URL actually resolves —
                    a typo'd direct link simply never paints. */}
                {editLogo ? (
                  <img
                    src={editLogo}
                    alt=""
                    style={{ width: '100%', height: '100%', objectFit: 'contain', padding: 4, boxSizing: 'border-box' }}
                    onError={(e) => { (e.currentTarget as HTMLImageElement).style.visibility = 'hidden'; }}
                    /* Clears the property rather than setting 'visible': an explicit
                       'visible' overrides the `visibility: hidden` the right panel
                       puts on inactive tabs, which would make this logo paint over
                       whichever tab is actually on screen. */
                    onLoad={(e) => { (e.currentTarget as HTMLImageElement).style.visibility = ''; }}
                  />
                ) : (
                  <ImageIcon size={15} strokeWidth={1.6} aria-hidden />
                )}
              </span>
              <ActionButton
                label={uploadingLogo ? t('settings.handoff.logo.uploading') : editLogo ? t('settings.handoff.logo.replace') : t('settings.handoff.logo.upload')}
                onClick={() => logoFileInput.current?.click()}
                disabled={uploadingLogo}
                height={32}
              />
              {editLogo ? (
                <button
                  type="button"
                  onClick={() => { setEditLogo(''); void handlePatchFlags({ logo_url: '' }); }}
                  style={{
                    background: 'transparent',
                    border: 'none',
                    padding: 0,
                    color: 'var(--text-muted)',
                    fontFamily: 'var(--font-content)',
                    fontSize: 12,
                    cursor: 'pointer',
                    textDecoration: 'underline',
                    flex: '0 0 auto',
                  }}
                >
                  {t('common.remove')}
                </button>
              ) : null}
            </div>
            <div
              className="flex items-center"
              style={{
                marginTop: 10,
                height: 40,
                padding: '0 14px',
                borderRadius: 8,
                backgroundColor: 'var(--surface-composer)',
                border: '1px solid var(--border-composer)',
              }}
            >
              <input
                type="url"
                value={editLogo}
                onChange={(e) => setEditLogo(e.target.value)}
                onBlur={() => {
                  if (editLogo !== state.logoUrl) {
                    void handlePatchFlags({ logo_url: editLogo });
                  }
                }}
                placeholder={t('settings.handoff.logo.urlPlaceholder')}
                className={inputCls}
                style={inputStyle}
              />
            </div>

            {/* Covers every branding write — agency name, logo upload, and the
                colour field while it is withheld below. Lived in the Primary
                color card until that was commented out; left there it would
                have taken the logo upload's only error slot with it. */}
            <Feedback scope="branding" />
          </SettingsCard>

          {/* ── Primary color — withheld for now ──
              The stored value is untouched: primary_color still round-trips
              through handlePatchFlags, the server still validates it as strict
              hex, and ReactChatPage still applies whatever is on file as a CSS
              token. This hides the control only, so a site that already set a
              colour keeps it. Uncommenting brings the field back as-is.

          <SettingsCard layout="stack">
            <SettingsRowTitle title="Primary color" subtitle="Hex only, e.g. #2271b1. Themes the chat accent color." />
            <div
              className="flex items-center"
              style={{
                marginTop: 12,
                height: 40,
                padding: '0 14px',
                borderRadius: 8,
                backgroundColor: 'var(--surface-composer)',
                border: '1px solid var(--border-composer)',
                gap: 10,
              }}
            >
              <input
                type="text"
                value={editColor}
                onChange={(e) => setEditColor(e.target.value)}
                onBlur={() => {
                  if (editColor !== state.primaryColor) {
                    void handlePatchFlags({ primary_color: editColor });
                  }
                }}
                placeholder="#2271b1"
                className={inputCls}
                style={inputStyle}
                spellCheck={false}
              />
              ── Colour selector, withheld before the card itself was ──
              The hex field above was the whole control; it saved on blur and
              the server still rejects anything that isn't strict hex, so
              nothing about storage changed. Markers stripped rather than
              nested — a {'/*'} block inside this one would close it early.

              <input
                type="color"
                aria-label="Pick primary color"
                value={/^#([0-9a-f]{6})$/i.test(editColor) ? editColor : (state.primaryColor || '#2271b1')}
                onChange={(e) => {
                  setEditColor(e.target.value);
                  if (e.target.value !== state.primaryColor) {
                    void handlePatchFlags({ primary_color: e.target.value });
                  }
                }}
                style={{
                  flex: '0 0 auto',
                  width: 24,
                  height: 24,
                  padding: 0,
                  borderRadius: 5,
                  border: '1px solid var(--border-composer)',
                  backgroundColor: 'transparent',
                  cursor: 'pointer',
                }}
              />
            </div>
          </SettingsCard>
          */}
        </>
      )}

      {/* ── Disclosure card — "What happens when handoff mode is enabled" ── */}
      <SettingsCard layout="stack">
        <div
          role="button"
          tabIndex={0}
          onClick={() => setWhatHappensOpen(!whatHappensOpen)}
          onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); setWhatHappensOpen(!whatHappensOpen); } }}
          className="flex items-center justify-between cursor-pointer"
        >
          <span
            className="font-medium"
            style={{ fontFamily: 'var(--font-content)', fontSize: 15, color: 'var(--text-muted)' }}
          >
            {t('settings.handoff.whatHappens.title')}
          </span>
          <svg
            width="17"
            height="17"
            viewBox="0 0 17 17"
            fill="none"
            className="shrink-0 transition-transform"
            style={{ transform: whatHappensOpen ? 'rotate(180deg)' : 'rotate(0deg)', color: 'var(--text-dim)' }}
          >
            <path d="M4.25 6.375L8.5 10.625L12.75 6.375" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round" />
          </svg>
        </div>

        {whatHappensOpen && (
          <ol
            style={{
              fontFamily: 'var(--font-content)',
              fontSize: 13,
              lineHeight: '22px',
              color: 'var(--G1-DM)',
              listStyleType: 'decimal',
              paddingInlineStart: 22,
              marginTop: 10,
              marginBottom: 0,
            }}
          >
            {/* Items 1 and 4 flip with "Show chat" — claiming AI is blocked
                while the client can still open chat would be plainly false. */}
            <li>
              {state.showChat
                ? t('settings.handoff.whatHappens.chatVisible')
                : t('settings.handoff.whatHappens.chatHidden')}
            </li>
            <li>{t('settings.handoff.whatHappens.noWidgets')}</li>
            <li>{t('settings.handoff.whatHappens.settingsLocked')}</li>
            <li>
              {state.showChat
                ? t('settings.handoff.whatHappens.aiViaChat')
                : t('settings.handoff.whatHappens.aiBlocked')}
            </li>
            <li>{t('settings.handoff.whatHappens.siteUnaffected')}</li>
            <li>{t('settings.handoff.whatHappens.nothingDeleted')}</li>
          </ol>
        )}
      </SettingsCard>
    </div>
  );
}


/* ── Account Tab Content ───────────────────────────────────────── */
/* Figma node 2415:3454 — horizontal row layout                     */
/* Avatar(52×52) + 14px + Name/Email + "Logout" right (#FF7262)    */
/* Divider (35px below avatar)                                      */
/* Credits label/subtitle + "update plan" right (#89caff)           */

function AccountContent() {
  const { t } = useT();
  const { credits } = useChat();
  const config = (window.wposConfig ?? window.wpchatNext) as any;

  const userName = config?.userName || t('settings.account.defaultUserName');
  const userEmail = config?.userEmail || '';
  const settingsUrl = config?.adminUrl
    ? config.adminUrl + 'admin.php?page=wpos-settings'
    : '';

  /* Generate initials from display name */
  const initials = userName
    .split(' ')
    .filter(Boolean)
    .map((n: string) => n[0])
    .join('')
    .toUpperCase()
    .slice(0, 2);

  const remaining = credits?.credits ?? 0;

  const handleLogout = async () => {
    try {
      const { settingsApi } = await import('../services/settingsApi');
      const r = await settingsApi.logout();
      if (r?.redirect_url) {
        window.location.href = r.redirect_url;
      } else {
        window.location.reload();
      }
    } catch {
      window.location.href = (config?.adminUrl || '/wp-admin/') + 'wp-login.php?action=logout';
    }
  };

  return (
    <div className="flex flex-col" style={{ gap: 10 }}>
      {/* Profile card — avatar + name/email + Logout action */}
      <SettingsCard>
        <div className="flex items-center" style={{ gap: 14, minWidth: 0, flex: 1 }}>
          <div
            className="shrink-0 flex items-center justify-center"
            style={{ width: 44, height: 44, borderRadius: 22, backgroundColor: 'var(--avatar-fallback-bg)' }}
          >
            <span
              className="font-semibold"
              style={{ fontFamily: 'var(--font-content)', fontSize: 15, color: 'var(--text-body)' }}
            >
              {initials}
            </span>
          </div>
          <div className="flex flex-col" style={{ minWidth: 0 }}>
            <span
              className="font-medium truncate"
              style={{ fontFamily: 'var(--font-content)', fontSize: 15, lineHeight: '19.5px', color: 'var(--text-muted)' }}
            >
              {userName}
            </span>
            <span
              className="font-medium"
              style={{ fontFamily: 'var(--font-content)', fontSize: 13, lineHeight: '16px', color: 'var(--G1-DM)', marginTop: 3 }}
            >
              {userEmail}
            </span>
          </div>
        </div>
        <ActionButton label={t('settings.account.logout')} onClick={handleLogout} />
      </SettingsCard>

      {/* Credits card */}
      <SettingsCard>
        <SettingsRowTitle title={t('settings.account.credits.title')} subtitle={t('settings.account.credits.remaining', { count: remaining, credits: remaining.toLocaleString() })} />
        <a
          href={dashboardUrl('/dashboard/plan')}
          target="_blank"
          rel="noopener noreferrer"
          data-styled
          className="connector-action-btn inline-flex items-center justify-center shrink-0"
          style={{
            height: 27,
            padding: '5px 12px',
            borderRadius: 8,
            fontFamily: 'var(--font-content)',
            fontSize: 13,
            fontWeight: 500,
            lineHeight: 1.3,
            textDecoration: 'none',
            gap: 6,
          }}
        >
          {t('settings.account.updatePlan')}
          <ArrowUpRight size={14} strokeWidth={2} aria-hidden />
        </a>
      </SettingsCard>

      {/* License + API URL — sections render their own SettingsCard */}
      <LicenseSection />
      <ApiUrlSection />
    </div>
  );
}

/* ── API URL section — editable endpoint override (dev/beta builds only) ── */
function ApiUrlSection() {
  const { t } = useT();
  const settings = useSettings();
  const stored = settings.data?.api_url ?? '';
  const [draft, setDraft] = React.useState(stored);
  const [busy, setBusy] = React.useState(false);
  const [feedback, setFeedback] = React.useState<{ kind: 'ok' | 'err'; msg: string } | null>(null);

  // Keep the input in sync if the server-side value updates (e.g. after
  // refresh or another tab edits it).
  React.useEffect(() => {
    setDraft(stored);
  }, [stored]);

  // Hooks above must run unconditionally on every render; the visibility
  // check comes after them so it can early-return without breaking that rule.
  if (!settings.data?.api_url_editable) return null;

  const dirty = draft.trim() !== stored.trim();
  const flash = (kind: 'ok' | 'err', msg: string) => {
    setFeedback({ kind, msg });
    window.setTimeout(() => setFeedback(null), 2400);
  };

  const handleSave = async () => {
    if (!dirty || busy) return;
    setBusy(true);
    try {
      const licenseWasConfigured = settings.data?.license.configured ?? false;
      const next = await settings.update({ api_url: draft.trim() });
      // Pointing at a different backend invalidates the current license
      // server-side (see SettingsApi::patchSettings) — reload so App.tsx
      // re-reads the localized needsLicense flag and drops into the
      // reconnect/welcome screen instead of continuing with a dead session.
      if (licenseWasConfigured && !next.license.configured) {
        flash('ok', t('settings.apiUrl.savedReconnecting'));
        window.setTimeout(() => window.location.reload(), 600);
        return;
      }
      flash('ok', t('settings.apiUrl.saved'));
    } catch (e: any) {
      flash('err', e?.message || t('settings.apiUrl.saveFailed'));
    } finally {
      setBusy(false);
    }
  };

  return (
    <SettingsCard layout="stack">
      <div className="flex items-start justify-between" style={{ gap: 16 }}>
        <SettingsRowTitle
          title={t('settings.apiUrl.title')}
          subtitle={t('settings.apiUrl.subtitle')}
        />
        {dirty && (
          <ActionButton
            label={busy ? t('common.saving') : t('common.save')}
            onClick={handleSave}
            disabled={busy}
          />
        )}
      </div>

      <div
        className="flex items-center"
        style={{
          marginTop: 12,
          height: 40,
          padding: '0 14px',
          borderRadius: 8,
          backgroundColor: 'var(--surface-composer)',
          border: '1px solid var(--border-composer)',
        }}
      >
        <input
          type="text"
          value={draft}
          onChange={(e) => setDraft(e.target.value)}
          placeholder={API_HOST}
          spellCheck={false}
          className="w-full bg-transparent outline-none border-none"
          style={{ fontFamily: 'var(--font-content)', fontSize: 13, color: 'var(--text-body)' }}
        />
      </div>

      {feedback && (
        <div
          style={{
            marginTop: 8,
            fontFamily: 'var(--font-content)',
            fontSize: 13,
            lineHeight: '16px',
            color: feedback.kind === 'ok' ? 'var(--accent-green)' : 'var(--danger-strong)',
          }}
        >
          {feedback.msg}
        </div>
      )}
    </SettingsCard>
  );
}

/* ── License section (Phase 8) — masked input + validate ─────────── */
function LicenseSection() {
  const { t } = useT();
  const settings = useSettings();
  const { applyCreditsBalance, markLicenseInvalid, credits: liveCredits } = useChat();
  /* May the member at the keyboard bring another site onto this install?
     Unknown counts as allowed — '' on a cold start, and absent entirely on a
     backend that predates the field — so the button keeps its old behaviour
     rather than vanishing while a licence response is in flight.

     LIVE: withdrawn by the owner, the button goes without a reload. */
  const canMigrate = useMemberPermissions().canMigrate !== '0';
  const [draft, setDraft] = React.useState('');
  const [busy, setBusy] = React.useState<'idle' | 'saving' | 'validating'>('idle');
  const [feedback, setFeedback] = React.useState<{ kind: 'ok' | 'err'; msg: string } | null>(null);
  const [showClearConfirm, setShowClearConfirm] = React.useState(false);
  /* Set when the licence was cleared here but WPOS could not be told, so the
     site is still listed on the dashboard. Non-null turns the confirm modal
     into an acknowledgement — see handleClear. */
  const [clearWarning, setClearWarning] = React.useState<string | null>(null);

  const masked = settings.data?.license.masked ?? '';
  /* '' when the server withheld it (behind a live handover) or when the PHP
     side predates the field — both mean "show the mask, offer no copy". */
  const licenseKey = settings.data?.license.key ?? '';
  const valid = settings.data?.license.valid ?? false;
  const planName = settings.data?.license.plan_name ?? settings.data?.license.plan ?? null;
  /* Prefer the live socket balance (credits_deducted / _reconciled land the
     moment a turn spends) over the snapshot figure, which PHP reads from the
     five-minute license-info transient and so lagged every message. */
  const credits = typeof liveCredits?.credits === 'number'
    ? liveCredits.credits
    : settings.data?.license.credits_remaining;

  const flash = (kind: 'ok' | 'err', msg: string) => {
    setFeedback({ kind, msg });
    window.setTimeout(() => setFeedback(null), 2400);
  };

  /**
   * Hand over to the licence screen with one of its tabs already chosen.
   *
   * That screen is the only place a key is pasted, and it is the same screen
   * whether the licence is missing or the user came here deliberately — so the
   * mode travels in sessionStorage, and a flag tells it this was a choice
   * rather than a site that fell off, which is what lets it offer a way back.
   * markLicenseInvalid() is what swaps the app over; the stored key is
   * untouched, so backing out restores everything.
   */
  const openLicenseScreen = (mode: 'connect' | 'move') => {
    try {
      sessionStorage.setItem('ewb-license-mode', mode);
      sessionStorage.setItem('ewb-license-deliberate', '1');
    } catch { /* private mode — the screen just opens on its default tab */ }
    markLicenseInvalid();
  };

  /* Reconnect is the one action that can be a no-op, and saying so beats
     sending someone to a screen to re-enter a key that is already working. */
  const handleReconnect = () => {
    if (valid) {
      flash('ok', t('settings.license.alreadyConnected'));
      return;
    }
    openLicenseScreen('connect');
  };

  const handleValidateStored = async () => {
    if (busy !== 'idle') return;
    setBusy('validating');
    try {
      const r = await settings.validate('license');
      flash(r.valid ? 'ok' : 'err', r.message);
      // Sync the live credits readout + exhausted modal from the validate result.
      const meta = r.meta as { plan?: string | null; credits?: { balance: number; used?: number; creditsIncluded?: number; included?: number } | null } | null | undefined;
      if (meta && meta.credits && typeof meta.credits.balance === 'number') {
        applyCreditsBalance(meta.credits.balance, meta.plan ?? undefined, meta.credits.used, meta.credits.creditsIncluded ?? meta.credits.included);
      }
      // Refresh snapshot to pick up updated plan/credits if backend filled them.
      void settings.refresh();
    } catch (e: any) {
      flash('err', e?.message || t('settings.license.validateFailed'));
    } finally {
      setBusy('idle');
    }
  };

  /* Tear down the licensed UI. Deferred behind the warning below when there is
     one, because markLicenseInvalid() swaps the entire app for the reconnect
     screen — anything still on this panel goes with it. */
  const finishClear = () => {
    setClearWarning(null);
    setShowClearConfirm(false);
    // No license → no usable credits. Drop the live readout to zero
    // immediately, without waiting for a page reload.
    applyCreditsBalance(0);
    // Surface the "Time to reconnect" onboarding screen right away — the
    // license is gone, so the chat UI shouldn't stay usable.
    markLicenseInvalid();
  };

  const handleClear = async () => {
    if (busy !== 'idle') return;
    setBusy('saving');
    try {
      const result = await settings.clearSecret('license');

      /* The key is gone locally either way — `warning` means the other half
         didn't happen: WPOS was not reachable, so the site is still listed on
         the dashboard. That is not a detail to flash for two seconds. The user
         has to go and remove it themselves, and the very next thing this
         function does is replace the whole screen, so the message would be
         gone before it could be read. Hold the modal open until it is
         acknowledged; finishClear() runs on the way out. */
      if (result.warning) {
        setClearWarning(
          result.message
            || t('settings.license.clearWarning')
        );
        return;
      }

      finishClear();
    } catch (e: any) {
      flash('err', e?.message || t('settings.license.clearFailed'));
      setShowClearConfirm(false);
    } finally {
      setBusy('idle');
    }
  };

  return (
    <SettingsCard layout="stack">
      <div className="flex items-start justify-between" style={{ gap: 16 }}>
        <SettingsRowTitle
          title={t('settings.license.title')}
          /* The key itself moved down to the SecretField below — a masked
             string in the subtitle was unreadable and uncopyable, which is the
             one thing anyone comes to this card wanting. What is left is the
             plan and balance, which is what the line is actually useful for. */
          subtitle={
            !licenseKey && !masked
              ? t('settings.license.none')
              : typeof credits === 'number'
                ? t('settings.license.planWithCredits', {
                    count: credits,
                    plan: planName || t('settings.license.licensed'),
                    credits: credits.toLocaleString(),
                  })
                : (planName || t('settings.license.licensed'))
          }
        />
        <SettingsStatusBadge
          on={valid}
          label={settings.loading ? t('common.loading') : valid ? t('settings.license.active') : t('settings.license.inactive')}
        />
      </div>

      {/* The active key, revealable and copyable. `key` is empty when the
          server withheld it (a caller behind a live handover) — the masked
          form still renders so the card doesn't look unlicensed, it just
          can't be revealed or copied. */}
      {licenseKey ? (
        <SecretField value={licenseKey} masked={masked} label={t('settings.license.secretLabel')} />
      ) : masked ? (
        <div
          className="flex items-center"
          style={{
            marginTop: 12, height: 40, padding: '0 14px',
            borderRadius: 8,
            backgroundColor: 'var(--surface-composer)',
            border: '1px solid var(--border-composer)',
            fontFamily: 'var(--font-content)', fontSize: 13, color: 'var(--G1-DM)',
          }}
        >
          {masked}
        </div>
      ) : null}

      {/* This card SHOWS the licence; it no longer takes one.
          Pasting a key is never just "save a value" — it reconnects this
          install, or brings another site’s whole history and content here —
          and a bare field with an Activate button beside it said none of that.
          The three things a key can do are three actions instead, each opening
          the licence screen on its own tab, where the choice is stated before
          anything is pasted. */}
      {/* Two actions, matching the licence screen's two tabs — one per KIND of
          key, which is the only thing the user has to get right. */}
      {/* MIGRATE IS WITHHELD, RECONNECT IS NOT, and the split is deliberate.

          Reconnect takes the account key that already belongs here and moves
          nothing; it is intentionally available to every role, because an
          assigned member signing in with the WordPress login WPOS gave them has
          to be able to paste the key minted for them.

          Migrate replaces this whole install with another site. That is what
          `sites.migrate` / `sandbox.migrate` govern in the dashboard, whose own
          site menu withholds the migration key without them — so an owner who
          has said "you do not move sites" should not find the same act offered
          one door along. Unknown counts as allowed ('' on a cold start, absent
          on a backend that predates the field), so the button keeps its old
          behaviour rather than vanishing while a licence response is in flight.

          Presentation only: Security::restMigratePermissionCallback and the
          guard in validateLicense are what actually refuse it. */}
      <div className="flex items-center" style={{ gap: 8, marginTop: 14, flexWrap: "wrap" }}>
        <LicenseActionButton icon={<RefreshCw size={14} />} label={t('settings.license.reconnect')} onClick={handleReconnect} />
        {canMigrate && (
          <LicenseActionButton icon={<MoveRight size={14} />} label={t('settings.license.migrateHere')} onClick={() => openLicenseScreen("move")} />
        )}
      </div>

      <p
        style={{
          fontFamily: 'var(--font-content)', fontSize: 12, lineHeight: '18px',
          color: 'var(--G1-DM)', margin: '10px 2px 0',
        }}
      >
        <strong style={{ fontWeight: 600 }}>{t('settings.license.reconnect')}</strong>{' '}
        {t('settings.license.help.reconnect')}
        {/* The second sentence describes a button that is not always drawn, and
            a paragraph explaining a control the reader cannot see is worse than
            no paragraph. When the grant is withheld it says who to ask instead
            — the same move the out-of-credits dialog makes for canBuyCredits. */}
        {canMigrate ? (
          <>
            {' '}
            <strong style={{ fontWeight: 600 }}>{t('settings.license.help.migrateLabel')}</strong>{' '}
            {t('settings.license.help.migrate')}
          </>
        ) : (
          <>
            {' '}{t('settings.license.help.migrateWithheld')}
          </>
        )}
      </p>

      {masked && (
        /* Buttons, not links: the same chrome as Reconnect and Migrate above.
           As bare text they read as footnotes to the paragraph, and one of
           them clears the licence. */
        <div className="flex items-center" style={{ gap: 8, marginTop: 12, flexWrap: 'wrap' }}>
          <LicenseActionButton
            icon={<ShieldCheck size={14} />}
            label={busy === 'validating' ? t('settings.license.validating') : t('settings.license.validateStored')}
            onClick={handleValidateStored}
            disabled={busy !== 'idle'}
          />
          <LicenseActionButton
            icon={<Trash2 size={14} />}
            label={t('settings.license.clear')}
            onClick={() => setShowClearConfirm(true)}
            disabled={busy !== 'idle'}
            tone="danger"
          />
        </div>
      )}

      {showClearConfirm && createPortal(
        <div
          className="fixed inset-0 flex items-center justify-center"
          style={{ fontFamily: 'var(--font-geist)', zIndex: 100000 }}
        >
          {/* Backdrop — same frosted dim as the design-system modals */}
          <div
            className="absolute inset-0"
            style={{ background: 'rgba(0, 0, 0, 0.2)', backdropFilter: 'blur(1px)' }}
            onClick={() => setShowClearConfirm(false)}
          />

          {/* Card — B5-DM surface + B6-DM hairline, centered (matches CreditsExhaustedModal) */}
          <div
            className="relative w-full mx-4 text-center"
            style={{
              maxWidth: 400,
              background: 'var(--surface-composer)',
              border: '1px solid var(--border-composer)',
              borderRadius: 16,
              padding: '32px 28px 28px',
            }}
          >
            <button
              type="button"
              data-styled
              /* Once the licence is gone, dismissing has to complete the
                 teardown — the panel behind this modal is describing a licence
                 that no longer exists. */
              onClick={() => (clearWarning ? finishClear() : setShowClearConfirm(false))}
              aria-label={t('common.close')}
              className="absolute flex items-center justify-center transition-colors text-[#797979] hover:text-[var(--text-body)]"
              style={{ top: 14, insetInlineEnd: 14, width: 28, height: 28, borderRadius: 8, background: 'transparent', border: 'none', cursor: 'pointer' }}
            >
              <X size={18} />
            </button>

            <h3 style={{ fontFamily: 'var(--font-geist)', fontSize: 20, fontWeight: 500, lineHeight: '28px', color: 'var(--text-body)', marginBottom: 8 }}>
              {clearWarning ? t('settings.license.clearedTitle') : t('settings.license.clearTitle')}
            </h3>

            <p style={{ fontFamily: 'var(--font-geist)', fontSize: 14, lineHeight: '20px', color: 'var(--text-muted)', marginBottom: 22 }}>
              {clearWarning
                ? clearWarning
                : t('settings.license.clearMessage')}
            </p>

            {/* After the fact there is nothing left to cancel — the licence is
                already gone — so the two-button choice collapses to a single
                acknowledgement. */}
            <div className="flex items-center" style={{ gap: 10 }}>
              {!clearWarning && (
                <button
                  type="button"
                  data-styled
                  onClick={() => setShowClearConfirm(false)}
                  className="flex items-center justify-center transition-opacity hover:opacity-90"
                  style={{ flex: 1, height: 44, borderRadius: 10, fontFamily: 'var(--font-geist)', fontSize: 15, fontWeight: 600, background: 'transparent', border: '1px solid var(--border-composer)', color: 'var(--text-muted)', cursor: 'pointer' }}
                >
                  {t('common.cancel')}
                </button>
              )}
              <button
                type="button"
                data-styled
                onClick={clearWarning ? finishClear : handleClear}
                disabled={busy !== 'idle'}
                className="flex items-center justify-center transition-opacity hover:opacity-90"
                style={{ flex: 1, height: 44, borderRadius: 10, fontFamily: 'var(--font-geist)', fontSize: 15, fontWeight: 600, background: 'var(--text-body)', border: 'none', color: 'var(--surface-composer)', cursor: busy !== 'idle' ? 'not-allowed' : 'pointer', opacity: busy !== 'idle' ? 0.6 : 1 }}
              >
                {clearWarning ? t('settings.license.gotIt') : busy === 'saving' ? t('settings.license.clearing') : t('settings.license.clear')}
              </button>
            </div>
          </div>
        </div>,
        portalRoot(),
      )}

      {feedback && (
        <p
          style={{
            marginTop: 10,
            fontFamily: 'var(--font-content)',
            fontSize: 13,
            color: feedback.kind === 'ok' ? 'var(--accent-green)' : 'var(--danger-strong)',
          }}
        >
          {feedback.msg}
        </p>
      )}
    </SettingsCard>
  );
}


/* ── Connectors Tab Content ────────────────────────────────────── */
/* Figma node 1730:5324 — all spacing calculated from metadata     */

/* ── Connector Icons — extracted from Figma SVG data ──────────── */

/* Figma's mark on a connector row, drawn as the account dashboard draws it
   (user-app connectorCatalog FigmaIcon): the five shapes in Figma's own
   colours, centred in a 35px box. The row used to take Composio's catalog
   logo for "figma" instead, a black tile the dashboard never shows, so the
   same connector looked different in the two places. */
function FigmaRowMark() {
  return (
    <span
      aria-hidden
      style={{
        width: 35, height: 35, borderRadius: 6, flexShrink: 0,
        display: 'inline-flex', alignItems: 'center', justifyContent: 'center',
      }}
    >
      <svg width="16" height="24" viewBox="0 0 38 57" fill="none">
        <path d="M19 28.5a9.5 9.5 0 1 1 19 0 9.5 9.5 0 0 1-19 0Z" fill="#1ABCFE" />
        <path d="M0 47.5A9.5 9.5 0 0 1 9.5 38H19v9.5a9.5 9.5 0 1 1-19 0Z" fill="#0ACF83" />
        <path d="M19 0v19h9.5a9.5 9.5 0 1 0 0-19H19Z" fill="#FF7262" />
        <path d="M0 9.5A9.5 9.5 0 0 0 9.5 19H19V0H9.5A9.5 9.5 0 0 0 0 9.5Z" fill="#F24E1E" />
        <path d="M0 28.5A9.5 9.5 0 0 0 9.5 38H19V19H9.5A9.5 9.5 0 0 0 0 28.5Z" fill="#A259FF" />
      </svg>
    </span>
  );
}

function FigmaIcon() {
  return (
    <svg width="28" height="42" viewBox="0 0 42 42" fill="none">
      <g transform="translate(7.875 0)">
        <path d="M0 7.05469C0 3.15 3.15 0 7.05469 0H14.1094V14.1094H7.05469C3.15 14.1094 0 10.9594 0 7.05469Z" fill="#F24E1E" />
      </g>
      <g transform="translate(21.98 0)">
        {/* Figma's own #FF7262. It was var(--danger-strong), which is this
            colour in dark but the app's error red (#CF222E) in light. */}
        <path d="M0 0H7.05469C10.9594 0 14.1094 3.15 14.1094 7.05469C14.1094 10.9594 10.9594 14.1094 7.05469 14.1094H0V0Z" fill="#FF7262" />
      </g>
      <g transform="translate(7.875 14.11)">
        <path d="M0 7.05469C0 3.15 3.15 0 7.05469 0H14.1094V14.1094H7.05469C3.15 14.1094 0 10.9594 0 7.05469Z" fill="#A259FF" />
      </g>
      <g transform="translate(21.98 14.11)">
        <path d="M14.1094 7.05469C14.1094 10.9594 10.9594 14.1094 7.05469 14.1094C3.15 14.1094 0 10.9594 0 7.05469C0 3.15 3.15 0 7.05469 0C10.9594 0 14.1094 3.15 14.1094 7.05469Z" fill="#1ABCFE" />
      </g>
      <g transform="translate(7.875 28.22)">
        <path d="M7.05469 14.1094C10.9594 14.1094 14.1094 10.9594 14.1094 7.05469V0H7.05469C3.15 0 0 3.15 0 7.05469C0 10.9594 3.15 14.1094 7.05469 14.1094Z" fill="#0ACF83" />
      </g>
    </svg>
  );
}

/* ── Lucide-based connector icons — colored wrappers for MCP servers ── */

function makeLucideIcon(Icon: React.ElementType, color: string): React.FC {
  const ConnectorIcon: React.FC = () => <Icon size={24} color={color} strokeWidth={1.8} />;
  return ConnectorIcon;
}

const WidgetsIcon = makeLucideIcon(Blocks, '#a78bfa');
const WordPressIcon = makeLucideIcon(Globe, '#60a5fa');
const ReferenceIcon = makeLucideIcon(BookOpen, '#94a3b8');
const ThemesIcon = makeLucideIcon(Palette, '#f472b6');
const ComponentsIcon = makeLucideIcon(LayoutGrid, '#34d399');
const TemplatesIcon = makeLucideIcon(FileText, '#fbbf24');
const ImagesIcon = makeLucideIcon(ImageIcon, '#fb923c');
const SnippetsIcon = makeLucideIcon(Code2, '#6ee7b7');
const SeoIcon = makeLucideIcon(Search, '#38bdf8');
const AcfIcon = makeLucideIcon(Database, '#c084fc');
const ImagineArtIcon = makeLucideIcon(Sparkles, '#f472b6');
const GeminiIcon = makeLucideIcon(BrainCircuit, '#60a5fa');
const DesignResearchIcon = makeLucideIcon(Telescope, '#818cf8');
const BrowserIcon = makeLucideIcon(Monitor, '#22d3ee');
const WebSearchIcon = makeLucideIcon(Globe2, '#4ade80');
const PageSpeedIcon = makeLucideIcon(Gauge, '#fb923c');
const StreamlineIcon = makeLucideIcon(PenTool, '#e879f9');
const BuilderBridgeIcon = makeLucideIcon(HardHat, '#fbbf24');

function WooCommerceIcon() {
  /* Exact SVG paths from Figma node 1777:7062 — speech bubble + "Woo" wordmark + tail.
     Rendered at 35×35 to match the Figma 5506:1733 brand-icon slot. */
  return (
    <svg width="35" height="35" viewBox="0 0 128 80" fill="none">
      {/* Speech bubble body */}
      <path d="M116.3 63.3H11.7C5.2 63.3 0 58.1 0 51.6V11.6C0 5.2 5.2 0 11.7 0H116.4C122.8 0 128.1 5.2 128.1 11.7V51.7C128 58.1 122.8 63.3 116.3 63.3Z" fill="#7F54B3" />
      {/* "Woo" text */}
      <g transform="translate(6.15 7)">
        <path d="M7.7 43.7C7.7 43.7 10.5 55.5 16.2 47.6C21.9 39.7 27.4 27.3 27.4 27.3C27.4 27.3 27.8 24.2 29.4 31C31 37.8 37.9 47 37.9 47C37.9 47 44.2 54.9 46.8 46.6C45.8 35.6 49.6 15.6 53.5 6C55.1-2.5 46.2-0.1 45.4 1.9C44.6 3.9 39.1 16.7 38.7 30.1C38.7 30.1 34 17.3 33.6 12.7C33.2 8 28.3 6.8 25.5 11.3C22.7 15.8 14.2 33.2 14.2 33.2L8.7 4.8C8.7 4.8 3.2-2.5 0 6.4C0 6.4 5.7 41.3 7.7 43.7ZM80.9 12.7C72.4-1.5 59.8 9.3 59.8 9.3C59.8 9.3 50.2 20.4 54.5 35.5C61.4 50.4 71.1 43.8 73.7 42.6C76.4 41.3 87.8 28.3 80.9 12.7ZM74.4 25.2C74.4 31.1 69.5 36.6 65.5 35.4C63.3 34.1 61.9 30.6 61.9 24.6C63.9 14.9 68.3 13.6 70.6 13.8C74.9 16.1 74.7 21.2 74.4 25.2ZM112.8 12.7C104.3-1.5 91.7 9.3 91.7 9.3C91.7 9.3 82.1 20.4 86.4 35.5C93.3 50.4 103 43.8 105.6 42.6C108.2 41.3 119.7 28.3 112.8 12.7ZM106.3 25.2C106.3 31.1 101.4 36.6 97.4 35.4C95.2 34.1 93.8 30.6 93.8 24.6C95.8 14.9 100.2 13.6 102.5 13.8C106.7 16.1 106.5 21.2 106.3 25.2Z" fill="white" />
      </g>
      {/* Speech bubble tail */}
      <path d="M44.5 67.2L66.8 80L62.1 67.2L49.3 63.6L44.5 67.2Z" fill="#7F54B3" />
    </svg>
  );
}

/* Jotform brand mark — the same Google favicon the list row pins
   (STATIC_LOGO_PIN) and the account dashboard shows, so the detail card header
   matches its row instead of falling back to a generic Lucide glyph. */
/* Connector art shipped with the plugin as a file, for marks the Composio
   catalog either doesn't carry or carries in the wrong variant (Shahmir's
   Figma hand-off: Google Stitch, WooCommerce).

   Discovered, not imported one-by-one — dropping `google-stitch.svg` into
   src/assets/connectors IS the whole install step. `import.meta.glob` resolves
   at build time, so a missing or empty folder compiles down to `{}` and the
   build still passes; the row just keeps whatever icon it has today. Vite
   hashes and serves the file like any other asset, so a true vector stays
   vector at every size and in both themes.

   Keyed by filename with punctuation stripped and matched against BOTH the
   mcpId and the display name, so `google-stitch.svg`, `stitch.svg` and
   `woocommerce.svg` all find their row without a lookup table to maintain. */
const LOCAL_CONNECTOR_LOGOS: Record<string, string> = Object.fromEntries(
  Object.entries(
    import.meta.glob('../assets/connectors/*.svg', {
      eager: true,
      query: '?url',
      import: 'default',
    }) as Record<string, string>,
  ).map(([path, url]) => [
    (path.split('/').pop() || '').replace(/\.svg$/i, '').toLowerCase().replace(/[^a-z0-9]/g, ''),
    url,
  ]),
);

/** The shipped mark for a connector, looked up by mcpId or display name. */
const localConnectorLogo = (...candidates: (string | undefined)[]): string | undefined => {
  for (const candidate of candidates) {
    if (!candidate) continue;
    const hit = LOCAL_CONNECTOR_LOGOS[candidate.toLowerCase().replace(/[^a-z0-9]/g, '')];
    if (hit) return hit;
  }
  return undefined;
};

/* Brand-logo PINS for static connectors — these WIN over the Composio catalog
   logo so the plugin matches the account dashboard (user-app) exactly. The
   dashboard shows Jotform's Google favicon, not Composio's catalog logo, so we
   pin the same favicon here (otherwise the plugin shows Composio's variant and
   the two surfaces diverge). Stitch is intentionally NOT pinned — it keeps its
   Lucide grid icon, matching the dashboard's StitchIcon. */
const STATIC_LOGO_PIN: Record<string, string> = {
  jotform: 'jotform.com',
  // monday.com is a first-party API-token row; pin the dashboard's favicon.
  monday: 'monday.com',
  // Shutterstock is a first-party access-token row; pin the dashboard's favicon.
  shutterstock: 'shutterstock.com',
};
/* Brand favicons shipped with the plugin (src/assets/connectors/favicons,
   named by domain). Nothing is fetched from google.com/s2/favicons: that would
   send the admin's IP to Google with no consent (WordPress.org guideline 8).
   A domain without a shipped file returns undefined, and the row falls back to
   the catalog logo or a letter tile. */
const LOCAL_FAVICONS: Record<string, string> = Object.fromEntries(
  Object.entries(
    import.meta.glob('../assets/connectors/favicons/*.png', {
      eager: true,
      query: '?url',
      import: 'default',
    }) as Record<string, string>,
  ).map(([path, url]) => [(path.split('/').pop() || '').replace(/\.png$/i, '').toLowerCase(), url]),
);
export const favicon = (domain: string): string | undefined => LOCAL_FAVICONS[(domain || '').toLowerCase()];

/* Icon for a static/first-party connector row. A logo we ship as a file wins
   outright — that's the whole point of shipping it, and the Composio catalog
   carries slugs for `stitch` and `woocommerce`, so without this first line a
   swapped icon would show in the detail card and silently do nothing on the
   row. Then the pinned brand favicon (so Jotform matches the dashboard), then
   the Composio catalog logo, then the connector's own hard-coded icon (core
   WP connectors, or before the catalog loads). */
/* A logo file the plugin ships (src/assets/connectors: Google Stitch,
   WooCommerce), drawn exactly as the account dashboard draws the same file
   (user-app StitchIcon / WooCommerceIcon): a 35px tile, radius 6, on a FIXED
   #1f1f1f. The Stitch logo is a transparent PNG, so the backdrop shows through
   it, and it had been --surface-hover, light grey in light mode: the same
   logo sat on a pale tile here and a dark one in the dashboard. Fixed, not a
   theme token, because it is the brand tile, not a surface of this app. */
function ShippedLogoTile({ src }: { src: string }) {
  return (
    <img
      src={src}
      alt=""
      aria-hidden
      style={{
        width: 35, height: 35, borderRadius: 6, flexShrink: 0,
        objectFit: 'contain', backgroundColor: '#1f1f1f',
      }}
    />
  );
}

export function connectorIcon(c: ConnectorItem, logoUrlBySlug: Map<string, string | undefined>): React.ReactElement {
  // Figma draws the dashboard's mark, ahead of any catalog logo for "figma".
  if ((c.mcpId || '').toLowerCase() === 'figma-official') return <FigmaRowMark />;
  const shipped = localConnectorLogo(c.mcpId, c.name);
  if (shipped) return <ShippedLogoTile src={shipped} />;
  const key = (c.mcpId || '').toLowerCase();
  const logo = (STATIC_LOGO_PIN[key] ? favicon(STATIC_LOGO_PIN[key]) : undefined)
    || logoUrlBySlug.get(key)
    || logoUrlBySlug.get((c.name || '').toLowerCase());
  if (logo) return <ComposioToolkitIconStatic logoUrl={logo} slug={c.mcpId || c.name} />;
  const Icon = c.icon;
  return <Icon />;
}

/* Icon for a Composio-backed row (connected or catalog). Same precedence as
   staticConnectorIcon, and for the same reason: a connector that migrates
   from static to Composio-backed must not change its mark on the way. Shipped
   file first, then the pinned brand favicon — a migrated connector (Jotform)
   keeps what the dashboard shows rather than Composio's catalog variant;
   before the pin, Jotform's row lost its favicon the moment it stopped being
   a static row. Falls back to the catalog logo, then the async per-slug
   lookup (which ends at a letter monogram if that fails too). */
export function composioRowIcon(slug: string, logoUrl?: string): React.ReactElement {
  const shipped = localConnectorLogo(slug);
  if (shipped) return <ShippedLogoTile src={shipped} />;
  const key = (slug || '').toLowerCase();
  const logo = (STATIC_LOGO_PIN[key] ? favicon(STATIC_LOGO_PIN[key]) : undefined)
    || logoUrl;
  if (logo) return <ComposioToolkitIconStatic logoUrl={logo} slug={slug} />;
  return <ComposioToolkitIcon slug={slug} />;
}

function JotformIcon() {
  return (
    <img
      src={favicon('jotform.com')}
      alt=""
      style={{ width: '100%', height: '100%', objectFit: 'contain', borderRadius: 4 }}
    />
  );
}

interface ConnectorTool {
  name: string;
  description: string;
}

/* Exported so the composer's connector picker lists the same set with the
   same icons and blurbs; a second catalog would drift the moment one side
   gained an integration. */
export interface ConnectorItem {
  name: string;
  mcpId: string;        // backend MCP server name
  /** 'expired' = credential saved but the provider rejected it — renders in the
   *  Connected group with a Reconnect action instead of a green "Connected". */
  status: 'active' | 'configure' | 'running' | 'expired';
  icon: React.FC;
  category: 'core' | 'configurable' | 'platform';
  description?: string;
  features?: string[];
  notes?: string[];
  tools?: ConnectorTool[];
}

/* The only catalog entries the Connectors tab renders as first-party rows.
   Everything else it shows arrives from Composio at runtime, and the core
   MCPs (Widgets, WordPress, Themes) are deliberately absent: they run by
   default and there is nothing to connect. Exported so the composer's
   connector picker shows the same rows as the tab rather than the whole
   catalog. */
export const STATIC_VISIBLE_CONNECTORS = new Set<string>(['stitch', 'figma-official', 'woocommerce', 'monday', 'shutterstock']);

export const CONNECTORS: ConnectorItem[] = [
  /* ── User-configurable (need API token) ── */
  {
    name: 'Figma', mcpId: 'figma-context', status: 'configure', icon: FigmaIcon, category: 'configurable',
    description: 'Design reference & asset sync',
    features: ['Access Figma design files directly from chat', 'Extract colors, typography, and spacing values', 'Get component specifications and layout details', 'Pull asset references for pixel-perfect implementation'],
    notes: ['Requires a personal access token from your Figma account. Go to Settings > Security > Personal access tokens.'],
    tools: [
      { name: 'get_figma_data', description: 'Get comprehensive Figma file data including layout, content, visuals, and component information.' },
      { name: 'download_figma_images', description: 'Download SVG and PNG images used in a Figma file based on the IDs of image or icon nodes.' },
    ],
  },
  {
    name: 'WooCommerce', mcpId: 'woocommerce', status: 'configure', icon: WooCommerceIcon, category: 'configurable',
    description: 'Product management & store ops',
    features: ['Manage products, categories, and attributes', 'Access and update order information', 'Sync inventory and stock levels', 'Configure store settings and shipping'],
    notes: ['Requires a WooCommerce REST API key. Go to WooCommerce > Settings > Advanced > REST API to generate one.'],
    tools: [
      { name: 'woo_list_products', description: 'List WooCommerce products with filtering options. Returns product data including price, stock, categories, and images.' },
      { name: 'woo_get_product', description: 'Get a single WooCommerce product by ID. Returns full product details including variations for variable products.' },
      { name: 'woo_create_product', description: 'Create a new WooCommerce product.' },
      { name: 'woo_update_product', description: 'Update an existing WooCommerce product.' },
      { name: 'woo_list_orders', description: 'List WooCommerce orders with filtering options.' },
      { name: 'woo_get_order', description: 'Get a single order by ID with full details including line items.' },
      { name: 'woo_list_customers', description: 'List WooCommerce customers.' },
      { name: 'woo_get_sales_report', description: 'Get sales report totals.' },
      { name: 'woo_get_top_sellers', description: 'Get top selling products.' },
      { name: 'woo_get_payment_gateways', description: 'List available payment gateways and their configuration.' },
      { name: 'woo_get_system_status', description: 'Get the WooCommerce system status report — used by the connector to validate credentials.' },
    ],
  },
  {
    name: 'Google Workspace', mcpId: 'google-workspace', status: 'configure', icon: makeLucideIcon(BrainCircuit, '#4285f4'), category: 'configurable',
    description: 'Gmail · Drive · Docs · Sheets · Calendar · Tasks',
    features: ['Search, read, draft, and send Gmail messages', 'Browse Drive items and read file contents', 'Create and edit Docs, Sheets, and Slides', 'Manage Calendar events and Tasks'],
    notes: ['Connects via OAuth. Click "Connect" to authorize Google in a popup. No password — uses Google sign-in.', 'Powered by taylorwilsdon/google_workspace_mcp.'],
    tools: [
      { name: 'search_gmail_messages', description: "Searches messages in a user's Gmail account based on a query." },
      { name: 'get_gmail_message_content', description: 'Retrieves the full content (subject, sender, recipients, body) of a specific Gmail message.' },
      { name: 'send_gmail_message', description: "Sends an email using the user's Gmail account. Supports both new emails and replies with optional attachments." },
      { name: 'draft_gmail_message', description: "Creates a draft email in the user's Gmail account. Supports both new drafts and reply drafts with optional attachments." },
      { name: 'list_drive_items', description: 'Lists files and folders in Google Drive, supporting shared drives.' },
      { name: 'search_drive_files', description: "Searches for files and folders within a user's Google Drive, including shared drives." },
      { name: 'get_drive_file_content', description: 'Retrieves the content of a specific Google Drive file by ID, supporting files in shared drives.' },
      { name: 'create_drive_file', description: 'Creates a new file in Google Drive, supporting creation within shared drives.' },
      { name: 'list_calendars', description: 'Retrieves a list of calendars accessible to the authenticated user.' },
      { name: 'get_events', description: 'Retrieves events from a specified Google Calendar. Can retrieve a single event by ID or multiple events within a time range.' },
      { name: 'manage_event', description: 'Manages calendar events. Supports creating, updating, deleting, and RSVP.' },
      { name: 'create_doc', description: 'Creates a new Google Doc and optionally inserts initial content.' },
      { name: 'get_doc_content', description: 'Retrieves content of a Google Doc or a Drive file (like .docx) identified by document_id.' },
      { name: 'read_sheet_values', description: 'Reads values from a specific range in a Google Sheet.' },
      { name: 'modify_sheet_values', description: 'Modifies values in a specific range of a Google Sheet — can write, update, or clear values.' },
      { name: 'list_tasks', description: 'List all tasks in a specific task list.' },
    ],
  },
  {
    name: 'Google Analytics', mcpId: 'google-analytics', status: 'configure', icon: makeLucideIcon(Gauge, '#F9AB00'), category: 'configurable',
    description: 'GA4 reports · realtime · property metadata',
    features: [
      'List the connected account\'s GA4 properties',
      'Run core reports (top pages, traffic sources, conversions) over any date range',
      'Pull realtime active-user counts and recent events',
      'Inspect a property\'s available dimensions, metrics, and custom definitions',
    ],
    notes: [
      'Shares one Google connection with Google Workspace and Search Console — connect or disconnect any of the three to control all.',
      'Existing Workspace connections need to reconnect once to grant the new analytics.readonly scope.',
    ],
    tools: [
      { name: 'list_properties', description: 'List GA4 properties the connected Google account has access to.' },
      { name: 'get_property_metadata', description: 'List dimensions, metrics, and custom definitions available on a specific GA4 property.' },
      { name: 'run_report', description: 'Run a GA4 core report (top pages, traffic sources, etc.) with custom dimensions, metrics, and date ranges.' },
      { name: 'run_realtime_report', description: 'Active users and events in the last 30 minutes — GA4 realtime endpoint.' },
      { name: 'run_pivot_report', description: 'Run a GA4 pivot report when you need a cross-tab (e.g. country × device).' },
    ],
  },
  {
    name: 'Search Console', mcpId: 'google-search-console', status: 'configure', icon: makeLucideIcon(Search, '#458cf5'), category: 'configurable',
    description: 'Queries · pages · URL inspection · sitemaps',
    features: [
      'Pull search analytics (impressions, clicks, CTR, position) by query, page, country, or device',
      'Inspect a single URL\'s indexing status (mirror of the URL Inspection tool)',
      'List submitted sitemaps and read per-sitemap submission details',
      'Compare search performance across date ranges',
    ],
    notes: [
      'Shares one Google connection with Google Workspace and Analytics — connect or disconnect any of the three to control all.',
      'Search Console data has a ~2-day lag; queries against "today" return zero rows.',
    ],
    tools: [
      { name: 'list_sites', description: 'List Search Console properties the connected Google account has access to.' },
      { name: 'query_search_analytics', description: 'Query impressions, clicks, CTR, position broken down by query/page/country/device/date.' },
      { name: 'inspect_url', description: 'Inspect a single URL\'s coverage, last crawl, robots.txt and indexing verdict.' },
      { name: 'list_sitemaps', description: 'List submitted sitemaps with status, last download, and error counts.' },
      { name: 'get_sitemap', description: 'Get detailed status of a single submitted sitemap.' },
    ],
  },
  {
    name: 'Jotform', mcpId: 'jotform', status: 'configure', icon: JotformIcon, category: 'configurable',
    description: 'Forms · Submissions',
    features: [
      'Browse your Jotform forms and their questions from chat',
      'List and read form submissions',
    ],
    // Jotform is a Composio API_KEY toolkit now — the old first-party
    // mcp.jotform.com OAuth copy and its 11-tool list described a connector
    // that no longer exists (ISS-1604). Tools come from the Composio toolkit,
    // so none are hard-coded here.
    notes: [
      'Connects with your Jotform API key (Jotform → Settings → API → Create New Key). The key is checked with Jotform before the connection is saved.',
      'Powered by the Composio Jotform toolkit.',
    ],
  },
  {
    // First-party API-token connector (NOT Composio): Composio's monday app is
    // OAuth2-only and needs a workspace-admin install, so it could never connect.
    name: 'monday.com', mcpId: 'monday', status: 'configure', icon: makeLucideIcon(LayoutGrid, '#ff3d57'), category: 'configurable',
    description: 'Boards · Items · Updates',
    features: [
      'Browse boards, groups, and items from chat',
      'Create and update items and post updates on them',
    ],
    notes: [
      'Requires a monday.com API token. In monday, open your profile picture > Developers > My access tokens > Show / copy your personal token.',
      'Powered by the official monday.com MCP server at mcp.monday.com.',
    ],
    tools: [
      { name: 'list_boards', description: 'List the boards you can access.' },
      { name: 'get_board_items', description: 'Read the items and columns of a board.' },
      { name: 'create_item', description: 'Create a new item on a board.' },
      { name: 'change_item_column_values', description: 'Update column values on an item.' },
      { name: 'create_update', description: 'Post an update (comment) on an item.' },
    ],
  },
  {
    // First-party access-token connector (NOT Composio: Composio has no
    // Shutterstock toolkit). The customer's OWN token, so licensed downloads
    // are charged to their Shutterstock plan, never a shared WPOS key.
    name: 'Shutterstock', mcpId: 'shutterstock', status: 'configure', icon: makeLucideIcon(ImageIcon, '#ef4444'), category: 'configurable',
    description: 'Stock photos · Licensed on your plan',
    features: [
      'Pick licensed stock photos from a search modal in the chat',
      'Selected images are licensed on your plan and added to the Media Library with licence info',
    ],
    notes: [
      'Create a free account at shutterstock.com, then at shutterstock.com/developers create an app and generate an access token with the licenses.create, licenses.view and purchases.view scopes. Paste it here; WPOS checks it before saving.',
      'Licensed downloads are charged to your own Shutterstock plan; WPOS never uses a shared key.',
      'Watermarked previews are only used to browse; they are never inserted into a page.',
    ],
    tools: [
      { name: 'search', description: 'Search Shutterstock previews (watermarked, browse only).' },
      { name: 'license', description: 'License the selected images on your plan and add them to the Media Library.' },
    ],
  },
  {
    name: 'Google Stitch', mcpId: 'stitch', status: 'configure', icon: makeLucideIcon(LayoutGrid, '#4285f4'), category: 'configurable',
    description: 'AI UI design · Screens · Design DNA',
    features: [
      'Generate new UI screens from a text prompt, right from chat',
      'Browse your Google Stitch projects and screens',
      'Pull a screen\'s frontend code and high-res screenshot for implementation',
      'Extract "Design DNA" (fonts, colors, layout) to keep new work on-style',
    ],
    notes: [
      'Requires a Google Stitch API key. In stitch.withgoogle.com, open your profile picture > Stitch settings > API key > Create key.',
      'Powered by Google\'s official hosted Stitch MCP server at stitch.googleapis.com, so tools update automatically as Google ships them.',
    ],
    tools: [
      { name: 'list_projects', description: 'List all your available Google Stitch projects.' },
      { name: 'get_project', description: 'Retrieve details of a specific project.' },
      { name: 'create_project', description: 'Create a new Google Stitch project.' },
      { name: 'list_screens', description: 'List all screens within a project.' },
      { name: 'get_screen', description: 'Get metadata for a specific screen.' },
      { name: 'generate_screen_from_text', description: 'Generate a new screen from a text prompt (and design context).' },
      { name: 'fetch_screen_code', description: 'Download the frontend code of a screen.' },
      { name: 'fetch_screen_image', description: 'Download the high-res screenshot of a screen.' },
      { name: 'extract_design_context', description: 'Scan a screen to extract its Design DNA: fonts, colors, layouts.' },
    ],
  },
  {
    // mcpId stays 'figma-official' — it is the STATIC_VISIBLE key and the
    // connector slug the backend stores under. The server it actually drives is
    // `figma-context` (Figma's hosted MCP is OAuth-only and closed to
    // third-party clients), so only the copy below describes the real path.
    name: 'Figma', mcpId: 'figma-official', status: 'configure', icon: FigmaIcon, category: 'configurable',
    description: 'Design context · Frames · Assets',
    features: [
      'Pull design context, layout, and styles from your Figma files',
      'Download images and icons from a file by node ID',
    ],
    notes: [
      'Requires a Figma personal access token. In Figma, open Settings > Security > Personal access tokens > Generate new token.',
      'The token is verified with Figma when you save it, so "Connected" means it actually works.',
    ],
  },
  {
    name: 'ACF', mcpId: MCP_SERVER_ACF, status: 'active', icon: AcfIcon, category: 'configurable',
    description: 'Advanced Custom Fields',
    features: ['Read and write custom field data', 'Manage field groups and layouts', 'Access repeater and flexible content fields'],
    notes: ['Auto-configured using the same API key as WPOS. Ensure ACF plugin is installed and active.'],
    tools: [
      { name: 'acf_list_field_groups', description: 'List all ACF field groups in WordPress.' },
      { name: 'acf_get_field_group', description: 'Get complete details of an ACF field group including all its fields.' },
      { name: 'acf_create_field_group', description: 'Create a new ACF field group with location rules.' },
      { name: 'acf_update_field_group', description: 'Update an existing ACF field group settings.' },
      { name: 'acf_create_field', description: 'Create a new field within an ACF field group.' },
      { name: 'acf_update_field', description: 'Update an existing ACF field settings.' },
      { name: 'acf_get_post_fields', description: 'Get all ACF field values for a specific post.' },
      { name: 'acf_update_field_value', description: 'Update the value of an ACF field for a specific post.' },
      { name: 'acf_set_image', description: 'Upload an image from URL and set it to an ACF image field in one call.' },
      { name: 'acf_search_by_field', description: 'Search for posts by ACF field value.' },
      { name: 'acf_create_post_type', description: 'Create a new custom post type via ACF.' },
      { name: 'acf_create_taxonomy', description: 'Create a new taxonomy via ACF.' },
      { name: 'acf_get_field_types', description: 'Get all available ACF field types with descriptions.' },
    ],
  },
  /* ── Core WordPress (auto-configured per site) ── */
  {
    name: 'Widgets', mcpId: 'ewb-widgets', status: 'active', icon: WidgetsIcon, category: 'core',
    description: 'Widget CRUD operations',
    features: ['Create, update, and delete custom widgets', 'Patch HTML/CSS/JS independently with live preview', 'Manage widget revisions with rollback', 'Bind widgets to dynamic datasources'],
    notes: ['Auto-configured per site. Calls /v2/widgets REST endpoints in the WPOS plugin.'],
    tools: [
      { name: 'list_widgets', description: 'List all custom widgets created with EWB.' },
      { name: 'create_widget', description: 'Create a new custom widget available in both Elementor and Gutenberg.' },
      { name: 'update_widget', description: 'Update widget metadata (title, icon, or active status only).' },
      { name: 'delete_widget', description: 'Permanently delete a widget from the database.' },
      { name: 'patch_widget_html', description: 'Apply incremental HTML patch — much faster than full update for small changes.' },
      { name: 'patch_widget_css', description: 'Apply incremental CSS patch — much faster than full update for small changes.' },
      { name: 'patch_widget_js', description: 'Apply incremental JS patch — much faster than full update for small changes.' },
      { name: 'preview_page', description: 'Show a WordPress page or post in the preview panel.' },
      { name: 'set_preview_page', description: 'Set the Elementor page where new widgets are automatically added.' },
      { name: 'list_widget_revisions', description: 'List all revisions for a widget.' },
      { name: 'rollback_widget_revision', description: 'Rollback a widget to a specific revision.' },
      { name: 'duplicate_widget', description: 'Duplicate an existing widget under a new name.' },
      { name: 'add_widget_to_page', description: 'Add an existing widget instance to a target page or post.' },
      { name: 'test_widget_render', description: 'Render a widget against a test datasource to verify output.' },
    ],
  },
  {
    name: 'WPOS tools (v2)', mcpId: 'wpos', status: 'active', icon: WidgetsIcon, category: 'core',
    description: 'Consolidated tool surface (when enabled for the account)',
    features: ['Widgets by name: create, save, edit, open, render-test, place', 'Themes, templates and components as site files', 'One REST door with a default-deny route policy', 'Snippets split into one-time and persistent'],
    notes: ['Only present when the WPOS tool surface v2 is switched on. Replaces the older per-family tools; they keep working as aliases.'],
    tools: [
      { name: 'widget_save', description: 'Create or update a widget by name; writes the files and syncs in one call.' },
      { name: 'widget_create', description: 'Create a widget (or adopt the existing one) with a starter template.' },
      { name: 'widget_edit', description: 'Replace an exact string in a widget file, then sync and render-check.' },
      { name: 'widget_open', description: 'Pull a widget into the workspace and return its files.' },
      { name: 'widget_list', description: 'List widgets.' },
      { name: 'widget_render_test', description: 'Render a widget with sample values and report errors.' },
      { name: 'widget_place', description: 'Add a widget to a page, or clear a page of widgets.' },
      { name: 'widget_publish', description: 'Turn a widget on or off.' },
      { name: 'widget_delete', description: 'Permanently delete a widget (needs a confirmation token).' },
      { name: 'widget_diagnose', description: 'Why a widget or page fails to render.' },
      { name: 'site_file_save', description: 'Create or update a theme, template or component by name.' },
      { name: 'site_file_open', description: 'Pull a theme, template or component into the workspace.' },
      { name: 'site_file_list', description: 'List themes, templates or components.' },
      { name: 'site_file_activate', description: 'Make a theme or template the active one.' },
      { name: 'site_file_delete', description: 'Permanently delete a site file (needs a confirmation token).' },
      { name: 'snippet_list', description: 'List or read snippets and one-time run history.' },
      { name: 'snippet_run_once', description: 'Run PHP once and discard it.' },
      { name: 'snippet_save', description: 'Create or update a persistent snippet (saved inactive).' },
      { name: 'snippet_toggle', description: 'Activate or deactivate a persistent snippet.' },
      { name: 'snippet_delete', description: 'Permanently delete a snippet (needs a confirmation token).' },
      { name: 'wp_api_search', description: 'Find REST routes that do a task.' },
      { name: 'wp_api_details', description: 'Arguments, scope and tier of one route.' },
      { name: 'wp_api_read', description: 'Read from a REST route (paged, capped).' },
      { name: 'wp_api_write', description: 'Change the site through a REST route the policy allows.' },
    ],
  },
  {
    name: 'WordPress', mcpId: 'wp-mcp', status: 'active', icon: WordPressIcon, category: 'core',
    description: 'Pages, posts & content',
    features: ['Create and edit pages, posts, and custom post types', 'Manage Gutenberg blocks programmatically', 'Upload and organize media library content', 'Configure site headers, footers, and templates', 'Manage users, roles, and WP options'],
    notes: ['Auto-configured per site. Calls /v2/pages and /v2/posts REST endpoints.'],
    tools: [
      { name: 'create_page', description: 'Create a new WordPress page.' },
      { name: 'update_page', description: 'Update an existing WordPress page.' },
      { name: 'delete_page', description: 'Move a page to trash or permanently delete it.' },
      { name: 'find_pages', description: 'Search for pages by query with relevance scoring.' },
      { name: 'wp_create_post', description: 'Create a new post of any type (post, page, product, custom post type) with ACF fields.' },
      { name: 'wp_update_post', description: 'Update a post including ACF custom fields.' },
      { name: 'wp_upload_media', description: 'Upload media from a URL and optionally attach to a post.' },
      { name: 'gb_set_page_content', description: 'Replace page content with Gutenberg blocks. Primary tool for building pages.' },
      { name: 'gb_add_block', description: 'Add a single Gutenberg block to a page at a specific position without replacing existing content.' },
      { name: 'site_set_header', description: 'Set an Elementor page as the site-wide header with display conditions.' },
      { name: 'site_set_footer', description: 'Set an Elementor page as the site-wide footer with display conditions.' },
      { name: 'create_user', description: 'Create a new WordPress user. Password is auto-generated if not provided.' },
      { name: 'get_option', description: 'Get a single WordPress option by exact name with full (non-truncated) value.' },
      { name: 'update_option', description: 'Update an existing WordPress option value or autoload setting (protected options like siteurl/home are blocked).' },
      { name: 'cpt_list_post_types', description: 'List all registered custom post types and their template assignments.' },
      { name: 'cpt_set_single_template', description: 'Bind an Elementor template to a custom post type as its single-view template.' },
    ],
  },
  {
    name: 'Reference', mcpId: 'ewb-reference', status: 'active', icon: ReferenceIcon, category: 'core',
    description: 'Datasource & control types',
    features: ['Look up widget control schema and constraints', 'Reference template patterns and best practices', 'Get accessibility and design guidance', 'Browse Elementor icon catalog'],
    notes: ['Read-only reference data. Used by the agent to validate schemas before writes.'],
    tools: [
      { name: 'get_control_types', description: 'Get all available Elementor control types and their configuration options.' },
      { name: 'get_datasource_types', description: 'Get all available data source types — custom post types, taxonomies, and registered data sources.' },
      { name: 'get_widget_patterns', description: 'Get common widget patterns and ready-to-use examples.' },
      { name: 'get_template_reference', description: 'Get Twig template syntax reference and available helpers.' },
      { name: 'get_design_guidance', description: 'Get design system guidance: spacing, typography, colors, layout patterns, responsive design, and animation principles.' },
      { name: 'get_copywriting_guide', description: 'Get copywriting best practices, microcopy templates, and voice/tone guidelines for widget content.' },
      { name: 'get_accessibility_guide', description: 'Get WCAG 2.1 AA accessibility standards: semantic HTML, ARIA patterns, contrast, keyboard navigation, and testing checklists.' },
      { name: 'get_elementor_icons', description: 'Get list of commonly used Elementor icon classes.' },
      { name: 'get_quick_reference', description: 'Get a condensed quick reference for common tasks, patterns, and syntax.' },
      { name: 'get_workflow_reference', description: 'Get step-by-step workflow documentation for widget creation, CPT templates, and verification.' },
      { name: 'get_troubleshooting_guide', description: 'Get troubleshooting guidance for widget creation, templates, datasources, and verification issues.' },
      { name: 'curate_ui_prompts', description: 'Break down high-level UI requests (landing pages, websites) into detailed component prompts and an execution plan.' },
    ],
  },
  {
    name: 'Themes', mcpId: 'ewb-themes', status: 'active', icon: ThemesIcon, category: 'core',
    description: 'Theme management',
    features: ['Initialize themes with design tokens', 'Update theme CSS and color/typography tokens', 'Activate, preview, or delete themes', 'Build and watch theme workspace files'],
    notes: ['Auto-configured per site. Manages WPOS theme records, not the active WP theme.'],
    tools: [
      { name: 'list_themes', description: 'List all themes in the local workspace.' },
      { name: 'init_theme', description: 'Initialize a new theme with starter files.' },
      { name: 'get_theme', description: 'Get full theme data including CSS content.' },
      { name: 'update_theme_css', description: 'Update theme custom CSS directly.' },
      { name: 'update_theme_tokens', description: 'Update theme tokens and regenerate CSS.' },
      { name: 'preview_theme_tokens', description: 'Preview the CSS that would be generated from a token set without applying it.' },
      { name: 'activate_theme', description: 'Activate a theme in WordPress.' },
      { name: 'delete_theme', description: 'Delete a theme from the local workspace.' },
      { name: 'pull_themes', description: 'Pull theme data from WordPress into the local workspace.' },
      { name: 'sync_themes', description: 'Sync local theme changes back to WordPress.' },
      { name: 'workspace_build', description: 'Build Tailwind CSS for the workspace.' },
      { name: 'workspace_watch', description: 'Start watch mode for auto-rebuilding the workspace.' },
    ],
  },
  {
    name: 'Components', mcpId: 'ewb-components', status: 'active', icon: ComponentsIcon, category: 'core',
    description: 'Component library',
    features: ['Build a reusable component library per site', 'Update component templates, props, and CSS', 'Bootstrap from a starter kit of common patterns', 'Sync components across the site'],
    tools: [
      { name: 'list_components', description: 'List all components in the local workspace.' },
      { name: 'init_component', description: 'Create a new component with starter files.' },
      { name: 'get_component', description: 'Get full component data including templates.' },
      { name: 'update_component_template', description: "Update a component's HTML template." },
      { name: 'update_component_props', description: "Update a component's props schema." },
      { name: 'update_component_css', description: "Update a component's CSS styles." },
      { name: 'get_component_types', description: 'Get the available component types.' },
      { name: 'init_starter_kit', description: 'Initialize all starter components at once.' },
      { name: 'get_starter_components', description: 'Get the list of available starter component templates.' },
      { name: 'pull_components', description: 'Pull component definitions from WordPress into the local workspace.' },
      { name: 'sync_components', description: 'Sync local component changes back to WordPress.' },
      { name: 'delete_component', description: 'Delete a component from the local workspace.' },
    ],
  },
  {
    name: 'Templates', mcpId: 'ewb-templates', status: 'active', icon: TemplatesIcon, category: 'core',
    description: 'Template management',
    features: ['Initialize and edit page templates', 'Update template HTML, CSS, and display options', 'Activate templates across pages or post types', 'Pull starter templates from the platform library'],
    tools: [
      { name: 'list_templates', description: 'List all templates in the local workspace.' },
      { name: 'init_template', description: 'Create a new template with starter files.' },
      { name: 'get_template', description: 'Get full template data including HTML and CSS.' },
      { name: 'update_template_html', description: "Update a template's HTML content." },
      { name: 'update_template_css', description: "Update a template's CSS styles." },
      { name: 'update_template_display', description: "Update a template's display conditions." },
      { name: 'update_template_options', description: "Update a template's general options and metadata." },
      { name: 'activate_template', description: 'Activate a template in WordPress.' },
      { name: 'get_template_types', description: 'Get the available template types.' },
      { name: 'get_display_presets', description: 'Get reusable display-condition presets for templates.' },
      { name: 'get_starter_templates', description: 'Get the list of available starter templates.' },
      { name: 'pull_templates', description: 'Pull templates from WordPress into the local workspace.' },
      { name: 'sync_templates', description: 'Sync local template changes back to WordPress.' },
      { name: 'delete_template', description: 'Delete a template from the local workspace.' },
    ],
  },
  {
    name: 'Images', mcpId: 'ewb-images', status: 'active', icon: ImagesIcon, category: 'core',
    description: 'Image uploads & media',
    features: ['Optimize images for the web (WebP, AVIF)', 'Bulk-optimize the media library', 'Restore originals when needed', 'Track optimization stats per site'],
    notes: ['Replaces the original file in-place. Originals are kept for restore.'],
    tools: [
      { name: 'list_unoptimized_images', description: 'List images in the WordPress media library that have not yet been optimized.' },
      { name: 'optimize_image', description: 'Optimize a single image: download from WordPress, process with Sharp, upload back.' },
      { name: 'optimize_images_bulk', description: 'Optimize multiple images sequentially. Processes one at a time to avoid memory spikes.' },
      { name: 'get_image_details', description: 'Get detailed before/after optimization info for a single image.' },
      { name: 'get_image_stats', description: 'Get aggregate image optimization statistics for the site.' },
      { name: 'restore_original_image', description: 'Restore a previously optimized image to its original version from backup.' },
    ],
  },
  {
    name: 'Snippets', mcpId: 'ewb-snippets', status: 'active', icon: SnippetsIcon, category: 'core',
    description: 'Code snippet execution',
    features: ['Create and run PHP snippets without editing functions.php', 'Hook into WordPress actions and filters', 'Toggle snippets on/off without redeployment', 'Validate snippet syntax before activation'],
    notes: ['Snippets execute in the WordPress process. Use only on trusted sites.'],
    tools: [
      { name: 'list_snippets', description: 'List all code snippets (PHP, JavaScript, CSS). Returns snippet metadata without code content for security.' },
      { name: 'create_snippet', description: 'Create a new code snippet. PHP code is automatically validated for dangerous functions before saving.' },
      { name: 'init_snippet', description: 'Create a new snippet folder with starter files locally.' },
      { name: 'get_snippet', description: 'Get the complete details of a snippet including the code content.' },
      { name: 'update_snippet', description: 'Update an existing snippet. Code updates are validated before saving.' },
      { name: 'toggle_snippet', description: 'Activate or deactivate a snippet. Activating clears previous error counts.' },
      { name: 'validate_snippet', description: 'Validate code without saving. Checks for syntax errors and dangerous functions.' },
      { name: 'duplicate_snippet', description: 'Create a copy of an existing snippet (inactive by default).' },
      { name: 'delete_snippet', description: 'Permanently delete a snippet.' },
      { name: 'get_available_hooks', description: 'Get the list of available WordPress hooks for global snippet execution, organized by category.' },
      { name: 'pull_snippets', description: 'Pull snippets from WordPress into the local workspace.' },
      { name: 'sync_snippets', description: 'Sync local snippet changes back to WordPress.' },
    ],
  },
  {
    name: 'SEO', mcpId: 'ewb-seo', status: 'active', icon: SeoIcon, category: 'core',
    description: 'SEO meta & optimization',
    features: ['Analyze post-level SEO health', 'Generate meta tags, alt text, and JSON-LD schema', 'Manage 301/302 redirects', 'Edit robots.txt, sitemap, and llms.txt', 'Suggest internal links across content'],
    tools: [
      { name: 'get_seo_dashboard', description: 'Get a site-wide SEO health overview.' },
      { name: 'analyze_post_seo', description: 'Run full SEO + AEO analysis on a post. Returns scores, issues, and recommendations.' },
      { name: 'get_seo_metadata', description: 'Get the SEO metadata (title, description, keywords) for a specific post.' },
      { name: 'update_seo_metadata', description: 'Update the SEO metadata for a specific post.' },
      { name: 'generate_meta_tags', description: 'Get post content for AI-driven meta tag generation.' },
      { name: 'generate_alt_text', description: 'Find images in a post that need alt text and prepare them for AI generation.' },
      { name: 'generate_schema', description: 'Generate connected JSON-LD schema markup for a post.' },
      { name: 'suggest_internal_links', description: 'Get existing internal link suggestions for a post, or trigger suggestion generation.' },
      { name: 'list_redirects', description: 'List all SEO redirects.' },
      { name: 'create_redirect', description: 'Create a URL redirect.' },
      { name: 'delete_redirect', description: 'Delete a URL redirect.' },
      { name: 'update_robots_txt', description: 'Update robots.txt rules. Set AI crawler permissions or custom rules.' },
      { name: 'get_robots_txt', description: 'Get the current robots.txt content.' },
      { name: 'regenerate_sitemap', description: 'Regenerate the XML sitemap cache.' },
      { name: 'regenerate_llms_txt', description: 'Regenerate the /llms.txt file from site content.' },
      { name: 'get_seo_settings', description: 'Get site-level SEO settings.' },
      { name: 'update_seo_settings', description: 'Update site-level SEO settings.' },
    ],
  },
  /* ── Platform tools (always available) ── */
  {
    name: 'Imagine Art', mcpId: 'imagine-art', status: 'active', icon: ImagineArtIcon, category: 'platform',
    description: 'AI image & video generation',
    features: ['Generate images from text prompts', 'Generate videos from text or source images', 'Remove backgrounds, objects, and noise', 'Upscale, resize, or generative-fill images'],
    notes: ['Requires a server-side IMAGINE_ART_API_KEY; the connector is silently skipped if it is not configured.', 'Video generation can take 30-60s — use get_video_status to poll.'],
    tools: [
      { name: 'text_to_image', description: 'Generate an image from a text prompt using Imagine.art AI.' },
      { name: 'text_to_video', description: 'Generate a video from a text prompt using AI.' },
      { name: 'image_to_video', description: 'Animate a static image into a video using AI.' },
      { name: 'upscale_image', description: 'Upscale and enhance an image to higher resolution using AI.' },
      { name: 'remove_background', description: 'Remove the background from an image using AI.' },
      { name: 'remove_object', description: 'Remove objects from an image using AI and a mask.' },
      { name: 'generative_fill', description: 'Fill masked areas of an image with AI-generated content based on a prompt.' },
      { name: 'ai_resize', description: 'Resize an image using AI with intelligent content-aware expansion (outpainting).' },
      { name: 'get_imagine_settings', description: 'Get Imagine.art available styles, models, and options.' },
      { name: 'get_video_status', description: 'Check the status of an async video generation job.' },
      { name: 'delete_video', description: 'Delete a generated video from Imagine.art servers.' },
    ],
  },
  {
    name: 'Design Research', mcpId: 'design-research', status: 'active', icon: DesignResearchIcon, category: 'platform',
    description: 'Design reference scraping',
    features: ['Build moodboards from real-world site references', 'Extract brand systems from logos or live URLs', 'Analyze color harmony and contrast ratios', 'Generate full design systems from research', 'Suggest font pairings'],
    tools: [
      { name: 'create_moodboard', description: 'Create a new design moodboard for collecting research and inspiration.' },
      { name: 'list_moodboards', description: 'List all moodboards in the current workspace.' },
      { name: 'get_moodboard', description: 'Get the full contents of a moodboard.' },
      { name: 'add_to_moodboard', description: 'Add an entry to an existing moodboard.' },
      { name: 'extract_brand_from_url', description: 'Extract brand colors, fonts, and tone from a previously scraped website.' },
      { name: 'extract_brand_from_logo', description: 'Extract a brand palette from an uploaded logo image.' },
      { name: 'extract_colors_from_image', description: 'Extract a color palette from an image file using k-means clustering.' },
      { name: 'analyze_color_harmony', description: 'Analyze whether a set of colors work well together.' },
      { name: 'check_contrast', description: 'Check WCAG contrast ratio between two colors.' },
      { name: 'generate_color_system', description: 'Generate a full color system (primary, neutrals, semantic) from a base color.' },
      { name: 'get_font_pairings', description: 'Get proven font pairings filtered by style or mood.' },
      { name: 'analyze_section_pattern', description: 'Classify a website section by its design pattern.' },
      { name: 'generate_site_media', description: 'Generate site media references (hero imagery, illustrations) from a research brief.' },
      { name: 'synthesize_design_system', description: "Convert a moodboard's collected research into a complete design system token set." },
    ],
  },
  {
    name: 'Browser', mcpId: 'playwright', status: 'active', icon: BrowserIcon, category: 'platform',
    description: 'Browser automation & testing',
    features: ['Navigate, click, type, and inspect any web page', 'Take screenshots and full DOM snapshots', 'Evaluate JS, intercept network requests, handle dialogs', 'Drag, hover, and fill complex forms'],
    notes: ['Backed by @playwright/mcp via Steel Browser CDP.'],
    tools: [
      { name: 'browser_navigate', description: 'Navigate to a URL.' },
      { name: 'browser_navigate_back', description: 'Go back to the previous page in the history.' },
      { name: 'browser_click', description: 'Perform a click on a web page.' },
      { name: 'browser_type', description: 'Type text into an editable element.' },
      { name: 'browser_fill_form', description: 'Fill multiple form fields in a single call.' },
      { name: 'browser_press_key', description: 'Press a key on the keyboard.' },
      { name: 'browser_hover', description: 'Hover over an element on the page.' },
      { name: 'browser_drag', description: 'Perform drag-and-drop between two elements.' },
      { name: 'browser_select_option', description: 'Select an option in a dropdown.' },
      { name: 'browser_handle_dialog', description: 'Handle a JavaScript dialog (alert, confirm, prompt).' },
      { name: 'browser_snapshot', description: 'Capture an accessibility snapshot of the current page (better than screenshot for actions).' },
      { name: 'browser_take_screenshot', description: 'Take a screenshot of the current page.' },
      { name: 'browser_evaluate', description: 'Evaluate a JavaScript expression on the page or an element.' },
      { name: 'browser_network_requests', description: 'Returns all network requests since loading the page.' },
      { name: 'browser_console_messages', description: 'Returns all console messages.' },
      { name: 'browser_tabs', description: 'List, create, close, or select a browser tab.' },
      { name: 'browser_resize', description: 'Resize the browser window.' },
      { name: 'browser_wait_for', description: 'Wait for text to appear or disappear, or for a specified time to pass.' },
      { name: 'browser_file_upload', description: 'Upload one or multiple files.' },
    ],
  },
  {
    name: 'Web Search', mcpId: 'web-search', status: 'active', icon: WebSearchIcon, category: 'platform',
    description: 'Web search & retrieval',
    features: ['Search the web and fetch full page content in one call', 'Get lightweight result summaries when content is not needed', 'Extract clean readable text from a single URL'],
    notes: ['Auto-detects model context limits and trims results accordingly.'],
    tools: [
      { name: 'full-web-search', description: 'Search the web and fetch complete page content from top results. Most comprehensive option — searches and follows links to extract full page content.' },
      { name: 'get-web-search-summaries', description: 'Search the web and return only the result snippets without following links. Lightweight alternative when you only need brief results.' },
      { name: 'get-single-web-page-content', description: 'Extract and return the full content from a single web page URL. Useful for getting detailed content from a specific page without searching.' },
    ],
  },
  {
    name: 'Streamline', mcpId: 'streamline', status: 'active', icon: StreamlineIcon, category: 'platform',
    description: 'Icons & illustrations',
    features: ['Search the StreamlineHQ catalog of icons, illustrations, and elements', 'Browse Families and Sets across multiple visual styles', 'Download assets as PNG or SVG via short-lived signed URLs'],
    notes: ['HTTP MCP at public-api.streamlinehq.com. Requires a server-side STREAMLINE_API_KEY; the connector is silently skipped if it is not configured.'],
    tools: [
      { name: 'search_icons_globally', description: 'Search for icons, illustrations or elements across all Families and Sets. Use when the user asks for an asset with no style or Family preference expressed.' },
      { name: 'search_icons_by_set', description: 'Search for icons, illustrations or elements within a Set identified by setSlug.' },
      { name: 'search_icons_by_family', description: 'Search for icons, illustrations or elements within a Family identified by familySlug.' },
      { name: 'search_families', description: 'Semantic search for Families by natural-language query. Use to discover relevant Families for broad or style-oriented requests.' },
      { name: 'search_sets', description: 'Semantic search for Sets by natural-language query — discovers Sets by meaning, not by substring on the stored name.' },
      { name: 'find_sets_by_name', description: 'Case-insensitive substring match on stored Set names (minimum 3 characters).' },
      { name: 'get_all_families', description: 'Returns all available Families. Use to present the full catalog or when the user wants to browse.' },
      { name: 'get_all_sets_from_family', description: 'Returns all Sets belonging to a specific Family.' },
      { name: 'get_family_extra_details', description: 'Returns full semantic context for one Family: use cases, when to avoid, visual rules, typography pairing.' },
      { name: 'get_icon_by_hash', description: 'Retrieves detailed information about an icon (Set, variants, preview URLs, tags). Use before downloading.' },
      { name: 'download_png', description: 'Returns a short-lived signed download URL for a PNG of the icon. Plain GET on the URL retrieves the bytes.' },
      { name: 'download_svg', description: 'Returns a short-lived signed download URL for an SVG of the icon. Plain GET on the URL retrieves the bytes.' },
    ],
  },
  {
    name: 'Builder Bridge', mcpId: 'builder-bridge', status: 'active', icon: BuilderBridgeIcon, category: 'platform',
    description: 'Divi page editing',
    features: ['Edit Divi 4 (shortcodes) and Divi 5 (blocks) pages via a unified element model', 'Add, move, update, find, or remove builder elements', 'Convert HTML markup to native Divi elements', 'Backup and restore full page contents'],
    notes: ['Requires the WPOS Builder Bridge plugin on the target site. Currently scoped to Divi only — Elementor and Gutenberg are not yet supported by this MCP.'],
    tools: [
      { name: 'divi_detect_builder', description: 'Detect whether a specific post uses Divi 4 (shortcodes) or Divi 5 (blocks).' },
      { name: 'divi_init_builder', description: 'Initialize a blank WordPress page to use a specific page builder.' },
      { name: 'divi_list_pages', description: 'List pages and posts available for Divi editing.' },
      { name: 'divi_get_page_elements', description: 'Read all Divi content elements from a page as a WpcElement tree.' },
      { name: 'divi_set_page_elements', description: 'Replace ALL Divi content on a page with a new WpcElement tree.' },
      { name: 'divi_add_element', description: 'Append a new Divi element to a page.' },
      { name: 'divi_update_element', description: 'Update a single Divi element on a page by its _native_id without touching anything else.' },
      { name: 'divi_move_element', description: 'Move or reorder an element within the page tree.' },
      { name: 'divi_remove_element', description: 'Remove a single element from a page by its _native_id.' },
      { name: 'divi_find_element', description: 'Find specific elements on a page by type or content substring.' },
      { name: 'divi_convert_html', description: 'Parse raw HTML into a WpcElement array for Divi pages.' },
      { name: 'divi_get_page_settings', description: 'Read page-level Divi settings (layout, background, custom CSS, gutter width, etc.).' },
      { name: 'divi_set_page_settings', description: 'Update page-level Divi settings. Only include settings you want to change.' },
      { name: 'divi_get_theme_styles', description: 'Read the global Divi theme customizer settings — colors, fonts, layout, buttons.' },
      { name: 'divi_get_site_info', description: 'Get Divi builder info for this WordPress site.' },
      { name: TOOL_DIVI_LIST_WIDGETS, description: 'List WPOS widgets available as native Divi modules.' },
      { name: 'divi_create_backup', description: 'Manually create a backup draft of a page before making changes.' },
      { name: 'divi_list_backups', description: 'List all WPOS Bridge backup drafts for a page.' },
      { name: 'divi_restore_backup', description: 'Restore a page from a WPOS Bridge backup draft.' },
      { name: 'divi_delete_backup', description: 'Permanently delete a backup draft. Call after confirming changes are correct.' },
    ],
  },
];

/* The catalog copy above (description, features, notes, tool descriptions)
   stays English in CONNECTORS: search ranks on it and other code reads it.
   It is translated where it is shown, through keys derived from the mcpId
   (connectors.catalog.<mcpId>.description / featureN / noteN / tools.<tool>).
   The lookup is keyed by the English text itself, so only copy that really
   came from this catalog is translated; a Composio card that reuses an mcpId
   keeps its own text. */
const connectorKeySegment = (s: string) =>
  s
    // A backend wire id (wpcursor-acf, divi_list_..._widgets) keys its copy under "wpos".
    .split(LEGACY_ID_WORD).join('wpos')
    .replace(/[^a-zA-Z0-9]+([a-zA-Z0-9])?/g, (_m, ch?: string) => (ch ? ch.toUpperCase() : ''));

let connectorCopyKeyMap: Map<string, string> | null = null;

/** English catalog text → its i18n key. */
export function connectorCopyKeys(): Map<string, string> {
  if (connectorCopyKeyMap) return connectorCopyKeyMap;
  const map = new Map<string, string>();
  const add = (text: string | undefined, key: string) => {
    if (text && !map.has(text)) map.set(text, key);
  };
  for (const c of CONNECTORS) {
    const base = `connectors.catalog.${connectorKeySegment(c.mcpId)}`;
    add(c.description, `${base}.description`);
    c.features?.forEach((f, i) => add(f, `${base}.feature${i + 1}`));
    c.notes?.forEach((n, i) => add(n, `${base}.note${i + 1}`));
    c.tools?.forEach((tool) => add(tool.description, `${base}.tools.${connectorKeySegment(tool.name)}`));
  }
  connectorCopyKeyMap = map;
  return map;
}

/** Translate a piece of CONNECTORS copy; any other text passes through as-is. */
export function translateConnectorCopy(text: string): string;
export function translateConnectorCopy(text: string | undefined): string | undefined;
export function translateConnectorCopy(text: string | undefined): string | undefined {
  if (!text) return text;
  const key = connectorCopyKeys().get(text);
  if (!key) return text;
  const out = translate(key);
  // A catalog without the key hands it back unchanged; show the English then.
  return out === key ? text : out;
}

/* ── Connectors Tab — Figma 5506-1733 (redesign) ──────────────────
 * Flat list, no section headers. One search input on top, uniform
 * 79px-tall rows for both static configurable connectors AND active
 * Composio external integrations. Final row is the "+ Add external
 * integration" CTA that opens the Composio toolkit picker.
 *
 * Style tokens (verbatim from Figma 5506-1733):
 *   bg-search:      var(--surface-composer)   B5-DM, search + categories pill bg
 *   bg-row-border:  var(--border-composer)   B6-DM, 1px inset on rows
 *   bg-button:      var(--border-composer)   B6-DM, Connect/Disconnect button fill
 *   bg-button-edge: var(--surface-hover)   B7-DM, button border
 *   text-title:     var(--text-muted)   G2-DM, row title + button label
 *   text-subtle:    #797979   G1-DM, row description + search placeholder
 *   text-connected: #38C778   fill_5X8HI1, "Connected" status label
 *   radius-row:     10px
 *   radius-button:  8px
 *   radius-pill:    6px       search + categories pills
 *   row-height:     79px
 *   brand-icon:     35×35
 *   button:         hug × 27, padding 5×12, gap 6
 *   icons:          filter-lines 16×16, link-02 / link-broken-01 15×15
 *
 * "Running by default" core MCPs (Widgets, WordPress, Reference,
 * Themes, etc.) are filtered out — the Connectors tab only shows
 * things the user explicitly manages.
 */

/**
 * Standalone Connectors panel — renders ConnectorsContent without the
 * Settings page chrome (no "Settings" title, no Preferences/Handoff/
 * Account/Usage sub-tab nav). Used by the right-panel "Connectors" tab
 * so opening it doesn't dump the user into the Settings page.
 *
 * SettingsPanel's outer scroll/width wrapper is preserved verbatim so
 * the connector rows lay out identically.
 */
export function ConnectorsPanel() {
  /* The view grant, live. Hook at the top level of the component, not inside
     the JSX - the rules of hooks, and the reason ConnectorsContent could never
     early-return on this in the first place. */
  const { canView } = useConnectorGrants();
  const { t } = useT();
  /* Figma 5506:1733 — right panel is 960 wide, content rows are 880
     wide → exactly 40px padding on each side. Search row sits at y=90
     in frame (panel-top at y=50) → 40px top padding. No max-width cap
     (the Settings page uses 1022; Connectors does not). */
  return (
    <div className="ewb-connectors-geist flex flex-col h-full select-none overflow-y-auto settings-overlay-scroll" style={{ scrollbarGutter: 'stable' }}>
      {/* Drop the previous `padding-top: 40` from this wrapper — the
         search/Categories row inside ConnectorsContent is now `position:
         sticky` with its own 40px top padding, mirroring the
         SkillsCatalogPanel header. Without removing this padding-top the
         sticky row would sit 40px below the scroll-container's top edge
         while pinned, defeating the stick. */}
      <div style={{ padding: '0 40px 0', boxSizing: 'border-box' }}>
        {/* THE VIEW GRANT, applied at the panel rather than inside the content.

            `connectors.view` is what the dashboard withholds, and withholding it
            means the whole list — which connectors the workspace has and which
            sites use them. Gating here rather than with an early return inside
            ConnectorsContent is deliberate: that component runs a long list of
            hooks, and a conditional return above them would break the rules of
            hooks. Not rendering it at all is both simpler and stricter — the
            catalog fetches never fire either.

            The REST routes refuse the same reads (restConnectorViewPermission-
            Callback), so this is the courtesy half. */}
        {canView ? (
          <ConnectorsContent />
        ) : (
          <div
            style={{
              marginTop: 40,
              fontFamily: 'var(--font-content)',
              fontSize: 13,
              lineHeight: '20px',
              color: 'var(--G1-DM)',
            }}
          >
            {t('connectors.noViewPermission')}
          </div>
        )}
      </div>
      <div className="shrink-0" style={{ height: 100 }} />
    </div>
  );
}

/* Read the cached settings snapshot synchronously and translate it into
   the status overrides this panel renders, so the first render already
   shows the correct WooCommerce / Figma / Google / Jotform state when
   the cache has been preloaded. Mirrors the async path inside
   `refreshConnectorStatuses` exactly. */
/* Curated connector allowlist — only these integrations are shown in the
   Connectors tab (static rows, already-connected Composio rows, and the
   browsable catalog). Anything else Composio's ~1040-toolkit catalog
   carries is hidden. Matching is done on a normalized (lowercase,
   non-alphanumeric stripped) name/slug so "Cal.com" ~ "calcom",
   "Twitter / X" ~ "twitter"/"x", etc. all resolve correctly. */
const ALLOWED_CONNECTOR_NAMES = [
  'Stripe', 'PayPal', 'BTCPay Server', '1Password', 'ClickUp', 'Persona',
  /* 'Figma' (Composio catalog) — commented out, superseded by the first-party
     'Figma Official' row below. Uncomment to bring the Composio Figma back. */
  'Shopify', /* 'Figma', */ 'Canva', 'Webflow', 'Zeplin',
  'Cloudflare', 'Cloudflare API Key', 'GitHub', 'npm',
  'Google Analytics', 'Google Calendar', 'Google Classroom', 'Google Docs',
  'Google Drive', 'Google Maps', 'Google Meet', 'Google Photos',
  'Google Search Console', 'Google Sheets', 'Google Slides',
  'Google Contacts', 'Google Forms', 'Excel', 'OneDrive', 'Outlook',
  'Microsoft Teams', 'Dropbox', 'PostHog', 'Gmail', 'Slack', 'Slack Bot',
  'WhatsApp', 'Telegram', 'Facebook', 'Twitter', 'X', 'TikTok', 'YouTube',
  'SoundCloud', 'Spotify', 'Instagram', 'Zoom', 'Zoho Mail', 'Mattersport',
  'Semrush', 'Ahrefs', 'ActiveCampaign', 'MailerLite', 'Calendly',
  'Cal.com', 'Mailchimp', 'Intercom', 'HubSpot', 'Notion', 'Jotform',
  'monday.com', 'Monday', 'Shutterstock',
  'Mobbin', 'Mobbin MCP',
  'Google Stitch', 'Stitch', 'Figma Official', 'WooCommerce',
  'Meta Ads', 'Google Ads', 'Google AdSense', 'LinkedIn Ads', 'TikTok Ads',
  'Pinterest Ads', 'Reddit Ads', 'Threads',
];
/* Connectability of a catalog toolkit — see the classification note in ConnectorsContent. */
const PLUGIN_SUPPORTS: import('../services/composioApi').ComposioAuthScheme[] = [
  'API_KEY', 'BEARER_TOKEN', 'BASIC_AUTH', 'NO_AUTH', 'OAUTH2', 'S2S_OAUTH2', 'GOOGLE_SERVICE_ACCOUNT',
];
export const connectabilityOf = (
  t: { composio_managed_auth?: boolean; dcr_oauth?: boolean; supported_schemes?: import('../services/composioApi').ComposioAuthScheme[] },
): 'managed' | 'byo' | 'noauth' | 'unsupported' => {
  // DCR toolkits (e.g. Mobbin) are one-click too: the backend registers the
  // OAuth client itself, so it flags them dcr_oauth rather than managed.
  if (t.composio_managed_auth || t.dcr_oauth) return 'managed';
  const supportedHere = (t.supported_schemes || []).filter((s) => PLUGIN_SUPPORTS.includes(s));
  if (supportedHere.length === 0) return 'unsupported';
  if (supportedHere.every((s) => s === 'NO_AUTH')) return 'noauth';
  return 'byo';
};

export const normalizeConnectorKey = (s: string) => s.toLowerCase().replace(/[^a-z0-9]/g, '');
const ALLOWED_CONNECTOR_KEYS = new Set(ALLOWED_CONNECTOR_NAMES.map(normalizeConnectorKey));
export const isAllowedConnector = (...candidates: (string | undefined)[]) =>
  !isConnectorHiddenByFlag(...candidates)
  && candidates.some((c) => c && ALLOWED_CONNECTOR_KEYS.has(normalizeConnectorKey(c)));

/* Toolkits we serve ourselves, so Composio must never render a second row
   for them. Figma sidesteps this by name alone — our row is called "Figma
   Official" while Composio's toolkit is "figma", and the latter is simply
   left out of the allowlist above. WooCommerce cannot: our static row and
   Composio's toolkit both normalize to "woocommerce", so allowlisting the
   name we need for the static row (line ~3192) would let the Composio
   catalog entry through as well and paint a duplicate. Filtered explicitly
   out of both Composio surfaces instead. */
const FIRST_PARTY_ONLY_KEYS = new Set(['woocommerce', 'monday', 'shutterstock']);
export const isFirstPartyOnly = (slug?: string) =>
  !!slug && FIRST_PARTY_ONLY_KEYS.has(normalizeConnectorKey(slug));

/* When the Connectors tab last forced a live status probe; see its mount
   effect. Module-level so it survives the tab closing and reopening. */
let lastStatusProbeAt = 0;
const STATUS_PROBE_TTL_MS = 60_000;

/* Stable empties, so a not-yet-loaded store reads as the SAME [] every render
   instead of a new one that would retrigger every memo and effect it feeds. */
const NO_CONNECTIONS: import('../services/composioApi').ComposioConnection[] = [];
const NO_AUTH_CONFIGS: import('../services/composioApi').ComposioAuthConfig[] = [];
const NO_TOOLKITS: import('../services/composioApi').ComposioToolkit[] = [];
const NO_LOGO_URLS = new Map<string, string | undefined>();

export function overridesFromSnapshot(snap: any): Record<string, ConnectorItem['status']> {
  const overrides: Record<string, ConnectorItem['status']> = {};
  if (!snap) return overrides;
  // Framelink Figma (snap.figma) is retired from the UI; the visible 'Figma'
  // row is now the first-party official connector, driven by snap.figma_official below.
  // if (snap.figma?.configured) overrides['Figma'] = 'running';
  if (snap.woo?.key_configured && snap.woo?.secret_configured) overrides['WooCommerce'] = 'running';
  if (snap.google?.connected) {
    overrides['Google Workspace'] = 'running';
    overrides['Google Analytics'] = 'running';
    overrides['Search Console'] = 'running';
  }
  // Jotform is a Composio BYO connector now — its connected state comes from
  // the /connections rollup (a real composio_connection), not this first-party
  // snapshot. (Legacy OAuth grants still report here but no longer drive a row.)
  if (snap.stitch?.configured) overrides['Google Stitch'] = 'running';
  if (snap.monday?.configured) overrides['monday.com'] = 'running';
  if (snap.shutterstock?.configured) overrides['Shutterstock'] = 'running';
  // Figma carries a LIVE validity verdict alongside `configured` (the PHP side
  // probes api.figma.com/v1/me). `valid === false` means Figma itself rejected
  // the stored token — expired or revoked — so the row must say Reconnect, not
  // Connected. `valid` null/undefined means unverifiable (account-level key, or
  // Figma unreachable); stay optimistic there rather than nagging on a blip.
  if (snap.figma_official?.configured) {
    overrides['Figma'] = snap.figma_official.valid === false ? 'expired' : 'running';
  }
  return overrides;
}

/* The three connector grants, read once for this whole panel.

   They mirror what the dashboard offers per member: View connectors, Connect
   connectors, Disconnect connectors. Unknown counts as allowed ('' on a cold
   start, absent on a backend that predates the fields), so the panel keeps its
   old behaviour rather than emptying while a licence response is in flight.

   PRESENTATION ONLY. Every route behind this panel is now gated server-side —
   see Security::restConnectorViewPermissionCallback and the two beside it —
   because a hidden button is a courtesy and the panel is reachable by anyone
   who can open devtools. */
export function useConnectorGrants() {
  /* LIVE. Read once at render, an owner revoking "Disconnect connectors" left
     the button on screen until the next page load - and the Connectors panel is
     exactly the kind of tab somebody leaves open all day. */
  const perms = useMemberPermissions();
  /* The agency's handoff sub-permissions narrow the member grants further;
     both have to allow it. Always true for anyone not behind a handover. */
  const handoffConnect = useSubPermission('connectors.connect');
  const handoffDisconnect = useSubPermission('connectors.disconnect');
  return {
    canView: perms.canViewConnectors !== '0',
    canConnect: perms.canConnectConnectors !== '0' && handoffConnect,
    canDisconnect: perms.canDisconnectConnectors !== '0' && handoffDisconnect,
  };
}

/** Hosting has its own grants (one key reaches every site in the workspace).
 *  '' = not known yet, which the routes settle; only an explicit '0' hides.
 *  Shared with the composer's connector strip so both gate alike. */
export function useHostingGrants() {
  const memberPerms = useMemberPermissions();
  return {
    canView: memberPerms.canViewHosting !== '0',
    canConnect: memberPerms.canConnectHosting !== '0',
    canDisconnect: memberPerms.canDisconnectHosting !== '0',
  };
}

function ConnectorsContent() {
  const grants = useConnectorGrants();
  const hostingGrants = useHostingGrants();
  /* `tr`, not `t`: the catalog render below names each toolkit `t`. */
  const { t: tr } = useT();
  const [detailConnector, setDetailConnector] = React.useState<ConnectorItem | null>(null);
  const [catalogDetail, setCatalogDetail] = React.useState<{ item: ConnectorItem; connect: () => void } | null>(null);
  /* Lazy init — read any session-cached settings snapshot synchronously
     so the very first paint is already populated. App.tsx preloads the
     snapshot at boot, so by the time the user opens the Connectors panel
     the cache is typically warm and this initializer returns the real
     overrides instead of an empty object. */
  /* Shared with the composer's connector strip (useConnectorStore): one
     record of the first-party statuses, so a connect made in either place
     shows in both. Seeded from the cached snapshot for a correct first paint. */
  const statusOverrides = useFirstPartyStatuses(() => overridesFromSnapshot(getCachedSettingsSnapshot()));
  const [search, setSearch] = React.useState('');
  /* Bulletproof anti-autofill: Chrome ignores autoComplete="off"/name hints
     and, right after a connector's API-key/OAuth flow (which registers a
     password field), autofills the saved WP username ("admin") into the next
     bare text field it finds — this search box. That silently filters the list
     to "No integrations match admin" and snaps the scroll to the top. A
     readonly field is never an autofill target, so we keep the input readonly
     until the user actually focuses it (then it's a normal editable box). */
  const [searchFocused, setSearchFocused] = React.useState(false);
  /* Show the sticky-header scroll fade ONLY once the list is actually
     scrolled (Atif's request) — at the top there's nothing beneath the
     header to fade, so the gradient stays hidden until scrollTop > 0. */
  const stickyHeaderRef = React.useRef<HTMLDivElement>(null);
  const [scrolled, setScrolled] = React.useState(false);
  React.useEffect(() => {
    /* Find the actual scrollable ancestor by walking up and checking computed
       overflow-y (robust — doesn't depend on a specific class name). */
    let el: HTMLElement | null = stickyHeaderRef.current?.parentElement ?? null;
    let scroller: HTMLElement | null = null;
    while (el) {
      const oy = getComputedStyle(el).overflowY;
      if (oy === 'auto' || oy === 'scroll') { scroller = el; break; }
      el = el.parentElement;
    }
    if (!scroller) return;
    const target = scroller;
    const onScroll = () => setScrolled(target.scrollTop > 0);
    onScroll();
    target.addEventListener('scroll', onScroll, { passive: true });
    return () => target.removeEventListener('scroll', onScroll);
  }, []);

  /* Universal-search "open this connector" handoff.
     NewTabLauncher publishes a focus target on connectorFocusBus when a
     Connectors hit is clicked; consume on mount and live-subscribe so
     the search input pins to that connector's name, collapsing the
     visible list to the picked row. Same lifecycle as
     MediaGalleryPanel's mediaFocusBus block. */
  React.useEffect(() => {
    const apply = (t: ConnectorFocusTarget) => setSearch(t.name);
    const pending = connectorFocusBus.consume();
    if (pending) apply(pending);
    return connectorFocusBus.subscribe(apply);
  }, []);

  /* Infinite-scroll pagination over the Composio catalog (~1040 items).
     Rendering them all at once locks the panel for ~1–2s — pagination
     keeps the initial render to PAGE_SIZE rows and grows by PAGE_SIZE
     each time the sentinel below the list scrolls into view. Reset
     to PAGE_SIZE whenever the filter changes (search edit / category
     swap) so the user always starts at the top of the new result set. */
  const PAGE_SIZE = 15;
  const [visibleCount, setVisibleCount] = React.useState(PAGE_SIZE);
  const loadMoreRef = React.useRef<HTMLDivElement | null>(null);

  /* Composio state — initialized from the session-level caches in
     composioApi (preloaded at App boot) so the very first render already
     has rows. `refreshComposio` below revalidates in the background. */
  /* Read live from the shared Composio caches (useConnectorStore), not copied
     into local state: the composer's connector strip shows the same data, and
     a copy here went stale the moment the strip connected something. */
  const composioConnections = useComposioConnections() ?? NO_CONNECTIONS;
  const composioAuthConfigs = useComposioAuthConfigs() ?? NO_AUTH_CONFIGS;
  // Composio connection id currently being disconnected — drives the inline
  // row's spinner + disabled state so the Disconnect button can't be clicked
  // twice while the request is in flight.
  // BYO setup modal — opened when the user clicks Connect on a toolkit that
  // needs customer-supplied credentials. `setupConfigId` carries this site's
  // existing credential for that toolkit when there is one, so the modal
  // updates it instead of trying (and failing) to create a second.
  const [setupToolkit, setSetupToolkit] = React.useState<import('../services/composioApi').ComposioToolkit | null>(null);
  const [setupConfigId, setSetupConfigId] = React.useState<number | null>(null);

  // Catalog state — load all toolkits once on mount, then filter in-memory.
  // Composio's catalog is ~1040 items and stable; one fetch loop drains the
  // cursor in the background, then `search` filters the rendered list with
  // no further network roundtrips.
  const catalog = useComposioCatalog() ?? NO_TOOLKITS;
  // Starts true (not false) — the fetch effect below always runs on mount,
  // but only flips this to true *after* the first paint. Starting false
  // meant one frame rendered with catalogLoading=false + empty catalog
  // (neither the loader nor any rows), before the loader appeared on the
  // next render — a brief "nothing, then loader" flash on every open.
  /* True only when there is nothing cached to show: a catalog another surface
     already loaded paints at once instead of behind a loader. */
  const [catalogLoading, setCatalogLoading] = React.useState(() => getCachedComposioCatalog() === null);
  // Same shape as catalogLoading, for the OTHER two independent fetches this
  // panel needs before a row's status is trustworthy (connections + static
  // statuses). Without these, isInitialLoading below gated on the catalog
  // fetch ALONE — the catalog is a single cached endpoint that typically wins
  // the race against the two connection/status round-trips, so the full list
  // painted immediately using whatever composioConnections/statusOverrides
  // held at that instant (cold/empty on a fresh load). An actually-connected
  // toolkit rendered in "Available" with a "Connect" button, then jumped into
  // "Connected" a moment later when the slower fetches landed — a wrong state
  // flashing to the right one, not a loading skeleton resolving.
  const [connectionsLoaded, setConnectionsLoaded] = React.useState(() => getCachedComposioConnections() !== null);
  /* A cached snapshot IS a loaded status: an empty record then means "none
     connected", not "still loading". Starting false made every reopen hold
     the whole list behind the loader until a fresh probe came back, whenever
     no first-party connector was connected. */
  const [statusLoaded, setStatusLoaded] = React.useState(() => getCachedSettingsSnapshot() !== null);

  const { connectionStatus, triggerComposioMcpReload, notifyComposioDisconnect, pushNotification } = useChat();
  const isConnected = connectionStatus === 'connected';
  void isConnected; // kept for parity with old code; unused after the redesign

  /* Fetch token-based connector statuses through the SWR helper so the
     module cache stays in sync with the latest snapshot. Falls back to
     the legacy connectorApi if settings is unreachable (e.g. pre-Phase-A
     backends). Always called via `void` from effects — fire-and-forget. */
  const refreshConnectorStatuses = React.useCallback(async (force = false) => {
    try {
      const snap = await refreshSettingsSnapshot(force);
      setFirstPartyStatuses(overridesFromSnapshot(snap));
    } catch {
      try {
        const { connectorApi } = await import('../services/api');
        const { connectors } = await connectorApi.getStatus();
        const overrides: Record<string, ConnectorItem['status']> = {};
        for (const [name, hasToken] of Object.entries(connectors)) {
          if (hasToken) overrides[name] = 'running';
        }
        setFirstPartyStatuses(overrides);
      } catch { /* silently fail */ }
    } finally {
      setStatusLoaded(true);
    }
  }, []);

  React.useEffect(() => {
    /* Cross-tab/sibling-instance signal that the snapshot changed —
       drop the cache so the next read fetches fresh data instead of
       serving the stale row that triggered the event. */
    const handler = () => {
      invalidateSettingsSnapshot();
      void refreshConnectorStatuses(true);
    };
    /* Force a live probe on mount (bypasses BOTH the frontend snapshot cache
       and the plugin's 60s account-level status transient) so a connection made
       elsewhere — e.g. Stitch connected from the dashboard — shows as connected
       the moment the Connectors panel opens, instead of only after the stale
       transient expires. */
    /* PAINT FIRST, REVALIDATE AFTER - the panel used to do the opposite.
     *
     * It called invalidateSettingsSnapshot() and then a FORCED refresh, and
     * waited on it. `?refresh=1` deletes four status transients on the way in,
     * so answering that one request made the plugin re-probe first-party,
     * Google, Jotform and Figma against the backend, one after another, before
     * a single connector row could be drawn. Opening Connectors therefore cost
     * the sum of four network round trips every single time - which is what
     * made the tab feel slow, and it got slower the more integrations a site
     * had.
     *
     * The intent behind it is real and is kept: a connection made somewhere
     * else - Stitch connected from the dashboard - has to show up here without
     * waiting out a 60s transient. But that is a job for a REVALIDATION, not
     * for the first paint. So:
     *
     *   1. the cached snapshot renders immediately (usually already in memory,
     *      seeded at boot by App.tsx), and
     *   2. the forced re-probe runs behind it and repaints if anything moved.
     *
     * Stale-while-revalidate, in other words. The worst case is a row showing
     * a status that is seconds old and correcting itself, which nobody notices;
     * the case it replaces is a blank panel for as long as four backend calls
     * take, which everybody does. */
    /* ONE request first, the revalidation after it. This used to fire both in
       the same tick, with an invalidate in between: on a cold open that put
       `/settings` and `/settings?refresh=1` on the wire together, and the second
       made the plugin drop all four status caches and probe again while the
       first, the one the first paint is waiting on, was still being answered.
       The snapshot is also no longer emptied before the re-probe, so a quick
       reopen finds it instead of the loader.

       The forced re-probe is how a connection made elsewhere (the dashboard)
       shows up here, so it stays, at most once a minute: the plugin caches these
       statuses for 60s server-side anyway, so re-probing sooner cannot learn
       anything. A connect or disconnect still refreshes at once, through the
       settings-updated event below.

       And no request that learns nothing: with a snapshot already in memory
       (the boot warm-up, or an earlier visit) there is nothing to wait for, so
       a due re-probe is the ONLY request, and otherwise one quiet revalidation
       of what is on screen. The plain read-then-re-probe pair is for a cold
       open, where the first answer is what the first paint is waiting on. */
    let alive = true;
    const haveSnapshot = getCachedSettingsSnapshot() !== null;
    const reprobeDue = Date.now() - lastStatusProbeAt > STATUS_PROBE_TTL_MS;
    void (async () => {
      if (!haveSnapshot) await refreshConnectorStatuses(false);
      if (!alive) return;
      if (reprobeDue) {
        lastStatusProbeAt = Date.now();
        await refreshConnectorStatuses(true);
      } else if (haveSnapshot) {
        await refreshConnectorStatuses(false);
      }
    })();
    window.addEventListener('wpos:settings-updated', handler);
    return () => {
      alive = false;
      window.removeEventListener('wpos:settings-updated', handler);
    };
  }, [refreshConnectorStatuses]);

  /* The curated allowlist and its two filters live at module scope
     (ALLOWED_CONNECTOR_NAMES, isAllowedConnector, isFirstPartyOnly below the
     imports) so the composer's connector strip shows exactly this tab's set. */

  /* Static connectors are whitelisted, not filtered by category. Anything
     not on this list is hidden from the UI:
       - 'core' / 'platform' MCPs run by default — no user action needed.
       - ACF runs on its own once the ACF plugin is installed.
       - Google Workspace / Analytics / Search Console move to Composio.
       - Figma also moves to Composio.
       - WooCommerce is back as a static/first-party row: it now carries the
         one-click connect flow (generates its own WC REST key in-process),
         so it needs its own card rather than a Composio catalog entry.
     Jotform and Stitch are static/first-party (their own auth flows below)
     — both must stay in ALLOWED_CONNECTOR_NAMES too so this filter doesn't
     hide their rows; the separate Composio-catalog filters below hide only
     the *duplicate* Composio "jotform" toolkit (Stitch has no Composio
     coverage to dedupe against). */
  // Jotform migrated to a Composio BYO connector — it renders from the catalog
  // + its /connections row like Slack/Notion, no longer a static/first-party row.
  /* Migrated connectors that KEEP their bespoke detail card. Their row now
     comes from /connections (a plain Composio row with a Disconnect button),
     which silently dropped the features/tools/notes view Jotform used to have.
     A slug listed here gets "View Details" on its connected row, opening the
     CONNECTORS entry below; disconnect happens inside that modal (routed to
     the Composio path by handleRemove). */
  const COMPOSIO_DETAIL_SLUGS = new Set<string>(['jotform']);
  const composioDetailFor = (slug: string): ConnectorItem | undefined => {
    const key = normalizeConnectorKey(slug);
    if (!COMPOSIO_DETAIL_SLUGS.has(slug.toLowerCase())) return undefined;
    return CONNECTORS.find((c) => normalizeConnectorKey(c.mcpId) === key);
  };
  const connectors = CONNECTORS
    .filter((c) => STATIC_VISIBLE_CONNECTORS.has(c.mcpId) && isAllowedConnector(c.name, c.mcpId))
    .map((c) => {
      if (statusOverrides[c.name]) return { ...c, status: statusOverrides[c.name] };
      return c;
    });

  /* All connector errors (load failures, connect failures, disconnect
     failures) surface in the chat-input notification stack above the
     composer — the same surface as the connect-success / disconnect
     banners — instead of an inline panel banner. Keyed on a stable id so a
     repeated failure replaces the previous one, with the bezier connector
     icon (mapped by id in ChatInput) and a 5s auto-dismiss. Defined before
     the handlers below so they can all reference it. */
  const pushComposioError = React.useCallback((message: string) => {
    pushNotification({
      id: 'composio-connect-error',
      type: 'error',
      message,
      dismissible: true,
      autoDismissMs: 5000,
    });
  }, [pushNotification]);

  /* ── Composio refresh + handlers ───────────────────────────────
     Runs both fetches through the SWR helpers so the module caches
     stay current. Concurrent callers share the same in-flight promise,
     so consecutive `refreshComposio()` calls (e.g. mount + focus +
     post-mutation refetch) collapse into one network round-trip per
     endpoint. */
  const refreshComposio = React.useCallback(async () => {
    try {
      // The caches emit on success, which repaints this tab and the strip.
      await Promise.all([
        refreshComposioConnections(),
        refreshComposioAuthConfigs(),
      ]);
    } catch (err: any) {
      // Backend not deployed yet → soft-fail: the rows read as empty.
      if (err?.status === 404) {
        /* nothing to show; the store stays empty */
      } else {
        pushComposioError(err?.message || translate('connectors.error.loadIntegrations'));
      }
    } finally {
      setConnectionsLoaded(true);
    }
  }, [pushComposioError]);

  /* On open, fetch only what has never been loaded. Data another surface (or
     an earlier open of this tab) already has is shown as it is, not fetched
     again; staying fresh is the job of the focus revalidation below and of
     the refresh every connect and disconnect already does. */
  React.useEffect(() => {
    if (composioConnectionsNeedFetch() || getCachedComposioAuthConfigs() === null) {
      void refreshComposio();
    } else {
      setConnectionsLoaded(true);
    }
  }, [refreshComposio]);

  /* Cross-surface freshness. The user-app dashboard and this plugin panel
     mutate the SAME backend connection rows, but each only refetches on its
     own connect/disconnect. So a disconnect done in the app leaves this panel
     showing "connected" until reopened. Revalidate against the backend (which
     live-reconciles Composio on every GET /connections) whenever this tab
     regains focus / becomes visible — the moment the user returns here after
     acting on the other surface, the list catches up. Idle cost is zero; no
     polling. Invalidate first so the SWR helpers refetch instead of serving
     the stale pre-change snapshot. */
  React.useEffect(() => {
    const revalidate = () => {
      if (document.visibilityState !== 'visible') return;
      invalidateComposioConnections();
      invalidateComposioAuthConfigs();
      void refreshComposio();
    };
    window.addEventListener('focus', revalidate);
    document.addEventListener('visibilitychange', revalidate);
    return () => {
      window.removeEventListener('focus', revalidate);
      document.removeEventListener('visibilitychange', revalidate);
    };
  }, [refreshComposio]);

  /* The flow itself lives in useComposioConnect so the composer's connector
     picker runs the SAME one rather than a second copy. What stays here is the
     part only this panel can do: resolving the toolkit and opening the BYO
     API-key modal when the backend says credentials are needed first. */
  const { locked: connectorsLocked, openUpgrade: openConnectorUpgrade } = useFreePlanConnectorLock();
  const { connect: handleComposioConnect, cancel: cancelComposioConnect, pendingSlug } = useComposioConnect({
    onNeedsSetup: (slug) => {
      /* Fall back to the synthetic Jotform toolkit when the catalog does not
         carry it: the backend caches the catalog for 24h, so right after
         Jotform was un-hidden `catalog.find` still misses. */
      const toolkit = catalog.find((t) => t.slug === slug)
        || (slug.toLowerCase() === 'jotform' ? JOTFORM_COMPOSIO_TOOLKIT : undefined);
      if (!toolkit) return false; // nothing to open; let the connect fail out loud
      setSetupConfigId(null);
      setSetupToolkit(toolkit);
      return true;
    },
    onError: pushComposioError,
    onConnected: (slug) => {
      // Trigger Claude to pick up the new MCP tools and report on them.
      const displayName = catalog.find((t) => t.slug === slug)?.name || slug;
      try {
        triggerComposioMcpReload(slug, displayName);
      } catch (err) {
        // Best-effort — never block the success path.
        console.warn('[Composio] failed to trigger MCP reload', err);
      }
    },
  });

  /**
   * Modal `onCreated` callback. Once the BYO auth_config is saved, immediately
   * re-fire the connect flow — backend now resolves the saved config and
   * hands us a redirectUrl (OAuth toolkits) or a no-op for NO_AUTH/API_KEY.
   */
  const handleByoCreated = React.useCallback(async ({ toolkitSlug }: { toolkitSlug: string }) => {
    setSetupToolkit(null);
    // Refresh auth_config list so the catalog can render "Setup complete"
    // badges for this toolkit on the next render pass.
    try {
      invalidateComposioAuthConfigs();
      await refreshComposioAuthConfigs(); // emits; both surfaces repaint
    } catch (_) { /* non-blocking */ }
    // Now re-fire the existing connect flow — the resolver picks up the
    // freshly-saved BYO config this time.
    void handleComposioConnect(toolkitSlug);
  }, [handleComposioConnect]);

  /* ── Read pre-loaded catalog ─────────────────────────────────────
   * The catalog is fetched + cached at app boot via
   * preloadComposioCatalog() in App.tsx, so by the time the user
   * opens the Connectors tab the array is already in memory. We just
   * await the cached promise here — typically resolves synchronously.
   * On a fresh tab open with no preload (paranoid path), getComposioCatalog
   * will fetch on demand and populate the cache for future opens. */
  React.useEffect(() => {
    // Already loaded, by the boot warm-up or the composer's strip: done.
    if (getCachedComposioCatalog() !== null) { setCatalogLoading(false); return; }
    let cancelled = false;
    setCatalogLoading(true);
    (async () => {
      try {
        const { getComposioCatalog } = await import('../services/composioApi');
        await getComposioCatalog(); // fills the shared cache, which repaints this
      } catch (err: any) {
        if (!cancelled) pushComposioError(err?.message || translate('connectors.error.loadCatalog'));
      } finally {
        if (!cancelled) setCatalogLoading(false);
      }
    })();
    return () => { cancelled = true; };
  }, []);

  /* Disconnect, Composio and first-party alike, runs through the shared
     useConnectorDisconnect so the composer's connector strip revokes a
     connector exactly as this tab does. The grant check, the slug-at-click-
     time revoke and the banners all live there now. */
  const {
    disconnectComposio: handleComposioDisconnect,
    disconnectFirstParty: handleRemove,
    disconnectingId,
  } = useConnectorDisconnect({ onError: pushComposioError });

  const handleStatusChange = (name: string, status: ConnectorItem['status']) => {
    patchFirstPartyStatus(name, status);
  };

  /* ── WooCommerce: connect straight from the row, no detail modal ──
     Every other first-party connector opens the modal because it has to —
     Figma/Stitch need a token pasted, Google needs an OAuth popup. Woo needs
     nothing: the plugin is already running on the same WordPress with admin
     caps, so it mints its own WC REST key in-process. Opening a modal just to
     show one button, then closing it again, is a dialog whose only content is
     the click that dismisses it.

     Feedback goes where every other connector's goes — the notification stack
     above the composer — rather than into a panel the user is leaving anyway.

     The modal is still reachable by clicking the row body ("View Details"):
     it holds the tools list and the manual paste-in fallback, which is the
     only path left on a site where the one-click generator can't run. */
  const [wooConnecting, setWooConnecting] = React.useState(false);
  const handleWooConnect = React.useCallback(async () => {
    if (wooConnecting) return;
    setWooConnecting(true);
    try {
      const { settingsApi } = await import('../services/settingsApi');
      const result = await settingsApi.connectors.woo.connect();

      const meta = result.meta;
      const skipped = meta?.validation === 'skipped';

      /* Only a real rejection is an error. 'skipped' is the HTTP-site case:
         the key was minted and saved, we just declined to prove it over
         plaintext. Treating that as a failure told the user "Credentials
         saved" in red and left the row sitting in Available — the message and
         the styling contradicting each other, on every local and staging
         site. */
      if (!result.validated && !skipped) {
        pushComposioError(
          meta?.message
            || translate('connectors.woo.validationFailed'),
        );
        return;
      }

      handleStatusChange('WooCommerce', 'running');
      window.dispatchEvent(new Event('wpos:settings-updated'));

      /* Rewrite .mcp.json and cycle the agent, exactly as a Composio connect
         does. The credential reaching the backend is not enough on its own:
         the running process was spawned from a config written before it
         existed, so without this the tools only appear after a page reload —
         which is precisely the state that had the agent insisting WooCommerce
         was connected while holding none of its tools. */
      triggerComposioMcpReload('woocommerce', 'WooCommerce');

      /* Verified → the shared first-party success strip, same id/wording as
         the modal's tail so one-click and pasted-key connects read alike.

         Unverified → its own id, because the shared one is shortened to
         "X connected" at the render layer and would eat the caveat. The
         caveat IS the message here: connected, unproven, and the first real
         call is what will tell us. */
      pushNotification(skipped
        ? {
          id: 'connector-connected-unverified',
          type: 'success',
          message: translate('connectors.woo.connectedUnverified'),
          dismissible: true,
          autoDismissMs: 8000,
        }
        : {
          id: 'connector-connected',
          type: 'success',
          message: translate('connectors.toast.connected', { name: 'WooCommerce' }),
          dismissible: true,
          autoDismissMs: 6000,
        });
    } catch (e: any) {
      pushComposioError(e?.message || translate('connectors.woo.connectFailed'));
    } finally {
      setWooConnecting(false);
    }
  }, [wooConnecting, pushComposioError, pushNotification, triggerComposioMcpReload]);

  /* Disconnect handler for static connectors (Figma, WooCommerce, Stitch,
     Google, Jotform). Was previously dead code — defined but never wired to
     any button, which is why "Disconnect" on e.g. Jotform did nothing (see
     kanban #1035 problem 2). Now passed into ConnectorDetailModal as
     onDisconnect; the modal renders a real Disconnect action next to the
     "Connected" pill and awaits this to know whether it actually worked.
     Also fixes a silent-failure bug: the google/jotform fetch() calls never
     checked response.ok, so a failed backend disconnect (403/500/etc.) was
     treated as success — status flipped locally, error swallowed. Now
     throws on a non-OK response so the caller sees the real failure. */


  /* ── Search filter — single input over both static + Composio rows ─ */
  const q = search.trim().toLowerCase();
  /* Name/slug substring match + relevance rank: see connectorSearch.ts. */
  const matches = (text?: string) => connectorMatches(q, text);
  const searchRank = (name = '', slug = '', description = '') =>
    connectorSearchRank(q, name, slug, description);

  /* All three result sets are sorted alphabetically by display name so
     the user always sees A→Z regardless of fetch order. localeCompare
     with `sensitivity: 'base'` ignores case + accents so "Airtable" and
     "airtable" sort identically. */
  const byName = (a: string, b: string) =>
    a.localeCompare(b, undefined, { sensitivity: 'base' });

  const filteredStatic = connectors
    .filter((c) => matches(c.name))
    .sort((a, b) => searchRank(a.name) - searchRank(b.name) || byName(a.name, b.name));
  // "Connected" means status === 'ACTIVE'. The backend /connections live-
  // reconciles against Composio before responding, so anything else
  // (INITIATED leftovers from a half-finished OAuth, EXPIRED, FAILED,
  // INACTIVE) is not actually a working connection and must not surface
  // a Disconnect button or block the slug from appearing in the catalog.
  // Jotform is served by our bespoke static connector (above), and its
  // Composio toolkit is filtered out of the catalog backend-side. Guard
  // here too so any pre-existing Composio Jotform grant (connected before
  // the toolkit was hidden) doesn't render a duplicate row.
  const visibleComposio = composioConnections.filter(
    (c) => c.status === 'ACTIVE'
      && isAllowedConnector(c.toolkitSlug)
      && !isFirstPartyOnly(c.toolkitSlug),
  );
  // ONE row per toolkit. A site can legitimately see two ACTIVE connections for
  // the same toolkit: the account-wide one it inherits from the dashboard, plus
  // its own site-scoped one — the backend's conflict check is per-scope, so
  // connecting here while the account is already connected creates a second row
  // rather than a 409. Rendering both painted a duplicate card (two identical
  // "Jotform" rows). Keep the site-scoped connection (the one this site owns);
  // Disconnect resolves by slug and revokes every ACTIVE row regardless.
  const dedupedComposio = Array.from(
    visibleComposio
      .reduce((m, c) => {
        const key = c.toolkitSlug.toLowerCase();
        const prev = m.get(key);
        if (!prev || (prev.scope !== 'site' && c.scope === 'site')) m.set(key, c);
        return m;
      }, new Map<string, import('../services/composioApi').ComposioConnection>())
      .values(),
  );
  const filteredComposio = dedupedComposio
    .filter((c) => matches(c.toolkitSlug.replace(/[_-]/g, ' ')))
    .sort((a, b) => {
      const an = a.toolkitSlug.replace(/[_-]/g, ' ');
      const bn = b.toolkitSlug.replace(/[_-]/g, ' ');
      return searchRank(an) - searchRank(bn) || byName(a.toolkitSlug, b.toolkitSlug);
    });

  // Slugs already connected — used both to:
  //   a) exclude them from the available-catalog block below, and
  //   b) flip the "Connected" visual on Composio rows up top.
  const connectedSlugs = new Set(
    composioConnections
      .filter((c) => c.status === 'ACTIVE')
      .map((c) => c.toolkitSlug.toLowerCase()),
  );
  // BYO Phase B+: surface every toolkit. Connectability is now a 3-state:
  //   - managed (one-click OAuth) → composio_managed_auth === true
  //   - BYO (setup modal required) → supported_schemes has at least one entry
  //     in our SUPPORTED_HERE_SET (API_KEY / BEARER_TOKEN / NO_AUTH for v1;
  //     more as Phases C–E land)
  //   - unsupported (OAUTH1, CUSTOM, or no schemes published) → show greyed
  //     out with "Not supported yet" pill
  // Older backends without supported_schemes fall back to the managed flag.
  /* Category filter — driven by the Categories dropdown. Composio tags each
     of its ~1040 toolkits with its own taxonomy (dozens of categories);
     that made sense when the catalog was browsable at full size, but now
     that ConnectorsContent only ever shows the curated Tier-1 allowlist
     (~17 connectors, see isAllowedConnector above), deriving the dropdown
     from raw t.categories produces a long, mostly-irrelevant list for a
     handful of items. Replaced with a small hand-picked taxonomy grouping
     just this allowlist into buckets that are actually useful to scan.
     Keyed by normalized slug/mcpId so it matches both Composio catalog
     rows (t.slug) and static rows (c.mcpId). */
  const CONNECTOR_CATEGORIES: Record<string, string> = {
    google_analytics: 'Analytics & SEO',
    google_search_console: 'Analytics & SEO',
    posthog: 'Analytics & SEO',
    stripe: 'Payments',
    paypal: 'Payments',
    mailchimp: 'Marketing & CRM',
    hubspot: 'Marketing & CRM',
    intercom: 'Marketing & CRM',
    calendly: 'Productivity',
    woocommerce: 'Payments',
    googlesheets: 'Productivity',
    googledrive: 'Productivity',
    googledocs: 'Productivity',
    googlecalendar: 'Productivity',
    notion: 'Productivity',
    monday: 'Productivity',
    shutterstock: 'Design',
    mobbin_mcp: 'Design',
    slack: 'Communication',
    canva: 'Design',
    figma: 'Design',
    stitch: 'Design',
    'figma-official': 'Design',
    jotform: 'Forms',
    metaads: 'Marketing & CRM',
    googleads: 'Marketing & CRM',
    google_adsense: 'Marketing & CRM',
    linkedin_ads: 'Marketing & CRM',
    tiktok_ads: 'Marketing & CRM',
    pinterest_ads: 'Marketing & CRM',
    reddit_ads: 'Marketing & CRM',
    threads: 'Communication',
  };
  const categoryOf = (slug?: string) => (slug ? CONNECTOR_CATEGORIES[slug.toLowerCase()] : undefined);
  const [categoryFilter, setCategoryFilter] = React.useState<string | null>(null);
  /* The English names above stay the filter values; only the label is translated. */
  const CATEGORY_LABEL_KEYS: Record<string, string> = {
    'Analytics & SEO': 'connectors.category.analyticsSeo',
    Payments: 'connectors.category.payments',
    'Marketing & CRM': 'connectors.category.marketingCrm',
    Productivity: 'connectors.category.productivity',
    Design: 'connectors.category.design',
    Communication: 'connectors.category.communication',
    Forms: 'connectors.category.forms',
    Hosting: 'connectors.category.hosting',
  };
  const prettyCategory = (c: string) => (CATEGORY_LABEL_KEYS[c] ? tr(CATEGORY_LABEL_KEYS[c]) : c);
  const HOSTING_CATEGORY = 'Hosting';
  const allCategories = [
    ...Array.from(new Set(Object.values(CONNECTOR_CATEGORIES))).sort((a, b) => byName(a, b)),
    ...(hostingGrants.canView ? [HOSTING_CATEGORY] : []),
  ];

  /* Connectability classification for a catalog toolkit:
       managed → one-click OAuth, byo → setup-credentials modal,
       noauth → public API (nothing to connect, "Ready to use"),
       unsupported → auth scheme we don't implement yet ("Unavailable").
     Only managed + byo are actionable, so noauth + unsupported rows are
     hidden from the list entirely. */
  const availableCatalog = catalog
    .filter((t) => isAllowedConnector(t.name, t.slug))
    .filter((t) => !isFirstPartyOnly(t.slug) && !isFirstPartyOnly(t.name))
    .filter((t) => !connectedSlugs.has((t.slug || '').toLowerCase()))
    .filter((t) => {
      const c = connectabilityOf(t);
      return c === 'managed' || c === 'byo';
    })
    .filter((t) => !categoryFilter || categoryOf(t.slug) === categoryFilter)
    .filter((t) => matches(t.name) || matches(t.slug));

  /* Slug → logo lookup over the already-cached catalog. Connected rows come
     from /connections (ComposioConnection) which carries only the slug, not a
     logo_url — so without this they fell back to a per-row async listToolkits()
     fetch that flashed a letter monogram (and showed the wrong/placeholder icon
     when it failed). The catalog is fetched + cached at app boot, so we can map
     the real logo straight onto the connected row and skip the fetch entirely. */
  const logoUrlBySlug = new Map(
    catalog.map((t) => [t.slug.toLowerCase(), t.logo_url || undefined]),
  );

  /* Icons resolve through the module-level connectorIcon / composioRowIcon,
     which the composer's connector strip calls too, so a connector's mark is
     the same in both places. */
  const staticConnectorIcon = (c: ConnectorItem) => connectorIcon(c, logoUrlBySlug);

  /* Merge non-running static connectors (e.g. WooCommerce when it's not
     configured) into the catalog stream and sort the whole list A→Z so
     WooCommerce lands in its alphabetical slot (the W's) instead of
     floating above the catalog. Each entry tags its `kind` so the
     render loop knows which row component to emit. */
  type StaticItem = (typeof connectors)[number];
  type CatalogItem = (typeof catalog)[number];
  type MergedRow =
    | { kind: 'catalog'; sortName: string; rank: number; data: CatalogItem }
    | { kind: 'static'; sortName: string; rank: number; data: StaticItem }
    | { kind: 'hosting'; sortName: string; rank: number; data: HostingEntry };
  /* Hosting providers are rows like any other: connected ones join the
     Connected group, the rest take their A→Z slot among the available. The
     Hosting category still lists them on their own (HostingConnectorRows). */
  const hosting = useHostingEntries({
    enabled: hostingGrants.canView,
    query: q,
    canConnect: hostingGrants.canConnect,
    canDisconnect: hostingGrants.canDisconnect,
  });
  const hostingInList = hostingGrants.canView && !categoryFilter;
  const nonRunningStatic = filteredStatic
    // 'expired' stays out of Available — it's still a connected connector, just
    // one holding a dead credential, and it renders up in the Connected group
    // with a Reconnect action. Listing it here too would show it twice.
    .filter((c) => c.status !== 'active' && c.status !== 'running' && c.status !== 'expired')
    .filter((c) => !categoryFilter || categoryOf(c.mcpId) === categoryFilter);
  const mergedAvailable: MergedRow[] = [
    ...availableCatalog.map<MergedRow>((t) => ({
      kind: 'catalog', sortName: t.name, rank: searchRank(t.name, t.slug, t.description), data: t,
    })),
    ...nonRunningStatic.map<MergedRow>((c) => ({
      kind: 'static', sortName: c.name, rank: searchRank(c.name, undefined, c.description), data: c,
    })),
    ...(hostingInList ? hosting.entries.filter((e) => !e.connected) : []).map<MergedRow>((e) => ({
      kind: 'hosting', sortName: e.name, rank: searchRank(e.name, undefined, 'hosting'), data: e,
    })),
  ].sort((a, b) => {
    // Active search → relevance rank wins, A→Z tiebreak. No search → pure
    // A→Z, matching the user-app dashboard's Connectors list style.
    if (q) return (a.rank - b.rank) || byName(a.sortName, b.sortName);
    return byName(a.sortName, b.sortName);
  });
  const visibleMerged = mergedAvailable.slice(0, visibleCount);
  const hasMoreCatalog = visibleCount < mergedAvailable.length;

  // The Categories chip is now a pure category filter (status options
  // removed), so both the connected and available sections always render.
  const [filterOpen, setFilterOpen] = React.useState(false);

  /* Reset to the first page whenever the result set changes — a search
     query edit or category swap invalidates the current page so the user
     lands at the top of the new list. */
  React.useEffect(() => {
    setVisibleCount(PAGE_SIZE);
  }, [q, categoryFilter]);

  /* IntersectionObserver on the sentinel below the list — when it
     scrolls into view (within the panel's scroll container), grow
     visibleCount by PAGE_SIZE. The 200px rootMargin gives us a small
     prefetch buffer so the next batch is ready before the user hits
     the very bottom. */
  React.useEffect(() => {
    if (!hasMoreCatalog) return;
    const sentinel = loadMoreRef.current;
    if (!sentinel || typeof IntersectionObserver === 'undefined') return;
    const io = new IntersectionObserver(
      (entries) => {
        for (const entry of entries) {
          if (entry.isIntersecting) {
            setVisibleCount((v) => Math.min(v + PAGE_SIZE, mergedAvailable.length));
            break;
          }
        }
      },
      { rootMargin: '200px 0px' },
    );
    io.observe(sentinel);
    return () => io.disconnect();
  }, [hasMoreCatalog, mergedAvailable.length]);

  // Close the filter dropdown on outside click.
  React.useEffect(() => {
    if (!filterOpen) return;
    const handler = () => setFilterOpen(false);
    document.addEventListener('click', handler);
    return () => document.removeEventListener('click', handler);
  }, [filterOpen]);

  /* The Hosting category shows only the hosting rows; every other category
     (and All) shows the app connectors as before. */
  const showConnected = categoryFilter !== HOSTING_CATEGORY;
  const showAvailable = categoryFilter !== HOSTING_CATEGORY;

  /* First open: the catalog, live connections, and static statuses are all
     still being fetched. Until EVERY ONE of the three lands, hold back EVERY
     row — including the static WooCommerce connector — and show a single
     loader instead. Otherwise WooCommerce (which is available synchronously)
     paints first and alone, then the Composio rows pop in and re-sort around
     it — and, worse, an already-connected toolkit briefly renders as
     "Available"/"Connect" using cold composioConnections/statusOverrides,
     then jumps into "Connected" a moment later once those two catch up. Gate
     each half on "already resolved OR already has data" so a cached/instant
     fetch skips the loader entirely instead of blocking on a state flip that
     already happened before this render. */
  const isInitialLoading =
    (catalogLoading && availableCatalog.length === 0) ||
    (!connectionsLoaded && composioConnections.length === 0);

  /* The first-party statuses (WooCommerce, Figma, Google, Stitch, monday) used
     to be a THIRD condition above, so the whole list sat behind the loader until
     the settings snapshot came back. That request is the slowest one on the
     page: the plugin rebuilds four integration statuses from caches that expire
     every minute, one backend probe each. The composer's connector strip never
     waited for it and is instant. Those statuses decide only the first-party
     rows, so only those rows wait: the Composio and hosting rows (whose state
     comes from the connections, still gated above) paint at once, and a
     first-party row shows a placeholder where its button goes until its state is
     known. */
  const statusPending = !statusLoaded && Object.keys(statusOverrides).length === 0;

  return (
    <>
      {/* Search input + categories pill — Figma 5506:1733.
          Search bar 757×32, B5-DM var(--surface-composer), radius 6, icon at x=9, text
          at x=29 (gap 6 from icon). Categories pill 115×32 same fill,
          8px gap from search to categories.
          Wrapped in a `position: sticky` container so the row stays
          pinned at the top of the scroll viewport while the connector
          list scrolls beneath it (mirrors the SkillsCatalogPanel
          header). Panel bg (var(--surface-canvas)) fills behind the row so card
          edges don't peek through during scroll. */}
      <div
        ref={stickyHeaderRef}
        style={{
          position: 'sticky',
          top: 0,
          zIndex: 5,
          backgroundColor: 'var(--surface-canvas)',
          padding: '40px 0 20px',
        }}
      >
        <div className="flex items-center" style={{ marginTop: 0, gap: 8 }}>
          <div
            className="flex items-center flex-1"
            style={{
              height: 32,
              backgroundColor: 'var(--surface-hover)',
              borderRadius: 6,
              padding: '0 9px',
              gap: 6,
            }}
          >
            <Search size={14} color="var(--text-placeholder)" strokeWidth={2} />
            <input
              type="text"
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              /* readonly until focused so Chrome can't autofill "admin" into it
                 after a connector's password field closes (see searchFocused). */
              readOnly={!searchFocused}
              onFocus={() => setSearchFocused(true)}
              placeholder={tr('connectors.searchPlaceholder')}
              /* Anti-autofill: without these, browsers treat this bare text
                 field as a username box and — right after the connector OAuth
                 login flow — autofill it with the saved WP username ("admin"),
                 which then reads as a search for "admin" ("No integrations
                 match admin"). A non-credential name + autoComplete="off" +
                 the password-manager ignore hints stop that. */
              name="wpos-integration-search"
              autoComplete="off"
              autoCorrect="off"
              autoCapitalize="off"
              spellCheck={false}
              data-1p-ignore
              data-lpignore="true"
              /* `.ewb-connector-search-input` pins the placeholder to
                 #797979 (G1-DM, per Figma 5506:1771) — without it the
                 global placeholder rule paints it #6e6e73. */
              className="ewb-connector-search-input flex-1 bg-transparent outline-none border-none"
              style={{
                fontFamily: 'var(--font-content)',
                fontSize: 13,
                fontWeight: 500,
                lineHeight: '16px',
                color: '#797979',
                /* WP admin's input rule still applies padding `0 8px` + 1px
                   margin (the global reset only kills border/bg), inflating
                   the icon→text gap well past the 6px the container's flex
                   gap sets. Zero them so only the 6px gap remains. */
                padding: 0,
                margin: 0,
              }}
            />
          </div>

          {/* Categories pill + dropdown — Figma 5639:24800 (pill) and
            5717:2201 (dropdown box). Wrap them in their own
            position:relative anchor so the menu width tracks the pill
            instead of the whole search row, matching the Skills
            catalog dropdown. */}
          <div style={{ position: 'relative', flexShrink: 0 }}>
            <button
              type="button"
              data-styled
              /* Reuse the Skills chip's color-pin class. Without
                 `data-styled` + the .ewb-skills-categories !important
                 rule, WP admin's button reset (globals.css ~155) was
                 making the chip's #797979 inline color flicker back to
                 inherited white in some contexts. The class also pins
                 bg/border/box-shadow which match this chip's spec
                 byte-for-byte, so reusing is safe. */
              className="ewb-skills-categories inline-flex items-center"
              onClick={(e) => { e.stopPropagation(); setFilterOpen((v) => !v); }}
              style={{
                height: 32,
                padding: '0 10px',
                gap: 8,
                borderRadius: 6,
                fontFamily: 'var(--font-content)',
                fontSize: 13,
                fontWeight: 500,
                cursor: 'pointer',
              }}
            >
              <IconFilterLines />
              {categoryFilter ? prettyCategory(categoryFilter) : tr('connectors.categories')}
            </button>

            {filterOpen && (
              <div
                onClick={(e) => e.stopPropagation()}
                role="menu"
                style={{
                  position: 'absolute',
                  /* Figma 5717:2201 — dropdown box.
                       • 6px gap below the chip.
                       • Width 100% of the chip wrapper (chip is 115px).
                       • Fill B6-DM (var(--border-composer)), 1px B7-DM (var(--surface-hover)) stroke,
                         6px radius — no box-shadow.
                       • 14px vertical padding, 14px row gap. Rows are
                         Geist Medium 13/17 so 14 + 3×17 + 2×14 + 14 =
                         107px for three items. */
                  top: 'calc(100% + 6px)',
                  insetInlineEnd: 0,
                  width: allCategories.length > 0 ? 168 : '100%',
                  maxHeight: 340,
                  overflowY: 'auto',
                  backgroundColor: 'var(--border-composer)',
                  border: '1px solid var(--surface-hover)',
                  borderRadius: 6,
                  padding: '14px 0',
                  display: 'flex',
                  flexDirection: 'column',
                  gap: 14,
                  zIndex: 30,
                  boxSizing: 'border-box',
                }}
              >
                {/* Pure category filter. `null` = "All categories"; the rest
                  come from the (localStorage-cached) catalog category list.
                  Reuses the Skills menu's color-pin class so WP admin's
                  `button:not([data-styled])` reset can't strip the colour. */}
                {allCategories.length === 0 ? (
                  <span
                    className="ewb-skills-category-row block w-full text-start"
                    style={{ padding: '0 10px', fontSize: 13, fontWeight: 500, lineHeight: '17px' }}
                  >
                    {tr('connectors.noCategories')}
                  </span>
                ) : (
                  ([null, ...allCategories] as (string | null)[]).map((cat) => (
                    <button
                      key={cat ?? '__all__'}
                      type="button"
                      data-styled
                      className="ewb-skills-category-row block w-full text-start"
                      onClick={() => { setCategoryFilter(cat); setFilterOpen(false); }}
                      style={{
                        padding: '0 10px',
                        fontSize: 13,
                        fontWeight: 500,
                        lineHeight: '17px',
                        background: 'transparent',
                        border: 'none',
                        cursor: 'pointer',
                      }}
                    >
                      {cat ? prettyCategory(cat) : tr('connectors.allCategories')}
                    </button>
                  ))
                )}
              </div>
            )}
          </div>
        </div>
        {/* Scroll fade — a soft var(--surface-canvas)→transparent gradient just below the
            pinned search / Categories row, so list cards fade out as they
            scroll under the sticky header instead of being hard-cut at its
            bottom edge. Only shown once scrolled (Atif's request): at the top
            there's nothing beneath the header to fade, so it stays hidden.
            pointer-events none so it never blocks row clicks. Shorter (14px,
            was 24px) and capped at 65% opacity at its strongest point (was a
            fully solid 100%) — the original reached far enough into the
            first row and dimmed it hard enough to read as a rendering glitch
            rather than an edge blend. */}
        {scrolled && (
          <div
            aria-hidden
            style={{
              position: 'absolute',
              left: 0,
              right: 0,
              top: '100%',
              height: 14,
              background: 'linear-gradient(to bottom, color-mix(in srgb, var(--surface-canvas) 65%, transparent) 0%, transparent 100%)',
              pointerEvents: 'none',
            }}
          />
        )}
      </div>


      {/* Unified list — Figma 5506:1733: 10px gap between 79px rows.
          Figma puts 20px between the search bar bottom (y=122) and the
          first card top (y=142). That 20px now lives inside the sticky
          header's `padding-bottom: 20` so the gap is preserved AND a
          visual buffer covers content scrolling beneath the pinned
          header — no `marginTop` here, otherwise the gap would double
          to 40px.
          Render order:
            1. Connected group (Composio ACTIVE + running static like
               WooCommerce) — sorted A→Z internally.
            2. Available group (Composio catalog + non-running static)
               — sorted A→Z then sliced for pagination. WooCommerce
               no longer hard-floats above the catalog; it lands in
               its alphabetical slot (deep in the W's) when not
               connected. */}
      <div className="flex flex-col" style={{ gap: 10 }}>
        {(() => {
          type RowEntry = { sortName: string; node: React.ReactElement };
          const connectedRows: RowEntry[] = [];

          if (showConnected && !isInitialLoading) {
            for (const c of filteredComposio) {
              const slug = c.toolkitSlug;
              const isPending = pendingSlug === slug;
              const isDisconnecting = disconnectingId === c.id;
              const expired = c.status === 'EXPIRED';
              const isActive = c.status === 'ACTIVE';
              // Prefer the catalog's own display name (e.g. "Google Docs") —
              // Composio's real slugs aren't all separator-delimited
              // (googledocs, googlesheets, googledrive, googlecalendar have
              // none), so the regex fallback below can't re-split them into
              // words and renders a squashed "Googledocs" instead. Only
              // falls back to the regex when the catalog hasn't loaded this
              // slug (rare — e.g. a connection whose toolkit dropped out of
              // the curated allowlist).
              const display = catalog.find((t) => t.slug === slug)?.name
                || slug.replace(/[_-]/g, ' ').replace(/\b\w/g, (m) => m.toUpperCase());
              // Migrated connectors (Jotform) keep their rich detail card: the
              // row opens it instead of disconnecting inline, and the modal
              // carries the Disconnect action.
              const detail = isActive && !expired ? composioDetailFor(slug) : undefined;
              const icon = composioRowIcon(slug, logoUrlBySlug.get(slug.toLowerCase()));
              connectedRows.push({
                sortName: display,
                node: detail ? (
                  <ConnectorRow
                    key={`composio-${c.id}`}
                    icon={icon}
                    name={detail.name}
                    connected
                    buttonLabel={isDisconnecting ? tr('connectors.disconnecting') : tr('connectors.viewDetails')}
                    buttonDisabled={isDisconnecting}
                    buttonBusy={isDisconnecting}
                    onButtonClick={() => setDetailConnector({ ...detail, status: 'running' })}
                    onRowClick={() => setDetailConnector({ ...detail, status: 'running' })}
                  />
                ) : (
                  <ConnectorRow
                    key={`composio-${c.id}`}
                    icon={icon}
                    name={display}
                    description={
                      expired
                        ? tr('connectors.composioExpired')
                        : undefined
                    }
                    connected={isActive}
                    buttonLabel={expired ? tr('connectors.reconnect') : isPending ? tr('connectors.connecting') : isDisconnecting ? tr('connectors.disconnecting') : tr('common.disconnect')}
                    /* ONE BUTTON, TWO GRANTS - which one applies depends on
                       what the button currently says. Expired offers Reconnect,
                       which is connecting; otherwise it offers Disconnect,
                       which is the owner-only-by-default one. Gating it on
                       either alone would leave the other act reachable through
                       the same pixel. */
                    buttonDisabled={isPending || isDisconnecting
                      || (expired ? !grants.canConnect : !grants.canDisconnect)}
                    buttonBusy={isDisconnecting}
                    onButtonClick={() =>
                      expired ? handleComposioConnect(slug) : handleComposioDisconnect(c.id, display, slug)
                    }
                  />
                ),
              });
            }
            for (const c of filteredStatic) {
              const isExpired = c.status === 'expired';
              const isRunning = c.status === 'active' || c.status === 'running';
              if (!isRunning && !isExpired) continue;
              connectedRows.push({
                sortName: c.name,
                node: (
                  <ConnectorRow
                    key={c.mcpId}
                    icon={staticConnectorIcon(c)}
                    name={c.name}
                    /* Expired: the provider rejected the stored credential, so
                       drop the green "Connected" for an amber explanation and
                       send the button straight to the token form. Mirrors the
                       Composio EXPIRED row above. */
                    description={
                      isExpired
                        ? tr('connectors.tokenExpired')
                        : undefined
                    }
                    descriptionTone={isExpired ? 'warning' : undefined}
                    connected={!isExpired}
                    buttonLabel={isExpired ? tr('connectors.reconnect') : tr('connectors.viewDetails')}
                    /* Reconnecting Woo is the same one click as connecting it
                       — mint a fresh key pair — so it skips the modal here
                       too. 'View Details' still opens it. */
                    buttonBusy={c.mcpId === 'woocommerce' && isExpired && wooConnecting}
                    /* Reconnect is a connect. 'View Details' is a read and stays
                       available - the row is already visible, so opening it
                       tells them nothing the list did not. */
                    buttonDisabled={(c.mcpId === 'woocommerce' && isExpired && wooConnecting)
                      || (isExpired && !grants.canConnect)}
                    onButtonClick={() => (
                      c.mcpId === 'woocommerce' && isExpired
                        ? handleWooConnect()
                        : setDetailConnector(c)
                    )}
                    onRowClick={() => setDetailConnector(c)}
                  />
                ),
              });
            }
          }

          if (showConnected && !isInitialLoading && hostingInList) {
            for (const e of hosting.entries) {
              if (e.connected) connectedRows.push({ sortName: e.name, node: e.node });
            }
          }

          connectedRows.sort((a, b) => byName(a.sortName, b.sortName));
          return <>{connectedRows.map((r) => r.node)}</>;
        })()}

        {/* Available group — Composio catalog + non-running static (e.g.
          WooCommerce) merged + sorted A→Z + paginated 15-at-a-time via
          the sentinel-driven IntersectionObserver below. Each row
          dispatches by kind: 'catalog' renders the Composio row,
          'static' renders the WooCommerce-style row. */}
        {showAvailable && !isInitialLoading && visibleMerged.map((row) => {
          if (row.kind === 'hosting') return row.data.node;
          if (row.kind === 'static') {
            const c = row.data;
            // Woo connects in place; every other static row opens its modal
            // because it needs input the row has nowhere to put.
            const isWooRow = c.mcpId === 'woocommerce';
            // Connect can only fail without the plugin, so say why up front
            // rather than in an error toast too short to read.
            const wooMissing = isWooRow && getCachedSettingsSnapshot()?.woo?.installed === false;
            return (
              <ConnectorRow
                key={`static-${c.mcpId}`}
                icon={staticConnectorIcon(c)}
                name={c.name}
                statusPending={statusPending}
                description={wooMissing ? tr('connectors.woo.notInstalledHint') : c.description}
                buttonLabel={connectorsLocked ? tr('connectors.upgradeToConnect') : wooMissing ? tr('connectors.notInstalled') : tr('common.connect')}
                buttonBusy={isWooRow && wooConnecting}
                /* THE FIRST-PARTY ROWS - WooCommerce, Figma, Google, Jotform.
                   Their Connect is ours rather than Composio's, and it was the
                   one still live after the catalog button was gated: same act,
                   same grant, different code path. Woo connects in one click
                   from here; the others open the detail modal, whose own
                   Connect is gated below. */
                buttonDisabled={connectorsLocked ? false : ((isWooRow && wooConnecting) || wooMissing || !grants.canConnect)}
                onButtonClick={() => (connectorsLocked ? openConnectorUpgrade() : isWooRow ? handleWooConnect() : setDetailConnector(c))}
                onRowClick={() => setDetailConnector(c)}
              />
            );
          }
          const t = row.data;
          const isPending = pendingSlug === t.slug;
          // noauth + unsupported are filtered out of availableCatalog above,
          // so only 'managed' and 'byo' reach this render.
          const connectability = connectabilityOf(t);
          // This site's own saved credential for the toolkit, if any. Only a
          // SITE-scoped one counts: the backend's connect resolver looks up BYO
          // configs by site_id and does NOT fall back to the account's, so an
          // account-scoped key still ends in setup_required here.
          const siteAuthConfig = composioAuthConfigs.find(
            (a) => a.toolkitSlug.toLowerCase() === t.slug.toLowerCase()
              && a.status === 'ACTIVE'
              && a.scope === 'site',
          );
          const connectCatalog = () => {
            if (connectorsLocked) { openConnectorUpgrade(); return; }
            // BYO toolkits always go through the credentials form, whether
            // this site is entering its key for the first time or
            // confirming/replacing a saved one — connecting a BYO connector
            // silently off a stored key gave the user no way to see or
            // change which credential the site is about to use. The modal's
            // onCreated re-fires /connect, so saving still connects in one
            // pass. Managed OAuth toolkits connect straight through.
            if (connectability === 'byo') {
              setSetupConfigId(siteAuthConfig?.id ?? null);
              setSetupToolkit(t);
              return;
            }
            void handleComposioConnect(t.slug);
          };

          return (
            <ConnectorRow
              key={`catalog-${t.slug}`}
              icon={composioRowIcon(t.slug, t.logo_url || undefined)}
              name={t.name === 'Paypal' ? 'PayPal' : t.name}
              description={
                connectability === 'unsupported'
                  ? tr('connectors.setupUnsupported')
                  : connectability === 'noauth'
                    ? tr('connectors.noSetupNeeded')
                    : t.description || undefined
              }
              buttonLabel={
                isPending
                  ? tr('connectors.connecting')
                  : connectorsLocked && (connectability === 'managed' || connectability === 'byo')
                    ? tr('connectors.upgradeToConnect')
                  : connectability === 'managed'
                    ? tr('common.connect')
                    : connectability === 'noauth'
                      ? tr('connectors.readyToUse')
                      : connectability === 'byo'
                        ? (siteAuthConfig ? tr('common.connect') : tr('connectors.setUp'))
                        : tr('connectors.unavailable')
              }
              /* `connectors.connect` withheld leaves the row visible and its
                 button inert, rather than hiding the connector entirely: the
                 member may still SEE what the workspace has (that is the view
                 grant, checked at the panel), they just may not add one. */
              buttonDisabled={isPending || connectability === 'unsupported' || connectability === 'noauth' || !grants.canConnect}
              onButtonClick={connectCatalog}
              onCancel={isPending ? cancelComposioConnect : undefined}
              /* The card opens its details, like the first-party rows do, so a
                 connector can be read before it is connected (QA ISS-1604). */
              onRowClick={() => setCatalogDetail({
                item: {
                  name: t.name,
                  mcpId: t.slug,
                  status: 'configure',
                  icon: () => composioRowIcon(t.slug, t.logo_url || undefined),
                  // 'platform' leaves the dialog's Connect inert, as the row's is.
                  category: connectability === 'managed' || connectability === 'byo' ? 'configurable' : 'platform',
                  description: t.description || undefined,
                },
                connect: connectCatalog,
              })}
            />
          );
        })}

        {/* Pagination sentinel — when this scrolls into view, IntersectionObserver
          grows visibleCount by PAGE_SIZE. The 1px height keeps it out of the
          layout while still being observable. */}
        {showAvailable && hasMoreCatalog && (
          <div ref={loadMoreRef} style={{ height: 1, width: '100%' }} aria-hidden />
        )}

        {showAvailable && hasMoreCatalog && (
          <p
            style={{
              fontFamily: 'var(--font-content)',
              fontSize: 13,
              color: '#797979',
              padding: '8px 4px',
              textAlign: 'center',
            }}
          >
            {tr('connectors.loadingMore')}
          </p>
        )}

        {/* First catalog load — ALL rows (including the static first-party
          connectors) are held back above via `!isInitialLoading` until the
          catalog AND the live connections are known, so this loader is the
          only thing on screen until the list is ready and renders at once.
          The first-party STATUSES are not part of that wait: those rows are
          drawn with a placeholder (statusPending) while the snapshot loads. Matches the preview "cooking" loader used
          elsewhere. Transparent bg so it blends with the panel instead of
          painting the loader's own var(--surface-canvas) box. */}
        {showAvailable && isInitialLoading && (
          <CookingLoader
            caption={tr('connectors.loadingIntegrations')}
            // CookingLoader already centers its icon+caption WITHIN its own
            // box (flex-col items-center justify-center) — the box itself
            // just had a small fixed `padding: 40px 0`, so it sat right
            // under the search bar instead of centering in the panel's
            // visible height. minHeight gives it room to actually center in
            // (offset roughly accounts for the sticky search/category header
            // above it, so the loader lands in the middle of the remaining
            // visible panel, not the middle of the whole viewport).
            style={{ backgroundColor: 'transparent', width: '100%', minHeight: 'calc(100vh - 260px)' }}
          />
        )}

        {hostingGrants.canView && !isInitialLoading && categoryFilter === HOSTING_CATEGORY && (
          <HostingConnectorRows
            query={q}
            canConnect={hostingGrants.canConnect}
            canDisconnect={hostingGrants.canDisconnect}
          />
        )}
        {/* The key dialog for a hosting row picked from the merged list. */}
        {hosting.modal}

        {categoryFilter !== HOSTING_CATEGORY && !catalogLoading && availableCatalog.length === 0
          && filteredStatic.length === 0
          && filteredComposio.length === 0
          && hosting.entries.length === 0
          && q && (
            <p
              style={{
                fontFamily: 'var(--font-content)',
                fontSize: 13,
                color: '#797979',
                padding: '12px 4px',
              }}
            >
              {tr('connectors.noMatches', { query: search })}
            </p>
          )}
      </div>

      {/* Detail Modal — rendered when a static connector is selected */}
      {detailConnector && (
        <ConnectorDetailModal
          connector={connectors.find((c) => c.name === detailConnector.name) ?? detailConnector}
          onClose={() => setDetailConnector(null)}
          onStatusChange={handleStatusChange}
          onDisconnect={handleRemove}
        />
      )}

      {/* Details for a Composio catalog card that isn't connected yet. Connect
          closes it and runs the card's own flow (setup form or OAuth popup). */}
      {catalogDetail && (
        <ConnectorDetailModal
          connector={catalogDetail.item}
          onClose={() => setCatalogDetail(null)}
          onConnect={() => { const go = catalogDetail.connect; setCatalogDetail(null); go(); }}
        />
      )}

      {/* BYO setup modal — fired when the user clicks Connect on a toolkit
          that needs customer-supplied credentials. Lazy-mounted so the
          50KB modal bundle stays out of the initial render. */}
      {setupToolkit && (
        <ComposioSetupModal
          toolkit={setupToolkit}
          defaultScope="site"
          existingConfigId={setupConfigId ?? undefined}
          onClose={() => { setSetupToolkit(null); setSetupConfigId(null); }}
          onCreated={handleByoCreated}
        />
      )}
    </>
  );
}

/* ── Shared row primitive — used by static + Composio + CTA ──────── */
/* Small inline spinner for the connector action button (e.g. while a
   Disconnect request is in flight). Uses Tailwind's `animate-spin`, already
   present elsewhere in the app. `currentColor` so it inherits the button's
   text color in both the Disconnect (red) and default states. */
function ConnectorBtnSpinner() {
  return (
    <svg
      width="13"
      height="13"
      viewBox="0 0 24 24"
      fill="none"
      className="animate-spin"
      style={{ flexShrink: 0 }}
      aria-hidden="true"
    >
      <circle cx="12" cy="12" r="9" stroke="currentColor" strokeWidth="3" strokeOpacity="0.25" />
      <path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" strokeWidth="3" strokeLinecap="round" />
    </svg>
  );
}

export function ConnectorRow({
  icon,
  name,
  description,
  descriptionTone,
  connected,
  buttonLabel,
  buttonDisabled,
  buttonBusy,
  onButtonClick,
  onCancel,
  onRowClick,
  compact = false,
  statusPending = false,
}: {
  icon: React.ReactNode;
  name: string;
  description?: string;
  /** 'warning' renders the description in amber and skips word-truncation —
   *  used for expired-credential notices, which must be read in full. */
  descriptionTone?: 'warning';
  connected?: boolean; // when true, replaces description with green-dot "Connected"
  buttonLabel: string;
  buttonDisabled?: boolean;
  buttonBusy?: boolean; // when true, shows a spinner instead of the link icon
  onButtonClick: () => void;
  /** While a connect is in flight: shows a Cancel next to the button. */
  onCancel?: () => void;
  onRowClick?: () => void;
  /** The composer's Use connector strip: a shorter row with a hover fill.
   *  The Connectors tab keeps the full-height row. */
  compact?: boolean;
  /** This row's connected/not-connected state is still being read (a first-party
   *  connector, before the settings snapshot lands). The row is drawn, so the
   *  list is not held back, but with a placeholder where the button goes and no
   *  click: offering "Connect" on something that may already be connected is the
   *  wrong answer shown briefly, which is worse than a short skeleton. */
  statusPending?: boolean;
}) {
  const { t } = useT();
  /* Button hover state lives in CSS (`.connector-action-btn:hover` in
     globals.css). Inline state-based hover gets stripped by the PHP-
     injected button reset (`background-color: transparent !important`
     on every #wpos-chat-root button) so we drive the hover from
     stylesheet rules with `!important` instead. */
  return (
    <div
      role={onRowClick && !statusPending ? 'button' : undefined}
      tabIndex={onRowClick && !statusPending ? 0 : undefined}
      aria-busy={statusPending || undefined}
      data-status-pending={statusPending ? 'true' : undefined}
      onClick={statusPending ? undefined : onRowClick}
      onKeyDown={(e) => {
        if (!onRowClick || statusPending) return;
        if (e.key === 'Enter' || e.key === ' ') {
          e.preventDefault();
          onRowClick();
        }
      }}
      className={cn(
        'flex items-center transition-colors hover:border-[var(--border-input)]',
        /* A hover fill in both places, from the design system's hover for
           each surface. The tab's rows sit on the panel canvas, where the
           list-row hover (--row-hover: #1C1C1C dark, #EAEAEA light) shows.
           The composer's strip sits on --surface-composer, which is that same
           #1C1C1C in dark, so it takes --surface-hover, the step above the
           composer surface (#242424 dark, #EAEAEA light). */
        compact ? 'hover:bg-[var(--surface-hover)]' : 'hover:bg-[var(--row-hover)]',
      )}
      style={{
        minHeight: compact ? 62 : 79,
        width: '100%',
        borderRadius: 10,
        border: '1px solid var(--border-composer)',
        /* Figma 5506:1733 — icon at row x=19.75, button right edge 20 from
           row right edge (1880 frame - 1763 btn - 97 btn width = 20). */
        padding: compact ? '8px 16px' : '12px 20px',
        boxSizing: 'border-box',
        cursor: onRowClick && !statusPending ? 'pointer' : 'default',
      }}
    >
      <div className="flex items-center justify-center shrink-0" style={{ width: 35, height: 35 }}>
        {icon}
      </div>
      <div style={{ marginInlineStart: 16, flex: 1, minWidth: 0 }}>
        <p
          className="font-medium truncate"
          style={{
            fontFamily: 'var(--font-content)',
            fontSize: 15,
            lineHeight: '19.5px',
            color: 'var(--text-muted)',
          }}
        >
          {name}
        </p>
        {connected ? (
          /* Figma 5506:1785 — single "Connected" label in fill_5X8HI1
             (#38C778). No leading dot in the Figma. */
          <span
            className="font-medium"
            style={{
              display: 'block',
              marginTop: 3,
              fontFamily: 'var(--font-content)',
              fontSize: 13,
              lineHeight: '16px',
              color: 'var(--connector-connected)', // #38C778 in dark; deeper in light
            }}
          >
            {t('common.connected')}
          </span>
        ) : description ? (
          <p
            className="font-medium"
            style={{
              fontFamily: 'var(--font-content)',
              fontSize: 13,
              lineHeight: '16px',
              /* Amber (#E0A82E) for warnings — reads as "needs attention"
                 next to the #38C778 Connected green, without the alarm of red. */
              color: descriptionTone === 'warning' ? '#E0A82E' : 'var(--G1-DM)', // #797979 in dark
              marginTop: 3,
              /* One line: a blurb written for the row (connectorBlurb), so it
                 reads whole. The ellipsis is only a safety net, and the full
                 catalog text is on hover. */
              whiteSpace: 'nowrap',
              overflow: 'hidden',
              textOverflow: 'ellipsis',
            }}
            title={descriptionTone === 'warning' ? undefined : translateConnectorCopy(description)}
          >
            {descriptionTone === 'warning' ? description : connectorBlurb(name, description)}
          </p>
        ) : null}
      </div>
      {statusPending ? (
        <span
          aria-hidden
          data-testid="connector-status-pending"
          className="skeleton-bone shrink-0"
          style={{ width: 84, height: 27, borderRadius: 8 }}
        />
      ) : null}
      {!statusPending && onCancel && (
        <button
          type="button"
          data-styled
          onClick={(e) => { e.stopPropagation(); onCancel(); }}
          className="connector-action-btn inline-flex items-center shrink-0"
          style={{
            height: 27, padding: '5px 12px', marginInlineEnd: 8, borderRadius: 8,
            fontFamily: 'var(--font-content)', fontSize: 13, fontWeight: 500, lineHeight: 1.3,
            cursor: 'pointer',
          }}
        >
          {t('common.cancel')}
        </button>
      )}
      {!statusPending && <button
        type="button"
        data-styled
        disabled={buttonDisabled}
        onClick={(e) => {
          e.stopPropagation();
          if (!buttonDisabled) onButtonClick();
        }}
        className="connector-action-btn inline-flex items-center shrink-0"
        style={{
          height: 27,
          padding: '5px 12px',
          gap: 6,
          borderRadius: 8,
          fontFamily: 'var(--font-content)',
          fontSize: 13,
          fontWeight: 500,
          lineHeight: 1.3,
          cursor: buttonDisabled ? 'not-allowed' : 'pointer',
        }}
      >
        {buttonBusy
          ? <ConnectorBtnSpinner />
          /* Callers may pass the English label or the translated one. */
          : buttonLabel === 'Disconnect' || buttonLabel === t('common.disconnect') ? <IconLinkBroken01 /> : <IconLink02 />}
        {buttonLabel}
      </button>}
    </div>
  );
}

/* ── Composio toolkit icon (connected rows) — fetches logo by slug ──
 * Used by connected-account rows where we only have the slug from
 * composio_connections and need to look up the logo. For catalog rows
 * we already have logo_url and skip the fetch — see ComposioToolkitIconStatic.
 */
function ComposioToolkitIcon({ slug }: { slug: string }) {
  const [src, setSrc] = React.useState<string | null>(null);
  React.useEffect(() => {
    let cancelled = false;
    (async () => {
      try {
        // Deduped, catalog-first lookup — repeated/concurrent rows for the same
        // slug share ONE request instead of each firing composio-toolkits?q=…
        const { getToolkitLogo } = await import('../services/composioApi');
        const logo = await getToolkitLogo(slug);
        if (!cancelled && logo) setSrc(logo);
      } catch (_) { /* fallback to monogram below */ }
    })();
    return () => { cancelled = true; };
  }, [slug]);
  return <ComposioToolkitIconStatic logoUrl={src || undefined} slug={slug} />;
}

/* ── Composio toolkit icon (catalog rows) — no fetch, logo provided ──
 * The infinite-scroll catalog already has logo_url for every item, so we
 * render directly. Falls back to a one-letter monogram if the logo URL is
 * missing or fails to load.
 */
export function ComposioToolkitIconStatic({ logoUrl, slug }: { logoUrl?: string; slug: string }) {
  /* 0 = logoUrl, 1 = brand favicon (the logo host can be blocked or down),
     2 = letter tile. */
  const [failures, setFailures] = React.useState(0);
  /* Brand icons in the Connectors row render at 35×35 verbatim per
     Figma 5506:1733 (brand icon size at row y+22). */
  const Override = COMPOSIO_ICON_OVERRIDES[(slug || '').toLowerCase()];
  if (Override) return <Override />;
  const fallback = slug && /^[a-z0-9-]+$/i.test(slug) ? favicon(`${slug.toLowerCase()}.com`) : undefined;
  const src = failures === 0 ? logoUrl : failures === 1 && fallback !== logoUrl ? fallback : undefined;
  if (src) {
    return (
      <img
        key={src}
        src={src}
        alt=""
        onError={() => setFailures((n) => n + 1)}
        /* Subtle dark tile behind the logo — matches the account dashboard
           (user-app's `.conn-row img { background:var(--surface-hover) }`) so transparent,
           small, or dark brand marks read consistently instead of floating on
           the row. objectFit:contain keeps the logo centered within the tile. */
        style={{ width: 35, height: 35, borderRadius: 6, objectFit: 'contain', backgroundColor: 'var(--surface-hover)' }}
      />
    );
  }
  return (
    <div
      className="flex items-center justify-center"
      style={{
        width: 35,
        height: 35,
        borderRadius: 6,
        backgroundColor: 'rgba(28,28,28,0.6)',
        fontFamily: 'var(--font-content)',
        fontSize: 15,
        fontWeight: 600,
        color: 'var(--text-muted)',
        textTransform: 'uppercase',
      }}
    >
      {(slug || '?').slice(0, 1)}
    </div>
  );
}

/* ── Connector Detail Modal ────────────────────────────────────── */
/* Figma node 2463:3318 — overlay + 772×578 card */
/* Overlay: bg rgba(5,5,5,0.74). Card: bg var(--bg-elevated), border var(--border-input), rounded-12 */
/* Header: icon (23×23) + title (Medium 22px var(--text-primary)) + gap 9px */
/* Connect button: bg #033863, rounded-6, Bold 13px #d3ecff */
/* Features: SemiBold 14px #ccc heading, Regular 15px #6e6e73 bullet list, leading 25px */
/* Tools: bg var(--bg-panel), rounded-6, px=10 py=4.5, Regular 13px #ccc, 10px gap */

/* Minimal synthetic Composio toolkit for Jotform. The backend strips the real
   "jotform" toolkit from the browsable catalog (the plugin ships a bespoke
   connector row instead), so it's never in `catalog`. ComposioSetupModal only
   needs slug/name/logo/schemes to render, and its Setup-guide iframe resolves
   docs.composio.dev/toolkits/jotform on its own — so a stub is enough to open
   the exact same "Connect Jotform" modal the account dashboard shows. */
const JOTFORM_COMPOSIO_TOOLKIT: import('../services/composioApi').ComposioToolkit = {
  slug: 'jotform',
  name: 'Jotform',
  description:
    'Jotform is an online form builder that allows users to create and manage forms for various purposes, including data collection, surveys, and more.',
  logo_url: favicon('jotform.com'),
  supported_schemes: ['API_KEY'],
  composio_managed_auth: false,
};

export function ConnectorDetailModal({
  connector,
  onClose,
  onStatusChange,
  onDisconnect,
  onConnect,
}: {
  connector: ConnectorItem;
  onClose: () => void;
  onStatusChange?: (name: string, status: ConnectorItem['status']) => void;
  onDisconnect?: (connector: ConnectorItem) => Promise<void>;
  /** Replaces the built-in first-party Connect — a Composio catalog card
   *  opens these details too, and connects through its own flow. */
  onConnect?: () => void;
}) {
  const isRunning = connector.status === 'active' || connector.status === 'running';
  /* THE MODAL IS A THIRD DOOR onto the same two acts. Gating the rows behind
     it left this pair live: open a connector's details and the Connect and
     Disconnect buttons in here were untouched by the grant. Same grants, read
     the same live way. */
  const modalGrants = useConnectorGrants();
  const { t } = useT();

  /* `isConfigurable` already decides whether this connector CAN be connected
     from here at all; the grant decides whether this person may. Folded
     together so every reader of it - the click handler, the cursor, the
     disabled styling - follows both without each having to remember the
     second. */
  const isConfigurable = connector.category === 'configurable' && modalGrants.canConnect;
  const [disconnecting, setDisconnecting] = React.useState(false);

  /* Token input state (for configurable + not-yet-connected) */
  const [tokenValue, setTokenValue] = React.useState('');
  // Woo needs a pair: ck_ + cs_. One-click is the default — manual paste is a
  // fallback for sites where the in-plugin generator can't run (no
  // manage_woocommerce cap, or the admin specifically wants a scoped key
  // they minted themselves).
  const [wooManualMode, setWooManualMode] = React.useState(false);
  const [wooKey, setWooKey] = React.useState('');
  const [wooSecret, setWooSecret] = React.useState('');
  const [saving, setSaving] = React.useState(false);
  const [error, setError] = React.useState('');
  const showTokenInput = isConfigurable && !isRunning;

  /* Connecting a Composio toolkit raises a green "X connected" strip above the
     composer; connecting a first-party one — Figma, Stitch, WooCommerce,
     Google — raised nothing at all. The modal simply closed, and the only
     evidence was a row in a panel the user was in the act of leaving. Two
     connectors, two different amounts of feedback, for the same act. */
  const { pushNotification, triggerConnectorMcpRefresh } = useChat();

  // Keyed on mcpId, not name: the visible 'Figma' row is the official
  // connector (mcpId 'figma-official'); the retired Framelink one is 'figma-context'.
  const isFigma = connector.mcpId === 'figma-context';
  const isWoo = connector.name === 'WooCommerce';
  // All three Google connectors share one OAuth grant — same Connect flow.
  const isGoogle = connector.name === 'Google Workspace'
    || connector.name === 'Google Analytics'
    || connector.name === 'Search Console';
  const isJotform = connector.name === 'Jotform';
  // Stitch takes a single API key (Stitch settings > API key), no OAuth.
  const isStitch = connector.name === 'Google Stitch';
  // Figma Official takes a single Figma personal access token, no OAuth.
  const isFigmaOfficial = connector.mcpId === 'figma-official';
  // monday.com takes a single personal API token, no OAuth.
  const isMonday = connector.mcpId === 'monday';
  // Shutterstock takes the customer's own access token (no OAuth).
  const isShutterstock = connector.mcpId === 'shutterstock';
  // "Sign in with Shutterstock": only offered when the backend has OAuth enabled. The flow
  // itself starts on the WPOS dashboard (needs a WPOS login), so this just opens that page.
  const [ssSignInUrl, setSsSignInUrl] = React.useState('');
  React.useEffect(() => {
    if (!isShutterstock) return;
    const config = (window.wposConfig ?? window.wpchatNext) as any;
    if (!config?.restUrl || !config?.nonce) return;
    let cancelled = false;
    fetch(`${config.restUrl.replace(/\/+$/, '')}/shutterstock-auth-url`, { headers: { 'X-WP-Nonce': config.nonce } })
      .then((r) => r.json())
      .then((d) => { if (!cancelled && d?.enabled && typeof d.url === 'string') setSsSignInUrl(d.url); })
      .catch(() => { /* paste-a-token stays available */ });
    return () => { cancelled = true; };
  }, [isShutterstock]);

  const handleConnect = async () => {
    setSaving(true);
    setError('');
    try {
      const { settingsApi } = await import('../services/settingsApi');
      if (isWoo) {
        if (wooManualMode) {
          // Manual paste-in fallback — kept for sites where the one-click
          // generator can't run (cap missing, custom auth setup, etc.).
          const k = wooKey.trim();
          const s = wooSecret.trim();
          if (!k.startsWith('ck_')) {
            setError(t('connectors.woo.keyPrefix'));
            setSaving(false);
            return;
          }
          if (!s.startsWith('cs_')) {
            setError(t('connectors.woo.secretPrefix'));
            setSaving(false);
            return;
          }
          // Save both halves; validate=true on the second so backend tests the pair.
          await settingsApi.setSecret('woo_key', k, false);
          const wooResult = await settingsApi.setSecret('woo_secret', s, true);
          if (wooResult.saved && !wooResult.validated) {
            const meta = wooResult.meta as { message?: string } | null | undefined;
            setError(meta?.message || t('connectors.woo.rejected'));
            setSaving(false);
            return;
          }
        } else {
          // One-click — plugin generates the key pair on-site and saves it.
          // Real validation failures come back with a meta.message we surface
          // directly; the row stays in WC's REST API table either way so the
          // admin can inspect it before retrying. meta.validation === 'skipped'
          // is NOT one of those: on an HTTP site we save the key and decline to
          // probe it over plaintext, which is a connection, not a failure.
          const result = await settingsApi.connectors.woo.connect();
          if (!result.validated && result.meta?.validation !== 'skipped') {
            setError(result.meta?.message || t('connectors.woo.validationFailed'));
            setSaving(false);
            return;
          }
        }
      } else if (isFigma) {
        if (!tokenValue.trim()) {
          setError(t('connectors.figma.tokenRequired'));
          setSaving(false);
          return;
        }
        const r = await settingsApi.setSecret('figma', tokenValue.trim(), true);
        if (!r.saved) {
          setError(t('connectors.figma.saveFailed'));
          setSaving(false);
          return;
        }
      } else if (isStitch) {
        if (!tokenValue.trim()) {
          setError(t('connectors.stitch.keyRequired'));
          setSaving(false);
          return;
        }
        const r = await settingsApi.setSecret('stitch', tokenValue.trim(), true);
        if (!r.saved) {
          setError(t('connectors.stitch.saveFailed'));
          setSaving(false);
          return;
        }
      } else if (isMonday) {
        if (!tokenValue.trim()) {
          setError(t('connectors.monday.tokenRequired'));
          setSaving(false);
          return;
        }
        const r = await settingsApi.setSecret('monday', tokenValue.trim(), true);
        if (!r.saved) {
          setError(t('connectors.monday.saveFailed'));
          setSaving(false);
          return;
        }
      } else if (isShutterstock) {
        // Shutterstock takes the customer's OWN access token (checked live against
        // Shutterstock when saved), so licensed downloads bill their plan.
        if (!tokenValue.trim()) {
          setError(t('connectors.shutterstock.tokenRequired'));
          setSaving(false);
          return;
        }
        const r = await settingsApi.setSecret('shutterstock', tokenValue.trim(), true);
        if (!r.saved) {
          setError(t('connectors.shutterstock.saveFailed'));
          setSaving(false);
          return;
        }
      } else if (isFigmaOfficial) {
        if (!tokenValue.trim()) {
          setError(t('connectors.figma.tokenRequired'));
          setSaving(false);
          return;
        }
        const r = await settingsApi.setSecret('figma_official', tokenValue.trim(), true);
        if (!r.saved) {
          setError(t('connectors.figma.saveFailed'));
          setSaving(false);
          return;
        }
      } else if (isGoogle) {
        // OAuth popup flow — opens window, listens for postMessage from backend redirect.
        const config = (window.wposConfig ?? window.wpchatNext) as any;
        if (!config?.restUrl || !config?.nonce) {
          setError(t('connectors.google.restConfigMissing'));
          setSaving(false);
          return;
        }
        const base = config.restUrl.replace(/\/+$/, '');
        const resp = await fetch(`${base}/google-auth-url`, {
          headers: { 'X-WP-Nonce': config.nonce },
        });
        const data = await resp.json();
        if (!data?.authUrl) {
          setError(data?.error || t('connectors.google.authStartFailed'));
          setSaving(false);
          return;
        }
        const popup = window.open(data.authUrl, 'google-oauth', 'width=600,height=700,scrollbars=yes');
        // Wait for success/error postMessage or popup close.
        await new Promise<void>((resolve) => {
          const onMsg = (event: MessageEvent) => {
            try {
              const d = typeof event.data === 'string' ? JSON.parse(event.data) : event.data;
              if (d?.type === 'google-oauth-success') {
                window.removeEventListener('message', onMsg);
                resolve();
              } else if (d?.type === 'google-oauth-error') {
                window.removeEventListener('message', onMsg);
                setError(d.error || t('connectors.google.authFailed'));
                resolve();
              }
            } catch { /* ignore non-JSON messages */ }
          };
          window.addEventListener('message', onMsg);
          // Fallback: poll for popup close, then resolve and let the snapshot refresh decide status.
          const poll = window.setInterval(() => {
            if (popup && popup.closed) {
              window.clearInterval(poll);
              window.removeEventListener('message', onMsg);
              resolve();
            }
          }, 500);
        });
      } else {
        // Jotform no longer reaches here — it connects via ComposioSetupModal
        // (BYO API key), opened by the early return in ConnectorDetailModal.
        setError(t('connectors.cannotConfigure'));
        setSaving(false);
        return;
      }
      onStatusChange?.(connector.name, 'running');
      window.dispatchEvent(new Event('wpos:settings-updated'));

      /* Make the running agent aware of the connector.
         'wpos:settings-updated' above only refreshes THIS UI — nothing
         on it touches the socket. So the warm Claude process kept the tool
         set it spawned with: asking the agent whether Stitch/Figma was
         connected got a "no", and only a page reload (which re-sends the
         setup_mcp_for_site handshake) fixed it. That is exactly the promise
         the strip below makes, so it has to happen here, on the shared tail,
         for every first-party connector rather than per-connector.

         Best-effort: a failed refresh must never turn a successful connect
         into an error. The credentials are stored either way, so the next
         reload still picks the connector up — same behaviour as before. */
      try {
        triggerConnectorMcpRefresh();
      } catch (refreshErr) {
        console.warn('[Connectors] failed to refresh MCP after connect', refreshErr);
      }

      /* Same strip, same words, same icon as a Composio connect — see the
         'composio-mcp-reload' banner in ChatContext. Deliberately the same
         sentence rather than a first-party variant: from where the user is
         standing these are not two kinds of connector, they are two things
         they just connected, and wording them differently would invent a
         distinction that only exists in our plumbing.

         Raised here, on the shared success tail, so every first-party
         connector gets it — not just the one being fixed today. One id, so a
         second connect replaces the first rather than stacking strips. */
      pushNotification({
        id: 'connector-connected',
        type: 'success',
        message: t('connectors.toast.connected', { name: connector.name }),
        dismissible: true,
        autoDismissMs: 6000,
      });

      onClose();
    } catch (e: any) {
      setError(e?.message || t('connectors.saveCredentialsFailed'));
    } finally {
      setSaving(false);
    }
  };

  /* Disconnect — was previously unreachable (kanban #1035 problem 2): this
     modal never rendered a Disconnect action when isRunning was true, so
     e.g. Jotform had no way to disconnect once connected. */
  const handleDisconnectClick = async () => {
    if (!onDisconnect || disconnecting) return;
    setDisconnecting(true);
    setError('');
    try {
      await onDisconnect(connector);
      onClose();
    } catch (e: any) {
      setError(e?.message || t('connectors.disconnectFailed'));
    } finally {
      setDisconnecting(false);
    }
  };

  /* ESC closes modal — standard UX, click-outside already works via overlay onClick */
  React.useEffect(() => {
    const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape') onClose(); };
    document.addEventListener('keydown', onKey);
    return () => document.removeEventListener('keydown', onKey);
  }, [onClose]);

  /* Portal into the FULL app-shell (left rail + conversations + right
     section), not just #ewb-right-section — otherwise the dim overlay
     stops at the chat column and leaves the left-side panel uncovered.
     Falls back to the right section, then null (renders in place). */
  const portalTarget =
    document.getElementById('ewb-app-shell') ||
    document.getElementById('ewb-right-section');

  /* ── Jotform connect — open the real ComposioSetupModal (exact parity with
     the account dashboard): API-key credential field on the left, live Composio
     docs iframe (docs.composio.dev/toolkits/jotform) on the right. The backend
     strips the Composio "jotform" toolkit from the browsable catalog, so we feed
     the modal a minimal synthetic toolkit. Only while not yet connected; the
     connected "Manage" view keeps the standard detail layout below. */
  if (isJotform && showTokenInput) {
    return (
      <ComposioSetupModal
        toolkit={JOTFORM_COMPOSIO_TOOLKIT}
        defaultScope="account"
        onClose={onClose}
        onCreated={() => {
          onStatusChange?.(connector.name, 'running');
          window.dispatchEvent(new Event('wpos:settings-updated'));
          onClose();
        }}
      />
    );
  }

  return createPortal(
    /* ph-no-capture: the connector's credential fields (tokens, key pairs)
       stay out of PostHog session replay. */
    <div
      className="ph-no-capture absolute inset-0 z-50 flex items-center justify-center"
      style={{ backgroundColor: 'rgba(5,5,5,0.74)' }}
      onClick={onClose}
    >
      <div
        className="relative flex flex-col"
        style={{
          width: 772,
          maxHeight: 578,
          backgroundColor: 'var(--bg-elevated)',
          border: '1px solid var(--border-input)',
          borderRadius: 12,
        }}
        onClick={(e) => e.stopPropagation()}
      >
        {/* Close — Escape and the backdrop also close, but neither is visible. */}
        <button
          type="button"
          aria-label={t('common.close')}
          onClick={onClose}
          className="absolute flex items-center justify-center rounded-[6px] hover:bg-[var(--bg-surface)]"
          style={{ top: 8, insetInlineEnd: 8, width: 24, height: 24, color: 'var(--text-muted)' }}
        >
          <X size={14} />
        </button>
        {/* ── Header ── */}
        <div className="shrink-0" style={{ padding: '30px 30px 0 30px' }}>
          <div className="flex items-start justify-between">
            {/* Icon + title — gap 9px, Medium 22px var(--text-primary). The icon
                is the list row's (connectorIcon), so a connector with a shipped
                logo (Google Stitch) shows the same mark in both places. */}
            <div className="flex items-center" style={{ gap: 9 }}>
              <div className="flex items-center justify-center shrink-0" style={{ minWidth: 23, minHeight: 23 }}>
                {connectorIcon(connector, NO_LOGO_URLS)}
              </div>
              <span
                className="text-[22px] leading-[normal] font-medium"
                style={{ fontFamily: 'var(--font-content)', color: 'var(--text-primary)' }}
              >
                {connector.name}
              </span>
            </div>

            {/* Connect / Connected button — Figma: bg #033863, rounded-6, Bold 13px #d3ecff */}
            {isRunning ? (
              <div className="flex items-center gap-[8px]">
                <div
                  className="flex items-center gap-[4px] rounded-[6px]"
                  style={{ padding: '4.5px 10px', backgroundColor: 'rgba(74, 218, 110, 0.12)' }}
                >
                  <span className="rounded-full" style={{ width: 6, height: 6, backgroundColor: '#4ada6e' }} />
                  <span
                    className="text-[13px] leading-[normal] font-bold"
                    style={{ fontFamily: 'var(--font-content)', color: '#4ada6e' }}
                  >
                    {t('common.connected')}
                  </span>
                </div>
                {/* Withheld means the button is not there, rather than there
                    and inert. This one is destructive and owner-only by
                    default - every site on the connector loses it, not just
                    this one - so an affordance that looks available and is not
                    is the wrong shape for it. */}
                {onDisconnect && modalGrants.canDisconnect && (
                  <div
                    role="button"
                    tabIndex={0}
                    onClick={disconnecting ? undefined : handleDisconnectClick}
                    onKeyDown={(e) => {
                      if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); !disconnecting && handleDisconnectClick(); }
                    }}
                    className={cn('rounded-[6px]', !disconnecting && 'cursor-pointer')}
                    style={{ padding: '4.5px 10px', backgroundColor: 'var(--surface-hover)' }}
                  >
                    <span
                      className="text-[13px] leading-[normal] font-bold"
                      style={{ fontFamily: 'var(--font-content)', color: 'var(--text-body)' }}
                    >
                      {disconnecting ? t('connectors.disconnecting') : t('common.disconnect')}
                    </span>
                  </div>
                )}
              </div>
            ) : (
              <div
                role="button"
                tabIndex={0}
                onClick={isConfigurable ? (onConnect ?? handleConnect) : undefined}
                onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); isConfigurable && (onConnect ?? handleConnect)(); } }}
                className={cn('rounded-[6px]', isConfigurable && 'cursor-pointer')}
                style={{ padding: '4.5px 10px', backgroundColor: 'var(--btn-navy-bg)' }}
              >
                <span
                  className="text-[13px] leading-[normal] font-bold"
                  style={{ fontFamily: 'var(--font-content)', color: 'var(--btn-navy-text)' }}
                >
                  {saving ? t('connectors.detail.connecting') : t('common.connect')}
                </span>
              </div>
            )}
          </div>

          {/* Subtitle — Figma: Regular 14px #ccc, below title */}
          <p
            className="text-[14px] leading-[normal] font-normal"
            style={{ fontFamily: 'var(--font-content)', color: 'var(--text-body)', marginTop: 6 }}
          >
            {translateConnectorCopy(connector.description) || t('connectors.detail.fallbackDescription')}
          </p>

          {/* Disconnect errors — the token-input error paragraph below is
              wrapped in showTokenInput, which is always false while
              connected (isRunning), so a failed disconnect needs its own
              visible error line here or it fails silently. */}
          {isRunning && error && (
            <p className="text-[13px] mt-2" style={{ color: 'var(--danger-strong)', fontFamily: 'var(--font-content)' }}>
              {error}
            </p>
          )}

          {/* Token input — shown for configurable connectors that aren't connected yet.
              Per-connector form because Figma takes one PAT, Woo takes a ck_/cs_ pair,
              Stitch takes one API key, Google opens a popup with no input field. */}
          {showTokenInput && (isFigma || isWoo || isStitch || isFigmaOfficial || isMonday || isShutterstock) && (
            <div style={{ marginTop: 16 }}>
              {/* Expired ≠ never-connected. Without this the modal looks
                  identical to a fresh connect and the user has no idea why the
                  connector they set up months ago is asking for a token again. */}
              {connector.status === 'expired' && (
                <div
                  className="rounded-[8px]"
                  style={{
                    marginBottom: 12,
                    padding: '10px 12px',
                    backgroundColor: 'rgba(224, 168, 46, 0.08)',
                    border: '1px solid rgba(224, 168, 46, 0.35)',
                    fontFamily: 'var(--font-content)',
                    fontSize: 13,
                    lineHeight: '18px',
                    color: '#E0A82E',
                  }}
                >
                  {t('connectors.figma.expiredBefore')}{' '}
                  <span style={{ color: '#f0c667' }}>{t('connectors.figma.expiredPath')}</span>{' '}
                  {t('connectors.figma.expiredAfter')}
                </div>
              )}
              {(isFigma || isFigmaOfficial) && (
                <div
                  className="flex items-center rounded-[8px]"
                  style={{ height: 40, backgroundColor: 'var(--bg-panel)', paddingInlineStart: 12, paddingInlineEnd: 12 }}
                >
                  <input
                    type="password"
                    value={tokenValue}
                    onChange={(e) => setTokenValue(e.target.value)}
                    placeholder={t('connectors.figma.tokenPlaceholder')}
                    className="w-full text-[14px] leading-[normal] font-normal bg-transparent outline-none border-none"
                    style={{ fontFamily: 'var(--font-content)', color: 'var(--text-body)' }}
                    onKeyDown={(e) => { if (e.key === 'Enter') handleConnect(); }}
                    autoComplete="off"
                  />
                </div>
              )}
              {isShutterstock && (
                <div>
                  <p
                    style={{ margin: '0 0 10px', fontFamily: 'var(--font-content)', fontSize: 13, lineHeight: '18px', color: 'var(--text-muted, var(--text-body))' }}
                  >
                    {t('connectors.shutterstock.tokenHint')}
                  </p>
                  {ssSignInUrl && (
                    <button
                      type="button"
                      onClick={() => window.open(ssSignInUrl, '_blank', 'noopener')}
                      className="mb-3 rounded-[8px] px-3 py-2 text-[13px]"
                      style={{ border: '1px solid var(--border, #ddd)', fontFamily: 'var(--font-content)', color: 'var(--text-body)' }}
                      data-testid="shutterstock-signin"
                    >
                      {t('connectors.shutterstock.signIn')}
                    </button>
                  )}
                  <div
                    className="flex items-center rounded-[8px]"
                    style={{ height: 40, backgroundColor: 'var(--bg-panel)', paddingInlineStart: 12, paddingInlineEnd: 12 }}
                  >
                    <input
                      type="password"
                      value={tokenValue}
                      onChange={(e) => setTokenValue(e.target.value)}
                      placeholder={t('connectors.shutterstock.tokenPlaceholder')}
                      className="w-full text-[14px] leading-[normal] font-normal bg-transparent outline-none border-none"
                      style={{ fontFamily: 'var(--font-content)', color: 'var(--text-body)' }}
                      onKeyDown={(e) => { if (e.key === 'Enter') handleConnect(); }}
                      autoComplete="off"
                      data-testid="shutterstock-token-input"
                    />
                  </div>
                </div>
              )}
              {isMonday && (
                <div
                  className="flex items-center rounded-[8px]"
                  style={{ height: 40, backgroundColor: 'var(--bg-panel)', paddingInlineStart: 12, paddingInlineEnd: 12 }}
                >
                  <input
                    type="password"
                    value={tokenValue}
                    onChange={(e) => setTokenValue(e.target.value)}
                    placeholder={t('connectors.monday.tokenPlaceholder')}
                    className="w-full text-[14px] leading-[normal] font-normal bg-transparent outline-none border-none"
                    style={{ fontFamily: 'var(--font-content)', color: 'var(--text-body)' }}
                    onKeyDown={(e) => { if (e.key === 'Enter') handleConnect(); }}
                    autoComplete="off"
                  />
                </div>
              )}
              {isStitch && (
                <div
                  className="flex items-center rounded-[8px]"
                  style={{ height: 40, backgroundColor: 'var(--bg-panel)', paddingInlineStart: 12, paddingInlineEnd: 12 }}
                >
                  <input
                    type="password"
                    value={tokenValue}
                    onChange={(e) => setTokenValue(e.target.value)}
                    placeholder={t('connectors.stitch.keyPlaceholder')}
                    className="w-full text-[14px] leading-[normal] font-normal bg-transparent outline-none border-none"
                    style={{ fontFamily: 'var(--font-content)', color: 'var(--text-body)' }}
                    onKeyDown={(e) => { if (e.key === 'Enter') handleConnect(); }}
                    autoComplete="off"
                  />
                </div>
              )}
              {isWoo && !wooManualMode && (
                <div
                  className="flex flex-col"
                  style={{ gap: 6 }}
                >
                  <p
                    className="text-[13px] leading-[normal] font-normal"
                    style={{ fontFamily: 'var(--font-content)', color: '#8a8a8a' }}
                  >
                    {t('connectors.woo.oneClickIntro')}
                    {' '}{t('connectors.woo.keyAppearsIn')} <span style={{ color: 'var(--text-body)' }}>{t('connectors.woo.restApiPath')}</span> {t('connectors.woo.keyAppearsAs')} <span style={{ color: 'var(--text-body)' }}>WPOS Plugin</span>{t('connectors.woo.keyAppearsEnd')}
                  </p>
                  <button
                    type="button"
                    onClick={() => { setError(''); setWooManualMode(true); }}
                    className="text-[12px] leading-[normal] font-normal text-start bg-transparent border-none p-0 cursor-pointer hover:underline self-start"
                    style={{ fontFamily: 'var(--font-content)', color: '#6e6e73' }}
                  >
                    {t('connectors.woo.pasteManually')}
                  </button>
                </div>
              )}
              {isWoo && wooManualMode && (
                <div className="flex flex-col" style={{ gap: 8 }}>
                  <div
                    className="flex items-center rounded-[8px]"
                    style={{ height: 40, backgroundColor: 'var(--bg-panel)', paddingInlineStart: 12, paddingInlineEnd: 12 }}
                  >
                    <input
                      type="password"
                      value={wooKey}
                      onChange={(e) => setWooKey(e.target.value)}
                      placeholder={t('connectors.woo.keyPlaceholder')}
                      className="w-full text-[14px] leading-[normal] font-normal bg-transparent outline-none border-none"
                      style={{ fontFamily: 'var(--font-content)', color: 'var(--text-body)' }}
                      autoComplete="off"
                    />
                  </div>
                  <div
                    className="flex items-center rounded-[8px]"
                    style={{ height: 40, backgroundColor: 'var(--bg-panel)', paddingInlineStart: 12, paddingInlineEnd: 12 }}
                  >
                    <input
                      type="password"
                      value={wooSecret}
                      onChange={(e) => setWooSecret(e.target.value)}
                      placeholder={t('connectors.woo.secretPlaceholder')}
                      className="w-full text-[14px] leading-[normal] font-normal bg-transparent outline-none border-none"
                      style={{ fontFamily: 'var(--font-content)', color: 'var(--text-body)' }}
                      onKeyDown={(e) => { if (e.key === 'Enter') handleConnect(); }}
                      autoComplete="off"
                    />
                  </div>
                  <button
                    type="button"
                    onClick={() => { setError(''); setWooManualMode(false); }}
                    className="text-[12px] leading-[normal] font-normal text-start bg-transparent border-none p-0 cursor-pointer hover:underline self-start"
                    style={{ fontFamily: 'var(--font-content)', color: '#6e6e73' }}
                  >
                    {t('connectors.woo.backToOneClick')}
                  </button>
                </div>
              )}
              {error && (
                <p className="text-[13px] mt-2" style={{ color: 'var(--danger-strong)', fontFamily: 'var(--font-content)' }}>
                  {error}
                </p>
              )}
            </div>
          )}
          {/* Google: no input field; the Connect button opens an OAuth popup. */}
          {showTokenInput && isGoogle && error && (
            <p className="text-[13px] mt-3" style={{ color: 'var(--danger-strong)', fontFamily: 'var(--font-content)' }}>
              {error}
            </p>
          )}
          {/* Jotform's connect UI is the account-dashboard ComposioSetupModal,
              rendered by the early return above — so nothing is emitted here. */}
        </div>

        {/* ── Divider — Figma: 712px wide, var(--border-input) ── */}
        <div style={{ margin: '20px 30px 0', borderBottom: '1px solid var(--border-input)' }} />

        {/* ── Scrollable content ── */}
        <div className="flex-1 overflow-y-auto" style={{ padding: '20px 30px 30px' }}>

          {/* Key Features — Figma: SemiBold 14px #ccc, bullet list Regular 15px #6e6e73, leading 25px */}
          {connector.features && connector.features.length > 0 && (
            <>
              <p
                className="text-[14px] leading-[normal] font-semibold"
                style={{ fontFamily: 'var(--font-content)', color: 'var(--text-body)' }}
              >
                {t('connectors.detail.keyFeatures')}
              </p>
              <ul
                className="font-normal text-[15px]"
                style={{
                  fontFamily: 'var(--font-content)',
                  color: '#6e6e73',
                  lineHeight: '25px',
                  marginInlineStart: 22.5,
                  listStyleType: 'disc',
                  marginTop: 8,
                }}
              >
                {connector.features.map((f, i) => <li key={i}>{translateConnectorCopy(f)}</li>)}
              </ul>
            </>
          )}

          {/* Notes — same styling as features */}
          {connector.notes && connector.notes.length > 0 && (
            <div style={{ marginTop: 20 }}>
              <p
                className="text-[14px] leading-[normal] font-semibold"
                style={{ fontFamily: 'var(--font-content)', color: 'var(--text-body)' }}
              >
                {t('connectors.detail.note')}
              </p>
              <ul
                className="font-normal text-[15px]"
                style={{
                  fontFamily: 'var(--font-content)',
                  color: '#6e6e73',
                  lineHeight: '25px',
                  marginInlineStart: 22.5,
                  listStyleType: 'disc',
                  marginTop: 8,
                }}
              >
                {connector.notes.map((n, i) => <li key={i}>{translateConnectorCopy(n)}</li>)}
              </ul>
            </div>
          )}

          {/* Tools — name (mono) + description per tool, separated by subtle divider */}
          {connector.tools && connector.tools.length > 0 && (
            <>
              <div style={{ margin: '20px 0', borderBottom: '1px solid var(--border-input)' }} />
              <div className="flex items-baseline justify-between" style={{ marginBottom: 12 }}>
                <p
                  className="text-[14px] leading-[normal] font-semibold"
                  style={{ fontFamily: 'var(--font-content)', color: 'var(--text-body)' }}
                >
                  {t('connectors.detail.tools')}
                </p>
                <span
                  className="text-[12px] leading-[normal] font-normal"
                  style={{ fontFamily: 'var(--font-content)', color: '#6e6e73' }}
                >
                  {t('connectors.detail.toolCount', { count: connector.tools.length })}
                </span>
              </div>
              <div className="flex flex-col" style={{ gap: 8 }}>
                {connector.tools.map((t, i) => (
                  <div
                    key={i}
                    className="rounded-[8px]"
                    style={{ padding: '10px 12px', backgroundColor: 'var(--bg-panel)', border: '1px solid var(--border)' }}
                  >
                    <code
                      className="text-[12.5px] leading-[normal] font-normal"
                      style={{ fontFamily: 'ui-monospace, SFMono-Regular, Menlo, Consolas, monospace', color: 'var(--link)' }}
                    >
                      {t.name}
                    </code>
                    <p
                      className="text-[13px] leading-[18px] font-normal"
                      style={{ fontFamily: 'var(--font-content)', color: '#9a9a9f', marginTop: 4 }}
                    >
                      {translateConnectorCopy(t.description)}
                    </p>
                  </div>
                ))}
              </div>
            </>
          )}
        </div>
      </div>
    </div>,
    portalTarget || document.body,
  );
}


/* ── Toggle Switch ──────────────────────────────────────────────── */
/* Figma: w=34, h=20, rounded-[10px], knob 16x16.
   ON: bg #2271b1, knob right (translate 14px). OFF: bg #303034, knob left (2px).
   Uses <div> not <button> to avoid WordPress color:inherit !important. */

function Toggle({ checked, onChange, label }: { checked: boolean; onChange: (v: boolean) => void; label: string }) {
  return (
    <div
      role="switch"
      aria-checked={checked}
      aria-label={label}
      tabIndex={0}
      onClick={() => onChange(!checked)}
      onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); onChange(!checked); } }}
      className="relative shrink-0 cursor-pointer rounded-full transition-colors"
      style={{
        width: 38,
        height: 22,
        backgroundColor: checked ? 'var(--accent-green)' : 'var(--border-composer)',
      }}
    >
      <div
        className="absolute rounded-full bg-white transition-transform"
        style={{
          width: 18,
          height: 18,
          top: 2,
          insetInlineStart: 2,
          transform: checked ? `translateX(${inlineX(16)}px)` : 'translateX(0)',
          boxShadow: '0 1px 2px rgba(0, 0, 0, 0.45)',
        }}
      />
    </div>
  );
}

/* ── Settings Card ──────────────────────────────────────────────────
   V1 chrome — mirrors ConnectorRow exactly (SettingsPanel.tsx:2992)
   so Preferences / Handoff / Account / Usage read as a "list of
   objects" that matches the Connectors tab.
     - Border:  1px var(--border-composer), hover lifts to var(--border-input)
     - Radius:  var(--radius-md) (10px)
     - Row layout (default): minHeight 79, padding 0 20px, items-center
     - Stack layout: padding 18px 20px, flex-col for cards that grow */

/* ── Settings Row Title — title 15px Medium G2-DM + subtitle 13px
   Medium G1-DM. Mirrors ConnectorRow's name/description typography so
   every card-row's left block reads identically across tabs. */


/* ── Settings Row ───────────────────────────────────────────────── */
/* Card-row variant — title/subtitle left, control right, wrapped in
   the V1 SettingsCard chrome. Subtitle is now optional. */


/* ── Segmented control — V1 chrome at card-row scale.
   Outer var(--bg-panel) trough, var(--surface-composer) active pill, 13px Medium
   labels (G3-DM active / text-dim inactive). Fits inside a 79px card
   without crowding the title/subtitle block. Width defaults to 320
   but accepts overrides for two-option pills. */

/* ── Settings status badge — single label that mirrors the Connector
   "Connected" treatment: just a colored label, no surrounding pill.
   For Settings rows that need a small "On / Off / Active / Inactive"
   indicator next to the title block. */

/* ── Settings primitives (SettingsCard, SettingsRowTitle, SettingsRow,
   SettingsSegmented, SettingsStatusBadge, SettingsInputBox) live in
   ./settings/primitives.tsx so tabs in their own files can share them. */

/* ── Action Button ─────────────────────────────────────────────── */
/* Default: bg var(--bg-panel), border var(--bg-elevated), text #6e6e73.
   Hover: border var(--border-input), text #ccc. Click feedback: label changes. */

/* ── Usage stat tile (Phase 7) ─────────────────────────────────── */
function UsageStat({ label, value }: { label: string; value: number }) {
  /* Stat tile — sits inside the V1 card chrome (border + radius from
     SettingsCard styling, no inner bg). Caption + large numeric value
     stack vertically; the parent renders three of these in a flex row. */
  return (
    <div
      className="flex flex-col transition-colors hover:border-[var(--border-input)]"
      style={{
        flex: 1,
        border: '1px solid var(--border-composer)',
        borderRadius: 'var(--radius-md)',
        padding: '14px 16px',
        gap: 6,
        minWidth: 0,
      }}
    >
      <span
        className="uppercase font-medium"
        style={{
          fontFamily: 'var(--font-content)',
          fontSize: 11,
          color: 'var(--G1-DM)',
          letterSpacing: 0.6,
        }}
      >
        {label}
      </span>
      <span
        className="font-semibold"
        style={{
          fontFamily: 'var(--font-content)',
          fontSize: 22,
          lineHeight: '26px',
          color: 'var(--text-body)',
        }}
      >
        {value.toLocaleString()}
      </span>
    </div>
  );
}

/* ── Daily bar chart for usage (no recharts dep) ──────────────── */
function UsageBars({ rows, max }: { rows: import('../types/settings').UsageDailyRow[]; max: number }) {
  // Reverse so the chart reads left=oldest → right=newest.
  const data = [...rows].reverse();
  /* Internal viewBox coordinate space. SVG scales to fill its container
     via width:100% + preserveAspectRatio:none — was a fixed `width={736}`
     which overflowed the new card chrome on narrow right-panel widths. */
  const VBW = 736;
  const VBH = 120;
  const PADDING = 4;
  const barCount = data.length;
  const barWidth = barCount > 0 ? Math.max(2, Math.floor((VBW - PADDING * (barCount + 1)) / barCount)) : 0;
  const safeMax = max > 0 ? max : 1;
  const { t } = useT();

  const fmtDay = (d: string) => {
    const t = new Date(d);
    return Number.isNaN(t.getTime()) ? d : t.toLocaleDateString(undefined, { month: 'short', day: 'numeric' });
  };

  return (
    <>
    <svg
      width="100%"
      height={VBH}
      viewBox={`0 0 ${VBW} ${VBH}`}
      preserveAspectRatio="none"
      role="img"
      aria-label={t('usage.chart.ariaLabel')}
      style={{ display: 'block' }}
    >
      {data.map((row, i) => {
        const h = Math.max(1, Math.round((row.credits / safeMax) * (VBH - 8)));
        const x = PADDING + i * (barWidth + PADDING);
        const y = VBH - h;
        return (
          <g key={`${row.date}-${i}`}>
            <rect
              x={x}
              y={y}
              width={barWidth}
              height={h}
              rx={2}
              fill={row.credits > 0 ? 'var(--accent-green)' : 'var(--border-composer)'}
            >
              <title>{t('usage.chart.barTitle', { day: fmtDay(row.date), credits: row.credits.toLocaleString(), messages: row.messages })}</title>
            </rect>
          </g>
        );
      })}
    </svg>
      {data.length > 0 && (
        <div className="flex justify-between" style={{ marginTop: 6, fontFamily: 'var(--font-content)', fontSize: 11, color: 'var(--G1-DM)' }}>
          <span>{fmtDay(data[0].date)}</span>
          <span>{t('usage.chart.peak', { max: max.toLocaleString() })}</span>
          <span>{fmtDay(data[data.length - 1].date)}</span>
        </div>
      )}
    </>
  );
}

/* ── Action button — V1 chrome via .connector-action-btn class.
   Same height / radius / hover treatment as the Connectors tab's
   Connect/Disconnect buttons so every actionable label across the
   Settings page lines up visually. The class lives in globals.css
   (~line 1023) and beats WP admin's button reset with !important. */
/**
 * One of the three things a licence key can do, as a button.
 *
 * Taller and icon-led rather than reusing ActionButton: these sit in a row of
 * three and each hands the app over to another screen, which is a different
 * weight of action from the inline Save this panel's other buttons perform.
 * Same surface tokens as the fields above them, so the card still reads as one.
 */
function LicenseActionButton({
  icon,
  label,
  onClick,
  disabled = false,
  tone = 'default',
}: {
  icon: React.ReactNode;
  label: string;
  onClick: () => void;
  disabled?: boolean;
  /** `danger` keeps the surface and swaps the text for the danger red, for
   *  an action that throws something away. */
  tone?: 'default' | 'danger';
}) {
  return (
    <button
      type="button"
      data-styled
      data-license-action={tone === 'danger' ? 'danger' : ''}
      onClick={onClick}
      disabled={disabled}
      className="inline-flex items-center justify-center shrink-0 transition-colors"
      style={{
        gap: 7,
        height: 34,
        padding: '0 13px',
        borderRadius: 8,
        fontFamily: 'var(--font-content)',
        fontSize: 13,
        fontWeight: 500,
        cursor: disabled ? 'default' : 'pointer',
        opacity: disabled ? 0.5 : 1,
      }}
    >
      <span style={{ display: 'inline-flex' }} aria-hidden>{icon}</span>
      {label}
    </button>
  );
}

function ActionButton({
  label,
  onClick,
  disabled = false,
  height = 27,
}: {
  label: string;
  onClick: () => void;
  disabled?: boolean;
  /** Override to sit level with a neighbour of a set size (the logo tile). */
  height?: number;
}) {
  return (
    <button
      type="button"
      data-styled
      disabled={disabled}
      onClick={onClick}
      className="connector-action-btn inline-flex items-center justify-center shrink-0"
      style={{
        height,
        padding: '5px 12px',
        borderRadius: 8,
        fontFamily: 'var(--font-content)',
        fontSize: 13,
        fontWeight: 500,
        lineHeight: 1.3,
        cursor: disabled ? 'not-allowed' : 'pointer',
      }}
    >
      {label}
    </button>
  );
}

/* ── Password field — the boxed input plus a reveal toggle.
   A handoff password is typed blind and then typed AGAIN to confirm, so being
   able to see it is the difference between a confident save and three "Passwords
   do not match" attempts. The eye sits inside the box so the field keeps its
   full width, and the box/input styling mirrors HandoffContent's inputCls +
   inputStyle (locals there, so the values are repeated rather than imported). */
function PasswordField({
  value,
  onChange,
  placeholder,
  onEnter,
  autoComplete = 'off',
  marginTop = 12,
}: {
  value: string;
  onChange: (v: string) => void;
  placeholder?: string;
  onEnter?: () => void;
  autoComplete?: string;
  marginTop?: number;
}) {
  const [revealed, setRevealed] = React.useState(false);
  const { t } = useT();
  const label = revealed ? t('fields.password.hide') : t('fields.password.show');

  return (
    <div
      className="flex items-center"
      style={{
        marginTop,
        height: 40,
        padding: '0 14px',
        borderRadius: 8,
        backgroundColor: 'var(--surface-composer)',
        border: '1px solid var(--border-composer)',
        gap: 10,
      }}
    >
      <input
        type={revealed ? 'text' : 'password'}
        value={value}
        onChange={(e) => onChange(e.target.value)}
        onKeyDown={(e) => { if (e.key === 'Enter' && onEnter) onEnter(); }}
        placeholder={placeholder}
        className="w-full bg-transparent outline-none border-none"
        style={{ fontFamily: 'var(--font-content)', color: 'var(--text-body)', fontSize: 13 }}
        autoComplete={autoComplete}
      />
      <button
        type="button"
        onClick={() => setRevealed((v) => !v)}
        aria-pressed={revealed}
        aria-label={label}
        title={label}
        style={{
          background: 'transparent',
          border: 'none',
          padding: 0,
          display: 'flex',
          alignItems: 'center',
          color: 'var(--G1-DM)',
          cursor: 'pointer',
          flex: '0 0 auto',
        }}
      >
        {revealed ? <EyeOff size={16} /> : <Eye size={16} />}
      </button>
    </div>
  );
}

/* ── Secret field — a stored value you may read but not retype.
   Same chrome as PasswordField, minus the editing: masked by default, an eye
   to reveal, and a copy button. Read-only because these are values the server
   already holds — typing into them would suggest an edit that has nowhere to
   go, and the real edit paths (Activate, Set a new password) are their own
   controls beneath.

   `value` is the secret; `masked` is what to draw while hidden, so the caller
   can pass the server's own mask instead of a row of bullets whose length
   would leak the real one. */
function SecretField({
  value,
  masked,
  label,
  marginTop = 12,
}: {
  value: string;
  masked?: string;
  label: string;
  marginTop?: number;
}) {
  const [revealed, setRevealed] = React.useState(false);
  const [copied, setCopied] = React.useState(false);
  const { t } = useT();
  const revealLabel = revealed ? t('fields.secret.hide', { label }) : t('fields.secret.show', { label });

  const copy = async () => {
    try {
      await navigator.clipboard.writeText(value);
      setCopied(true);
      window.setTimeout(() => setCopied(false), 2500);
    } catch {
      /* Clipboard is permission-gated and absent on insecure origins. Reveal
         is the fallback — the value is on screen and selectable either way. */
      setRevealed(true);
    }
  };

  return (
    <div
      className="flex items-center"
      style={{
        marginTop,
        height: 40,
        padding: '0 14px',
        borderRadius: 8,
        backgroundColor: 'var(--surface-composer)',
        border: '1px solid var(--border-composer)',
        gap: 10,
      }}
    >
      <input
        type="text"
        value={revealed ? value : (masked || '•'.repeat(Math.min(value.length, 32)))}
        readOnly
        aria-label={label}
        className="w-full bg-transparent outline-none border-none"
        style={{
          fontFamily: 'var(--font-content)',
          color: 'var(--text-body)',
          fontSize: 13,
          /* Read-only, but still selectable — the whole point is getting the
             value out, and clipboard access can fail. */
          cursor: 'text',
        }}
        onFocus={(e) => e.currentTarget.select()}
      />
      <button
        type="button"
        onClick={() => setRevealed((v) => !v)}
        aria-pressed={revealed}
        aria-label={revealLabel}
        title={revealLabel}
        style={{
          background: 'transparent', border: 'none', padding: 0,
          display: 'flex', alignItems: 'center',
          color: 'var(--G1-DM)', cursor: 'pointer', flex: '0 0 auto',
        }}
      >
        {revealed ? <EyeOff size={16} /> : <Eye size={16} />}
      </button>
      <button
        type="button"
        onClick={() => void copy()}
        aria-label={t('fields.secret.copy', { label })}
        title={copied ? t('common.copied') : t('fields.secret.copy', { label })}
        style={{
          background: 'transparent', border: 'none', padding: 0,
          display: 'flex', alignItems: 'center',
          color: copied ? 'var(--accent-green)' : 'var(--G1-DM)',
          cursor: 'pointer', flex: '0 0 auto',
          transition: 'color 120ms',
        }}
      >
        {copied ? <Check size={16} /> : <Copy size={16} />}
      </button>
      {/* QA ST-06: the tick alone reverting read as a glitch — say it. */}
      <span
        role="status"
        style={{ fontSize: 12, color: 'var(--accent-green)', flex: '0 0 auto', minWidth: copied ? undefined : 0 }}
      >
        {copied ? t('common.copied') : ''}
      </span>
    </div>
  );
}

/* ── Input box — V1 chrome for single-line text/password fields.
   Bg var(--surface-composer), 1px var(--border-composer) border that lifts to
   var(--border-input) on hover/focus. Used inside SettingsCard
   stack layouts (License key, Agency name, API URL, password
   fields). The class is applied so focus-within can drive the
   border without inline mouse handlers. */


/* ── Usage Tab Content ──────────────────────────────────────────── */
/* Figma node 2420:3671 — horizontal row layout                     */
/* Credits label (140×42) left + segmented control (430×47) right  */
/* Divider (40px below)                                             */
/* "Buy addon credits" button (185×38)                              */

/* Module-level cache for `/usage` responses, keyed by the period the
 * user selected. Survives unmount/remount of UsageContent (which happens
 * every time the user switches settings sub-tabs or right-panel tabs),
 * so we don't hit the API on every mount. 30s TTL keeps the numbers
 * fresh while preventing rapid-fire requests. */
type UsagePeriod = 'this_month' | 'last_month' | 'all_time';
const USAGE_CACHE = new Map<
  UsagePeriod,
  { data: import('../types/settings').UsageResponse; ts: number }
>();
const USAGE_CACHE_TTL_MS = 30_000;

/* In-flight request de-dupe, keyed by period. Two effect runs for the same
 * period (StrictMode's double-invoke in dev, or a quick remount) share ONE
 * network request instead of each firing `/usage` — the second await joins the
 * first promise. Cleared once the request settles. */
const USAGE_INFLIGHT = new Map<UsagePeriod, Promise<import('../types/settings').UsageResponse>>();

function UsageContent() {
  const { credits } = useChat();
  const { t } = useT();
  const remaining = credits?.credits ?? 0;
  const [period, setPeriod] = React.useState<UsagePeriod>('this_month');
  const [usage, setUsage] = React.useState<import('../types/settings').UsageResponse | null>(
    () => USAGE_CACHE.get('this_month')?.data ?? null,
  );
  const [usageLoading, setUsageLoading] = React.useState(false);
  const [usageError, setUsageError] = React.useState<string | null>(null);

  const config = (window.wposConfig ?? window.wpchatNext) as any;
  const billingUrl = dashboardUrl('/dashboard/plan/addon');


  // Fetch usage when period changes (and on mount).
  React.useEffect(() => {
    /* Cache hit within TTL → reuse the previous response, skip the
       network call entirely. This is what makes repeat mounts (every
       Usage-tab click) cheap. */
    const cached = USAGE_CACHE.get(period);
    if (cached && Date.now() - cached.ts < USAGE_CACHE_TTL_MS) {
      setUsage(cached.data);
      setUsageLoading(false);
      setUsageError(null);
      return;
    }

    let cancelled = false;
    setUsageLoading(true);
    setUsageError(null);
    (async () => {
      try {
        /* Reuse an in-flight request for this period if one exists; otherwise
           start one and register it synchronously so a second effect run joins
           it instead of firing a duplicate `/usage` call. */
        let pending = USAGE_INFLIGHT.get(period);
        if (!pending) {
          pending = (async () => {
            const { settingsApi } = await import('../services/settingsApi');
            return settingsApi.usage(period);
          })();
          USAGE_INFLIGHT.set(period, pending);
          void pending.finally(() => USAGE_INFLIGHT.delete(period));
        }
        const r = await pending;
        if (!cancelled) {
          USAGE_CACHE.set(period, { data: r, ts: Date.now() });
          setUsage(r);
        }
      } catch (e: any) {
        if (!cancelled) setUsageError(e?.message || translate('usage.loadFailed'));
      } finally {
        if (!cancelled) setUsageLoading(false);
      }
    })();
    return () => { cancelled = true; };
  }, [period]);

  // Compute summary lines from server data when available.
  const periodMessages = usage?.summary.messages ?? 0;
  const periodCredits = usage?.summary.credits ?? 0;
  const periodWidgets = usage?.summary.widgets ?? 0;
  const dailyMax = (usage?.daily ?? []).reduce((m, r) => Math.max(m, r.credits), 0);

  const periodLabel = period === 'this_month' ? t('usage.period.thisMonthPhrase')
    : period === 'last_month' ? t('usage.period.lastMonthPhrase')
      : t('usage.period.allTimePhrase');

  return (
    <div className="flex flex-col" style={{ gap: 10 }}>
      <SettingsCard>
        <SettingsRowTitle
          title={t('usage.credits.title')}
          subtitle={t('usage.credits.subtitle', { remaining: remaining.toLocaleString(), used: periodCredits.toLocaleString(), period: periodLabel })}
        />
        <SettingsSegmented
          options={[
            { id: 'this_month', label: t('usage.period.thisMonth') },
            { id: 'last_month', label: t('usage.period.lastMonth') },
            { id: 'all_time', label: t('usage.period.allTime') },
          ] as const}
          value={period}
          onChange={setPeriod}
          width={320}
        />
      </SettingsCard>

      {usageLoading && (
        <SettingsCard layout="stack">
          <span style={{ fontFamily: 'var(--font-content)', fontSize: 13, color: 'var(--G1-DM)' }}>
            {t('usage.loading')}
          </span>
        </SettingsCard>
      )}
      {usageError && (
        <SettingsCard layout="stack">
          <span style={{ fontFamily: 'var(--font-content)', fontSize: 13, color: 'var(--danger-strong)' }}>
            {usageError}
          </span>
        </SettingsCard>
      )}

      {!usageLoading && !usageError && usage && (
        <>
          {/* Stat tiles — three borderless tiles inside a row gap. Each
              tile renders its own border via UsageStat's local chrome
              so they read as the same card-row family as everything
              else on this tab. */}
          <div className="flex" style={{ gap: 10 }}>
            <UsageStat label={t('usage.stat.messages')} value={periodMessages} />
            <UsageStat label={t('usage.stat.creditsUsed')} value={periodCredits} />
            <UsageStat label={t('usage.stat.widgets')} value={periodWidgets} />
          </div>

          {usage.daily.length > 0 ? (
            <SettingsCard layout="stack">
              <SettingsRowTitle title={t('usage.daily.title')} subtitle={t('usage.daily.subtitle', { period: periodLabel })} />
              <div style={{ marginTop: 14 }}>
                <UsageBars rows={usage.daily} max={dailyMax} />
              </div>
            </SettingsCard>
          ) : (
            <SettingsCard layout="stack">
              <span style={{ fontFamily: 'var(--font-content)', fontSize: 13, color: 'var(--G1-DM)' }}>
                {t('usage.empty', { period: periodLabel })}
              </span>
            </SettingsCard>
          )}
        </>
      )}

      <SettingsCard>
        <SettingsRowTitle title={t('usage.addCredits.title')} subtitle={t('usage.addCredits.subtitle')} />
        <a
          href={billingUrl}
          target="_blank"
          rel="noopener noreferrer"
          className="connector-action-btn inline-flex items-center shrink-0"
          style={{
            height: 27,
            padding: '5px 12px',
            borderRadius: 8,
            fontFamily: 'var(--font-content)',
            fontSize: 13,
            fontWeight: 500,
            lineHeight: 1.3,
            textDecoration: 'none',
          }}
        >
          {t('usage.addCredits.button')}
        </a>
      </SettingsCard>
    </div>
  );
}
