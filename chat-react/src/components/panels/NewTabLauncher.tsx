import * as React from 'react';
import { useMemberPermissions } from '../../hooks/useMemberPermissions';
import { useLayout, type RightPanelView } from '../../context/LayoutContext';
import { useChat } from '../../context/ChatContext';
import { useSiteMedia } from '../../hooks/useSiteMedia';
import { mediaFocusBus } from '../../services/mediaFocusBus';
import { skillFocusBus } from '../../services/skillFocusBus';
import { connectorFocusBus } from '../../services/connectorFocusBus';
import { useSkills } from '../../hooks/useSkills';
import { getCachedComposioCatalog, getCachedComposioConnections } from '../../services/composioApi';
import { ticketsApi } from '../../services/api';
import { isHandoffLocked } from '../../utils/handoff';
import {
  hiddenPanelKeys,
  isPanelAvailable,
  withheldPanelsAreHidden,
  handoffDisabledLabel,
} from '../../constants/panelCapabilities';
import { usePanelPreview } from '../../hooks/usePanelPreview';
import { ConnectorRow, ComposioToolkitIconStatic } from '../SettingsPanel';
import {
  FileRow,
  categorizeSiteMedia,
  formatFileSize,
  guessMimeFromName,
  type FileItem,
} from './MediaGalleryPanel';
import { SkillCard, toSkill } from './SkillsCatalogPanel';
import { canSeeReferrals } from '../../constants/referral';
import { useT } from '../../i18n/react';
import {
  MessageSquare,
  ListChecks,
  SlidersHorizontal,
} from 'lucide-react';

/**
 * Right-panel "New tab" launcher — Figma 5364:26822 (pixel-perfect).
 *
 * Layout (verbatim from Figma at the 960-wide right panel):
 *  - Body padding: 40 L / 40 R / 40 top / 24 bottom
 *  - Search input: 879×32, bg var(--border-composer) (B6-DM), radius 6
 *      • search-md icon at left, 9px inset, 14×14
 *      • 6px gap to the input/placeholder (Geist Medium 13/16 #797979)
 *  - 20px gap from search bar bottom to first row band
 *  - Row band: 78px tall total. The icon tile is 50×50, leaving 14px clear
 *    above and below for vertical rhythm.
 *      • 50×50 icon box on the left, radius 6, bg var(--bg-elevated), 1px var(--border-composer)
 *        stroke; 20×20 icon centered (color = category tint)
 *      • 10px L padding before the icon box (icon lands at panel-x 50)
 *      • 12px gap to text stack
 *      • Title (Geist Medium 15/20 var(--text-muted)) on top
 *      • Description (Geist Medium 13/16 #797979) directly below
 *      • Stack vertically centered inside the 50px icon-tile height
 *  - Hover/focus: full-row band fills with B5-DM var(--surface-composer) at radius 10
 *    (matches Figma node 5364:26849 — the row 1 hover rectangle).
 *  - Dividers: 1px B5-DM var(--surface-composer) between every pair of consecutive rows
 *    (8 dividers across 9 rows). Hidden adjacent to the hovered row so
 *    the hover bg reads as one clean rectangle.
 */

const FONT_GEIST = 'Geist, Inter Tight, ui-sans-serif, system-ui';

const BODY_PAD_X = 40;
const BODY_PAD_TOP = 40;
const SEARCH_TO_FIRST_ROW = 20;
/* Row geometry per Figma 5364:26822 — the row band is 78px tall: 14px
 * gap above + 50px icon tile + 14px gap below. The hover bg fills the
 * full 78px band (NOT an inner card) so it visually replaces the
 * dividers above and below it on hover — matches the Figma hover
 * rectangle (5364:26849, 79×B5-DM, radius 10). */
const ROW_HEIGHT = 78;
const ROW_ICON_TILE = 50;
const ROW_PAD_X = 10;

const COLOR = {
  searchBg: 'var(--surface-hover)',
  searchIcon: '#797979',
  searchText: 'var(--text-body)',
  /* Divider between rows — 1px stroke B5-DM var(--surface-composer) per Figma (Line
     27/28/.../33 strokeWeight 1, strokes B5-DM in node 5364:26822). */
  separator: 'var(--border-composer)',
  iconBoxStroke: 'var(--border-composer)',
  title: 'var(--text-muted)',
  description: '#797979',
} as const;

type Category = {
  key: string;
  title: string;
  description: string;
  /** i18n keys for the visible title / description. The English `title` /
   *  `description` above stay for the launcher search, which matches both. */
  titleKey: string;
  descriptionKey: string;
  /** Icon stroke color — the colored tint that distinguishes the category.
   *  Box bg is a uniform dark surface; only the icon glyph is colored. */
  tint: string;
  view: RightPanelView;
  /** Optional id of the fixed tab this category maps to. When the launcher
   *  knows the bar already has this tab open, it hides the row — clicking
   *  the existing tab is the obvious path instead. */
  tabId?: string;
  icon: React.ReactNode;
};

/* ── Icons (verbatim Figma path data, 20×20 viewBox scaled to 22).
   stroke="currentColor" so the parent .iconBox color drives the stroke. */

