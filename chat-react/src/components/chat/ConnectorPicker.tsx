import * as React from 'react';
import { ScrollFadeList } from './ScrollFadeList';
import { PickerCollapseButton } from './PickerCollapseButton';
import { useDismissOnOutside } from './useDismissOnOutside';
import { Link2, Plug, RotateCw, Search } from 'lucide-react';
import {
  CONNECTORS,
  STATIC_VISIBLE_CONNECTORS,
  ConnectorDetailModal,
  ConnectorRow as ConnectorRowView,
  overridesFromSnapshot,
  useConnectorGrants,
  useHostingGrants,
  connectorIcon,
  composioRowIcon,
  isAllowedConnector,
  isFirstPartyOnly,
  type ConnectorItem,
} from '../SettingsPanel';
import { ComposioSetupModal } from '../modals/ComposioSetupModal';
import { useHostingEntries, byConnectedThenName } from '../settings/HostingConnectors';
import {
  getCachedComposioCatalog,
  getComposioCatalog,
  composioConnectionsNeedFetch,
  refreshComposioConnections,
  type ComposioToolkit,
  type ComposioConnection,
  invalidateComposioAuthConfigs,
} from '../../services/composioApi';
import { getCachedSettingsSnapshot, refreshSettingsSnapshot } from '../../services/settingsApi';
import { useComposioConnect } from '../../hooks/useComposioConnect';
import { useConnectorDisconnect } from '../../hooks/useConnectorDisconnect';
import { useFreePlanConnectorLock } from '../../hooks/useFreePlanConnectorLock';
import {
  useComposioCatalog,
  useComposioConnections,
  useFirstPartyStatuses,
  setFirstPartyStatuses,
  patchFirstPartyStatus,
} from '../../hooks/useConnectorStore';
import { useChat } from '../../context/ChatContext';
import { connectorBlurb, connectorBlurbEnglish } from '../../utils/connectorBlurbs';
import { useT } from '../../i18n/react';

/* Stable empties, so a not-yet-loaded store is the SAME [] every render. */
const NO_TOOLKITS: ComposioToolkit[] = [];
const NO_CONNECTIONS: ComposioConnection[] = [];

/** A row in the strip. Static catalog entries and Composio toolkits are
 *  different shapes; this is what they both flatten to. */
export interface ConnectorRow {
  key: string;
  name: string;
  description?: string;
  /** The same blurb in English. Search matches it as well as the shown
   *  `description`, so English words still find a row in any language. */
  descriptionEn?: string;
  live: boolean;
  /** The Connectors tab's own mark for this connector (connectorIcon /
   *  composioRowIcon), so it looks the same in both places. */
  iconEl: React.ReactElement;
  /** Present for Composio rows, which is what the connect flow keys on. */
  slug?: string;
  /** The live Composio connection, when there is one: what Disconnect revokes. */
  connectionId?: number;
  /** Present for first-party rows: the catalog entry the detail card takes. */
  item?: ConnectorItem;
  /** Live, but on a credential the service has since rejected. */
  expired?: boolean;
}


/* `expired` counts as live, the way the Connectors tab treats it: the
   credential is saved and only needs renewing, so offering Connect again
   would read as never having set it up. */
const isLive = (c: ConnectorItem) =>
  c.status === 'active' || c.status === 'running' || c.status === 'expired';

/* What the first-party rows are actually worth: a saved Figma token, a Woo
   key pair, a Stitch key. `CONNECTORS` is a static catalog and every entry in
   it says 'configure', so reading it alone made all three rows offer Connect
   forever, including to someone who connected Figma an hour ago. The Connectors
   tab resolves this from the settings snapshot; so does this, through the same
   function, off the same cache. */
