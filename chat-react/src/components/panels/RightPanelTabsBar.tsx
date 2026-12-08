import * as React from 'react';
import { PanelToggleButton } from '../RightPanelToggleChip';
import { useT } from '../../i18n/react';

/**
 * Right-panel tabs bar — Figma 4661:6367 ("Tabs bar"), pixel-perfect.
 *
 * Tab pills only. Plus button, X-close, and the palette decoration on the
 * Theme tab were intentionally dropped per design feedback. The right
 * cluster (stars-01 + credits) is preserved.
 *
 * Geometry (verbatim from Figma at the natural 830px width):
 *  - Container: 50px tall, bg var(--surface-canvas), 1px bottom + 1px left border var(--border-composer)
 *  - Active pill:   30px tall, radius 5px, bg var(--border-composer), text var(--text-muted)
 *  - Inactive pill: 28px tall, radius 4px, transparent,   text #797979
 *  - Pill width 143px, 8px gap; 8px internal padding L/R; 6px icon→label gap
 *  - Vertical dividers (1px × 28px, var(--border-composer)) between non-adjacent-to-active
 *    cells; the active fill replaces the divider on either side of it
 *  - Right cluster: stars-01 (15×15) + 13/16 credit label, color #797979
 *
 * Icon path data is the verbatim Figma export, retargeted to currentColor
 * so the parent text color drives the stroke (active=var(--text-muted), inactive=
 * #797979).
 */

export type RightPanelTab = {
  id: string;
  label: string;
  icon:
    | 'monitor'
    | 'folder'
    | 'file'
    | 'file-pdf'
    | 'file-image'
    | 'file-video'
    | 'file-audio'
    | 'palette'
    | 'code'
    | 'search'
    | 'connectors'
    | 'abilities'
    | 'receptionist'
    | 'bug'
    | 'support'
    | 'settings'
    | 'asterisk'
    | 'stars'
    | 'clapperboard'
    | 'git-branch'
    | 'none';
  /** Withheld by handoff: still drawn, greyed and inert. See disabledReason. */
  disabled?: boolean;
  /** Tooltip on a disabled pill — e.g. "Disabled by handoff". */
  disabledReason?: string;
};

interface Props {
  tabs: RightPanelTab[];
  activeId: string | null;
  onTabClick: (id: string) => void;
  /** Right-cluster credit display (e.g. "512"). Hidden when undefined. */
  credits?: string;
  /** Close button (X) on the active tab. Hidden when undefined. */
  onTabClose?: (id: string) => void;
  /** "+" button after the last tab. Hidden when undefined. */
  onAddTab?: () => void;
  /** When true, new-tab (launcher) pills get a close X like real tabs.
   *  When false / undefined, launcher pills hide their X — used by
   *  RightPanel to keep the bar from ever reading as empty (a launcher
   *  alone in the bar should not be closable). */
  allowNewTabClose?: boolean;
  /** Drag-to-reorder. Receives the new order of the bar's tab ids on drop. */
  onReorder?: (orderedIds: string[]) => void;
}

// Active pill bg + text live in `.rpt-tab--active` (globals.css) because
// WP admin's button reset uses !important to strip inline backgrounds.
const INACTIVE_TEXT = '#797979';
const DIVIDER = 'var(--border-composer)';
const PANEL_BG = 'var(--surface-canvas)';

const BP_HIDE_CREDITS = 380;
const BP_ICON_ONLY    = 320;

type Breakpoint = 'xs' | 'sm' | 'md' | 'lg' | 'xl';
function bpFor(width: number | null): Breakpoint {
  if (width === null)        return 'xl';
  if (width <  BP_ICON_ONLY) return 'xs';
  if (width <  BP_HIDE_CREDITS) return 'sm';
  if (width <  480)          return 'md';
  if (width <  600)          return 'lg';
  return 'xl';
}

function useContainerWidth<T extends HTMLElement>(): [React.RefObject<T>, number | null] {
  const ref = React.useRef<T>(null);
  const [width, setWidth] = React.useState<number | null>(null);
  React.useEffect(() => {
    const el = ref.current;
    if (!el) return;
    if (typeof ResizeObserver === 'undefined') {
      setWidth(el.getBoundingClientRect().width);
      return;
    }
    const ro = new ResizeObserver((entries) => {
      for (const entry of entries) setWidth(entry.contentRect.width);
    });
    ro.observe(el);
    return () => ro.disconnect();
  }, []);
  return [ref, width];
}

