import * as React from 'react';
import { PreviewUrlDropdown, type PreviewPage } from './PreviewUrlDropdown';
import { useT } from '../../i18n/react';

/**
 * Preview-panel header — Figma component 4670:493 ("Preview panel"), top 50px.
 *
 * Pixel-perfect contract (verbatim from Figma):
 *  - Container: 50px tall, bg var(--surface-canvas), 1px left border var(--border-composer)
 *  - Left icon row (each 14×14, color var(--text-placeholder)):
 *      • maximize-02       at x:20
 *      • link-external-02  at x:46  (12px gap)
 *      • refresh-cw-01     at x:72  (12px gap)
 *  - URL pill: x:98, y:9, 608×32, bg var(--border-composer), radius 6px
 *      • search-md icon   at x:9   (inside pill), 14×14, var(--text-placeholder)
 *      • title text       at x:29  (inside pill), Geist Medium 13/18, #797979
 *      • chevron-down     at x:585 (inside pill), 14×14, var(--text-placeholder)
 *  - Right viewport group at x:718, y:9, 100×32 — three 32×32 buttons, 2px gap:
 *      • Active   bg var(--surface-composer), radius 8, icon var(--text-muted)
 *      • Inactive bg var(--surface-canvas), radius 6, icon var(--text-placeholder)
 *      • Order: desktop / mobile / tablet (per layout dims 13.33×12, 9.33×13.33, 10.67×13.33)
 *
 * The header carries no inspect toggle: the composer toolbar owns that mode,
 * next to the selection chips it produces. A second entry point here only
 * duplicated it (removed 23 Sep 2026).
 */

export type PreviewViewport = 'desktop' | 'mobile' | 'tablet';

interface Props {
  /** Title shown inside the URL pill (e.g. page title or "Services"). */
  title: string;
  /** URL opened by the external-link icon and the URL pill click target. */
  url: string;
  viewport: PreviewViewport;
  onViewportChange: (vp: PreviewViewport) => void;
  onReload: () => void;
  /** Optional. If omitted, the maximize button is a no-op (kept for visual parity). */
  onMaximize?: () => void;
  /** Optional. When given, a Share button opens the WPOS share flow for this page (Share to Community). */
  onShare?: () => void;
  /** Page list shown by the URL-pill dropdown (Figma 4880:395). When omitted
   *  a small built-in placeholder list is used so the dropdown still demos. */
  pages?: PreviewPage[];
  /** Blog posts shown by the dropdown's Blog Posts tab. */
  posts?: PreviewPage[];
  /** Currently-selected page id in the dropdown. */
  activePageId?: string;
  onSelectPage?: (id: string) => void;
}

/* Default page list — keeps the dropdown demo-able when no `pages` prop is
   wired through. Mirrors the Figma mock (node 4880:395). */
const DEFAULT_PAGES: PreviewPage[] = [
  { id: 'services',   title: 'Services',   lastModified: '39m ago', published: true },
  { id: 'homepage',   title: 'Homepage' },
  { id: 'features',   title: 'Features' },
  { id: 'bookings',   title: 'Bookings' },
  { id: 'faqs',       title: "FAQ's" },
  { id: 'contact-us', title: 'Contact us' },
  { id: 'change-log', title: 'Change log' },
  { id: '404',        title: '404' },
];

const BG_PANEL = 'var(--surface-canvas)';
const BORDER = 'var(--border-composer)';
const PILL_BG = 'var(--border-composer)';
const ICON_DIM = 'var(--text-placeholder)';
const ICON_ACTIVE = 'var(--text-muted)';
const TEXT = '#797979';
const ACTIVE_BG = 'var(--surface-composer)';

/* ── Icons (verbatim from Figma 4670:493) ──────────────────────────── */

function IconMaximize() {
  return (
    <svg width="14" height="14" viewBox="0 0 14 14" fill="none" aria-hidden>
      <path
        d="M4.66667 1.75H4.55C3.56991 1.75 3.07986 1.75 2.70552 1.94074C2.37623 2.10852 2.10852 2.37623 1.94074 2.70552C1.75 3.07986 1.75 3.56991 1.75 4.55V4.66667M4.66667 12.25H4.55C3.56991 12.25 3.07986 12.25 2.70552 12.0593C2.37623 11.8915 2.10852 11.6238 1.94074 11.2945C1.75 10.9201 1.75 10.4301 1.75 9.45V9.33333M12.25 4.66667V4.55C12.25 3.56991 12.25 3.07986 12.0593 2.70552C11.8915 2.37623 11.6238 2.10852 11.2945 1.94074C10.9201 1.75 10.4301 1.75 9.45 1.75H9.33333M12.25 9.33333V9.45C12.25 10.4301 12.25 10.9201 12.0593 11.2945C11.8915 11.6238 11.6238 11.8915 11.2945 12.0593C10.9201 12.25 10.4301 12.25 9.45 12.25H9.33333"
        stroke="currentColor" strokeWidth="1.4" strokeLinecap="round" strokeLinejoin="round"
      />
    </svg>
  );
}