function useStaticStatuses(enabled: boolean) {
  /* The SAME record the Connectors tab paints from (useConnectorStore), not a
     copy: a connect made in either place shows in both. */
  const overrides = useFirstPartyStatuses(() => overridesFromSnapshot(getCachedSettingsSnapshot()));

  React.useEffect(() => {
    if (!enabled) return;
    let live = true;
    const read = async (force: boolean) => {
      try {
        const snap = await refreshSettingsSnapshot(force);
        if (live) setFirstPartyStatuses(overridesFromSnapshot(snap));
      } catch { /* the cached read above already painted something */ }
    };
    void read(false);
    /* Connecting from the card in here fires this, and so does connecting
       from the Connectors tab while the strip sits open behind it. */
    const onUpdated = () => { void read(true); };
    window.addEventListener('wpos:settings-updated', onUpdated);
    return () => { live = false; window.removeEventListener('wpos:settings-updated', onUpdated); };
  }, [enabled]);

  return overrides;
}

/* A row that is not there yet, in the shape of one that is: same 35x35 mark,
   same two lines of text, same action on the right. A line of prose saying
   the rest were coming told the user to wait without showing what for; this
   shows the list arriving. `skeleton-bone` is the breathing placeholder the
   upload card already uses, and it is built on theme tokens, so it follows
   light mode with everything else. */
function SkeletonRow() {
  return (
    <div
      aria-hidden
      data-testid="connector-skeleton"
      className="flex items-center"
      style={{
        gap: 12,
        padding: '12px 14px',
        borderRadius: 10,
        border: '1px solid var(--border-composer)',
        backgroundColor: 'var(--surface-composer)',
      }}
    >
      <span className="skeleton-bone shrink-0" style={{ width: 35, height: 35, borderRadius: 8 }} />
      <span className="flex flex-col" style={{ gap: 6, flex: 1 }}>
        <span className="skeleton-bone" style={{ width: '38%', height: 10, borderRadius: 3 }} />
        <span className="skeleton-bone" style={{ width: '62%', height: 9, borderRadius: 3 }} />
      </span>
      <span className="skeleton-bone shrink-0" style={{ width: 84, height: 27, borderRadius: 8 }} />
    </div>
  );
}

/* The Composio catalog and the live connections both sit behind module-level
   caches shared with the Connectors tab, so opening this strip costs nothing
   once that tab has been visited, and warms the same cache when it has not. */
function useComposioConnectors(enabled: boolean) {
  /* Live reads of the caches the Connectors tab also reads
     (useConnectorStore). Whatever either surface loaded, this shows; a
     connect made in either repaints both. There is no local copy left to go
     stale, which is also what used to leave this strip on three static rows:
     it had copied the caches once, at mount, before they were filled. */
  const toolkits = useComposioCatalog() ?? NO_TOOLKITS;
  const connections = useComposioConnections() ?? NO_CONNECTIONS;
  const [loading, setLoading] = React.useState(false);
  const [failed, setFailed] = React.useState(false);
  /* Bumped by retry(). The fetch resets its own promise on rejection, so
     asking again really does ask again rather than re-await the failure. */
  const [attempt, setAttempt] = React.useState(0);

  React.useEffect(() => {
    if (!enabled) return;
    let live = true;
    setFailed(false);
    const needCatalog = getCachedComposioCatalog() === null;
    // Already here, from the boot warm-up or the tab: nothing to fetch.
    if (!needCatalog && !composioConnectionsNeedFetch()) return;

    /* Each call fills its shared cache when it lands, which repaints this
       strip and the tab; the catalog is the rows, so only its failure is
       worth saying out loud. The fetch helpers share an in-flight request,
       so the tab asking at the same moment does not double it. */
    if (needCatalog) {
      setLoading(true);
      getComposioCatalog().then(
        () => { if (live) setFailed(false); },
        () => { if (live) setFailed(true); },
      ).finally(() => { if (live) setLoading(false); });
    }
    if (composioConnectionsNeedFetch()) {
      refreshComposioConnections().catch(() => { /* rows still list; only order and badges suffer */ });
    }

    return () => { live = false; };
  }, [enabled, attempt]);

  const retry = React.useCallback(() => setAttempt((n) => n + 1), []);

  return { toolkits, connections, loading, failed, retry };
}

