import * as React from 'react';
import { ArrowLeftRight, Image, LayoutGrid, MousePointer2, Palette, Search, Sparkles, TriangleAlert, Type, type LucideIcon } from 'lucide-react';
import { useChat } from '../../../context/ChatContext';
import { useDesignChangeLog } from '../../../hooks/useDesignChangeLog';
import { useDesignSystem, type DesignSystemError } from '../../../hooks/useDesignSystem';
import { useSiteFonts } from '../../../hooks/useSiteFonts';
import { useT } from '../../../i18n/react';
import { ToastStack, useToasts } from '../../Toast';
import { colorByRole, primaryFamily } from '../../../utils/designSystem/designSystem';
import { brandFontFaces } from '../../../utils/designSystem/brandTheme';
import { readableOn } from '../../../utils/designSystem/color';
import { cn } from '../../../utils/cn';
import { MoodboardPanel } from '../MoodboardPanel';
import { ColorsPage } from './ColorsPage';
import { LogoPage } from './LogoPage';
import { OverviewPage } from './OverviewPage';
import { SpacingIconsPage } from './SpacingIconsPage';
import { TypographyPage } from './TypographyPage';
import { UiElementsPage, UI_PIECE_COUNT, hasUiPieces } from './UiElementsPage';
import { searchKit } from './search';
import { DesignSystemSkeleton } from './DesignSystemSkeleton';
import { BrandImage, EmptyState, agoText, brandVars, useElementWidth, type PageId } from './shared';

/** Below this width the sidebar becomes a row of tabs. */
const COMPACT_BELOW = 560;

const NAV: { id: PageId; icon: LucideIcon }[] = [
  { id: 'overview', icon: LayoutGrid },
  { id: 'logo', icon: Sparkles },
  { id: 'colors', icon: Palette },
  { id: 'typography', icon: Type },
  { id: 'ui', icon: MousePointer2 },
  { id: 'spacing', icon: ArrowLeftRight },
  { id: 'moodboard', icon: Image },
];

const initials = (name: string) => name.split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0]?.toUpperCase()).join('');

/**
 * The Design System: the site's brand as one browsable guide (overview, logo,
 * colours, typography, UI elements, spacing and icons) plus the moodboard the
 * agent collected. The data comes from useDesignSystem; the bar at the bottom hands
 * a request about any of it to the chat agent.
 *
 * The interface itself is the app's neutral design (Geist, the grey ramp, 8px
 * cards). The site's brand shows only where it is the subject: the logo chip,
 * colour dots, type samples, buttons and the banner, through the --bk-*
 * variables set on the root.
 */