function IconShare() {
  return (
    <svg width="14" height="14" viewBox="0 0 14 14" fill="none" aria-hidden>
      <circle cx="10.5" cy="3" r="1.5" stroke="currentColor" strokeWidth="1.3" />
      <circle cx="3.5" cy="7" r="1.5" stroke="currentColor" strokeWidth="1.3" />
      <circle cx="10.5" cy="11" r="1.5" stroke="currentColor" strokeWidth="1.3" />
      <path d="M4.8 6.3l4.4-2.6M4.8 7.7l4.4 2.6" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" />
    </svg>
  );
}

function IconLinkExternal() {
  return (
    <svg width="14" height="14" viewBox="0 0 14 14" fill="none" aria-hidden>
      <path
        d="M8.74999 1.75001H12.25L12.25 5.25001M12.25 1.75001L7 7M5.83333 1.75H4.55C3.56991 1.75 3.07986 1.75 2.70552 1.94074C2.37623 2.10852 2.10852 2.37623 1.94074 2.70552C1.75 3.07986 1.75 3.56991 1.75 4.55V9.45C1.75 10.4301 1.75 10.9201 1.94074 11.2945C2.10852 11.6238 2.37623 11.8915 2.70552 12.0593C3.07986 12.25 3.56991 12.25 4.55 12.25H9.45C10.4301 12.25 10.9201 12.25 11.2945 12.0593C11.6238 11.8915 11.8915 11.6238 12.0593 11.2945C12.25 10.9201 12.25 10.4301 12.25 9.45V8.16667"
        stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round"
      />
    </svg>
  );
}

function IconRefresh() {
  return (
    <svg width="14" height="14" viewBox="0 0 14 14" fill="none" aria-hidden>
      <path
        d="M12.8333 5.83333C12.8333 5.83333 11.6638 4.23979 10.7136 3.28898C9.76343 2.33816 8.4504 1.75 7 1.75C4.1005 1.75 1.75 4.1005 1.75 7C1.75 9.89949 4.1005 12.25 7 12.25C9.39347 12.25 11.4129 10.6483 12.0448 8.45833M9.33333 5.83333H12.8333V2.33333"
        stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round"
      />
    </svg>
  );
}

function IconSearch() {
  return (
    <svg width="14" height="14" viewBox="0 0 14 14" fill="none" aria-hidden>
      <path
        d="M12.25 12.25L9.7125 9.7125M11.0833 6.41667C11.0833 8.994 8.994 11.0833 6.41667 11.0833C3.83934 11.0833 1.75 8.994 1.75 6.41667C1.75 3.83934 3.83934 1.75 6.41667 1.75C8.994 1.75 11.0833 3.83934 11.0833 6.41667Z"
        stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round"
      />
    </svg>
  );
}