function IconFolder() {
  return (
    <svg width="20" height="20" viewBox="0 0 20 20" fill="none" aria-hidden>
      <path d="M10.6663 6.10497L9.92265 4.59003C9.70861 4.15403 9.60158 3.93602 9.44192 3.77674C9.30073 3.63589 9.13056 3.52877 8.94372 3.46314C8.73245 3.38892 8.49315 3.38892 8.01454 3.38892H5.46634C4.7196 3.38892 4.34624 3.38892 4.06102 3.53693C3.81014 3.66713 3.60616 3.87488 3.47833 4.13041C3.33301 4.42091 3.33301 4.80119 3.33301 5.56176V6.10497M3.33301 6.10497H13.4663C14.5864 6.10497 15.1465 6.10497 15.5743 6.32699C15.9506 6.52229 16.2566 6.83391 16.4484 7.21721C16.6663 7.65295 16.6663 8.22338 16.6663 9.36423V12.3519C16.6663 13.4927 16.6663 14.0632 16.4484 14.4989C16.2566 14.8822 15.9506 15.1938 15.5743 15.3891C15.1465 15.6111 14.5864 15.6111 13.4663 15.6111H6.53301C5.4129 15.6111 4.85285 15.6111 4.42503 15.3891C4.0487 15.1938 3.74274 14.8822 3.55099 14.4989C3.33301 14.0632 3.33301 13.4927 3.33301 12.3519V6.10497Z" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

/* Untitled-UI palette (same 20 viewBox, stroke weight as its neighbours). */
function IconPalette() {
  return (
    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" aria-hidden>
      <path d="M2 12C2 17.5228 6.47715 22 12 22C13.6569 22 15 20.6569 15 19V18.5C15 18.0356 15 17.8034 15.0257 17.6084C15.2029 16.2622 16.2622 15.2029 17.6084 15.0257C17.8034 15 18.0356 15 18.5 15H19C20.6569 15 22 13.6569 22 12C22 6.47715 17.5228 2 12 2C6.47715 2 2 6.47715 2 12Z" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round" />
      <path d="M7 13C7.55228 13 8 12.5523 8 12C8 11.4477 7.55228 11 7 11C6.44772 11 6 11.4477 6 12C6 12.5523 6.44772 13 7 13Z" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round" />
      <path d="M16 9C16.5523 9 17 8.55228 17 8C17 7.44772 16.5523 7 16 7C15.4477 7 15 7.44772 15 8C15 8.55228 15.4477 9 16 9Z" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round" />
      <path d="M10 8C10.5523 8 11 7.55228 11 7C11 6.44772 10.5523 6 10 6C9.44772 6 9 6.44772 9 7C9 7.55228 9.44772 8 10 8Z" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconStars() {
  return (
    <svg width="20" height="20" viewBox="0 0 20 20" fill="none" aria-hidden>
      <path d="M5.41699 10.8334L6.07071 12.1408C6.29195 12.5833 6.40257 12.8045 6.55035 12.9962C6.68148 13.1663 6.834 13.3189 7.00412 13.45C7.19584 13.5978 7.41708 13.7084 7.85956 13.9296L9.16699 14.5834L7.85956 15.2371C7.41708 15.4583 7.19584 15.5689 7.00412 15.7167C6.834 15.8478 6.68148 16.0004 6.55035 16.1705C6.40257 16.3622 6.29195 16.5834 6.07071 17.0259L5.41699 18.3334L4.76328 17.0259C4.54204 16.5834 4.43141 16.3622 4.28363 16.1705C4.1525 16.0004 3.99999 15.8478 3.82986 15.7167C3.63815 15.5689 3.4169 15.4583 2.97442 15.2371L1.66699 14.5834L2.97442 13.9296C3.4169 13.7084 3.63815 13.5978 3.82986 13.45C3.99999 13.3189 4.1525 13.1663 4.28363 12.9962C4.43141 12.8045 4.54204 12.5833 4.76328 12.1408L5.41699 10.8334Z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
      <path d="M12.5003 1.66669L13.4825 4.22037C13.7175 4.83139 13.835 5.13691 14.0178 5.39389C14.1797 5.62165 14.3787 5.82064 14.6065 5.98259C14.8634 6.16532 15.1689 6.28282 15.78 6.51783L18.3337 7.50002L15.78 8.4822C15.169 8.71721 14.8634 8.83472 14.6065 9.01745C14.3787 9.1794 14.1797 9.37839 14.0178 9.60615C13.835 9.86313 13.7175 10.1686 13.4825 10.7797L12.5003 13.3334L11.5181 10.7797C11.2831 10.1686 11.1656 9.86313 10.9829 9.60615C10.8209 9.37839 10.622 9.1794 10.3942 9.01745C10.1372 8.83472 9.8317 8.71721 9.22067 8.4822L6.66699 7.50002L9.22067 6.51783C9.8317 6.28282 10.1372 6.16532 10.3942 5.98259C10.622 5.82064 10.8209 5.62165 10.9829 5.39389C11.1656 5.13691 11.2831 4.83139 11.5181 4.22037L12.5003 1.66669Z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconReceptionist() {
  return (
    <svg width="20" height="20" viewBox="0 0 20 20" fill="none" aria-hidden>
      <path d="M3.333 11.667V10a6.667 6.667 0 0 1 13.334 0v1.667M16.667 11.667v1.666A1.667 1.667 0 0 1 15 15h-.833v-4.167H15a1.667 1.667 0 0 1 1.667 1.667zM3.333 11.667v1.666A1.667 1.667 0 0 0 5 15h.833v-4.167H5a1.667 1.667 0 0 0-1.667 1.667zM15 15c0 1.381-2.239 2.5-5 2.5" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconAbilities() {
  return (
    <svg width="20" height="20" viewBox="0 0 20 20" fill="none" aria-hidden>
      <path d="M10.833 1.667L3.333 11.667h6.667l-.833 6.666 7.5-10H10l.833-6.666z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconConnectors() {
  return (
    <svg width="20" height="20" viewBox="0 0 20 20" fill="none" aria-hidden>
      <path d="M8.33349 16.8861C5.76024 16.2655 3.73475 14.2399 3.11417 11.6666M16.8866 11.6667C16.266 14.2399 14.2405 16.2654 11.6673 16.8861M11.6672 3.11383C14.2405 3.73443 16.266 5.75996 16.8866 8.33326M3.11434 8.33335C3.73493 5.76001 5.76049 3.73444 8.33383 3.11383M3.00033 11.6667H3.66699C4.1337 11.6667 4.36706 11.6667 4.54532 11.5759C4.70212 11.496 4.8296 11.3685 4.9095 11.2117C5.00033 11.0334 5.00033 10.8001 5.00033 10.3334V9.66669C5.00033 9.19998 5.00033 8.96662 4.9095 8.78836C4.8296 8.63156 4.70212 8.50408 4.54532 8.42418C4.36706 8.33335 4.1337 8.33335 3.66699 8.33335H3.00033C2.53362 8.33335 2.30026 8.33335 2.122 8.42418C1.9652 8.50408 1.83771 8.63156 1.75782 8.78836C1.66699 8.96662 1.66699 9.19998 1.66699 9.66669V10.3334C1.66699 10.8001 1.66699 11.0334 1.75782 11.2117C1.83771 11.3685 1.9652 11.496 2.122 11.5759C2.30026 11.6667 2.53361 11.6667 3.00033 11.6667ZM16.3337 11.6667H17.0003C17.467 11.6667 17.7004 11.6667 17.8786 11.5759C18.0355 11.496 18.1629 11.3685 18.2428 11.2117C18.3337 11.0334 18.3337 10.8001 18.3337 10.3334V9.66669C18.3337 9.19998 18.3337 8.96662 18.2428 8.78836C18.1629 8.63156 18.0355 8.50408 17.8786 8.42418C17.7004 8.33335 17.467 8.33335 17.0003 8.33335H16.3337C15.8669 8.33335 15.6336 8.33335 15.4553 8.42418C15.2985 8.50408 15.171 8.63156 15.0912 8.78836C15.0003 8.96662 15.0003 9.19998 15.0003 9.66669V10.3334C15.0003 10.8001 15.0003 11.0334 15.0912 11.2117C15.171 11.3685 15.2985 11.496 15.4553 11.5759C15.6336 11.6667 15.8669 11.6667 16.3337 11.6667ZM9.66699 5.00002H10.3337C10.8004 5.00002 11.0337 5.00002 11.212 4.90919C11.3688 4.8293 11.4963 4.70181 11.5762 4.54501C11.667 4.36675 11.667 4.1334 11.667 3.66669V3.00002C11.667 2.53331 11.667 2.29995 11.5762 2.12169C11.4963 1.96489 11.3688 1.83741 11.212 1.75751C11.0337 1.66669 10.8004 1.66669 10.3337 1.66669H9.66699C9.20028 1.66669 8.96693 1.66669 8.78867 1.75751C8.63186 1.83741 8.50438 1.96489 8.42449 2.12169C8.33366 2.29995 8.33366 2.53331 8.33366 3.00002V3.66669C8.33366 4.1334 8.33366 4.36675 8.42449 4.54501C8.50438 4.70181 8.63186 4.8293 8.78867 4.90919C8.96693 5.00002 9.20028 5.00002 9.66699 5.00002ZM9.66699 18.3334H10.3337C10.8004 18.3334 11.0337 18.3334 11.212 18.2425C11.3688 18.1626 11.4963 18.0351 11.5762 17.8783C11.667 17.7001 11.667 17.4667 11.667 17V16.3334C11.667 15.8666 11.667 15.6333 11.5762 15.455C11.4963 15.2982 11.3688 15.1707 11.212 15.0908C11.0337 15 10.8004 15 10.3337 15H9.66699C9.20028 15 8.96693 15 8.78867 15.0908C8.63186 15.1707 8.50438 15.2982 8.42449 15.455C8.33366 15.6333 8.33366 15.8666 8.33366 16.3334V17C8.33366 17.4667 8.33366 17.7001 8.42449 17.8783C8.50438 18.0351 8.63186 18.1626 8.78867 18.2425C8.96693 18.3334 9.20028 18.3334 9.66699 18.3334Z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconSettings() {
  return (
    <svg width="20" height="20" viewBox="0 0 20 20" fill="none" aria-hidden>
      <path d="M7.82888 16.1426L8.31591 17.238C8.4607 17.564 8.69698 17.8411 8.9961 18.0355C9.29522 18.2299 9.64434 18.3334 10.0011 18.3334C10.3579 18.3334 10.707 18.2299 11.0061 18.0355C11.3052 17.8411 11.5415 17.564 11.6863 17.238L12.1733 16.1426C12.3467 15.7539 12.6383 15.4299 13.0067 15.2167C13.3773 15.0029 13.8061 14.9118 14.2317 14.9565L15.4233 15.0834C15.778 15.1209 16.136 15.0547 16.4539 14.8928C16.7717 14.7309 17.0358 14.4803 17.2141 14.1713C17.3925 13.8625 17.4776 13.5086 17.4588 13.1524C17.4401 12.7963 17.3184 12.4532 17.1085 12.1648L16.403 11.1954C16.1517 10.8476 16.0175 10.429 16.0196 10C16.0195 9.57218 16.155 9.15531 16.4067 8.80928L17.1122 7.83983C17.3221 7.55148 17.4438 7.20841 17.4625 6.85225C17.4813 6.49608 17.3962 6.14214 17.2178 5.83335C17.0395 5.52438 16.7754 5.27376 16.4576 5.11188C16.1397 4.94999 15.7817 4.8838 15.427 4.92132L14.2354 5.04817C13.8098 5.09286 13.381 5.00179 13.0104 4.78798C12.6413 4.57356 12.3496 4.24782 12.177 3.85743L11.6863 2.76206C11.5415 2.436 11.3052 2.15895 11.0061 1.96452C10.707 1.77009 10.3579 1.66663 10.0011 1.66669C9.64434 1.66663 9.29522 1.77009 8.9961 1.96452C8.69698 2.15895 8.4607 2.436 8.31591 2.76206L7.82888 3.85743C7.65632 4.24782 7.3646 4.57356 6.99554 4.78798C6.62489 5.00179 6.1961 5.09286 5.77054 5.04817L4.57517 4.92132C4.22045 4.8838 3.86246 4.94999 3.5446 5.11188C3.22675 5.27376 2.96269 5.52438 2.78443 5.83335C2.60595 6.14214 2.52092 6.49608 2.53965 6.85225C2.55839 7.20841 2.68009 7.55148 2.88999 7.83983L3.59554 8.80928C3.84716 9.15531 3.98266 9.57218 3.98258 10C3.98266 10.4279 3.84716 10.8447 3.59554 11.1908L2.88999 12.1602C2.68009 12.4486 2.55839 12.7916 2.53965 13.1478C2.52092 13.504 2.60595 13.8579 2.78443 14.1667C2.96286 14.4755 3.22696 14.726 3.54476 14.8878C3.86257 15.0497 4.22047 15.116 4.57517 15.0787L5.76684 14.9519C6.1924 14.9072 6.62119 14.9983 6.99184 15.2121C7.36228 15.4259 7.65535 15.7517 7.82888 16.1426Z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
      <path d="M9.99961 12.5C11.3803 12.5 12.4996 11.3807 12.4996 10C12.4996 8.61931 11.3803 7.50002 9.99961 7.50002C8.6189 7.50002 7.49961 8.61931 7.49961 10C7.49961 11.3807 8.6189 12.5 9.99961 12.5Z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconGitBranch() {
  return (
    <svg width="20" height="20" viewBox="0 0 20 20" fill="none" aria-hidden>
      <path d="M3.75 3.75V10.8333C3.75 12.0001 3.75 12.5835 3.97707 13.0291C4.17681 13.4212 4.49552 13.7399 4.88752 13.9396C5.33317 14.1667 5.91656 14.1667 7.08333 14.1667H12.0833M12.0833 14.1667C12.0833 15.3173 13.0161 16.25 14.1667 16.25C15.3173 16.25 16.25 15.3173 16.25 14.1667C16.25 13.0161 15.3173 12.0833 14.1667 12.0833C13.0161 12.0833 12.0833 13.0161 12.0833 14.1667ZM3.75 7.22222L12.0833 7.22222M12.0833 7.22222C12.0833 8.37282 13.0161 9.30556 14.1667 9.30556C15.3173 9.30556 16.25 8.37282 16.25 7.22222C16.25 6.07163 15.3173 5.13889 14.1667 5.13889C13.0161 5.13889 12.0833 6.07163 12.0833 7.22222Z" stroke="currentColor" strokeWidth="1.1" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconSearchSm() {
  /* Figma 5291:25464 search-md — verbatim path data. */
  return (
    <svg width="14" height="14" viewBox="0 0 14 14" fill="none" aria-hidden>
      <path d="M12.25 12.25L9.7125 9.7125M11.0833 6.41667C11.0833 8.994 8.994 11.0833 6.41667 11.0833C3.83934 11.0833 1.75 8.994 1.75 6.41667C1.75 3.83934 3.83934 1.75 6.41667 1.75C8.994 1.75 11.0833 3.83934 11.0833 6.41667Z" stroke={COLOR.searchIcon} strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconMonitor() {
  /* Figma monitor-01 scaled to 22 (20 viewBox). */
  return (
    <svg width="20" height="20" viewBox="0 0 20 20" fill="none" aria-hidden>
      <path d="M6.66626 17.5H13.3329M9.99959 14.1667V17.5M5.66626 14.1667H14.3329C15.7331 14.1667 16.4331 14.1667 16.9679 13.8942C17.4383 13.6545 17.8208 13.272 18.0605 12.8016C18.3329 12.2669 18.3329 11.5668 18.3329 10.1667V6.5C18.3329 5.09987 18.3329 4.3998 18.0605 3.86502C17.8208 3.39462 17.4383 3.01217 16.9679 2.77249C16.4331 2.5 15.7331 2.5 14.3329 2.5H5.66626C4.26613 2.5 3.56607 2.5 3.03129 2.77249C2.56088 3.01217 2.17843 3.39462 1.93874 3.86502C1.66626 4.3998 1.66626 5.09987 1.66626 6.5V10.1667C1.66626 11.5668 1.66626 12.2669 1.93874 12.8016C2.17843 13.272 2.56088 13.6545 3.03129 13.8942C3.56607 14.1667 4.26613 14.1667 5.66626 14.1667Z" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconSupport() {
  /* message-chat-circle (Untitled-UI) — matches the Support tab pill glyph
     (RightPanelTabsBar.IconSupport). 16-viewBox path rendered at 20px. */
  return (
    <svg width="20" height="20" viewBox="0 0 16 16" fill="none" aria-hidden>
      <path d="M14.667 7.667c0 3.682-2.985 6.666-6.667 6.666-.737 0-1.447-.12-2.111-.341l-3.222 1.008 1.018-3.025A6.633 6.633 0 011.333 7.667C1.333 3.985 4.318 1 8 1c3.682 0 6.667 2.985 6.667 6.667z" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
      <circle cx="5.333" cy="7.667" r="0.667" fill="currentColor" />
      <circle cx="8" cy="7.667" r="0.667" fill="currentColor" />
      <circle cx="10.667" cy="7.667" r="0.667" fill="currentColor" />
    </svg>
  );
}

function IconBug() {
  /* bug-02 (Untitled-UI) — matches the Report-a-Bug tab pill glyph
     (RightPanelTabsBar.IconBug). 16-viewBox path rendered at 20px. */
  return (
    <svg width="20" height="20" viewBox="0 0 16 16" fill="none" aria-hidden>
      <path d="M10.667 5.333v-.666a2.667 2.667 0 10-5.334 0v.666M5.333 10v.667a2.667 2.667 0 105.334 0V10M2 8h12M3.333 4l.934.934M11.733 4.934L12.667 4M3.333 12l.934-.934M11.733 11.066L12.667 12M5.333 5.333h5.334v3.334a2.667 2.667 0 11-5.334 0V5.333z" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconPlaybook() {
  /* asterisk-01 — VERBATIM the same path as the Playbook tab glyph
     (IconAsterisk in RightPanelTabsBar, TAB_DEFINITIONS icon 'asterisk'), so
     the icon matches in the launcher and the top-bar tab (#624). The old path
     here was a 4-arm asterisk (no horizontal arm) — a visibly different glyph.
     Same 16-unit viewBox scaled to 20 keeps the geometry identical. */
  return (
    <svg width="20" height="20" viewBox="0 0 16 16" fill="none" aria-hidden>
      <path d="M7.99967 1.33337V14.6667M12.7137 3.286L3.28563 12.7141M14.6663 8.00004H1.33301M12.7137 12.7141L3.28563 3.286" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

/* ── Category rows ──
 * Each row maps to a RightPanelView; rows without a built panel route to
 * 'activity' (the empty placeholder) so the click still feels responsive.
 * `tint` is the icon stroke color — boxes share the same dark bg, only
 * the icon glyph carries the category's tint. Order matches the design
 * mock exactly. */
const CATEGORIES: Category[] = [
  {
    key: 'preview',
    title: 'Preview',
    description: 'This site, rendered live. Inspect any element to see its tokens.',
    titleKey: 'nav.launcher.preview.title',
    descriptionKey: 'nav.launcher.preview.description',
    tint: '#6C8DA8',
    /* 'page-preview' view always routes to PagePreviewPanel (or its
       PreviewPendingPanel fallback when pagePreview is unset) — so
       clicking this row goes straight to the live preview surface, the
       same way Files takes you to the media gallery. */
    view: 'page-preview',
    tabId: 'preview',
    icon: <IconMonitor />,
  },
  {
    key: 'site-tree',
    title: 'Site tree',
    description: 'Pages, sections, components, and globals. The whole site, layer by layer.',
    titleKey: 'nav.launcher.siteTree.title',
    descriptionKey: 'nav.launcher.siteTree.description',
    tint: '#5F8068',
    view: 'site-tree',
    tabId: 'site-tree',
    icon: <IconGitBranch />,
  },
  {
    key: 'files',
    title: 'Files',
    description: 'Every asset on this site: images, audios, videos, PDFs, fonts, downloads.',
    titleKey: 'nav.launcher.files.title',
    descriptionKey: 'nav.launcher.files.description',
    tint: '#AC7E70',
    view: 'media',
    tabId: 'library',
    icon: <IconFolder />,
  },
  {
    key: 'branding-kit',
    title: 'Design System',
    description: "This site's colours, typography and spacing, and the moodboard the agent designed from.",
    titleKey: 'nav.launcher.brandingKit.title',
    descriptionKey: 'nav.launcher.brandingKit.description',
    tint: '#A86C97',
    view: 'design-system',
    tabId: 'branding-kit',
    icon: <IconPalette />,
  },
  {
    key: 'skills',
    title: 'Skills',
    description: "Specialized abilities for this site's agents. GA4, schema, A/B testing.",
    titleKey: 'nav.launcher.skills.title',
    descriptionKey: 'nav.launcher.skills.description',
    tint: '#6C8DA8',
    view: 'skills',
    tabId: 'skills',
    icon: <IconStars />,
  },
  {
    key: 'playbook',
    title: 'Playbook',
    description: "This site's playbook. Brand voice, rules and guidelines the agents follow.",
    titleKey: 'nav.launcher.playbook.title',
    descriptionKey: 'nav.launcher.playbook.description',
    tint: '#7E6CA8',
    view: 'playbook',
    tabId: 'playbook',
    icon: <IconPlaybook />,
  },
  {
    key: 'connectors',
    title: 'Connectors',
    description: 'External services this site talks to. Stripe, Mailchimp, Analytics, custom APIs.',
    titleKey: 'nav.launcher.connectors.title',
    descriptionKey: 'nav.launcher.connectors.description',
    tint: '#7E7C4B',
    view: 'connectors',
    tabId: 'connectors',
    icon: <IconConnectors />,
  },
  {
    key: 'receptionist',
    title: 'Site Agents',
    description: 'An AI on your site that answers visitors from your pages, takes leads and books callbacks.',
    titleKey: 'nav.launcher.receptionist.title',
    descriptionKey: 'nav.launcher.receptionist.description',
    tint: '#6C8DA8',
    view: 'receptionist',
    tabId: 'receptionist',
    icon: <IconReceptionist />,
  },
  {
    key: 'abilities',
    title: 'Abilities',
    description: 'What your plugins let agents do. Elementor, WooCommerce and more, switch by switch.',
    titleKey: 'nav.launcher.abilities.title',
    descriptionKey: 'nav.launcher.abilities.description',
    tint: '#C9A24B',
    view: 'abilities',
    tabId: 'abilities',
    icon: <IconAbilities />,
  },
  {
    key: 'support',
    title: 'Support',
    description: 'Talk to a human. Questions, issues, or account help we’re here.',
    titleKey: 'nav.launcher.support.title',
    descriptionKey: 'nav.launcher.support.description',
    tint: '#6C97A8',
    view: 'support',
    tabId: 'support',
    icon: <IconSupport />,
  },
  {
    key: 'bug',
    title: 'Report a bug',
    description: 'Found something broken? Send us the details and we’ll fix it.',
    titleKey: 'nav.launcher.bug.title',
    descriptionKey: 'nav.launcher.bug.description',
    tint: '#A86C6C',
    view: 'bug',
    tabId: 'bug',
    icon: <IconBug />,
  },
  {
    key: 'settings',
    title: 'Settings',
    description: 'WPOS preferences for this site. AI model, budget, notifications, privacy.',
    titleKey: 'nav.launcher.settings.title',
    descriptionKey: 'nav.launcher.settings.description',
    tint: '#956F7F',
    view: 'settings',
    tabId: 'settings',
    icon: <IconSettings />,
  },
];

/* ── Result leading visual (#163) ──
   Each universal-search result carries a small leading tile that mirrors how
   the same item appears in its native tab — file thumbnails / type icons,
   connector logos, etc. — so results feel related to the rest of the product
   instead of reading as generic text rows. A 30×30 tile matching the
   launcher's icon-box styling (bg var(--bg-elevated), 1px var(--border-composer) stroke, radius 6). */
function ResultTile({ image, children }: { image?: string; children?: React.ReactNode }) {
  return (
    <span
      aria-hidden
      style={{
        // 38×38 / radius 8 / var(--bg-elevated) on var(--border-composer) — matches the Files-tab
        // thumbnail tile (MediaGalleryPanel) so results read as native rows.
        flexShrink: 0,
        width: 38,
        height: 38,
        borderRadius: 8,
        background: image ? `var(--bg-elevated) url("${image}") center / cover no-repeat` : 'var(--bg-elevated)',
        border: '1px solid var(--border-composer)',
        display: 'inline-flex',
        alignItems: 'center',
        justifyContent: 'center',
        color: 'var(--text-muted)',
        overflow: 'hidden',
      }}
    >
      {image ? null : children}
    </span>
  );
}

/* Files — reuse the REAL Files-tab row (#163). FileRow's preview card is
   driven by parent-owned state, so this thin wrapper owns the per-row
   open/close (same shape as MediaGalleryPanel). Actions behave like the Files
   tab: "Use in chat" attaches the file to the chat DIRECTLY (no navigation),
   Download downloads it; only Delete falls back to opening the Files panel. */
function SearchFileRow({ file, isFirst, onOpen }: { file: FileItem; isFirst: boolean; onOpen: () => void }) {
  const { attachExistingFile, attachedFiles } = useChat();
  /* Thumb click toggles the card; a click anywhere else or Escape closes
     it (same shape as MediaGalleryPanel — the card is click-driven now,
     not hover). */
  const [hovered, setHovered] = React.useState(false);
  const open = React.useCallback(() => setHovered((v) => !v), []);
  React.useEffect(() => {
    if (!hovered) return;
    const onDocClick = () => setHovered(false);
    const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape') setHovered(false); };
    document.addEventListener('click', onDocClick);
    document.addEventListener('keydown', onKey);
    return () => {
      document.removeEventListener('click', onDocClick);
      document.removeEventListener('keydown', onKey);
    };
  }, [hovered]);

  const handleAction = React.useCallback((action: 'download' | 'use-in-chat' | 'delete', f: FileItem) => {
    if (action === 'use-in-chat') {
      /* Attach the file straight into the chat — same fast path the Files tab
         uses for already-hosted assets (wp:/ws:): push a synthetic pill that
         references the existing URL, no re-upload. */
      if (!f.thumbUrl) return;
      const filenameFromUrl =
        (f.thumbUrl.split('?')[0].split('#')[0].split('/').pop() || '').trim() || f.name || 'attachment';
      if (attachedFiles.some((af) => af.name === filenameFromUrl)) return; // de-dup
      const mime = guessMimeFromName(filenameFromUrl);
      attachExistingFile({
        id: f.id,
        name: filenameFromUrl,
        type: mime,
        size: 0,
        path: f.thumbUrl,
        previewUrl: (mime || '').startsWith('image/') ? f.thumbUrl : undefined,
      });
      return;
    }
    if (action === 'download' && f.thumbUrl) {
      const a = document.createElement('a');
      a.href = f.thumbUrl;
      a.download = f.name;
      a.target = '_blank';
      a.rel = 'noopener noreferrer';
      document.body.appendChild(a);
      a.click();
      a.remove();
      return;
    }
    // delete (and anything else) — hand off to the Files panel.
    onOpen();
  }, [attachExistingFile, attachedFiles, onOpen]);

  return (
    <FileRow
      file={file}
      isFirst={isFirst}
      isHovered={hovered}
      onPreviewOpen={open}
      onAction={handleAction}
      onOpenFile={onOpen}
    />
  );
}

/* ── Universal-search results renderer ──
   Groups the flat hit list by `group` and emits a small section header
   above each group, followed by clickable rows that route to the right
   destination via the parent's onClick.  Lives inline (no separate file)
   because it only exists to render universalHits — there's no reuse. */
function UniversalResults({
  hits,
}: {
  hits: ReadonlyArray<{ key: string; group: string; title: string; sublabel?: string; leading?: React.ReactNode; node?: React.ReactNode; onClick: () => void }>;
}) {
  const grouped: Record<string, typeof hits> = {};
  for (const h of hits) {
    (grouped[h.group] ||= [] as unknown as typeof hits);
    (grouped[h.group] as Array<typeof h>).push(h);
  }
  /* Group order — Files first (the user mostly searches files), then
     Skills + Connectors (newly added), then Tasks (chat history) and
     Settings sub-tabs last. Any group missing from this list won't
     render even if it has hits, so keep it in sync with the
     UniversalHit['group'] union in the parent. */
  const groupOrder = ['Files', 'Skills', 'Connectors', 'Tasks', 'Settings'];
  const { t } = useT();
  /* Group ids stay English (they key the logic); only the header is translated. */
  const groupLabelKeys: Record<string, string> = {
    Files: 'nav.launcher.group.files',
    Skills: 'nav.launcher.group.skills',
    Connectors: 'nav.launcher.group.connectors',
    Tasks: 'nav.launcher.group.tasks',
    Settings: 'nav.launcher.group.settings',
  };
  return (
    <div style={{ paddingTop: 24, display: 'flex', flexDirection: 'column', gap: 16 }}>
      {groupOrder
        .filter((g) => grouped[g]?.length)
        .map((g) => (
          <div key={g}>
            <div
              style={{
                fontFamily: FONT_GEIST,
                fontWeight: 500,
                fontSize: 12,
                lineHeight: '16px',
                color: 'var(--text-placeholder)',
                textTransform: 'uppercase',
                letterSpacing: '0.6px',
                padding: '0 10px 8px',
              }}
            >
              {t(groupLabelKeys[g])}
            </div>
            {grouped[g].map((h) => (
              /* If the hit carries a native entity card (`node`) — e.g. the
                 real ConnectorRow — render it verbatim so the result matches
                 that entity's existing design system (#163). Otherwise fall
                 back to the compact generic row. */
              h.node ? (
                /* Connector/skill cards are discrete bordered cards → gap
                   between them; file rows stack with their own dividers like
                   the Files tab → no gap. */
                <div key={h.key} style={{ marginBottom: g === 'Files' ? 0 : 8 }}>{h.node}</div>
              ) : (
              <button
                key={h.key}
                type="button"
                onClick={h.onClick}
                className="ewb-launcher-row"
                style={{
                  display: 'flex',
                  flexDirection: 'row',
                  alignItems: 'center',
                  gap: 12,
                  width: '100%',
                  padding: '8px 10px',
                  textAlign: 'start',
                  cursor: 'pointer',
                  boxSizing: 'border-box',
                }}
              >
                {h.leading}
                <span
                  style={{
                    display: 'flex',
                    flexDirection: 'column',
                    gap: 2,
                    minWidth: 0,
                    flex: 1,
                  }}
                >
                  <span
                    style={{
                      fontFamily: FONT_GEIST,
                      fontWeight: 500,
                      fontSize: 14,
                      lineHeight: '18px',
                      color: 'var(--text-body)',
                      whiteSpace: 'nowrap',
                      overflow: 'hidden',
                      textOverflow: 'ellipsis',
                      maxWidth: '100%',
                    }}
                  >
                    {h.title}
                  </span>
                  {h.sublabel && (
                    <span
                      style={{
                        fontFamily: FONT_GEIST,
                        fontWeight: 400,
                        fontSize: 12,
                        lineHeight: '16px',
                        color: '#797979',
                        whiteSpace: 'nowrap',
                        overflow: 'hidden',
                        textOverflow: 'ellipsis',
                        maxWidth: '100%',
                      }}
                    >
                      {h.sublabel}
                    </span>
                  )}
                </span>
              </button>
              )
            ))}
          </div>
        ))}
    </div>
  );
}

function LauncherRow({
  cat,
  onClick,
  disabled,
}: {
  cat: Category;
  onClick: () => void;
  /** Withheld by handoff — the row stays, greyed and inert, with a chip
   *  naming the reason. Dropping it left no evidence a switch existed. */
  disabled?: boolean;
}) {
  const { t } = useT();
  return (
    <button
      type="button"
      onClick={disabled ? undefined : onClick}
      disabled={disabled}
      aria-disabled={disabled || undefined}
      title={disabled ? `${t(cat.titleKey)} — ${handoffDisabledLabel()}` : undefined}
      /* No hover band on a row that does nothing — the class is what paints
         it, so it comes off rather than being overridden. */
      className={disabled ? undefined : 'ewb-launcher-row'}
      style={{
        /* Full-width row band, 78px tall. The hover bg fills this entire
           band (via globals.css) so the dividers above/below are visually
           absorbed by the hover rectangle — matches Figma 5364:26849. */
        display: 'flex',
        alignItems: 'center',
        gap: 12,
        width: '100%',
        height: ROW_HEIGHT,
        padding: `0 ${ROW_PAD_X}px`,
        margin: 0,
        cursor: disabled ? 'not-allowed' : 'pointer',
        opacity: disabled ? 0.45 : 1,
        textAlign: 'start',
        boxSizing: 'border-box',
      }}
    >
      {/* Icon tile — Figma 5310:26185: 50×50, bg B4-DM (var(--bg-elevated)),
          1px stroke B6-DM (var(--border-composer)), radius 6. Only the icon glyph
          carries the category tint via currentColor. */}
      <span
        aria-hidden
        style={{
          flexShrink: 0,
          width: ROW_ICON_TILE,
          height: ROW_ICON_TILE,
          borderRadius: 6,
          backgroundColor: 'var(--bg-elevated)',
          border: `1px solid ${COLOR.iconBoxStroke}`,
          boxSizing: 'border-box',
          display: 'inline-flex',
          alignItems: 'center',
          justifyContent: 'center',
          color: cat.tint,
        }}
      >
        {cat.icon}
      </span>

      {/* Text stack — vertically centered inside the 50px icon tile */}
      <span
        style={{
          flex: 1,
          minWidth: 0,
          display: 'flex',
          flexDirection: 'column',
          justifyContent: 'center',
          height: ROW_ICON_TILE,
          gap: 2,
        }}
      >
        <span
          style={{
            fontSize: 15,
            lineHeight: '20px',
            fontWeight: 500,
            color: COLOR.title,
            whiteSpace: 'nowrap',
            overflow: 'hidden',
            textOverflow: 'ellipsis',
          }}
        >
          {t(cat.titleKey)}
        </span>
        <span
          style={{
            fontSize: 13,
            lineHeight: '16px',
            fontWeight: 500,
            color: COLOR.description,
            whiteSpace: 'nowrap',
            overflow: 'hidden',
            textOverflow: 'ellipsis',
          }}
        >
          {t(cat.descriptionKey)}
        </span>
      </span>

      {/* Trailing chip. Sits opposite the title rather than replacing the
          description, so the row still says what the surface would have done
          — which is the whole point of leaving it on screen. */}
      {disabled && (
        <span
          style={{
            flexShrink: 0,
            marginInlineStart: 8,
            padding: '3px 8px',
            borderRadius: 4,
            border: `1px solid ${COLOR.iconBoxStroke}`,
            backgroundColor: 'var(--bg-elevated)',
            fontFamily: FONT_GEIST,
            fontWeight: 500,
            fontSize: 12,
            lineHeight: '16px',
            color: COLOR.description,
            whiteSpace: 'nowrap',
          }}
        >
          {handoffDisabledLabel()}
        </span>
      )}
    </button>
  );
}

/* Last universal-search query — module-level so it survives the launcher
   unmounting/remounting when the user clicks a result, navigates away, and
   comes back. Without this the search box reset to empty on every return. */
let lastUniversalQuery = '';

export function NewTabLauncher({
  openTabIds = [],
  onSelect,
}: {
  openTabIds?: string[];
  /** Optional override — when provided, the parent owns the click handler
   *  (e.g. to replace the new-tab pill with the chosen category instead
   *  of leaving the launcher pill in the bar). When omitted, the
   *  launcher falls back to setActiveRightPanel + setSettingsInitialTab
   *  directly so it still works in standalone usage. */
  onSelect?: (view: RightPanelView) => void;
}) {
  const { setActiveRightPanel, setSettingsInitialTab } = useLayout();
  const { conversations, selectConversation, currentTodos, openSkillTab } = useChat();
  /* `tr`, not `t`: the search loops below already bind `t` to catalog items. */
  const { t: tr } = useT();
  /* Skill list (built-in + user) — used as one of the universal-search
     groups so typing in the launcher surfaces skills directly. */
  const { skills: rawSkills } = useSkills();
  const { media: siteMedia } = useSiteMedia();
  const [query, setQuery] = React.useState(() => lastUniversalQuery);
  /* Persist the query across remounts so returning to the launcher restores
     the last search instead of an empty box. */
  React.useEffect(() => { lastUniversalQuery = query; }, [query]);
  /* Track whether the categories list is scrolled away from the top.
     The top-edge fade gradient only shows when scrolled > 0 — it's a
     scroll-affordance, not part of the resting layout. */
  const scrollRef = React.useRef<HTMLDivElement>(null);
  const [scrolled, setScrolled] = React.useState(false);

  /* Support vs Report-a-bug is gated on whether the user has any tickets:
     before the first ticket only 'Report a bug' shows; once a ticket exists
     it flips to only 'Support' (see the filter below). Seed from a localStorage
     flag so the right row shows instantly on re-open, then reconcile against
     the live ticket count. */
  const [hasTickets, setHasTickets] = React.useState(() => {
    try { return localStorage.getItem('wpos:has-tickets') === '1'; } catch { return false; }
  });
  React.useEffect(() => {
    let cancelled = false;
    // Shared cache — reuses SupportPanel's fetch instead of hitting /tickets
    // independently when the launcher opens.
    ticketsApi.listCached()
      .then((r) => {
        if (cancelled) return;
        const has = (r.total ?? r.tickets?.length ?? 0) > 0;
        setHasTickets(has);
        try { if (has) localStorage.setItem('wpos:has-tickets', '1'); } catch { /* ignore */ }
      })
      .catch(() => { /* best-effort — keep the cached value */ });
    return () => { cancelled = true; };
  }, []);
  React.useEffect(() => {
    const el = scrollRef.current;
    if (!el) return;
    const onScroll = () => setScrolled(el.scrollTop > 0);
    el.addEventListener('scroll', onScroll, { passive: true });
    onScroll(); // seed initial state in case the list mounts already scrolled
    return () => el.removeEventListener('scroll', onScroll);
  }, []);

  /* Withheld panels — off-handoff this is empty and every check below is a
     no-op. Keyed on `previewing`: Chat preview is the only thing that changes
     the set without a reload. */
  const previewing = usePanelPreview();
  const hiddenPanels = React.useMemo(() => hiddenPanelKeys(), [previewing]);

  /* Handoff withholds surfaces per-panel, so this asks the registry rather
     than naming two of them. Defaults preserve the old behaviour exactly —
     Settings and Connectors are the two that start off — while the other
     eight are switchable instead of hard-wired on.

     Keyed on the tab id where there is one, since that is what
     HANDOFF_PANEL_KEYS is keyed by; c.key is the launcher's own row id and
     only coincides for some rows. */
  const isWithheld = React.useCallback(
    (c: Category) => {
      const panelId = c.tabId ?? c.key;
      return !!panelId && !isPanelAvailable(panelId, hiddenPanels);
    },
    [hiddenPanels]
  );

  /* Client → the row is dropped. An unlocked agency admin withholds nothing
     from themselves, so hiddenPanels is empty for them and nothing here fires.
     See withheldPanelsAreHidden. */
  const hideWithheld = React.useMemo(() => withheldPanelsAreHidden(), [previewing]);

  /* Live member grants, for the rows whose surface is permission-gated. */
  const memberPerms = useMemberPermissions();

  const filtered = React.useMemo(() => {
    const q = query.trim().toLowerCase();
    /* Hide rows whose corresponding tab is already in the bar — closing
       the tab brings the row back. Then apply the text search filter. */
    return CATEGORIES.filter((c) => {
      // Support and Report-a-bug are mutually exclusive, gated on whether the
      // user has any tickets yet:
      //   - No tickets  → only 'bug' (Report a bug) so they can file the first.
      //   - Has tickets → only 'support' (their tickets live there); the bug
      //     entry point now lives inside the Support panel, so hide the
      //     standalone 'Report a bug' row to avoid two ways in.
      if (c.key === 'support' && !hasTickets) return false;
      // Backend has Site Agents switched off: hide the tab (explicit '0' only).
      if (c.key === 'receptionist' && String((window.wposConfig ?? window.wpchatNext)?.siteAgentsAvailable ?? '1') === '0') return false;
      if (c.key === 'bug' && hasTickets) return false;
      /* THE CONNECTORS GRANT, ON THE ROW THAT OPENS IT.
         Gating the panel was not enough: this launcher is a second door onto
         the same surface, and it is the one people actually use — so an owner
         who revoked "View connectors" still saw the row sitting there offering
         it. Live, so it disappears while they are looking at it rather than on
         the next page load. Presentation only, as everywhere else: the routes
         behind the panel refuse on their own authority. */
      if (c.key === 'connectors' && memberPerms.canViewConnectors === '0') return false;
      if (hideWithheld && isWithheld(c)) return false;
      if (c.tabId && openTabIds.includes(c.tabId)) return false;
      if (!q) return true;
      /* English always matches (as before); the translated label and
         description match too, so a search typed in the UI language works. */
      return (
        c.title.toLowerCase().includes(q) ||
        c.description.toLowerCase().includes(q) ||
        tr(c.titleKey).toLowerCase().includes(q) ||
        tr(c.descriptionKey).toLowerCase().includes(q)
      );
    });
  /* `memberPerms.canViewConnectors` IS A DEPENDENCY, and leaving it out was
     the whole of the "it only disappears when I click" bug. The memo read the
     grant but did not list it, so React kept the previous result until some
     OTHER dependency moved - typing in the search box, or a tab opening. The
     poll was working the entire time; the list simply was not being recomputed
     with the answer. */
  }, [query, openTabIds, hasTickets, hideWithheld, isWithheld, memberPerms.canViewConnectors, tr]);

  const open = (cat: Category) => {
    /* Belt and braces: the row is already inert, but `open` is also reached
       from the search-result path below. */
    if (isWithheld(cat)) return;
    /* Connectors reuses the Settings panel pre-routed to its sub-tab.
       Settings clears the sub-tab so it opens at the default landing
       page rather than wherever it was left. */
    if (cat.view === 'connectors') setSettingsInitialTab('connectors');
    else if (cat.view === 'settings') setSettingsInitialTab(null);
    if (onSelect) onSelect(cat.view);
    else setActiveRightPanel(cat.view);
  };

  /* Universal-search results.
     When the user types a query, the launcher stops being just a category
     picker and surfaces matches across the whole app:
       • Files (WP Media Library — siteMedia.filename)
       • Skills (built-in + user skills from /.claude/skills)
       • Connectors (Composio toolkit catalog — name + description)
       • Tasks (chat history — conversations.title + current todos)
       • Settings sub-tabs (preferences, connectors, handoff, account, usage)
     Categories already participate via `filtered` above.
     Empty when the query is empty — the resting state stays the existing
     category browser unchanged. */
  type UniversalHit = {
    key: string;
    group: 'Files' | 'Skills' | 'Connectors' | 'Tasks' | 'Settings';
    title: string;
    sublabel?: string;
    /* Leading visual mirroring the item's native-tab presentation (#163). */
    leading?: React.ReactNode;
    /* Full native entity card (e.g. the real ConnectorRow) rendered verbatim
       so results match that entity's existing design (#163). When set, the
       generic title/sublabel/leading row is bypassed. */
    node?: React.ReactNode;
    onClick: () => void;
  };
  /* English label/sublabel stay for matching; the *Key fields are what shows. */
  const SETTINGS_TABS: ReadonlyArray<{ id: string; label: string; sublabel: string; labelKey: string; sublabelKey: string }> = [
    { id: 'preferences', label: 'Preferences', sublabel: 'AI model, budget, notifications.', labelKey: 'nav.launcher.settingsTab.preferences.label', sublabelKey: 'nav.launcher.settingsTab.preferences.sublabel' },
    { id: 'connectors',  label: 'Connectors',  sublabel: 'Stripe, Mailchimp, custom APIs.', labelKey: 'nav.launcher.settingsTab.connectors.label', sublabelKey: 'nav.launcher.settingsTab.connectors.sublabel' },
    { id: 'handoff',     label: 'Handoff',     sublabel: 'Agency / client mode toggles.', labelKey: 'nav.launcher.settingsTab.handoff.label', sublabelKey: 'nav.launcher.settingsTab.handoff.sublabel' },
    { id: 'account',     label: 'Account',     sublabel: 'License + workspace identity.', labelKey: 'nav.launcher.settingsTab.account.label', sublabelKey: 'nav.launcher.settingsTab.account.sublabel' },
    { id: 'usage',       label: 'Usage',       sublabel: 'Tokens, cost, request log.', labelKey: 'nav.launcher.settingsTab.usage.label', sublabelKey: 'nav.launcher.settingsTab.usage.sublabel' },
    { id: 'referrals',   label: 'Referrals',   sublabel: 'Invite anyone — get 5,000 credits.', labelKey: 'nav.launcher.settingsTab.referrals.label', sublabelKey: 'nav.launcher.settingsTab.referrals.sublabel' },
  ];
  const universalHits = React.useMemo<UniversalHit[]>(() => {
    const q = query.trim().toLowerCase();
    if (!q) return [];
    const out: UniversalHit[] = [];
    /* Files — WP Media + current task's todos (todos are surfaced under
       the Tasks group separately, see below). Limited to 8 to keep the
       results pane scannable; the user can refine with more characters. */
    for (const m of siteMedia) {
      if (out.filter((h) => h.group === 'Files').length >= 8) break;
      const name = m.filename || m.title;
      if (!name) continue;
      if (!name.toLowerCase().includes(q)) continue;
      const isFirstFile = out.filter((h) => h.group === 'Files').length === 0;
      const cat = categorizeSiteMedia(m);
      const openFile = () => {
        /* Publish the focus target BEFORE flipping panels so the gallery
           can read it on first mount (mediaFocusBus.consume() in its mount
           effect) — opens the specific file, not the generic Files list. */
        mediaFocusBus.focus({ id: m.id, filename: name, mimeType: m.mimeType });
        if (onSelect) onSelect('media');
        else setActiveRightPanel('media');
      };
      out.push({
        key: `file:${m.id}`,
        group: 'Files',
        title: name,
        // Reuse the REAL Files-tab row (#163) — thumbnail/type, filename,
        // size, source, hover preview — identical to the Files tab.
        node: (
          <SearchFileRow
            file={{
              id: `wp:${m.id}`,
              name,
              category: cat,
              source: 'Uploaded',
              thumbUrl: cat === 'images' ? (m.thumbnailUrl || m.url) : m.url,
              size: formatFileSize(m.filesize),
            }}
            isFirst={isFirstFile}
            onOpen={openFile}
          />
        ),
        onClick: openFile,
      });
    }
    /* Skills — built-in + user skills, matched on name OR description.
       Mirrors the Files hit behaviour: publish the focus target on
       skillFocusBus BEFORE flipping the panel, so SkillsCatalogPanel's
       mount effect consumes it and pre-filters the catalog to that one
       card (instead of just opening the generic Skills list). */
    for (const s of (rawSkills ?? [])) {
      if (out.filter((h) => h.group === 'Skills').length >= 8) break;
      const hay = `${s.name} ${s.description ?? ''}`.toLowerCase();
      if (!hay.includes(q)) continue;
      const openSkill = () => {
        skillFocusBus.focus({ name: s.name });
        if (onSelect) onSelect('skills');
        else setActiveRightPanel('skills');
      };
      out.push({
        key: `skill:${s.origin}:${s.name}`,
        group: 'Skills',
        title: s.name,
        // Reuse the REAL skill card (#163) so skill results match the Skills
        // tab. "See details" opens the skill's own detail tab DIRECTLY (same
        // as the Skills tab — openSkillTab), instead of navigating to the
        // Skills panel. Install/remove still route to the Skills panel.
        node: (
          <SkillCard
            skill={toSkill(s)}
            onRemove={openSkill}
            onDetails={() => openSkillTab(s.name)}
          />
        ),
        onClick: openSkill,
      });
    }
    /* Connectors — Composio toolkit catalog (~1040 items). Reads from
       the module-level cache so we don't pay a network round-trip on
       every keystroke. Same Files-style handoff: publish the focus
       target on connectorFocusBus before opening the panel, so
       ConnectorsContent filters the visible list to the clicked
       connector instead of just landing on the generic page. */
    // Connector results route into the Settings panel's Connectors tab, so they
    // are suppressed under handoff for the same reason the category row is.
    const catalog = isHandoffLocked() ? [] : (getCachedComposioCatalog() ?? []);
    /* ACTIVE Composio connections → drives the "Connected" state on the
       connector card, same as the Connectors tab. */
    const connectedConnectorSlugs = new Set(
      (getCachedComposioConnections() ?? [])
        .filter((c) => c.status === 'ACTIVE')
        .map((c) => c.toolkitSlug.toLowerCase()),
    );
    for (const t of catalog) {
      if (out.filter((h) => h.group === 'Connectors').length >= 8) break;
      /* Prefix match on the connector NAME only (matches the Connectors tab
         search): typing "f" surfaces connectors whose name starts with "f"
         (Figma, Freshdesk, …), "figma" narrows to just Figma. We don't match
         inside descriptions or mid-name, so "drive" won't pull in rows that
         merely mention it. Slug is a fallback for catalog quirks. */
      if (!(t.name.toLowerCase().startsWith(q) || t.slug.toLowerCase().startsWith(q))) continue;
      const isConnected = connectedConnectorSlugs.has(t.slug.toLowerCase());
      const openConnector = () => {
        connectorFocusBus.focus({ slug: t.slug, name: t.name });
        if (onSelect) onSelect('connectors');
        else setActiveRightPanel('connectors');
      };
      out.push({
        key: `connector:${t.slug}`,
        group: 'Connectors',
        title: t.name,
        sublabel: (t.description || '').slice(0, 80) || t.slug,
        // Reuse the REAL connector card (#163) so connector results match the
        // Connectors tab exactly — same icon/logo, name, description and
        // Connect/Connected button. Clicking either routes to the Connectors
        // tab with this connector focused (where the actual connect flow runs).
        node: (
          <ConnectorRow
            icon={<ComposioToolkitIconStatic logoUrl={t.logo_url || undefined} slug={t.slug} />}
            name={t.name}
            description={t.description}
            connected={isConnected}
            buttonLabel={isConnected ? tr('nav.launcher.manage') : tr('common.connect')}
            onButtonClick={openConnector}
            onRowClick={openConnector}
          />
        ),
        onClick: openConnector,
      });
    }
    /* Tasks — past conversations whose title matches, plus current todos. */
    for (const c of conversations) {
      if (out.filter((h) => h.group === 'Tasks').length >= 8) break;
      if (!c.title.toLowerCase().includes(q)) continue;
      out.push({
        key: `task:${c.id}`,
        group: 'Tasks',
        title: c.title,
        sublabel: c.lastMessage?.slice(0, 60) || undefined,
        leading: <ResultTile><MessageSquare size={16} strokeWidth={1.8} /></ResultTile>,
        onClick: () => {
          selectConversation(c.id).catch(() => { /* handled by ChatContext */ });
        },
      });
    }
    for (const t of currentTodos) {
      if (out.filter((h) => h.group === 'Tasks').length >= 8) break;
      if (!t.content.toLowerCase().includes(q)) continue;
      out.push({
        key: `todo:${t.content}`,
        group: 'Tasks',
        title: t.content,
        sublabel: t.status === 'in_progress' ? tr('nav.launcher.running') : t.status,
        leading: <ResultTile><ListChecks size={16} strokeWidth={1.8} /></ResultTile>,
        onClick: () => { /* todos live in the chat thread — no nav */ },
      });
    }
    /* Settings sub-tabs — search is otherwise a second way in, which is how a
       panel hidden from the launcher stayed reachable.

       Two separate gates here, because the tabs are not equivalent:

         - Connectors has its own switch, so it follows the registry.
         - Handoff is NEVER offered while a handover is live, switch or no
           switch. It holds these very toggles and the Disable form, so an
           agency who grants the client Settings must not be granting them the
           ability to lift the handover. It stays behind the password.
         - The rest ride the Settings switch. */
    const settingsGranted = isPanelAvailable('settings', hiddenPanels);
    const visibleSettingsTabs = SETTINGS_TABS.filter((s) => {
      if (s.id === 'handoff') return !isHandoffLocked();
      if (s.id === 'referrals') return settingsGranted && canSeeReferrals(memberPerms);
      /* The grant first, then the handoff switch. A revoked grant hides this
         however the handover is configured — the two say different things and
         either one is enough to withhold the row. */
      if (s.id === 'connectors') {
        return memberPerms.canViewConnectors !== '0'
          && isPanelAvailable('connectors', hiddenPanels);
      }
      return settingsGranted;
    });

    for (const s of visibleSettingsTabs) {
      const label = tr(s.labelKey);
      const sublabel = tr(s.sublabelKey);
      if (!(
        s.label.toLowerCase().includes(q) || s.sublabel.toLowerCase().includes(q) ||
        label.toLowerCase().includes(q) || sublabel.toLowerCase().includes(q)
      )) continue;
      out.push({
        key: `settings:${s.id}`,
        group: 'Settings',
        title: label,
        sublabel,
        leading: <ResultTile><SlidersHorizontal size={16} strokeWidth={1.8} /></ResultTile>,
        onClick: () => {
          setSettingsInitialTab(s.id);
          if (onSelect) onSelect('settings');
          else setActiveRightPanel('settings');
        },
      });
    }
    return out;
    /* Same reason as `filtered` above: this list also hides the Connectors
       settings row on the grant, so it has to recompute when the grant moves. */
  }, [query, siteMedia, rawSkills, conversations, currentTodos, onSelect, selectConversation, setActiveRightPanel, setSettingsInitialTab, openSkillTab, memberPerms.canViewConnectors, memberPerms.canViewReferrals, tr]);
  const hasQuery = query.trim().length > 0;

  return (
    <div
      style={{
        fontFamily: FONT_GEIST,
        /* Flex column filling the parent RightPanel body. Splits the
           launcher into two stacked regions: a fixed (non-scrolling)
           header that holds the search bar, and a scrollable list of
           categories. Internal scroll lives on the categories area
           instead of relying on `position: sticky` (which only worked
           sometimes depending on the outer scroll-context chain). */
        display: 'flex',
        flexDirection: 'column',
        height: '100%',
        minHeight: 0,
      }}
    >
      {/* ── Sticky header: search input — Figma 5291:25459 ──
          Lives outside the scrolling region so it can't move. Bg matches
          the panel so the area on the sides of the input reads as part
          of the chrome. */}
      <div
        style={{
          flexShrink: 0,
          padding: `${BODY_PAD_TOP}px ${BODY_PAD_X}px ${SEARCH_TO_FIRST_ROW}px`,
          backgroundColor: 'var(--surface-canvas)',
          position: 'relative',
          zIndex: 2,
        }}
      >
        <div
          style={{
            display: 'flex',
            alignItems: 'center',
            gap: 6,
            height: 32,
            padding: '0 9px',
            backgroundColor: COLOR.searchBg,
            borderRadius: 6,
          }}
        >
          <IconSearchSm />
          <input
            type="text"
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            placeholder={tr('nav.launcher.searchPlaceholder')}
            /* Anti-autofill — same guard as the Connectors search: stop the
               browser from dropping the saved WP username ("admin") into this
               bare text field after a connector OAuth login. */
            name="wpos-launcher-search"
            autoComplete="off"
            autoCorrect="off"
            autoCapitalize="off"
            spellCheck={false}
            data-1p-ignore
            data-lpignore="true"
            style={{
              flex: 1,
              background: 'transparent',
              border: 'none',
              outline: 'none',
              color: COLOR.searchText,
              fontFamily: FONT_GEIST,
              fontWeight: 500,
              fontSize: 13,
              lineHeight: '16px',
              padding: 0,
            }}
          />
        </div>
      </div>

      {/* ── Scrollable categories area ──
          A very subtle gradient fades the rows as they pass under the
          sticky search header. Smooth, soft, almost invisible — just
          enough to indicate the scroll edge without painting a heavy
          curtain. Activates only when scrolled. */}
      <div style={{ position: 'relative', flex: 1, minHeight: 0 }}>
        <div
          aria-hidden
          style={{
            position: 'absolute',
            top: 0,
            left: 0,
            right: 0,
            height: 48,
            background:
              'linear-gradient(to bottom, color-mix(in srgb, var(--surface-canvas) 60%, transparent) 0%, color-mix(in srgb, var(--surface-canvas) 20%, transparent) 45%, transparent 100%)',
            pointerEvents: 'none',
            zIndex: 1,
            opacity: scrolled ? 1 : 0,
            transition: 'opacity 240ms ease',
          }}
        />
      {/* ── Category rows + dividers ──
          Each row is a self-contained button. Between rows we render a
          1px divider as its own element so the hover card outline (drawn
          on the row) doesn't collide with a row-borderTop. */}
      <div
        ref={scrollRef}
        style={{
          height: '100%',
          overflowY: 'auto',
          padding: `0 ${BODY_PAD_X}px 24px`,
        }}
      >
        {filtered.map((cat, i) => (
          <React.Fragment key={cat.key}>
            {/* 1px B5-DM divider between every pair of consecutive rows
                (8 dividers for 9 rows). Class hook lets globals.css hide
                the divider adjacent to a hovered/focused row so the hover
                bg reads as a single clean rectangle. */}
            {i > 0 && (
              <div
                aria-hidden
                className="ewb-launcher-divider"
                style={{
                  height: 1,
                  backgroundColor: COLOR.separator,
                }}
              />
            )}
            <LauncherRow cat={cat} onClick={() => open(cat)} disabled={isWithheld(cat)} />
          </React.Fragment>
        ))}
        {/* Universal search hits — appended below the matching categories
            when there's an active query. Grouped by source ("Files",
            "Tasks", "Settings") with a Geist Medium 12/16 var(--text-placeholder) header
            above each group so they read as a single results column. */}
        {hasQuery && universalHits.length > 0 && (
          <UniversalResults hits={universalHits} />
        )}
        {hasQuery && filtered.length === 0 && universalHits.length === 0 && (
          <div
            style={{
              fontFamily: FONT_GEIST,
              fontWeight: 500,
              fontSize: 13,
              lineHeight: '16px',
              color: COLOR.description,
              padding: '20px 0',
            }}
          >
            {tr('nav.launcher.noMatches', { query: query.trim() })}
          </div>
        )}
      </div>
      </div>
    </div>
  );
}