function IconMonitor() {
  /* Figma 5291:25491 monitor-01 — verbatim path data. */
  return (
    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden>
      <path d="M5.33301 14H10.6663M7.99967 11.3333V14M4.53301 11.3333H11.4663C12.5864 11.3333 13.1465 11.3333 13.5743 11.1153C13.9506 10.9236 14.2566 10.6176 14.4484 10.2413C14.6663 9.81349 14.6663 9.25344 14.6663 8.13333V5.2C14.6663 4.0799 14.6663 3.51984 14.4484 3.09202C14.2566 2.71569 13.9506 2.40973 13.5743 2.21799C13.1465 2 12.5864 2 11.4663 2H4.53301C3.4129 2 2.85285 2 2.42503 2.21799C2.0487 2.40973 1.74274 2.71569 1.55099 3.09202C1.33301 3.51984 1.33301 4.0799 1.33301 5.2V8.13333C1.33301 9.25344 1.33301 9.81349 1.55099 10.2413C1.74274 10.6176 2.0487 10.9236 2.42503 11.1153C2.85285 11.3333 3.4129 11.3333 4.53301 11.3333Z" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

export function IconFolder() {
  /* Figma 5291:25500 folder — verbatim path data. */
  return (
    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden>
      <path d="M8.53366 4.78392L7.9387 3.57198C7.76747 3.22317 7.68185 3.04876 7.55412 2.92135C7.44117 2.80867 7.30503 2.72297 7.15557 2.67046C6.98655 2.61108 6.7951 2.61108 6.41221 2.61108H4.37366C3.77627 2.61108 3.47757 2.61108 3.2494 2.7295C3.0487 2.83366 2.88552 2.99986 2.78325 3.20428C2.66699 3.43668 2.66699 3.7409 2.66699 4.34936V4.78392M2.66699 4.78392H10.7737C11.6697 4.78392 12.1178 4.78392 12.46 4.96154C12.7611 5.11778 13.0059 5.36708 13.1593 5.67372C13.3337 6.02231 13.3337 6.47865 13.3337 7.39133V9.78145C13.3337 10.6941 13.3337 11.1505 13.1593 11.4991C13.0059 11.8057 12.7611 12.055 12.46 12.2112C12.1178 12.3889 11.6697 12.3889 10.7737 12.3889H5.22699C4.33091 12.3889 3.88287 12.3889 3.54061 12.2112C3.23955 12.055 2.99478 11.8057 2.84138 11.4991C2.66699 11.1505 2.66699 10.6941 2.66699 9.78145V4.78392Z" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconClose() {
  return (
    <svg width="12" height="12" viewBox="0 0 12 12" fill="none" aria-hidden>
      <path d="M3 3L9 9M9 3L3 9" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconPlus() {
  /* Figma 5291:25487 plus — verbatim path data. */
  return (
    <svg width="14" height="14" viewBox="0 0 14 14" fill="none" aria-hidden>
      <path d="M7.00033 2.91663V6.99996V11.0833M2.91699 6.99996H11.0837" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconCode() {
  /* Figma code-02 — `</>` with the diagonal slash, verbatim path data. */
  return (
    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden>
      <path d="M11.333 11.3333L14.6663 8L11.333 4.66667M4.66634 4.66667L1.33301 8L4.66634 11.3333M9.33301 2L6.66634 14" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconPalette() {
  /* Figma 5364:27100 palette — verbatim path data (Untitled-UI). */
  return (
    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden>
      <path d="M1.33301 8.00004C1.33301 11.6819 4.31778 14.6667 7.99967 14.6667C9.10424 14.6667 9.99967 13.7713 9.99967 12.6667V12.3334C9.99967 12.0238 9.99967 11.869 10.0168 11.739C10.1349 10.8415 10.8412 10.1353 11.7386 10.0172C11.8686 10 12.0234 10 12.333 10H12.6663C13.7709 10 14.6663 9.10461 14.6663 8.00004C14.6663 4.31814 11.6816 1.33337 7.99967 1.33337C4.31778 1.33337 1.33301 4.31814 1.33301 8.00004Z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
      <path d="M4.66634 8.66671C5.03453 8.66671 5.33301 8.36823 5.33301 8.00004C5.33301 7.63185 5.03453 7.33337 4.66634 7.33337C4.29815 7.33337 3.99967 7.63185 3.99967 8.00004C3.99967 8.36823 4.29815 8.66671 4.66634 8.66671Z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
      <path d="M10.6663 6.00004C11.0345 6.00004 11.333 5.70156 11.333 5.33337C11.333 4.96518 11.0345 4.66671 10.6663 4.66671C10.2982 4.66671 9.99967 4.96518 9.99967 5.33337C9.99967 5.70156 10.2982 6.00004 10.6663 6.00004Z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
      <path d="M6.66634 5.33337C7.03453 5.33337 7.33301 5.0349 7.33301 4.66671C7.33301 4.29852 7.03453 4.00004 6.66634 4.00004C6.29815 4.00004 5.99967 4.29852 5.99967 4.66671C5.99967 5.0349 6.29815 5.33337 6.66634 5.33337Z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconAsterisk() {
  /* Figma 5364:27110 asterisk-01 — verbatim path data. */
  return (
    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden>
      <path d="M7.99967 1.33337V14.6667M12.7137 3.286L3.28563 12.7141M14.6663 8.00004H1.33301M12.7137 12.7141L3.28563 3.286" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconReceptionist() {
  /* headset — the site's agents. Same 16×16 stroke family as the other pills. */
  return (
    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden>
      <path d="M2.667 9.333V8a5.333 5.333 0 0 1 10.666 0v1.333M13.333 9.333v1.334a1.333 1.333 0 0 1-1.333 1.333h-.667V8.667H12a1.333 1.333 0 0 1 1.333 1.333zM2.667 9.333v1.334A1.333 1.333 0 0 0 4 12h.667V8.667H4a1.333 1.333 0 0 0-1.333 1.333zM12 12c0 1.105-1.79 2-4 2" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconAbilities() {
  /* zap-fast — a bolt, for "what the site can do". Same 16×16 stroke
     family as the other pills. */
  return (
    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden>
      <path d="M8.667 1.333L2.667 9.333h5.333L7.333 14.667l6-8H8L8.667 1.333z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

export function IconStarsTab() {
  /* Figma 5364:27115 stars-01 — verbatim path data. Distinct from
     <IconStars/> (the 15×15 credits glyph) — this is the tab pill icon. */
  return (
    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden>
      <path d="M4.33301 8.66671L4.85598 9.71265C5.03297 10.0666 5.12147 10.2436 5.23969 10.397C5.3446 10.5331 5.46661 10.6551 5.60271 10.76C5.75608 10.8782 5.93308 10.9667 6.28706 11.1437L7.33301 11.6667L6.28706 12.1897C5.93308 12.3667 5.75608 12.4552 5.60271 12.5734C5.46661 12.6783 5.3446 12.8003 5.23969 12.9364C5.12147 13.0898 5.03297 13.2668 4.85598 13.6208L4.33301 14.6667L3.81004 13.6208C3.63304 13.2668 3.54455 13.0898 3.42632 12.9364C3.32141 12.8003 3.1994 12.6783 3.06331 12.5734C2.90993 12.4552 2.73294 12.3667 2.37895 12.1897L1.33301 11.6667L2.37895 11.1437C2.73294 10.9667 2.90993 10.8782 3.06331 10.76C3.1994 10.6551 3.32141 10.5331 3.42632 10.397C3.54455 10.2436 3.63304 10.0666 3.81004 9.71265L4.33301 8.66671Z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
      <path d="M9.99967 1.33337L10.7854 3.37632C10.9734 3.86514 11.0674 4.10955 11.2136 4.31513C11.3432 4.49734 11.5024 4.65654 11.6846 4.7861C11.8902 4.93228 12.1346 5.02628 12.6234 5.21429L14.6663 6.00004L12.6234 6.78579C12.1346 6.9738 11.8902 7.0678 11.6846 7.21398C11.5024 7.34354 11.3432 7.50274 11.2136 7.68495C11.0674 7.89053 10.9734 8.13494 10.7854 8.62376L9.99967 10.6667L9.21393 8.62376C9.02592 8.13494 8.93191 7.89053 8.78573 7.68495C8.65617 7.50274 8.49698 7.34354 8.31477 7.21398C8.10918 7.0678 7.86477 6.9738 7.37595 6.78579L5.33301 6.00004L7.37595 5.21429C7.86477 5.02628 8.10918 4.93228 8.31477 4.7861C8.49698 4.65654 8.65617 4.49734 8.78573 4.31513C8.93191 4.10955 9.02592 3.86514 9.21393 3.37632L9.99967 1.33337Z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconGitBranchTab() {
  /* Figma 5364:27052 git-branch-01 — verbatim path data. The launcher
     uses a slightly larger version of this glyph; the tab pill scales
     it down to 16×16. */
  return (
    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden>
      <path d="M3 3V8.66667C3 9.60009 3 10.0668 3.18166 10.4233C3.34144 10.7369 3.59641 10.9919 3.91002 11.1517C4.26654 11.3333 4.73325 11.3333 5.66667 11.3333H9.66667M9.66667 11.3333C9.66667 12.2538 10.4129 13 11.3333 13C12.2538 13 13 12.2538 13 11.3333C13 10.4129 12.2538 9.66667 11.3333 9.66667C10.4129 9.66667 9.66667 10.4129 9.66667 11.3333ZM3 5.77778L9.66667 5.77778M9.66667 5.77778C9.66667 6.69825 10.4129 7.44444 11.3333 7.44444C12.2538 7.44444 13 6.69825 13 5.77778C13 4.8573 12.2538 4.11111 11.3333 4.11111C10.4129 4.11111 9.66667 4.8573 9.66667 5.77778Z" stroke="currentColor" strokeWidth="1.1" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconClapperboard() {
  /* Figma 5364:27158 clapperboard — verbatim path data. Used by the
     "New tab" launcher pill. */
  return (
    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden>
      <path d="M5.99967 2L5.33301 5.33333M10.6663 2L9.99967 5.33333M14.6663 5.33333H1.33301M4.53301 14H11.4663C12.5864 14 13.1465 14 13.5743 13.782C13.9506 13.5903 14.2566 13.2843 14.4484 12.908C14.6663 12.4802 14.6663 11.9201 14.6663 10.8V5.2C14.6663 4.0799 14.6663 3.51984 14.4484 3.09202C14.2566 2.71569 13.9506 2.40973 13.5743 2.21799C13.1465 2 12.5864 2 11.4663 2H4.53301C3.4129 2 2.85285 2 2.42503 2.21799C2.0487 2.40973 1.74274 2.71569 1.55099 3.09202C1.33301 3.51984 1.33301 4.0799 1.33301 5.2V10.8C1.33301 11.9201 1.33301 12.4802 1.55099 12.908C1.74274 13.2843 2.0487 13.5903 2.42503 13.782C2.85285 14 3.4129 14 4.53301 14Z" stroke="currentColor" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconSearch() {
  /* search-md (Untitled-UI), 14px viewBox scaled to 16. */
  return (
    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden>
      <path d="M13.3333 13.3333L11.2 11.2M12.6667 7.33333C12.6667 10.2789 10.2789 12.6667 7.33333 12.6667C4.38782 12.6667 2 10.2789 2 7.33333C2 4.38782 4.38782 2 7.33333 2C10.2789 2 12.6667 4.38782 12.6667 7.33333Z" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

export function IconConnectors() {
  /* Figma 5364:27139 bezier-curve-02 — verbatim path data. Same glyph
     family as before (compass-on-grid) but with the precise Figma
     coordinates so the tab pill matches the Figma row exactly. */
  return (
    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden>
      <g clipPath="url(#rpt-conn)">
        <path d="M6.66621 13.5089C4.6076 13.0124 2.98721 11.392 2.49075 9.33334M13.5087 9.33337C13.0122 11.392 11.3919 13.0124 9.33327 13.5089M9.33314 2.49109C11.3918 2.98757 13.0122 4.60799 13.5087 6.66663M2.49089 6.66671C2.98736 4.60803 4.60781 2.98757 6.66647 2.49109M2.39967 9.33337H2.93301C3.30638 9.33337 3.49306 9.33337 3.63567 9.26071C3.76111 9.1968 3.8631 9.09481 3.92701 8.96937C3.99967 8.82676 3.99967 8.64008 3.99967 8.26671V7.73337C3.99967 7.36001 3.99967 7.17332 3.92701 7.03071C3.8631 6.90527 3.76111 6.80329 3.63567 6.73937C3.49306 6.66671 3.30638 6.66671 2.93301 6.66671H2.39967C2.02631 6.66671 1.83962 6.66671 1.69701 6.73937C1.57157 6.80329 1.46959 6.90527 1.40567 7.03071C1.33301 7.17332 1.33301 7.36001 1.33301 7.73337V8.26671C1.33301 8.64008 1.33301 8.82676 1.40567 8.96937C1.46959 9.09481 1.57157 9.1968 1.69701 9.26071C1.83962 9.33337 2.02631 9.33337 2.39967 9.33337ZM13.0663 9.33337H13.5997C13.973 9.33337 14.1597 9.33337 14.3023 9.26071C14.4278 9.1968 14.5298 9.09481 14.5937 8.96937C14.6663 8.82676 14.6663 8.64008 14.6663 8.26671V7.73337C14.6663 7.36001 14.6663 7.17332 14.5937 7.03071C14.5298 6.90527 14.4278 6.80329 14.3023 6.73937C14.1597 6.66671 13.973 6.66671 13.5997 6.66671H13.0663C12.693 6.66671 12.5063 6.66671 12.3637 6.73937C12.2382 6.80329 12.1363 6.90527 12.0723 7.03071C11.9997 7.17332 11.9997 7.36001 11.9997 7.73337V8.26671C11.9997 8.64008 11.9997 8.82676 12.0723 8.96937C12.1363 9.09481 12.2382 9.1968 12.3637 9.26071C12.5063 9.33337 12.693 9.33337 13.0663 9.33337ZM7.73301 4.00004H8.26634C8.63971 4.00004 8.82639 4.00004 8.969 3.92738C9.09444 3.86346 9.19643 3.76148 9.26035 3.63603C9.33301 3.49343 9.33301 3.30674 9.33301 2.93337V2.40004C9.33301 2.02667 9.33301 1.83999 9.26035 1.69738C9.19643 1.57194 9.09444 1.46995 8.969 1.40604C8.82639 1.33337 8.63971 1.33337 8.26634 1.33337H7.73301C7.35964 1.33337 7.17296 1.33337 7.03035 1.40604C6.90491 1.46995 6.80292 1.57194 6.739 1.69738C6.66634 1.83999 6.66634 2.02667 6.66634 2.40004V2.93337C6.66634 3.30674 6.66634 3.49343 6.739 3.63603C6.80292 3.76148 6.90491 3.86346 7.03035 3.92738C7.17296 4.00004 7.35964 4.00004 7.73301 4.00004ZM7.73301 14.6667H8.26634C8.63971 14.6667 8.82639 14.6667 8.969 14.594C9.09444 14.5301 9.19643 14.4281 9.26035 14.3027C9.33301 14.1601 9.33301 13.9734 9.33301 13.6V13.0667C9.33301 12.6933 9.33301 12.5067 9.26035 12.364C9.19643 12.2386 9.09444 12.1366 8.969 12.0727C8.82639 12 8.63971 12 8.26634 12H7.73301C7.35964 12 7.17296 12 7.03035 12.0727C6.90491 12.1366 6.80292 12.2386 6.739 12.364C6.66634 12.5067 6.66634 12.6933 6.66634 13.0667V13.6C6.66634 13.9734 6.66634 14.1601 6.739 14.3027C6.80292 14.4281 6.90491 14.5301 7.03035 14.594C7.17296 14.6667 7.35964 14.6667 7.73301 14.6667Z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
      </g>
      <defs><clipPath id="rpt-conn"><rect width="16" height="16" fill="white" /></clipPath></defs>
    </svg>
  );
}

function IconBug() {
  /* bug-02 (Untitled-UI). */
  return (
    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden>
      <path d="M10.667 5.333v-.666a2.667 2.667 0 10-5.334 0v.666M5.333 10v.667a2.667 2.667 0 105.334 0V10M2 8h12M3.333 4l.934.934M11.733 4.934L12.667 4M3.333 12l.934-.934M11.733 11.066L12.667 12M5.333 5.333h5.334v3.334a2.667 2.667 0 11-5.334 0V5.333z" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconSupport() {
  /* message-chat-circle (Untitled-UI). */
  return (
    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden>
      <path d="M14.667 7.667c0 3.682-2.985 6.666-6.667 6.666-.737 0-1.447-.12-2.111-.341l-3.222 1.008 1.018-3.025A6.633 6.633 0 011.333 7.667C1.333 3.985 4.318 1 8 1c3.682 0 6.667 2.985 6.667 6.667z" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
      <circle cx="5.333" cy="7.667" r="0.667" fill="currentColor" />
      <circle cx="8" cy="7.667" r="0.667" fill="currentColor" />
      <circle cx="10.667" cy="7.667" r="0.667" fill="currentColor" />
    </svg>
  );
}

function IconSettings() {
  /* Figma 5364:27143 settings-02 — verbatim path data. Single-gear
     variant per the new tab spec (the previous settings-04 multi-gear
     glyph lived here before this Figma pass). */
  return (
    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden>
      <path d="M6.26369 12.9141L6.65332 13.7904C6.76914 14.0513 6.95817 14.2729 7.19747 14.4284C7.43677 14.584 7.71606 14.6668 8.00146 14.6667C8.28687 14.6668 8.56616 14.584 8.80546 14.4284C9.04476 14.2729 9.23379 14.0513 9.34961 13.7904L9.73924 12.9141C9.87794 12.6032 10.1112 12.3439 10.4059 12.1734C10.7024 12.0023 11.0455 11.9295 11.3859 11.9652L12.3392 12.0667C12.623 12.0967 12.9094 12.0438 13.1637 11.9143C13.418 11.7848 13.6292 11.5843 13.7718 11.3371C13.9146 11.09 13.9826 10.8069 13.9677 10.522C13.9527 10.237 13.8553 9.96257 13.6874 9.73189L13.1229 8.95634C12.922 8.67813 12.8146 8.34325 12.8163 8.00004C12.8162 7.65777 12.9246 7.32427 13.1259 7.04745L13.6904 6.27189C13.8583 6.04121 13.9556 5.76675 13.9706 5.48182C13.9856 5.19689 13.9176 4.91373 13.7748 4.66671C13.6322 4.41953 13.4209 4.21903 13.1667 4.08953C12.9124 3.96002 12.626 3.90706 12.3422 3.93708L11.3889 4.03856C11.0484 4.07431 10.7054 4.00145 10.4089 3.83041C10.1136 3.65888 9.88025 3.39828 9.74221 3.08597L9.34961 2.20967C9.23379 1.94882 9.04476 1.72718 8.80546 1.57164C8.56616 1.4161 8.28687 1.33333 8.00146 1.33337C7.71606 1.33333 7.43677 1.4161 7.19747 1.57164C6.95817 1.72718 6.76914 1.94882 6.65332 2.20967L6.26369 3.08597C6.12564 3.39828 5.89227 3.65888 5.59702 3.83041C5.3005 4.00145 4.95747 4.07431 4.61702 4.03856L3.66072 3.93708C3.37694 3.90706 3.09055 3.96002 2.83627 4.08953C2.58198 4.21903 2.37073 4.41953 2.22813 4.66671C2.08535 4.91373 2.01732 5.19689 2.03231 5.48182C2.0473 5.76675 2.14466 6.04121 2.31258 6.27189L2.87702 7.04745C3.07831 7.32427 3.18671 7.65777 3.18665 8.00004C3.18671 8.34232 3.07831 8.67581 2.87702 8.95263L2.31258 9.72819C2.14466 9.95887 2.0473 10.2333 2.03231 10.5183C2.01732 10.8032 2.08535 11.0863 2.22813 11.3334C2.37088 11.5804 2.58215 11.7808 2.8364 11.9103C3.09064 12.0398 3.37697 12.0928 3.66072 12.063L4.61406 11.9615C4.9545 11.9258 5.29753 11.9986 5.59406 12.1697C5.89041 12.3407 6.12486 12.6014 6.26369 12.9141Z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
      <path d="M8.00027 10C9.10484 10 10.0003 9.10461 10.0003 8.00004C10.0003 6.89547 9.10484 6.00004 8.00027 6.00004C6.8957 6.00004 6.00027 6.89547 6.00027 8.00004C6.00027 9.10461 6.8957 10 8.00027 10Z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconStars() {
  return (
    <svg width="15" height="15" viewBox="0 0 15 15" fill="none" aria-hidden>
      <path d="M4.06274 8.12469L4.55303 9.10527C4.71896 9.43713 4.80193 9.60306 4.91276 9.74685C5.01111 9.87444 5.1255 9.98882 5.25309 10.0872C5.39688 10.198 5.56281 10.281 5.89467 10.4469L6.87524 10.9372L5.89467 11.4275C5.56281 11.5934 5.39688 11.6764 5.25309 11.7872C5.1255 11.8856 5.01111 11.9999 4.91276 12.1275C4.80193 12.2713 4.71896 12.4373 4.55303 12.7691L4.06274 13.7497L3.57246 12.7691C3.40653 12.4373 3.32356 12.2713 3.21272 12.1275C3.11437 11.9999 2.99999 11.8856 2.8724 11.7872C2.72861 11.6764 2.56268 11.5934 2.23082 11.4275L1.25024 10.9372L2.23082 10.4469C2.56268 10.281 2.72861 10.198 2.8724 10.0872C2.99999 9.98882 3.11437 9.87444 3.21272 9.74685C3.32356 9.60306 3.40653 9.43713 3.57246 9.10527L4.06274 8.12469Z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
      <path d="M9.37524 1.24969L10.1119 3.16496C10.2881 3.62322 10.3763 3.85236 10.5133 4.0451C10.6348 4.21592 10.784 4.36516 10.9548 4.48662C11.1476 4.62367 11.3767 4.7118 11.835 4.88806L13.7502 5.62469L11.835 6.36133C11.3767 6.53759 11.1476 6.62572 10.9548 6.76277C10.784 6.88423 10.6348 7.03347 10.5133 7.20429C10.3763 7.39703 10.2881 7.62616 10.1119 8.08443L9.37524 9.99969L8.6386 8.08443C8.46235 7.62616 8.37422 7.39703 8.23717 7.20429C8.11571 7.03347 7.96646 6.88423 7.79564 6.76277C7.60291 6.62572 7.37377 6.53759 6.91551 6.36133L5.00024 5.62469L6.9155 4.88806C7.37377 4.7118 7.60291 4.62367 7.79564 4.48662C7.96646 4.36516 8.11571 4.21592 8.23717 4.0451C8.37422 3.85236 8.46235 3.62322 8.6386 3.16496L9.37524 1.24969Z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconFileTab() {
  /* Document/text-file glyph (#476) — used by opened doc/md tabs in the
     right-panel header. Stroke retargeted to currentColor so the tab's
     active (var(--text-muted)) / inactive (#797979) color drives it, like every other
     tab icon. */
  return (
    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden>
      <path d="M9.33464 7.33337H5.33464M6.66797 10H5.33464M10.668 4.66671H5.33464M13.3346 4.53337V11.4667C13.3346 12.5868 13.3346 13.1469 13.1166 13.5747C12.9249 13.951 12.6189 14.257 12.2426 14.4487C11.8148 14.6667 11.2547 14.6667 10.1346 14.6667H5.86797C4.74786 14.6667 4.18781 14.6667 3.75999 14.4487C3.38366 14.257 3.0777 13.951 2.88596 13.5747C2.66797 13.1469 2.66797 12.5868 2.66797 11.4667V4.53337C2.66797 3.41327 2.66797 2.85322 2.88596 2.42539C3.0777 2.04907 3.38366 1.74311 3.75999 1.55136C4.18781 1.33337 4.74786 1.33337 5.86797 1.33337H10.1346C11.2547 1.33337 11.8148 1.33337 12.2426 1.55136C12.6189 1.74311 12.9249 2.04907 13.1166 2.42539C13.3346 2.85322 13.3346 3.41327 13.3346 4.53337Z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconFilePdf() {
  /* PDF document glyph (#476) — a file with a folded corner + a "PDF" label
     plate, so PDF tabs read as PDFs instead of sharing the plain text-document
     glyph. Stroke = currentColor so the active/inactive tab color drives it. */
  return (
    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden>
      <path
        d="M9 1.33H5.87C4.75 1.33 4.19 1.33 3.76 1.55C3.38 1.74 3.08 2.05 2.89 2.43C2.67 2.85 2.67 3.41 2.67 4.53V11.47C2.67 12.59 2.67 13.15 2.89 13.57C3.08 13.95 3.38 14.26 3.76 14.45C4.19 14.67 4.75 14.67 5.87 14.67H10.13C11.25 14.67 11.81 14.67 12.24 14.45C12.62 14.26 12.92 13.95 13.12 13.57C13.33 13.15 13.33 12.59 13.33 11.47V5.67L9 1.33Z"
        stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round"
      />
      <path d="M8.83 1.5V4.27C8.83 4.8 8.83 5.07 8.94 5.27C9.03 5.45 9.18 5.6 9.36 5.69C9.56 5.8 9.83 5.8 10.36 5.8H13.17" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
      <path d="M5.2 11.6V8.7H6.05C6.5 8.7 6.77 8.98 6.77 9.4C6.77 9.82 6.5 10.1 6.05 10.1H5.2M8.2 11.6V8.7H8.83C9.5 8.7 9.87 9.24 9.87 10.15C9.87 11.06 9.5 11.6 8.83 11.6H8.2M11.9 8.7H10.97V11.6M10.97 10.25H11.7" stroke="currentColor" strokeWidth="0.95" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconFileImage() {
  /* image-01 (Untitled-UI), scaled to the 16px tab-icon grid — used by
     opened image tabs so they read distinctly from the plain doc glyph. */
  return (
    <svg width="16" height="16" viewBox="0 0 20 20" fill="none" aria-hidden>
      <path d="M13.5 17.5H5.77614C5.2713 17.5 5.01887 17.5 4.90199 17.4002C4.80056 17.3135 4.74674 17.1836 4.75721 17.0506C4.76927 16.8974 4.94776 16.7189 5.30474 16.3619L12.3905 9.27614C12.7205 8.94613 12.8855 8.78112 13.0758 8.7193C13.2432 8.66492 13.4235 8.66492 13.5908 8.7193C13.7811 8.78112 13.9461 8.94613 14.2761 9.27614L17.5 12.5V13.5M13.5 17.5C14.9001 17.5 15.6002 17.5 16.135 17.2275C16.6054 16.9878 16.9878 16.6054 17.2275 16.135C17.5 15.6002 17.5 14.9001 17.5 13.5M13.5 17.5H6.5C5.09987 17.5 4.3998 17.5 3.86502 17.2275C3.39462 16.9878 3.01217 16.6054 2.77248 16.135C2.5 15.6002 2.5 14.9001 2.5 13.5V6.5C2.5 5.09987 2.5 4.3998 2.77248 3.86502C3.01217 3.39462 3.39462 3.01217 3.86502 2.77248C4.3998 2.5 5.09987 2.5 6.5 2.5H13.5C14.9001 2.5 15.6002 2.5 16.135 2.77248C16.6054 3.01217 16.9878 3.39462 17.2275 3.86502C17.5 4.3998 17.5 5.09987 17.5 6.5V13.5M8.75 7.08333C8.75 8.00381 8.00381 8.75 7.08333 8.75C6.16286 8.75 5.41667 8.00381 5.41667 7.08333C5.41667 6.16286 6.16286 5.41667 7.08333 5.41667C8.00381 5.41667 8.75 6.16286 8.75 7.08333Z" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconFileVideo() {
  /* play-square-01 (Untitled-UI), scaled to the 16px tab-icon grid — used
     by opened video tabs. */
  return (
    <svg width="16" height="16" viewBox="0 0 20 20" fill="none" aria-hidden>
      <path d="M7.91667 7.47111C7.91667 7.07337 7.91667 6.8745 7.99978 6.76348C8.07222 6.66673 8.18309 6.6062 8.30365 6.59759C8.44199 6.58771 8.60927 6.69524 8.94384 6.91032L12.8777 9.43921C13.168 9.62585 13.3131 9.71917 13.3633 9.83783C13.4071 9.9415 13.4071 10.0585 13.3633 10.1622C13.3131 10.2808 13.168 10.3742 12.8777 10.5608L8.94384 13.0897C8.60927 13.3048 8.44199 13.4123 8.30365 13.4024C8.18309 13.3938 8.07222 13.3333 7.99978 13.2365C7.91667 13.1255 7.91667 12.9266 7.91667 12.5289V7.47111Z" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
      <path d="M2.5 6.5C2.5 5.09987 2.5 4.3998 2.77248 3.86502C3.01217 3.39462 3.39462 3.01217 3.86502 2.77248C4.3998 2.5 5.09987 2.5 6.5 2.5H13.5C14.9001 2.5 15.6002 2.5 16.135 2.77248C16.6054 3.01217 16.9878 3.39462 17.2275 3.86502C17.5 4.3998 17.5 5.09987 17.5 6.5V13.5C17.5 14.9001 17.5 15.6002 17.2275 16.135C16.9878 16.6054 16.6054 16.9878 16.135 17.2275C15.6002 17.5 14.9001 17.5 13.5 17.5H6.5C5.09987 17.5 4.3998 17.5 3.86502 17.2275C3.39462 16.9878 3.01217 16.6054 2.77248 16.135C2.5 15.6002 2.5 14.9001 2.5 13.5V6.5Z" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconFileAudio() {
  /* music-note-01 (Untitled-UI), scaled to the 16px tab-icon grid — used
     by opened audio tabs. */
  return (
    <svg width="16" height="16" viewBox="0 0 20 20" fill="none" aria-hidden>
      <path d="M7.5 15V5.29622C7.5 4.89494 7.5 4.6943 7.573 4.53157C7.63735 4.38812 7.74097 4.2658 7.87189 4.17875C8.0204 4.07998 8.21831 4.047 8.61413 3.98103L15.9475 2.75881C16.4816 2.66978 16.7487 2.62527 16.9568 2.70258C17.1395 2.77042 17.2926 2.90012 17.3895 3.06913C17.5 3.26173 17.5 3.53249 17.5 4.074V13.3334M7.5 15C7.5 16.3808 6.38071 17.5 5 17.5C3.61929 17.5 2.5 16.3808 2.5 15C2.5 13.6193 3.61929 12.5 5 12.5C6.38071 12.5 7.5 13.6193 7.5 15ZM17.5 13.3334C17.5 14.7141 16.3807 15.8334 15 15.8334C13.6193 15.8334 12.5 14.7141 12.5 13.3334C12.5 11.9527 13.6193 10.8334 15 10.8334C16.3807 10.8334 17.5 11.9527 17.5 13.3334Z" stroke="currentColor" strokeWidth="1.4" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function renderTabIcon(icon: RightPanelTab['icon']) {
  switch (icon) {
    case 'monitor':      return <IconMonitor />;
    case 'folder':       return <IconFolder />;
    case 'file':         return <IconFileTab />;
    case 'file-pdf':     return <IconFilePdf />;
    case 'file-image':   return <IconFileImage />;
    case 'file-video':   return <IconFileVideo />;
    case 'file-audio':   return <IconFileAudio />;
    case 'palette':      return <IconPalette />;
    case 'code':         return <IconCode />;
    case 'search':       return <IconSearch />;
    case 'connectors':   return <IconConnectors />;
    case 'abilities':    return <IconAbilities />;
    case 'receptionist': return <IconReceptionist />;
    case 'bug':          return <IconBug />;
    case 'support':      return <IconSupport />;
    case 'settings':     return <IconSettings />;
    case 'asterisk':     return <IconAsterisk />;
    case 'stars':        return <IconStarsTab />;
    case 'clapperboard': return <IconClapperboard />;
    case 'git-branch':   return <IconGitBranchTab />;
    case 'none':         return null;
  }
}

interface TabPillProps {
  tab: RightPanelTab;
  active: boolean;
  iconOnly: boolean;
  /** Computed pill width — varies between MIN_TAB_WIDTH and MAX_TAB_WIDTH
   *  as tabs are added (Chrome-style auto-shrink). Ignored when
   *  iconOnly is true (the pill collapses to a 30×30 square). */
  width: number;
  onClick: () => void;
  onClose?: () => void;
  draggable?: boolean;
  dragging?: boolean;
  onDragStartPill?: () => void;
  onDragEnterPill?: () => void;
  onDragEndPill?: () => void;
}

function IconLock() {
  /* lock-01 (Untitled-UI), trimmed to the 12px close-slot so a disabled pill
     reads at a glance without changing the pill's geometry. */
  return (
    <svg width="12" height="12" viewBox="0 0 16 16" fill="none" aria-hidden>
      <path d="M11.333 7.333V5.333a3.333 3.333 0 10-6.666 0v2M4.4 14.667h7.2c.746 0 1.12 0 1.405-.146.25-.128.454-.331.582-.582.146-.285.146-.659.146-1.405V9.4c0-.746 0-1.12-.146-1.405a1.333 1.333 0 00-.582-.582c-.285-.146-.659-.146-1.405-.146H4.4c-.746 0-1.12 0-1.405.146-.25.128-.454.331-.582.582-.146.285-.146.659-.146 1.405v3.134c0 .746 0 1.12.146 1.405.128.25.331.454.582.582.285.146.659.146 1.405.146z" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function TabPill({ tab, active, iconOnly, width, onClick, onClose, draggable, dragging, onDragStartPill, onDragEnterPill, onDragEndPill }: TabPillProps) {
  const { t } = useT();
  const showLabel = !iconOnly;
  const hasIcon = tab.icon !== 'none';
  /* A withheld pill stays in the bar, greyed and inert. Removing it was the
     old behaviour and it lied by omission — the bar just looked shorter.
     Everything that could act on it is switched off here rather than at the
     call site so no future caller can re-arm one of them by accident. */
  const isDisabled = !!tab.disabled;
  /* An opened file, code file or skill is named after the customer's own
     content, and the name rides on the pill three times: the label, its
     title and aria-label, and the close X's aria-label. Masking only hides
     text nodes, so the whole pill is blocked from session replay instead.
     The fixed tabs (Files, Preview, Settings, ...) stay readable. */
  const userNamed = /^(doc|code|skill):/.test(tab.id);
  /* Reveal-on-hover close X for every tab, active included (keeps the bar quiet
     at rest). iconOnly mode collapses pills to 30×30 squares with no room for an
     X, so it's never closable there. The X is always rendered when closable and
     smoothly fades + scales in on hover (opacity/transform, not mount/unmount)
     so it eases in and the label width stays stable — same approach as the
     message-row timestamp. Its own hover highlight lives in .rpt-tab-close. */
  const [hovered, setHovered] = React.useState(false);
  const canClose = !iconOnly && !!onClose && !isDisabled;
  // Bg + text color come from `.rpt-tab--active` / `.rpt-tab--inactive` in
  // globals.css with !important — WP admin's button reset strips inline
  // backgrounds, so colors must live in the stylesheet to survive.
  return (
    <button
      type="button"
      onClick={isDisabled ? undefined : onClick}
      disabled={isDisabled}
      aria-disabled={isDisabled || undefined}
      onMouseEnter={() => setHovered(true)}
      onMouseLeave={() => setHovered(false)}
      onFocus={() => setHovered(true)}
      onBlur={() => setHovered(false)}
      /* The label ellipsizes as tabs crowd the bar ("Se…", "Pr…"), so the
         full name always rides on the pill: hover tooltip + accessible name. */
      title={isDisabled ? t('nav.tabs.disabledTitle', { label: tab.label, reason: tab.disabledReason ?? t('nav.tabs.unavailable') }) : tab.label}
      aria-label={isDisabled ? t('nav.tabs.disabledTitle', { label: tab.label, reason: tab.disabledReason ?? t('nav.tabs.unavailable') }) : tab.label}
      data-styled
      draggable={draggable && !isDisabled}
      onDragStart={draggable ? (e) => { e.dataTransfer.effectAllowed = 'move'; try { e.dataTransfer.setData('text/plain', tab.id); } catch { /* some browsers require data; ignore if blocked */ } onDragStartPill?.(); } : undefined}
      onDragEnter={draggable ? (e) => { e.preventDefault(); onDragEnterPill?.(); } : undefined}
      onDragOver={draggable ? (e) => { e.preventDefault(); e.dataTransfer.dropEffect = 'move'; } : undefined}
      onDrop={draggable ? (e) => { e.preventDefault(); onDragEndPill?.(); } : undefined}
      onDragEnd={draggable ? () => onDragEndPill?.() : undefined}
      /* Always the inactive skin when disabled — the active fill reads as
         "you are here", which a pill you cannot reach never is. */
      className={`rpt-tab ${active && !isDisabled ? 'rpt-tab--active' : 'rpt-tab--inactive'}${userNamed ? ' ph-no-capture' : ''}`}
      style={{
        display: 'flex',
        alignItems: 'center',
        justifyContent: iconOnly ? 'center' : 'flex-start',
        gap: hasIcon ? 6 : 0,
        height: 30,
        padding: iconOnly ? 0 : '0 8px',
        // Figma 5291:25432 — pills cap at 143×30; below that they
        // auto-shrink Chrome-style (label truncates with ellipsis) as
        // more tabs land in the bar. Icon-only mode (very narrow bar)
        // collapses them to 30×30 square hit-targets.
        width: iconOnly ? 30 : width,
        borderRadius: 4,
        fontFamily: 'var(--font-geist)',
        fontWeight: 500,
        fontSize: 13,
        lineHeight: '16px',
        cursor: isDisabled ? 'not-allowed' : dragging ? 'grabbing' : 'pointer',
        opacity: isDisabled ? 0.45 : dragging ? 0.4 : 1,
        // Fixed 143px-wide pills per Figma 5291:25432; never stretch or
        // shrink. If the bar runs out of width (many tabs), the parent
        // container scrolls horizontally (overflowX: auto on rpt-tabs-scroll).
        flex: '0 0 auto',
        minWidth: 0,
        // Figma 5291:25432 — all pills share the same geometry. Active vs
        // inactive is purely a color shift (handled by rpt-tab--* classes).
        boxSizing: 'border-box',
        /* Chrome-style width animation: when tabs are added, the existing
           pills smoothly shrink to make room (and grow back on close).
           Padding/gap transition along so the icon→label spacing eases
           too, otherwise the label snaps as the pill resizes. */
        transition:
          'width 180ms cubic-bezier(0.4, 0.0, 0.2, 1), ' +
          'padding 180ms cubic-bezier(0.4, 0.0, 0.2, 1), ' +
          'gap 180ms cubic-bezier(0.4, 0.0, 0.2, 1), ' +
          'background-color 120ms, color 120ms',
      }}
    >
      {renderTabIcon(tab.icon)}
      {showLabel && (
        <span
          style={{
            flex: 1,
            textAlign: 'start',
            whiteSpace: 'nowrap',
            overflow: 'hidden',
            textOverflow: 'ellipsis',
            minWidth: 0,
          }}
        >
          {tab.label}
        </span>
      )}
      {/* Takes the close X's slot, so a disabled pill is the same width as
          every other one and the bar doesn't reflow when a switch flips. */}
      {isDisabled && !iconOnly && (
        <span
          aria-hidden
          style={{
            display: 'inline-flex',
            alignItems: 'center',
            justifyContent: 'center',
            width: 16,
            height: 16,
            marginInlineStart: 2,
            marginInlineEnd: -2,
            color: '#797979',
            flexShrink: 0,
          }}
        >
          <IconLock />
        </span>
      )}
      {canClose && (
        <span
          role="button"
          aria-label={t('nav.tabs.close', { label: tab.label })}
          className="rpt-tab-close"
          onClick={(e) => {
            e.stopPropagation();
            onClose?.();
          }}
          style={{
            display: 'inline-flex',
            alignItems: 'center',
            justifyContent: 'center',
            width: 16,
            height: 16,
            marginInlineStart: 2,
            marginInlineEnd: -2,
            borderRadius: 3,
            color: '#797979',
            cursor: 'pointer',
            flexShrink: 0,
            // Smooth reveal: fade + slight scale in on hover, no layout jump.
            opacity: hovered ? 1 : 0,
            transform: hovered ? 'scale(1)' : 'scale(0.8)',
            pointerEvents: hovered ? 'auto' : 'none',
            transition: 'opacity 130ms ease, transform 130ms ease',
          }}
        >
          <IconClose />
        </span>
      )}
    </button>
  );
}

/* Figma 5291:25432 — pills cap at 143px. Below that the bar shrinks
   Chrome-style with the label ellipsing. Once equal-share drops below
   `MIN_TAB_WIDTH_LABELED`, every tab locks at that minimum and the
   row begins horizontal-scrolling instead of falling to icon-only
   squares — labels stay visible at every panel width, the user can
   swipe / scroll to reach offscreen pills. */
const MAX_TAB_WIDTH = 143;
const MIN_TAB_WIDTH_LABELED = 70;
const TAB_GAP = 4;
const ADD_BUTTON_WIDTH = 28;

export function RightPanelTabsBar({ tabs, activeId, onTabClick, credits, onTabClose, onAddTab, allowNewTabClose, onReorder }: Props) {
  const { t } = useT();
  // ── Drag-to-reorder ──
  // While dragging, `order` holds a live preview of the tab id order so the
  // pills shift to make room; on drop we commit it via onReorder.
  const [dragId, setDragId] = React.useState<string | null>(null);
  const [order, setOrder] = React.useState<string[] | null>(null);
  const baseIds = React.useMemo(() => tabs.map((t) => t.id), [tabs]);
  const displayTabs = React.useMemo(() => {
    if (!order) return tabs;
    const byId = new Map(tabs.map((t) => [t.id, t] as const));
    const mapped = order.map((id) => byId.get(id)).filter((t): t is RightPanelTab => !!t);
    return mapped.length === tabs.length ? mapped : tabs;
  }, [order, tabs]);
  const beginDrag = (id: string) => { setDragId(id); setOrder(baseIds.slice()); };
  const dragOverPill = (overId: string) => {
    setOrder((prev) => {
      const cur = prev ?? baseIds.slice();
      if (!dragId || overId === dragId) return cur;
      const from = cur.indexOf(dragId);
      const to = cur.indexOf(overId);
      if (from < 0 || to < 0 || from === to) return cur;
      const next = cur.slice();
      const [moved] = next.splice(from, 1);
      next.splice(to, 0, moved);
      return next;
    });
  };
  const endDrag = () => {
    if (order && dragId && onReorder && order.join(',') !== baseIds.join(',')) onReorder(order);
    setDragId(null);
    setOrder(null);
  };

  const [barRef, barWidth] = useContainerWidth<HTMLDivElement>();
  const [scrollRef, scrollWidth] = useContainerWidth<HTMLDivElement>();
  const bp = bpFor(barWidth);
  // The collapse toggle belongs to the panel chrome, not the credits readout —
  // it must stay reachable even before the WS `credits_info` event hydrates the
  // balance. So gate the toggle on width alone, and the credits number on width
  // AND availability. (Previously both lived behind one flag, so an un-hydrated
  // balance made the whole collapse control vanish.)
  const showToggle = bp !== 'xs' && bp !== 'sm';
  const showCredits = showToggle && credits !== undefined;

  /* Chrome-like auto-shrink. Each pill takes an equal share of the
     scroll container's width, capped at MAX_TAB_WIDTH and floored at
     MIN_TAB_WIDTH_LABELED. When equal-share would drop below the
     floor, pills lock at the floor and the row horizontal-scrolls so
     all tabs are still reachable — labels never disappear. The old
     iconOnly fallback is kept only for the extreme `xs` breakpoint
     where even one labeled pill wouldn't fit. */
  const { tabWidth, iconOnly } = React.useMemo(() => {
    if (bp === 'xs') return { tabWidth: 30, iconOnly: true };
    const count = tabs.length;
    if (count === 0 || scrollWidth === null) {
      return { tabWidth: MAX_TAB_WIDTH, iconOnly: false };
    }
    // The "+" lives outside the scroll strip now, so the strip's own width is all tabs.
    const reservedForAdd = 0;
    const reservedForGaps = Math.max(0, count - 1) * TAB_GAP;
    const available = Math.max(0, scrollWidth - reservedForAdd - reservedForGaps);
    const share = Math.floor(available / count);
    // Below the labeled floor: stay labeled at the floor width and let
    // the scroll container handle overflow. Never fall to iconOnly.
    if (share < MIN_TAB_WIDTH_LABELED) {
      return { tabWidth: MIN_TAB_WIDTH_LABELED, iconOnly: false };
    }
    return { tabWidth: Math.min(MAX_TAB_WIDTH, share), iconOnly: false };
  }, [bp, tabs.length, scrollWidth, onAddTab]);

  /* With many tabs the strip scrolls: keep the active tab in view so it
     can't end up hidden off-screen / behind the credits chip. */
  React.useEffect(() => {
    const el = scrollRef.current?.querySelector<HTMLElement>('.rpt-tab--active');
    el?.scrollIntoView?.({ block: 'nearest', inline: 'nearest' });
  }, [activeId, tabs.length]);

  return (
    <div
      ref={barRef}
      className="shrink-0"
      style={{
        height: 50,
        backgroundColor: PANEL_BG,
        borderBottom: `1px solid ${DIVIDER}`,
        // borderLeft moved up to RightPanel's outer wrapper so it runs
        // continuously below this bar (was breaking once the body started).
        display: 'flex',
        alignItems: 'center',
        paddingInlineStart: iconOnly ? 8 : 12,
        // Figma 5268:24481 — the credits+toggle group (6686:3702) sits 12px
        // from the panel's right edge (group right x=1908 in a panel ending at
        // 1920), symmetric with the 12px left padding. The visible chip is the
        // floating one in App.tsx; this matching padding keeps the hidden
        // spacer below it pixel-aligned so tabs reserve the right width.
        paddingInlineEnd: iconOnly ? 8 : 12,
        gap: 0,
      }}
    >
      {/* "+" button BEFORE the tabs (left edge), OUTSIDE the scrolling strip so it can never be overlapped or scrolled away however many tabs are open. Stays transparent (no inactive-pill
          bg) per design feedback — it's a chrome action, not a tab.
          Always rendered when `onAddTab` is provided so the user can
          spawn a new tab from any state, including when only one tab
          (e.g. the launcher) is open. */}
      {onAddTab && (
        <button
          type="button"
          data-styled
          onClick={onAddTab}
          aria-label={t('nav.tabs.add')}
          title={t('nav.tabs.add')}
          className="rpt-add-btn"
          style={{
            display: 'inline-flex',
            alignItems: 'center',
            justifyContent: 'center',
            width: 28,
            height: 28,
            borderRadius: 4,
            marginInlineEnd: TAB_GAP,
            background: PANEL_BG,
            border: 'none',
            padding: 0,
            color: INACTIVE_TEXT,
            cursor: 'pointer',
            flexShrink: 0,
            transition: 'background-color 120ms, color 120ms',
          }}
        >
          <IconPlus />
        </button>
      )}

      <div
        ref={scrollRef}
        className="rpt-tabs-scroll"
        style={{
          display: 'flex',
          alignItems: 'center',
          gap: TAB_GAP,
          flex: 1,
          minWidth: 0,
          /* Auto-shrink keeps every pill visible; horizontal scroll only
             kicks in if a future change pushes content past the bar
             (defensive — under the current sizing math this should
             never happen). */
          overflowX: 'auto',
          overflowY: 'hidden',
          scrollbarWidth: 'none',
        }}
      >
        {displayTabs.map((tab) => {
          const isActive = tab.id === activeId;
          return (
            <TabPill
              key={tab.id}
              tab={tab}
              active={isActive}
              iconOnly={iconOnly}
              width={tabWidth}
              onClick={() => onTabClick(tab.id)}
              onClose={onTabClose && (!tab.id.startsWith('new-tab') || allowNewTabClose) ? () => onTabClose(tab.id) : undefined}
              draggable={!!onReorder && !iconOnly && tabs.length > 1}
              dragging={dragId === tab.id}
              onDragStartPill={() => beginDrag(tab.id)}
              onDragEnterPill={() => dragOverPill(tab.id)}
              onDragEndPill={endDrag}
            />
          );
        })}

      </div>

      {/* Credits + toggle SPACER. The visible, interactive copy is the single
          always-mounted chip in App.tsx, which floats pixel-exactly over this
          slot. We keep the markup here only to RESERVE the identical width so
          the tabs don't slide under the floating chip — hence visibility:hidden
          + aria-hidden (no double-render, nothing focusable). Rendering one
          persistent chip instead of swapping this bar copy in/out on
          collapse/expand is what removes the credit blink. */}
      {showToggle && (
        <div
          aria-hidden
          style={{
            display: 'flex',
            alignItems: 'center',
            gap: 12,
            color: INACTIVE_TEXT,
            flexShrink: 0,
            paddingInlineStart: 12,
            visibility: 'hidden',
          }}
        >
          {showCredits && (
            <div style={{ display: 'flex', alignItems: 'center', gap: 6 }}>
              <IconStars />
              <span
                style={{
                  fontFamily: 'var(--font-geist)',
                  fontWeight: 500,
                  fontSize: 13,
                  lineHeight: '16px',
                }}
              >
                {credits}
              </span>
            </div>
          )}
          {/* The floating chip also holds the theme toggle (32px) — reserve it
              too, or the credits readout slides over the last tab and "+". */}
          <span style={{ width: 32, height: 32, flexShrink: 0 }} />
          {/* Toggle kept for width reservation only — hidden + non-interactive. */}
          <PanelToggleButton />
        </div>
      )}
    </div>
  );
}