function IconChevronDown() {
  return (
    <svg width="14" height="14" viewBox="0 0 14 14" fill="none" aria-hidden>
      <path d="M3.5 5.25L7 8.75L10.5 5.25" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconChevronUp() {
  return (
    <svg width="14" height="14" viewBox="0 0 14 14" fill="none" aria-hidden>
      <path d="M3.5 8.75L7 5.25L10.5 8.75" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

/* Viewport icons — extracted from Figma right-actions-group (4670:479).
   Each icon renders inside a 16×16 box centered in the 32×32 button.
   Exported so the maximize-popup header can render the same toggle row
   without duplicating the SVG paths. */

export function IconMonitor() {
  return (
    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden>
      <path
        d="M5.33325 14H10.6666M7.99992 11.3333V14M4.53325 11.3333H11.4666C12.5867 11.3333 13.1467 11.3333 13.5746 11.1153C13.9509 10.9236 14.2569 10.6176 14.4486 10.2413C14.6666 9.81349 14.6666 9.25344 14.6666 8.13333V5.2C14.6666 4.0799 14.6666 3.51984 14.4486 3.09202C14.2569 2.71569 13.9509 2.40973 13.5746 2.21799C13.1467 2 12.5867 2 11.4666 2H4.53325C3.41315 2 2.85309 2 2.42527 2.21799C2.04895 2.40973 1.74299 2.71569 1.55124 3.09202C1.33325 3.51984 1.33325 4.0799 1.33325 5.2V8.13333C1.33325 9.25344 1.33325 9.81349 1.55124 10.2413C1.74299 10.6176 2.04895 10.9236 2.42527 11.1153C2.85309 11.3333 3.41315 11.3333 4.53325 11.3333Z"
        stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round"
      />
    </svg>
  );
}

export function IconMobile() {
  return (
    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden>
      <path
        d="M7.99992 11.6667H8.00658M5.46659 14.6667H10.5333C11.28 14.6667 11.6534 14.6667 11.9386 14.5213C12.1895 14.3935 12.3934 14.1895 12.5213 13.9387C12.6666 13.6534 12.6666 13.2801 12.6666 12.5333V3.46667C12.6666 2.71993 12.6666 2.34656 12.5213 2.06135C12.3934 1.81047 12.1895 1.60649 11.9386 1.47866C11.6534 1.33334 11.28 1.33334 10.5333 1.33334H5.46659C4.71985 1.33334 4.34648 1.33334 4.06127 1.47866C3.81038 1.60649 3.6064 1.81047 3.47857 2.06135C3.33325 2.34656 3.33325 2.71993 3.33325 3.46667V12.5333C3.33325 13.2801 3.33325 13.6534 3.47857 13.9387C3.6064 14.1895 3.81038 14.3935 4.06127 14.5213C4.34648 14.6667 4.71985 14.6667 5.46659 14.6667ZM8.33325 11.6667C8.33325 11.8508 8.18401 12 7.99992 12C7.81583 12 7.66659 11.8508 7.66659 11.6667C7.66659 11.4826 7.81583 11.3333 7.99992 11.3333C8.18401 11.3333 8.33325 11.4826 8.33325 11.6667Z"
        stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round"
      />
    </svg>
  );
}

export function IconTablet() {
  return (
    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden>
      <path
        d="M8.00008 11.6667H8.00674M4.80008 14.6667H11.2001C11.9468 14.6667 12.3202 14.6667 12.6054 14.5213C12.8563 14.3935 13.0603 14.1895 13.1881 13.9387C13.3334 13.6534 13.3334 13.2801 13.3334 12.5333V3.46667C13.3334 2.71993 13.3334 2.34656 13.1881 2.06135C13.0603 1.81047 12.8563 1.60649 12.6054 1.47866C12.3202 1.33334 11.9468 1.33334 11.2001 1.33334H4.80008C4.05334 1.33334 3.67998 1.33334 3.39476 1.47866C3.14388 1.60649 2.93991 1.81047 2.81208 2.06135C2.66675 2.34656 2.66675 2.71993 2.66675 3.46667V12.5333C2.66675 13.2801 2.66675 13.6534 2.81208 13.9387C2.93991 14.1895 3.14388 14.3935 3.39476 14.5213C3.67998 14.6667 4.05334 14.6667 4.80008 14.6667ZM8.33342 11.6667C8.33342 11.8508 8.18417 12 8.00008 12C7.81599 12 7.66675 11.8508 7.66675 11.6667C7.66675 11.4826 7.81599 11.3333 8.00008 11.3333C8.18417 11.3333 8.33342 11.4826 8.33342 11.6667Z"
        stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round"
      />
    </svg>
  );
}

/* ── Building blocks ────────────────────────────────────────────────── */

interface NavButtonProps {
  onClick?: () => void;
  title: string;
  ariaLabel: string;
  /** Toggle-on visual: dim icon → bg + bright icon, mirrors ViewportButton. */
  active?: boolean;
  children: React.ReactNode;
}

/** 22×22 hit target with icon (14×14) centered → icon offset +4px.
 *  Parent paddingLeft 16 + 4px gaps keeps Figma icon positions x:20/46/72.
 *  Default color is preview.icon-dim (var(--text-placeholder)); hover adds bg + bright icon. */
function NavButton({ onClick, title, ariaLabel, active = false, children }: NavButtonProps) {
  return (
    <button
      type="button"
      onClick={onClick}
      title={title}
      aria-label={ariaLabel}
      data-styled
      aria-pressed={active}
      className={`preview-nav-btn ${active ? 'preview-nav-btn--active' : ''}`}
      style={{
        width: 22,
        height: 22,
        display: 'inline-flex',
        alignItems: 'center',
        justifyContent: 'center',
        border: 'none',
        padding: 0,
        margin: 0,
        borderRadius: 6,
        cursor: 'pointer',
        flexShrink: 0,
        transition: 'background-color 120ms, color 120ms',
      }}
    >
      {children}
    </button>
  );
}

export interface ViewportButtonProps {
  active: boolean;
  onClick: () => void;
  title: string;
  ariaLabel: string;
  children: React.ReactNode;
}

export function ViewportButton({ active, onClick, title, ariaLabel, children }: ViewportButtonProps) {
  return (
    <button
      type="button"
      onClick={onClick}
      title={title}
      aria-label={ariaLabel}
      aria-pressed={active}
      data-styled
      className={`preview-viewport-btn ${active ? 'preview-viewport-btn--active' : 'preview-viewport-btn--inactive'}`}
      style={{
        width: 32,
        height: 32,
        display: 'inline-flex',
        alignItems: 'center',
        justifyContent: 'center',
        background: active ? ACTIVE_BG : 'transparent',
        border: 'none',
        padding: 0,
        borderRadius: active ? 8 : 6,
        cursor: 'pointer',
        flexShrink: 0,
        transition: 'background-color 120ms, color 120ms',
      }}
      onMouseEnter={(e) => { if (!active) e.currentTarget.style.backgroundColor = ACTIVE_BG; }}
      onMouseLeave={(e) => { if (!active) e.currentTarget.style.backgroundColor = 'transparent'; }}
    >
      {children}
    </button>
  );
}

/* ── Main component ─────────────────────────────────────────────────── */

export function PreviewPanelHeader({
  title,
  url,
  viewport,
  onViewportChange,
  onReload,
  onMaximize,
  onShare,
  pages,
  posts,
  activePageId,
  onSelectPage,
}: Props) {
  const [dropdownOpen, setDropdownOpen] = React.useState(false);
  const { t } = useT();
  /* Always pass through the live pages prop — never fall back to a fixed
     placeholder list, since clicks on placeholders carry fake ids that the
     parent's handleSelectPage can't resolve, which silently breaks
     navigation. Empty list = the dropdown shows "No matches" until the live
     fetch lands. */
  const effectivePages = pages ?? [];
  const effectiveActiveId =
    activePageId ?? effectivePages.find((p) => p.title === title)?.id ?? effectivePages[0]?.id;

  const openExternal = () => {
    if (!url) return;
    window.open(url, '_blank', 'noopener,noreferrer');
  };

  /* Track header width so we can drop the optional clusters as the panel
     narrows. The 50px header has three blocks — left nav (≈70px),
     URL pill (flex), right viewport buttons (≈88px) — plus 28px padding +
     24px gaps = ~210px chrome before the pill gets any room. Below those
     thresholds the URL pill (and the dropdown that anchors to it) gets
     squeezed below useful width. */
  const headerRef = React.useRef<HTMLDivElement>(null);
  const [headerWidth, setHeaderWidth] = React.useState(0);
  React.useEffect(() => {
    const el = headerRef.current;
    if (!el) return;
    const ro = new ResizeObserver(([entry]) => setHeaderWidth(entry.contentRect.width));
    ro.observe(el);
    return () => ro.disconnect();
  }, []);
  // Below 520 → drop the left nav cluster. Below 380 → also drop viewport buttons.
  const showNavCluster = true; // reload / open / maximize must stay reachable at every width — the URL pill shrinks instead
  const showViewportCluster = headerWidth === 0 || headerWidth >= 380;

  return (
    <div
      ref={headerRef}
      className="relative shrink-0"
      style={{
        height: 50,
        backgroundColor: BG_PANEL,
        // borderLeft moved up to RightPanel's outer wrapper so it runs
        // continuously below this header.
        display: 'flex',
        alignItems: 'center',
        // Figma icon positions x:20/46/72 with NavButton 22×22 (icon centered,
        // +4px offset) → paddingLeft 16 puts the first button at x:16 / icon
        // at x:20. Inter-button gap 4px gives 26px center-to-center spacing.
        // Right group ends at x=818 of 830 → 12px right padding.
        paddingInlineStart: 16,
        paddingInlineEnd: 12,
        gap: 12,
      }}
    >
      {/* Left nav cluster — maximize / external / refresh.
          4px gap between 22×22 buttons = 26px icon-to-icon (matches Figma).
          marginInlineEnd: -4 absorbs 4 of the parent's 12px gap so the URL pill
          lands at x:98 (cluster ends at x:90 + 8 = 98). Hidden below 520px
          header width — the URL pill needs the room more than the
          nav buttons (refresh is duplicated by the browser, external by
          opening the URL in a new tab from the picker). */}
      {showNavCluster && (
      <div style={{ display: 'flex', alignItems: 'center', gap: 4, marginInlineEnd: -4, flexShrink: 0 }}>
        <NavButton title={t('preview.header.maximize')} ariaLabel={t('preview.header.maximizeAria')} onClick={onMaximize}>
          <IconMaximize />
        </NavButton>
        <NavButton title={t('panels.embed.openInNewTab')} ariaLabel={t('panels.embed.openInNewTab')} onClick={openExternal}>
          <IconLinkExternal />
        </NavButton>
        <NavButton title={t('panels.embed.reload')} ariaLabel={t('preview.header.reloadAria')} onClick={onReload}>
          <IconRefresh />
        </NavButton>
        {onShare && (
          <NavButton title={t('preview.header.shareCommunity')} ariaLabel={t('preview.header.shareCommunityAria')} onClick={onShare}>
            <IconShare />
          </NavButton>
        )}
      </div>
      )}

      {/* URL pill — flex-grows to fill the middle column. Clicking it toggles
          the page-picker dropdown (rendered as a sibling below so it can span
          beyond the pill's flex cell). The external-link icon in the left
          cluster still opens the URL in a new tab. */}
      <button
        type="button"
        onClick={() => setDropdownOpen((v) => !v)}
        title={url}
        aria-haspopup="dialog"
        aria-expanded={dropdownOpen}
        data-styled
        className="preview-url-pill"
        style={{
          /* Fluid width — fills the entire middle column between the
             optional nav and viewport clusters. `flex: 1 1 0` + `minWidth: 0`
             handles shrinking; removing the prior 608px cap lets it grow
             to cover wide right panels too. */
          flex: '1 1 0',
          minWidth: 0,
          height: 32,
          display: 'flex',
          alignItems: 'center',
          gap: 6,
          padding: '0 9px',
          borderRadius: 6,
          backgroundColor: PILL_BG,
          border: 'none',
          cursor: 'pointer',
          color: ICON_DIM,
          textAlign: 'start',
          // Hide visually when the dropdown is open — its search row mirrors
          // the pill's geometry exactly, so the dropdown overlay replaces it.
          // `undefined` rather than 'visible' when closed: an explicit
          // 'visible' OVERRIDES the `visibility: hidden` the right panel puts
          // on inactive tabs, so this pill kept painting over the tab that was
          // actually on screen (Site tree's search row). Unset = inherit.
          visibility: dropdownOpen ? 'hidden' : undefined,
        }}
      >
        <span style={{ display: 'inline-flex', flexShrink: 0, color: ICON_DIM }}>
          <IconSearch />
        </span>
        <span
          style={{
            flex: 1,
            minWidth: 0,
            whiteSpace: 'nowrap',
            overflow: 'hidden',
            textOverflow: 'ellipsis',
            fontFamily: 'Geist, Inter Tight, ui-sans-serif, system-ui',
            fontWeight: 500,
            fontSize: 13,
            lineHeight: '16px',
            color: TEXT,
          }}
        >
          {title}
        </span>
        <span style={{ display: 'inline-flex', flexShrink: 0, color: ICON_DIM }}>
          {dropdownOpen ? <IconChevronUp /> : <IconChevronDown />}
        </span>
      </button>

      {/* Page-picker dropdown — sibling of the pill so it can stretch across
          the full header width (Figma 806×337 card). Positioned absolutely
          relative to the header's `relative` wrapper. */}
      <PreviewUrlDropdown
        open={dropdownOpen}
        onClose={() => setDropdownOpen(false)}
        pages={effectivePages}
        posts={posts ?? []}
        activePageId={effectiveActiveId}
        onSelectPage={onSelectPage}
      />

      {/* Right viewport group — desktop / mobile / tablet, 2px gap (per Figma 4670:493).
          Hidden below 380px header width: at that size the URL pill is
          already squeezed and viewport switching becomes secondary. */}
      {showViewportCluster && (
      <div style={{ display: 'flex', alignItems: 'center', gap: 2, flexShrink: 0 }}>
        <ViewportButton
          active={viewport === 'desktop'}
          onClick={() => onViewportChange('desktop')}
          title={t('preview.viewport.desktop')}
          ariaLabel={t('preview.viewport.desktopAria')}
        >
          <IconMonitor />
        </ViewportButton>
        <ViewportButton
          active={viewport === 'mobile'}
          onClick={() => onViewportChange('mobile')}
          title={t('preview.viewport.mobile')}
          ariaLabel={t('preview.viewport.mobileAria')}
        >
          <IconMobile />
        </ViewportButton>
        <ViewportButton
          active={viewport === 'tablet'}
          onClick={() => onViewportChange('tablet')}
          title={t('preview.viewport.tablet')}
          ariaLabel={t('preview.viewport.tabletAria')}
        >
          <IconTablet />
        </ViewportButton>
      </div>
      )}

    </div>
  );
}