/**
 * The connectors strip above the composer, matching the library and skills
 * pickers.
 *
 * Unlike those two, a connector is not attached to the message: there is no
 * such thing as a connector pill. Picking one opens it in Settings, which is
 * the only thing "use this connector" can mean before it is connected. So the
 * tiles carry no selected state, and the strip closes on a pick.
 */
export function ConnectorPicker({
  open,
  onClose,
  onPick,
  onError,
  boundary,
}: {
  open: boolean;
  onClose: () => void;
  /** The prompt box. A press outside it puts the strip away; there is no
   *  close button of its own. Escape still closes it. */
  boundary?: React.RefObject<HTMLElement | null>;
  /** Sending the user to the Connectors tab. The last resort now: every
   *  connector the strip lists finishes in here, and this fires only for a
   *  row whose card the picker could not raise. */
  onPick: (row: ConnectorRow) => void;
  onError?: (message: string) => void;
}) {
  /* The Connectors tab's own grants hook, not a copy of its logic, so an
     owner's "View connectors" and "Connect connectors" switches mean the same
     thing in both places. This strip used to ignore them: a member without
     Connect could connect from here, and one without View saw the list. The
     tab is presentation only too; the server refuses either way. */
  const grants = useConnectorGrants();
  const { t, lang } = useT();
  const { toolkits, connections, loading, failed, retry } = useComposioConnectors(open && grants.canView);
  const overrides = useStaticStatuses(open);
  /* The two cards the Connectors tab raises, raised from here instead: the
     first-party detail card (Figma's token field, Woo's key pair, Stitch's
     API key) and the BYO credentials modal. Both are the tab's own
     components, portalled over the whole shell, so what opens above the
     composer is the same card either door leads to. */
  const [detail, setDetail] = React.useState<ConnectorItem | null>(null);
  const [setupToolkit, setSetupToolkit] = React.useState<ComposioToolkit | null>(null);
  /* Hosting providers (Kinsta, WP Engine, …) are the Connectors tab's
     Hosting rows, the component itself, under their own hosting grants. */
  const hostingGrants = useHostingGrants();
  const [hostingModalOpen, setHostingModalOpen] = React.useState(false);
  /* Fetched only while open, not at boot. A connect made here is the
     workspace's, same as the tab's; the agent reaches it mid-chat through
     the hosting server's find/run tools. */
  const hosting = useHostingEntries({
    enabled: open && hostingGrants.canView,
    query: '',
    canConnect: hostingGrants.canConnect,
    canDisconnect: hostingGrants.canDisconnect,
    compact: true,
    onModalChange: setHostingModalOpen,
  });
  /* Held while a connector's card or setup form is up: those sit over the
     app, outside the prompt box, and pressing in them must not put the list
     behind away. */
  useDismissOnOutside(open, boundary, onClose, !!detail || !!setupToolkit || hostingModalOpen);
  const { triggerComposioMcpReload } = useChat();
  /* Both halves of what the Connectors tab shows: its three first-party rows
     (the core MCPs run by default and have nothing to connect, so the tab
     hides them and so does this) and every Composio toolkit. */
  const rows = React.useMemo<ConnectorRow[]>(() => {
    const liveBySlug = new Map(
      connections
        .filter((c) => c.status === 'ACTIVE')
        .map((c) => [c.toolkitSlug.toLowerCase(), c.id] as const),
    );
    const logoUrlBySlug = new Map(toolkits.map((t) => [t.slug.toLowerCase(), t.logo_url || undefined]));

    /* The Connectors tab's set, through the tab's own filter: this strip used
       to list every toolkit in Composio's catalog while the tab showed its
       curated few, so the two surfaces disagreed about what exists. */
    const staticRows: ConnectorRow[] = CONNECTORS
      .filter((c) => STATIC_VISIBLE_CONNECTORS.has(c.mcpId) && isAllowedConnector(c.name, c.mcpId))
      .map((c) => {
        const status = overrides[c.name];
        const item: ConnectorItem = status ? { ...c, status } : c;
        return {
          key: c.mcpId,
          name: c.name,
          description: connectorBlurb(c.name, c.description, c.mcpId),
          descriptionEn: connectorBlurbEnglish(c.name, c.description, c.mcpId),
          live: isLive(item),
          expired: item.status === 'expired',
          iconEl: connectorIcon(item, logoUrlBySlug),
          item,
        };
      });

    const seen = new Set(staticRows.map((r) => r.name.toLowerCase()));
    const composioRows: ConnectorRow[] = toolkits
      /* A toolkit the backend cannot set up (OAUTH1-only, CUSTOM scheme) has
         no connect path, so listing it would offer a dead button. */
      .filter((t) => !t.supported_schemes || t.supported_schemes.length > 0)
      .filter((t) => isAllowedConnector(t.name, t.slug) && !isFirstPartyOnly(t.slug))
      /* Figma and WooCommerce exist on both sides; the first-party row wins
         because it is the one with the bespoke detail card. */
      .filter((t) => !seen.has(t.name.toLowerCase()))
      .map((t) => {
        const connectionId = liveBySlug.get(t.slug.toLowerCase());
        return {
          key: `composio:${t.slug}`,
          name: t.name,
          description: connectorBlurb(t.name, t.description, t.slug),
          descriptionEn: connectorBlurbEnglish(t.name, t.description, t.slug),
          // Live is the slug being ACTIVE; the id is only what Disconnect revokes.
          live: liveBySlug.has(t.slug.toLowerCase()),
          iconEl: composioRowIcon(t.slug, t.logo_url || undefined),
          slug: t.slug,
          connectionId,
        };
      });

    return [...staticRows, ...composioRows]
      .sort((a, b) => a.name.localeCompare(b.name));
    // `lang`: the blurbs are read in the current language.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [toolkits, connections, overrides, lang]);

  const [query, setQuery] = React.useState('');
  /* readOnly until focused, and the anti-autofill hints below, for the same
     reason the Connectors tab carries them: a bare text field right after a
     connector OAuth login gets the saved WP username poured into it, and the
     list then reads "no connectors match admin". This picker runs that same
     OAuth flow now, so it inherits the hazard. */
  const [searchFocused, setSearchFocused] = React.useState(false);

  /* A fresh open starts unfiltered; a stale query would hide most of the
     list with nothing on screen explaining why. */
  React.useEffect(() => { if (!open) { setQuery(''); setSearchFocused(false); } }, [open]);

  const rowsRef = React.useRef<ConnectorRow[]>([]);
  rowsRef.current = rows;
  const toolkitsRef = React.useRef<ComposioToolkit[]>([]);
  toolkitsRef.current = toolkits;

  const filtered = React.useMemo(() => {
    const q = query.trim().toLowerCase();
    if (!q) return rows;
    return rows.filter((r) => (
      r.name.toLowerCase().includes(q) || (r.description || '').toLowerCase().includes(q)
      || (r.descriptionEn || '').toLowerCase().includes(q)
    ));
  }, [rows, query]);

  /* Live first, then alphabetical. No headings: every row already says
     Connect or Connected, so a label above them repeated what each one
     states for itself. */
  const ordered = React.useMemo(
    () => [...filtered].sort((a, b) => Number(b.live) - Number(a.live) || a.name.localeCompare(b.name)),
    [filtered],
  );

  const hostingShown = React.useMemo(() => {
    const q = query.trim().toLowerCase();
    if (!q) return hosting.entries;
    return hosting.entries.filter((e) => e.name.toLowerCase().includes(q) || 'hosting'.includes(q));
  }, [hosting.entries, query]);

  React.useEffect(() => {
    if (!open) return;
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') { e.preventDefault(); onClose(); }
    };
    document.addEventListener('keydown', onKey, true);
    return () => document.removeEventListener('keydown', onKey, true);
  }, [open, onClose]);

  const routeToTab = React.useCallback((r: ConnectorRow) => {
    onPick(r);
    onClose();
  }, [onPick, onClose]);

  /* The same flow the Connectors tab runs, not a second copy of it. */
  const { connect, pendingSlug } = useComposioConnect({
    onNeedsSetup: (slug) => {
      /* The toolkit wants credentials of its own before it can connect.
         That is the tab's BYO modal, opened here rather than arrived at. */
      const toolkit = toolkitsRef.current.find((t) => t.slug === slug);
      if (toolkit) { setSetupToolkit(toolkit); return true; }
      /* No catalog entry to feed the modal (a toolkit the backend hides, or
         a cold cache) — the tab knows how to find one. */
      const row = rowsRef.current.find((r) => r.slug === slug);
      if (row) { routeToTab(row); return true; }
      return false; // neither door opens, so the hook reports the failure
    },
    onError: (message) => onError?.(message),
    onConnected: (slug) => {
      /* The row repaints from the shared connections cache. This is the other half,
         and the reason a connector is worth connecting: Claude reloads its
         MCP tools and says what it can now do. */
      const name = toolkitsRef.current.find((t) => t.slug === slug)?.name || slug;
      try { triggerComposioMcpReload(slug, name); }
      catch (err) { console.warn('[Composio] failed to trigger MCP reload', err); }
    },
  });

  const pick = React.useCallback((r: ConnectorRow) => {
    /* A first-party row opens its card. Its flow is bespoke - a token, a key
       pair - and that card is where it lives, so the card comes to the user
       rather than the user being posted off to the tab holding it. */
    if (r.item) { setDetail(r.item); return; }
    /* A Composio toolkit connects in place. One already live has only
       Disconnect left, which is the tab's. */
    if (!r.live && r.slug) {
      // Withheld: the button reads disabled, and a click on it does nothing.
      if (grants.canConnect) void connect(r.slug);
      return;
    }
    routeToTab(r);
  }, [connect, routeToTab, grants.canConnect]);

  /* The Connectors tab's own row, verbatim from its Figma notes: 35x35 brand
     mark, title over a one-line blurb, action on the right, 1px inset border,
     radius 10. Stacked vertically rather than the square tiles the library and
     skills strips use, because a connector is a thing you act on, not a thing
     you recognise by its picture. */
  /* Disconnect runs the Connectors tab's own flow (useConnectorDisconnect):
     the same grant check, the same revoke-by-slug, the same banners. */
  const { disconnectComposio, disconnectFirstParty, disconnectingId } = useConnectorDisconnect({
    onError: (message) => onError?.(message),
  });
  // A first-party disconnect has no connection id to show as busy.
  const [firstPartyBusy, setFirstPartyBusy] = React.useState<string | null>(null);

  const { locked: connectorsLocked, openUpgrade } = useFreePlanConnectorLock();
  const onButton = (c: ConnectorRow) => {
    if (connectorsLocked && !(c.live && !c.expired)) { openUpgrade(); return; }
    if (c.live && !c.expired) {
      if (c.connectionId !== undefined && c.slug) { void disconnectComposio(c.connectionId, c.name, c.slug); return; }
      if (c.item) {
        const item = c.item;
        setFirstPartyBusy(item.name);
        disconnectFirstParty(item)
          .catch((err: any) => onError?.(err?.message || t('composer.connectors.disconnectFailed')))
          .finally(() => setFirstPartyBusy(null));
      }
      return;
    }
    pick(c); // Connect, or Reconnect an expired credential through its card
  };

  /* Each row IS the Connectors tab's row, the component itself rather than a
     copy of its styling: mark, name, one-line blurb, the green Connected, and
     the one button whose label and grant follow what it currently does. */
  const row = (c: ConnectorRow) => {
    const connecting = !!c.slug && pendingSlug === c.slug;
    const disconnecting = (c.connectionId !== undefined && disconnectingId === c.connectionId)
      || (!!c.item && firstPartyBusy === c.item.name);
    const offersDisconnect = c.live && !c.expired;
    return (
      <div key={c.key} data-testid="connector-item" data-name={c.name} role="option" aria-selected={false}>
        <ConnectorRowView
          icon={c.iconEl}
          name={c.name}
          description={c.expired ? t('composer.connectors.authExpired') : c.description}
          descriptionTone={c.expired ? 'warning' : undefined}
          connected={offersDisconnect}
          buttonLabel={connecting ? t('connectors.connecting')
            : disconnecting ? t('connectors.disconnecting')
            : c.expired ? t('connectors.reconnect')
            : offersDisconnect ? t('common.disconnect')
            : connectorsLocked ? t('connectors.upgradeToConnect')
            : t('common.connect')}
          /* One button, two grants, as in the tab: Disconnect answers to the
             Disconnect grant, Connect and Reconnect to the Connect grant. */
          buttonDisabled={connecting || disconnecting
            || (offersDisconnect ? !grants.canDisconnect : !grants.canConnect && !connectorsLocked)}
          buttonBusy={disconnecting}
          onButtonClick={() => onButton(c)}
          onRowClick={() => pick(c)}
          compact
        />
      </div>
    );
  };

  return (
    <>
    <div
      className="grid"
      style={{
        transition: 'grid-template-rows 260ms cubic-bezier(0.16, 1, 0.3, 1), margin-bottom 260ms cubic-bezier(0.16, 1, 0.3, 1)',
        gridTemplateRows: open ? '1fr' : '0fr',
        marginBottom: open ? 6 : 0,
      }}
    >
      <div style={{ overflow: 'hidden' }}>
        <div
          role="listbox"
          aria-label={t('composer.attach.connectors')}
          className="relative"
          style={{
            backgroundColor: 'var(--surface-composer)',
            /* The welcome screen centres the composer's contents and every
               row in here inherited it. Stated once at the panel root so
               nothing inside has to think about it. */
            textAlign: 'start',
            borderRadius: 14,
            border: '1px solid var(--border-composer)',
            boxSizing: 'border-box',
            overflow: 'hidden',
            opacity: open ? 1 : 0,
            transition: 'opacity 200ms ease',
          }}
        >
          {/* Same search chrome as the Connectors tab (Figma 5506:1771): 32px
              pill on --surface-hover, radius 6, 14px glyph, 6px gap. */}
          <div className="flex items-center" style={{ padding: '10px 10px 0', gap: 8 }}>
            <div
              className="flex items-center"
              style={{
                flex: 1,
                minWidth: 0,
                height: 32,
                backgroundColor: 'var(--surface-hover)',
                borderRadius: 6,
                padding: '0 9px',
                gap: 6,
              }}
            >
              <Search size={14} color="var(--text-placeholder)" strokeWidth={2} />
              <input
                value={query}
                onChange={(e) => setQuery(e.target.value)}
                readOnly={!searchFocused}
                onFocus={() => setSearchFocused(true)}
                placeholder={t('connectors.searchPlaceholder')}
                aria-label={t('connectors.searchPlaceholder')}
                data-testid="connector-search"
                name="wpos-connector-picker-search"
                autoComplete="off"
                autoCorrect="off"
                autoCapitalize="off"
                spellCheck={false}
                data-1p-ignore
                data-lpignore="true"
                className="ewb-connector-search-input flex-1 bg-transparent outline-none border-none"
                style={{
                  fontFamily: 'var(--font-content)',
                  fontSize: 13,
                  fontWeight: 500,
                  lineHeight: '16px',
                  color: 'var(--G1-DM)',
                  /* WP admin's input rule still applies padding + margin; zero
                     them so only the container's 6px gap shows. */
                  padding: 0,
                  margin: 0,
                }}
              />
            </div>
            <PickerCollapseButton onClose={onClose} />
          </div>

          {/* The design system's scroll fades, shared by the three pickers
              above the composer: see ScrollFadeList. */}
          <ScrollFadeList
            style={{
              display: 'flex',
              flexDirection: 'column',
              gap: 12,
              padding: 10,
              maxHeight: 320,
              overflowY: 'auto',
              scrollbarWidth: 'none',
            }}
          >
            {/* The three first-party rows are always here, so the list is
                never empty and every status below has to sit BESIDE them
                rather than instead of them. That is what made a slow or
                failed catalog invisible: the strip looked complete at three
                rows and simply never grew. */}
            {!grants.canView && (
              <span
                style={{
                  padding: '14px 4px',
                  fontFamily: 'var(--font-geist)',
                  fontSize: 13,
                  color: 'var(--text-muted)',
                }}
              >
                {t('connectors.noViewPermission')}
              </span>
            )}
            {grants.canView && query.trim() && ordered.length === 0 && hostingShown.length === 0 && (
              <span
                style={{
                  padding: '14px 4px',
                  fontFamily: 'var(--font-geist)',
                  fontSize: 13,
                  color: 'var(--text-muted)',
                }}
              >
                {t('composer.connectors.noMatches')}
              </span>
            )}
            {/* Hosting providers sit IN the list, not after it: one order
                for everything, connected first, then A→Z. */}
            {[
              ...(grants.canView ? ordered.map((c) => ({ name: c.name, connected: c.live, node: row(c) })) : []),
              ...hostingShown.map((e) => ({
                ...e,
                node: (
                  <div key={e.key} data-testid="connector-item" data-name={e.name} role="option" aria-selected={false}>
                    {e.node}
                  </div>
                ),
              })),
            ].sort(byConnectedThenName).map((e) => e.node)}

            {/* Under the rows, not over them: the ones already listed stay
                usable while the rest arrive. */}
            {loading && [0, 1, 2].map((i) => <SkeletonRow key={`skel-${i}`} />)}

            {!loading && failed && (
              <div
                className="flex items-center justify-between"
                style={{ gap: 10, padding: '10px 4px 4px' }}
              >
                <span
                  style={{
                    fontFamily: 'var(--font-geist)',
                    fontSize: 12,
                    lineHeight: '16px',
                    color: 'var(--text-placeholder)',
                  }}
                >
                  {t('composer.connectors.loadFailed')}
                </span>
                <div
                  role="button"
                  tabIndex={0}
                  onClick={retry}
                  onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); retry(); } }}
                  className="shrink-0 flex items-center cursor-pointer"
                  style={{
                    gap: 6,
                    height: 27,
                    padding: '0 12px',
                    borderRadius: 8,
                    background: 'var(--border-composer)',
                    border: '1px solid var(--surface-hover)',
                    fontFamily: 'var(--font-geist)',
                    fontWeight: 500,
                    fontSize: 12,
                    lineHeight: '16px',
                    color: 'var(--text-muted)',
                  }}
                >
                  <RotateCw size={13} strokeWidth={2.2} />
                  {t('common.tryAgain')}
                </div>
              </div>
            )}
          </ScrollFadeList>
        </div>
      </div>
    </div>

    {/* The Connectors tab's own detail card, portalled over the whole app
        shell. Status changes land in the same override map the rows read,
        so connecting Figma in here repaints its row behind the overlay
        without waiting on the settings round trip. */}
    {detail && (
      <ConnectorDetailModal
        connector={detail}
        onClose={() => setDetail(null)}
        onStatusChange={(name, status) => {
          patchFirstPartyStatus(name, status); // the tab sees it too
          setDetail((d) => (d && d.name === name ? { ...d, status } : d));
        }}
      />
    )}

    {/* A hosting provider's key dialog (Kinsta's API key and company ID, …). */}
    {hosting.modal}

    {/* Credentials for a BYO toolkit. Saving them re-fires the connect the
        404 interrupted, so the user finishes the act they started rather
        than being handed back a closed modal and a row still saying
        Connect. */}
    {setupToolkit && (
      <ComposioSetupModal
        toolkit={setupToolkit}
        defaultScope="site"
        onClose={() => setSetupToolkit(null)}
        onCreated={({ toolkitSlug }) => {
          setSetupToolkit(null);
          /* The tab caches auth configs to badge its rows 'Setup complete';
             that cache is now a version behind. */
          try { invalidateComposioAuthConfigs(); } catch { /* best effort */ }
          void connect(toolkitSlug);
        }}
      />
    )}
    </>
  );
}