export function DesignSystemView() {
  const { moodboard, requestLatestMoodboard, moodboardOpenNonce, sendMessage, connectionStatus } = useChat();
  const { t } = useT();
  const { kit, status, error, skipped, reload } = useDesignSystem();
  const { fonts: library } = useSiteFonts();
  const tokens = React.useMemo(() => brandVars(kit), [kit]);
  const fontFaces = React.useMemo(() => brandFontFaces(kit, library), [kit, library]);

  const [picked, setPicked] = React.useState<PageId | null>(null);
  /* The moodboard leads when there is one, as it did before the kit had pages. */
  const page: PageId = picked ?? (moodboard ? 'moodboard' : 'overview');

  /* The moodboard only arrived live, while the agent built it — so a reload,
     or opening the kit in a later session, showed nothing. Load the newest
     saved one (ChatContext sends it once the server has authenticated). */
  React.useEffect(() => { requestLatestMoodboard(); }, [requestLatestMoodboard]);
  // The agent opened its moodboard: show it, whatever page was picked before.
  React.useEffect(() => { if (moodboardOpenNonce) setPicked(null); }, [moodboardOpenNonce]);

  const [rootRef, width] = useElementWidth<HTMLDivElement>();
  const compact = width > 0 && width < COMPACT_BELOW;

  const pageLabels = React.useMemo(
    () => Object.fromEntries(NAV.map((n) => [n.id, t(`designSystem.nav.${n.id}`)])) as Record<PageId, string>,
    [t],
  );

  // ---- search ----
  const [query, setQuery] = React.useState('');
  const [searchOpen, setSearchOpen] = React.useState(false);
  const [activeHit, setActiveHit] = React.useState(0);
  const hits = React.useMemo(() => searchKit(kit, query, pageLabels, {
    grid: t('designSystem.spacing.layout'),
    content: t('designSystem.search.layoutContent'),
    wide: t('designSystem.search.layoutWide'),
    gap: t('designSystem.search.layoutGap'),
    columns: (count) => t('designSystem.spacing.columns', { count }),
  }), [kit, query, pageLabels, t]);
  const openHit = (index: number) => {
    const hit = hits[index];
    if (!hit) return;
    setPicked(hit.page);
    setQuery('');
    setSearchOpen(false);
  };
  const onSearchKey = (e: React.KeyboardEvent<HTMLInputElement>) => {
    if (e.key === 'ArrowDown') { e.preventDefault(); setActiveHit((i) => Math.min(hits.length - 1, i + 1)); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); setActiveHit((i) => Math.max(0, i - 1)); }
    else if (e.key === 'Enter') { e.preventDefault(); openHit(activeHit); }
    else if (e.key === 'Escape') { setQuery(''); setSearchOpen(false); }
  };

  // ---- ask the agent ----
  const askRef = React.useRef<HTMLInputElement>(null);
  const askFormRef = React.useRef<HTMLFormElement>(null);
  const [askText, setAskText] = React.useState('');
  const [askState, setAskState] = React.useState<'idle' | 'confirm' | 'sent' | 'failed'>('idle');
  /* On by default: ask the agent to describe a change and wait for the user's OK
     before making it. It is a request in the prompt, not a lock: the agent runs
     with its own permissions, and the confirm step says so. */
  const { toasts, push: pushToast, dismiss: dismissToast } = useToasts();
  /* The answer to Ask agent is a corner toast, like the site agent's, not a line under the field. */
  React.useEffect(() => {
    if (askState === 'sent') pushToast({ variant: 'success', title: t('designSystem.ask.sent'), durationMs: 3000 });
    else if (askState === 'failed') pushToast({ variant: 'error', title: t('designSystem.ask.failed') });
  }, [askState, pushToast, t]);
  const [proposeFirst, setProposeFirst] = React.useState(true);
  const prefill = React.useCallback((text: string) => {
    setAskText(text);
    setAskState('idle');
    askRef.current?.focus();
  }, []);
  /* Pressing Ask agent never sends: it opens a confirmation, because the agent
     can change the site's design directly. */
  const requestAsk = () => {
    if (!askText.trim()) return;
    setAskState('confirm');
  };
  const confirmAsk = async () => {
    const text = askText.trim();
    if (!text) return;
    /* sendMessage returns quietly when the chat is not connected, which would
       read as a success here. Only claim it when the message can really go. */
    if (connectionStatus !== 'connected') { setAskState('failed'); return; }
    try {
      await sendMessage(proposeFirst ? `${t('designSystem.ask.proposeFirstInstruction')}\n\n${text}` : text);
      setAskText('');
      setAskState('sent');
    } catch {
      setAskState('failed');
    }
  };
  React.useEffect(() => {
    if (askState !== 'sent') return;
    const id = window.setTimeout(() => setAskState('idle'), 3000);
    return () => window.clearTimeout(id);
  }, [askState]);

  const placeholder = (() => {
    const primary = colorByRole(kit, 'primary') ?? kit.colors[0];
    if (page === 'overview' && primary) return t('designSystem.ask.suggestColor', { name: primary.name });
    if (page === 'colors' && primary) {
      const other = colorByRole(kit, 'surface') ?? kit.colors.find((c) => c !== primary);
      return other ? t('designSystem.ask.suggestColors', { name: primary.name, other: other.name }) : t('designSystem.ask.suggestColor', { name: primary.name });
    }
    if (page === 'typography' && kit.fonts[0]) return t('designSystem.ask.suggestFont', { name: primaryFamily(kit.fonts[0].family) || kit.fonts[0].name });
    if (page === 'logo') return t('designSystem.ask.suggestLogo');
    if (page === 'ui') return primary ? t('designSystem.ask.suggestUiNamed', { name: primary.name }) : t('designSystem.ask.suggestUi');
    if (page === 'spacing') return t('designSystem.ask.suggestSpacing');
    return t('designSystem.ask.placeholder');
  })();

  const counts: Partial<Record<PageId, number>> = {
    logo: kit.logo.variations.length,
    colors: kit.colors.length,
    typography: kit.typography.length || kit.fonts.length,
    ui: hasUiPieces(kit) ? UI_PIECE_COUNT : 0,
    spacing: kit.spacing.length + kit.radius.length + kit.icons.length,
  };

  const loading = status === 'loading' && !kit.hasData;
  const sources = Array.from(new Set(Object.values(kit.sources).filter(Boolean))) as string[];

  // The site chip: the brand colour, with the name's initials in the brand's heading font.
  const primary = colorByRole(kit, 'primary');
  const chipBg = primary?.color;
  const chipFg = primary ? readableOn(primary.color, '#ffffff', '#000000') : undefined;

  const errorDetail = (e: DesignSystemError): string => (e.kind === 'http' ? t('designSystem.error.http', { status: e.status ?? '' }) : t(`designSystem.error.${e.kind}`));

  /* "Live" means WordPress itself reported design data on a finished, error-free
     read. Guide content (logo files, icons) never makes the kit live. */
  const live = status === 'ready' && !error && kit.hasLive;
  const statusText = status === 'loading'
    ? t('designSystem.status.reading')
    : error ? t('designSystem.status.partial')
    : kit.hasLive ? t('designSystem.status.live')
    : t('designSystem.status.noLive');

  const changeLog = useDesignChangeLog(kit, live);
  const pageProps = { kit, go: setPicked, ask: prefill, compact, history: changeLog.entries, now: changeLog.now };
  // The footer: the guide's version (labelled as the guide's) and when the live design last changed.
  const footerParts = [
    kit.version ? t('designSystem.footer.version', { version: kit.version }) : '',
    changeLog.entries[0] ? t('designSystem.footer.updated', { ago: agoText(t, changeLog.entries[0].at, changeLog.now) }) : '',
  ].filter(Boolean);

  const renderPage = () => {
    if (page === 'moodboard') return <MoodboardPanel />;
    // Nothing could be read from WordPress and nothing else described the brand: say why, not "no branding found".
    if (error && !kit.hasData) {
      return (
        <EmptyState
          icon={<TriangleAlert size={28} />}
          title={t('designSystem.error.title')}
          hint={errorDetail(error)}
          action={error.kind === 'forbidden' ? undefined : { label: t('designSystem.error.retry'), onClick: reload }}
        />
      );
    }
    if (loading) return <DesignSystemSkeleton />;
    // WordPress answered and reported nothing (and the guide adds no logo or icons): say so, centred in the tab.
    if (!kit.hasData) {
      return <EmptyState fill icon={<Palette size={28} />} title={t('designSystem.noLive.title')} hint={t('designSystem.noLive.hint')} />;
    }
    switch (page) {
      case 'logo': return <LogoPage {...pageProps} />;
      case 'colors': return <ColorsPage {...pageProps} />;
      case 'typography': return <TypographyPage {...pageProps} />;
      case 'ui': return <UiElementsPage {...pageProps} />;
      case 'spacing': return <SpacingIconsPage {...pageProps} />;
      default: return <OverviewPage {...pageProps} />;
    }
  };

  return (
    <div ref={rootRef} className="bk-ds flex flex-col h-full min-h-0" style={{ ...tokens, fontFamily: 'var(--font-geist)' }}>
      {fontFaces && <style>{fontFaces}</style>}

      {/* Search */}
      <div className="relative px-5 pt-5 pb-3">
        <div className="flex items-center gap-2 h-8 px-[9px] rounded-[6px] bg-[var(--row-active)] border border-transparent transition-colors focus-within:border-[var(--border-input)]">
          <Search size={14} className="shrink-0 text-[var(--G0-DM)]" aria-hidden="true" />
          <input
            type="search"
            value={query}
            onChange={(e) => { setQuery(e.target.value); setSearchOpen(true); setActiveHit(0); }}
            onFocus={() => setSearchOpen(true)}
            onBlur={() => setSearchOpen(false)}
            onKeyDown={onSearchKey}
            placeholder={t('designSystem.search.placeholder')}
            aria-label={t('designSystem.search.label')}
            role="combobox"
            aria-expanded={searchOpen && query.trim() !== ''}
            aria-controls="design-system-search-results"
            aria-autocomplete="list"
            aria-activedescendant={searchOpen && hits[activeHit] ? `design-system-hit-${hits[activeHit].id}` : undefined}
            className="flex-1 min-w-0 bg-transparent outline-none text-[13px] font-medium text-[var(--G3-DM)] placeholder:text-[var(--G1-DM)]"
          />
        </div>
        {searchOpen && query.trim() !== '' && (
          <ul
            id="design-system-search-results"
            role="listbox"
            className="absolute z-20 inset-x-5 top-[calc(100%-8px)] max-h-64 overflow-y-auto rounded-lg border border-[var(--sidebar-border)] bg-[var(--bg-elevated)] shadow-lg py-1"
          >
            {hits.length === 0 ? (
              <li className="px-3 py-2 text-[12px] text-[var(--G1-DM)]">{t('designSystem.search.none', { query: query.trim() })}</li>
            ) : hits.map((hit, i) => (
              <li
                key={hit.id}
                id={`design-system-hit-${hit.id}`}
                role="option"
                aria-selected={i === activeHit}
                // mousedown, not click: the input's blur would close the list first
                onMouseDown={(e) => { e.preventDefault(); openHit(i); }}
                onMouseEnter={() => setActiveHit(i)}
                className={cn('flex items-center gap-2 px-3 py-1.5 cursor-pointer text-[12px] text-[var(--G3-DM)]', i === activeHit && 'bg-[var(--row-active)]')}
              >
                {hit.swatch && <span className="w-3 h-3 rounded-full border border-[var(--sidebar-border)] shrink-0" style={{ backgroundColor: hit.swatch }} aria-hidden="true" />}
                <span className="truncate flex-1">{hit.label}</span>
                <span className="bk-mono text-[8px] text-[var(--G0-DM)] shrink-0">{hit.kind}</span>
              </li>
            ))}
          </ul>
        )}
      </div>

      {/* Sidebar + page */}
      <div className={cn('flex-1 min-h-0 flex', compact ? 'flex-col' : 'flex-row')}>
        <nav
          aria-label={t('designSystem.nav.label')}
          className={cn(
            'shrink-0',
            compact ? 'flex flex-row items-center gap-1 overflow-x-auto px-5 pb-2' : 'w-[216px] flex flex-col overflow-y-auto border-e border-[var(--sidebar-border)] ps-5 pe-[14px]',
          )}
        >
          {!compact && (
            <div className="flex items-center gap-2 pb-[9px] mb-[10px] border-b border-[var(--sidebar-border)]">
              <span
                className="w-[26px] h-[26px] shrink-0 rounded-[7px] flex items-center justify-center overflow-hidden text-[10px] font-bold bg-[var(--row-active)] text-[var(--G3-DM)]"
                style={{ background: kit.site.icon ? undefined : chipBg, color: kit.site.icon ? undefined : chipFg, fontFamily: 'var(--bk-font-heading, inherit)' }}
              >
                {kit.site.icon ? <BrandImage src={kit.site.icon} className="w-full h-full object-cover" fallback={initials(kit.site.name)} /> : initials(kit.site.name)}
              </span>
              <span className="min-w-0" title={sources.length ? t('designSystem.status.sources', { sources: sources.join(' · ') }) : undefined}>
                <span className="block text-[10.5px] font-medium leading-[14px] text-[var(--G3-DM)] truncate">{kit.site.host || kit.site.name}</span>
                <span className="flex items-center gap-1 bk-mono text-[7.5px] leading-[10px] text-[var(--G1-DM)] truncate">
                  <span className={cn('w-[5px] h-[5px] rounded-full shrink-0', live ? 'bg-[#427d51]' : 'bg-[var(--G0-DM)]')} aria-hidden="true" />
                  {status === 'loading'
                    ? <span className="skeleton-bone h-[7px] w-[44px] rounded-[3px]" role="status" aria-label={statusText} />
                    : <span className="truncate">{statusText}</span>}
                </span>
              </span>
            </div>
          )}
          <div className={cn(compact ? 'flex flex-row gap-1' : 'flex flex-col gap-[2px]')}>
            {NAV.map(({ id, icon: Icon }) => {
              const active = page === id;
              const count = counts[id];
              return (
                <button
                  key={id}
                  type="button"
                  data-styled
                  onClick={() => setPicked(id)}
                  aria-current={active ? 'page' : undefined}
                  className={cn('bk-nav flex items-center gap-[7px] h-[26px] px-2 rounded-[6px] text-[11px] font-medium shrink-0 text-start', active && 'bk-nav-active')}
                >
                  <Icon size={13} aria-hidden="true" className="shrink-0 text-[var(--G1-DM)]" />
                  <span className="flex-1 truncate">{pageLabels[id]}</span>
                  {!compact && count ? <span className="bk-mono text-[8px] text-[var(--G0-DM)]">{count}</span> : null}
                </button>
              );
            })}
          </div>
          {!compact && (footerParts.length > 0 || sources.length > 0) && (
            <span className="mt-auto pt-3 pb-1 bk-mono text-[7.5px] text-[var(--G0-DM)]">
              {footerParts.length > 0 ? footerParts.join(' · ') : sources.join(' · ')}
            </span>
          )}
        </nav>

        <div className="flex-1 min-w-0 min-h-0 flex flex-col">
        <main className="flex-1 min-h-0 overflow-y-auto px-5 pb-4 flex flex-col">
        <div className="flex-1">
          {error && kit.hasData && (
            <div role="alert" className="mb-3 flex items-center justify-between gap-3 px-3 py-2 rounded-lg border border-[var(--accent-red)] text-[11px] text-[var(--G3-DM)]">
              <span className="min-w-0">{t('designSystem.error.title')}. {errorDetail(error)}</span>
              {error.kind !== 'forbidden' && (
                <button type="button" data-styled onClick={reload} className="bk-surface shrink-0 px-2 py-1 rounded-[6px] text-[10px] text-[var(--G3-DM)]">
                  {t('designSystem.error.retry')}
                </button>
              )}
            </div>
          )}
          {skipped.length > 0 && page !== 'moodboard' && (
            <div role="note" className="mb-3 px-3 py-2 rounded-lg border border-[var(--border-input)] text-[11px] text-[var(--G2-DM)]">
              {t('designSystem.skipped', { files: skipped.join(', ') })}
            </div>
          )}
          {renderPage()}
        </div>
        {/* Ask agent: at the bottom of the tab on a short page, after the content (and scrolling with it) on a long one */}
        <form ref={askFormRef} className="mt-auto pt-6" onSubmit={(e) => { e.preventDefault(); requestAsk(); }}>
          <div className="flex items-center gap-2 h-[39px] ps-3 pe-[10px] rounded-lg bg-[var(--row-active)] border border-transparent transition-colors focus-within:border-[var(--border-input)]">
            <Sparkles size={13} className="shrink-0 text-[var(--G2-DM)]" aria-hidden="true" />
            <input
              ref={askRef}
              value={askText}
              onChange={(e) => { setAskText(e.target.value); setAskState('idle'); }}
              placeholder={placeholder}
              aria-label={t('designSystem.ask.label')}
              className="flex-1 min-w-0 bg-transparent outline-none text-[11px] text-[var(--G3-DM)] placeholder:text-[var(--G1-DM)]"
            />
            <button
              type="submit"
              disabled={!askText.trim()}
              data-styled
              className="bk-solid shrink-0 h-[21px] px-[10px] rounded-[6px] text-[10px] font-medium"
            >
              {t('designSystem.ask.button')}
            </button>
          </div>
          {askState === 'confirm' && (
            <div role="group" aria-label={t('designSystem.ask.confirmTitle')} className="mt-2 px-3 py-2 rounded-lg border border-[var(--border-input)] bg-[var(--bg-elevated)] text-[10px] leading-[14px] text-[var(--G2-DM)]">
              <div className="text-[var(--G3-DM)] font-medium">{t('designSystem.ask.confirmTitle')}</div>
              <div className="mt-[2px]">{t('designSystem.ask.confirmNote')}</div>
              <label className="mt-2 flex items-center gap-[6px] cursor-pointer">
                <input
                  type="checkbox"
                  checked={proposeFirst}
                  onChange={(e) => setProposeFirst(e.target.checked)}
                  data-ds-check
                />
                <span>{t('designSystem.ask.proposeFirst')}</span>
              </label>
              <div className="mt-2 flex items-center justify-end gap-[6px]">
                <button type="button" data-styled onClick={() => setAskState('idle')} className="bk-surface h-[21px] px-[10px] rounded-[6px] text-[10px] text-[var(--G3-DM)]">
                  {t('designSystem.ask.cancel')}
                </button>
                <button type="button" data-styled onClick={() => void confirmAsk()} className="bk-solid h-[21px] px-[10px] rounded-[6px] text-[10px] font-medium">
                  {t('designSystem.ask.send')}
                </button>
              </div>
            </div>
          )}
        </form>
        </main>
        <ToastStack toasts={toasts} onDismiss={dismissToast} compact above={askFormRef.current} />

        </div>
      </div>
    </div>
  );
}
