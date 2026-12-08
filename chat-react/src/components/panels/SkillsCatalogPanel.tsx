import * as React from 'react';
import { type SkillListEntry, SKILL_NAME_RE } from '../../services/skillsApi';
import { useSkills, createSkill, deleteSkill } from '../../hooks/useSkills';
import { useChat } from '../../context/ChatContext';
import { skillFocusBus, type SkillFocusTarget } from '../../services/skillFocusBus';
import { useSubPermission } from '../../hooks/useSubPermission';
import { prefetchCherry } from './CherryMarkdownEditor';
import { useT } from '../../i18n/react';
import { t as translate } from '../../i18n';

/**
 * SkillsCatalogPanel — Figma 5364:26822 ("Chat > skills").
 *
 * NOTE: dev's SkillsPanel (this same directory) is a different feature —
 * a rail/files/body editor for the local Claude Code skill folders. This
 * panel is the *catalog* (browse + install) variant matching the Figma
 * frame above. Renamed at merge time so both coexist; wire it into a
 * route in RightPanel.tsx when the catalog feature is ready to ship.
 *
 * Layout (verbatim from the 960-wide Figma right panel, fluid-scaled to
 * the live --right-panel-width):
 *  - Header (32px tall): search bar fills the row with a "Categories"
 *    chip pinned at the right. B6-DM bg, radius 6 on the search; the
 *    chip is the same bg with a filter-lines glyph + label.
 *  - Body: vertical list of skill cards (79px tall, B3-DM bg with 1px
 *    B6-DM stroke, radius 10) separated by 10px gaps. Each card has:
 *      • 40×40 thumb at the left (stars-01 glyph, B3.5-DM bg).
 *      • Title (Geist 15/20 G2-DM) + 1-line description (Geist 13/16 G1-DM).
 *      • Right side: an "Installed" pill (with kebab) for already-added
 *        skills, or an "Install" pill (with download-01 glyph) otherwise.
 *
 * Glyph paths are verbatim Figma exports retargeted to currentColor so
 * the parent text color drives the stroke (matching MediaGalleryPanel's
 * convention).
 */

const FONT_GEIST = 'Geist, Inter Tight, ui-sans-serif, system-ui';

/* Verbatim Figma 5717:1860 tokens — every value here is read directly
   off a node in the design (search-bar fill, card stroke, etc.). Don't
   substitute "looks close" values: the right panel is B3.5-DM (var(--surface-canvas)),
   NOT B3-DM (var(--surface-canvas)); the search bar is B5-DM (var(--surface-composer)), NOT B6-DM. */
const COLOR = {
  panelBg: 'var(--surface-canvas)', // B3-DM — matched to the Connectors tab panel bg (#631)
  cardStroke: 'var(--border-composer)', // B6-DM — card stroke 5717:1944+
  textHeading: 'var(--text-body)', // W3-LM / G3-DM — header titles + primary CTA text
  searchBg: 'var(--surface-hover)', // B5-DM — search 5717:1914 + Categories 5717:1915
  pillBg: 'var(--border-composer)', // B6-DM — Install/Installed pill 5717:1957
  pillStroke: 'var(--surface-hover)', // B7-DM — pill stroke
  textBright: 'var(--text-muted)', // G2-DM — title + pill text
  textDim: '#797979', // G1-DM — description + search placeholder
  iconBright: 'var(--text-muted)', // G2-DM
  iconDim: '#797979', // G1-DM
  iconDimmest: 'var(--text-placeholder)', // G0-DM — kebab dots stroke (Figma 5717:1945)
  menuBg: 'var(--border-composer)', // B6-DM — kebab popover 5717:2020
  menuStroke: 'var(--surface-hover)', // B7-DM
  menuText: 'var(--text-muted)', // G2-DM
  menuDanger: 'var(--accent-red)', // fill_OH60B5 — Remove row
} as const;

export type Skill = {
  id: string;
  title: string;
  description: string;
  /** Always true once we have an entry from skillsApi.list() — the listed
   *  skills are already on disk in /.claude/skills. Kept on the type so
   *  the existing pill/kebab UI keeps working without a refactor. */
  installed: boolean;
  /** Pass through so the kebab actions can call the right endpoint. */
  origin: SkillListEntry['origin'];
  /** ISO mtime — surfaced inline next to the title as "3d ago" so the
   *  user can scan staleness at a glance (matches dev's SkillsPanel). */
  mtime: string;
  /** SKILL.md `category:` frontmatter, or OTHER_CATEGORY when it has none. */
  category: string;
  /** Lower-cased name + FULL description — `description` above is cut to
   *  one line, so searching it missed anything past the cut. */
  searchText: string;
};

export const OTHER_CATEGORY = 'Other';

/* Relative-time formatter — same shape as dev's SkillsPanel helper so
   "3d ago" / "2h ago" reads identically across both UIs. */
export function relativeTime(iso: string): string {
  if (!iso) return '';
  const ts = new Date(iso).getTime();
  if (!Number.isFinite(ts)) return '';
  const diff = Math.max(0, Date.now() - ts);
  const m = Math.floor(diff / 60000);
  if (m < 1) return translate('skills.time.justNow');
  if (m < 60) return translate('skills.time.minutes', { n: m });
  const h = Math.floor(m / 60);
  if (h < 24) return translate('skills.time.hours', { n: h });
  const d = Math.floor(h / 24);
  if (d < 7) return translate('skills.time.days', { n: d });
  const w = Math.floor(d / 7);
  if (w < 4) return translate('skills.time.weeks', { n: w });
  const mo = Math.floor(d / 30);
  if (mo < 12) return translate('skills.time.months', { n: mo });
  return translate('skills.time.years', { n: Math.floor(d / 365) });
}

/* Map a backend SkillListEntry to the catalog-card shape. Built-in skills
   ship with the plugin and are read-only; user skills live in the local
   workspace and can be removed.
   The SKILL.md `description:` frontmatter can carry newlines, leading/
   trailing whitespace, or be missing entirely — normalise here so the
   single-line card description renders cleanly with ellipsis and never
   shows a literal "\n" or wraps mid-card. */
/* Figma 5717:1935 ("Helps users discover and install agent skills when
   they ask questions lik...") truncates the single-line card description and
   appends "...". This is a hard mid-word character cut, not a CSS
   pixel-width ellipsis — Figma's truncation must be reproducible across
   every viewport size, so we do it in JS instead of relying on the
   container width. The `title` attribute on the card div still carries
   the full text for the native tooltip on hover.
   P10: comment previously said 73 but the value is 50 — reconciled to 50,
   which is what's used everywhere below. */
const DESCRIPTION_TRUNCATE_AT = 50;

function normalizeDescription(raw: string, origin: SkillListEntry['origin']): string {
  const cleaned = (raw || '')
    .replace(/\r\n?/g, '\n')
    .replace(/\s+/g, ' ')
    .trim();
  if (!cleaned) {
    return origin === 'builtin'
      ? translate('skills.catalog.fallbackBuiltin')
      : origin === 'workspace' ? translate('skills.catalog.fallbackWorkspace') : translate('skills.catalog.fallbackUser');
  }
  if (cleaned.length <= DESCRIPTION_TRUNCATE_AT) return cleaned;
  /* Trim trailing whitespace at the cut so we don't render "questions  ..." */
  return cleaned.slice(0, DESCRIPTION_TRUNCATE_AT).replace(/\s+$/, '') + '...';
}

export function toSkill(entry: SkillListEntry): Skill {
  return {
    id: `${entry.origin}:${entry.name}`,
    title: entry.name,
    description: normalizeDescription(entry.description, entry.origin),
    installed: true,
    origin: entry.origin,
    mtime: entry.mtime,
    category: entry.category?.trim() || OTHER_CATEGORY,
    searchText: `${entry.name} ${entry.description || ''}`.replace(/\s+/g, ' ').toLowerCase(),
  };
}

/* Category menu options: the categories the listed skills actually carry
   (SKILL.md `category:`), alphabetical, with "Other" last. Built from the
   data so a category can never be listed empty or miss its skills. */
export function skillCategories(skills: ReadonlyArray<Pick<Skill, 'category'>>): string[] {
  const set = new Set(skills.map((s) => s.category));
  const named = [...set].filter((c) => c !== OTHER_CATEGORY).sort((a, b) => a.localeCompare(b));
  return set.has(OTHER_CATEGORY) ? [...named, OTHER_CATEGORY] : named;
}

export function filterSkills(skills: Skill[], query: string, category: string | null): Skill[] {
  const q = query.trim().toLowerCase();
  return skills.filter((s) => (!q || s.searchText.includes(q)) && (!category || s.category === category));
}

/* Skills action errors (name taken, save/delete failed, …) show in the red
   banner above the chat input, like other chat errors. Returns a setter
   with the old `setError(msg | null)` shape; null is a no-op. */
export function useSkillErrorBanner(): (message: string | null) => void {
  const { pushNotification } = useChat();
  return React.useCallback((message: string | null) => {
    if (message) pushNotification({ id: 'skill-error', type: 'error', message, dismissible: true });
  }, [pushNotification]);
}

/* Plain-language slug rule, shown instead of the raw regex. A function so
   it reads the current UI language when shown. */
export function slugHint(): string {
  return translate('skills.catalog.slugHint');
}

/* The "Other" bucket is matched by its English value; this is its label. */
function categoryLabel(category: string): string {
  return category === OTHER_CATEGORY ? translate('skills.catalog.otherCategory') : category;
}

/* ── Glyphs — 16×16 unless noted, verbatim Figma exports. */

function IconSearch() {
  /* Figma 5717:1919 search-md — verbatim path, stroke var(--text-placeholder) (G0-DM). */
  return (
    <svg width="14" height="14" viewBox="0 0 14 14" fill="none" aria-hidden>
      <path d="M12.25 12.25L9.7125 9.7125M11.0833 6.41667C11.0833 8.994 8.994 11.0833 6.41667 11.0833C3.83934 11.0833 1.75 8.994 1.75 6.41667C1.75 3.83934 3.83934 1.75 6.41667 1.75C8.994 1.75 11.0833 3.83934 11.0833 6.41667Z" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconFilterLines() {
  /* Figma 5717:1916 filter-lines — verbatim path data. Three lines:
     middle (4→12), top (2→14), bottom (6→10). All uppercase H = absolute
     horizontal lineto so the lengths render identically across renderers. */
  return (
    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden>
      <path d="M4 8H12M2 4H14M6 12H10" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconStars({ size = 16 }: { size?: number }) {
  /* Figma 5717:1901 stars-01 — verbatim path exports. */
  return (
    <svg width={size} height={size} viewBox="0 0 16 16" fill="none" aria-hidden>
      <path d="M4.33398 8.66667L4.85696 9.71261C5.03395 10.0666 5.12245 10.2436 5.24067 10.397C5.34558 10.5331 5.46759 10.6551 5.60369 10.76C5.75706 10.8782 5.93405 10.9667 6.28804 11.1437L7.33398 11.6667L6.28804 12.1896C5.93405 12.3666 5.75706 12.4551 5.60369 12.5734C5.46759 12.6783 5.34558 12.8003 5.24067 12.9364C5.12245 13.0897 5.03395 13.2667 4.85696 13.6207L4.33398 14.6667L3.81101 13.6207C3.63402 13.2667 3.54552 13.0897 3.4273 12.9364C3.32239 12.8003 3.20038 12.6783 3.06428 12.5734C2.91091 12.4551 2.73391 12.3666 2.37993 12.1896L1.33398 11.6667L2.37993 11.1437C2.73391 10.9667 2.91091 10.8782 3.06428 10.76C3.20038 10.6551 3.32239 10.5331 3.4273 10.397C3.54552 10.2436 3.63402 10.0666 3.81101 9.71261L4.33398 8.66667Z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
      <path d="M10.0006 1.33334L10.7864 3.37628C10.9744 3.8651 11.0684 4.10951 11.2146 4.3151C11.3442 4.4973 11.5033 4.6565 11.6856 4.78606C11.8911 4.93224 12.1356 5.02625 12.6244 5.21425L14.6673 6L12.6244 6.78575C12.1356 6.97376 11.8911 7.06776 11.6856 7.21394C11.5033 7.3435 11.3442 7.5027 11.2146 7.68491C11.0684 7.89049 10.9744 8.1349 10.7864 8.62372L10.0007 10.6667L9.2149 8.62372C9.02689 8.1349 8.93289 7.89049 8.78671 7.68491C8.65715 7.5027 8.49795 7.3435 8.31575 7.21394C8.11016 7.06776 7.86575 6.97376 7.37693 6.78575L5.33398 6L7.37693 5.21425C7.86575 5.02625 8.11016 4.93224 8.31574 4.78606C8.49795 4.6565 8.65715 4.4973 8.78671 4.3151C8.93289 4.10951 9.02689 3.8651 9.2149 3.37628L10.0006 1.33334Z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconDownload() {
  return (
    <svg width="15" height="15" viewBox="0 0 15 15" fill="none" aria-hidden>
      <path d="M13.125 9.375V10.125C13.125 11.1751 13.125 11.7001 12.9206 12.1012C12.7409 12.454 12.454 12.7409 12.1012 12.9206C11.7001 13.125 11.1751 13.125 10.125 13.125H4.875C3.8249 13.125 3.29985 13.125 2.89877 12.9206C2.54596 12.7409 2.25913 12.454 2.07936 12.1012C1.875 11.7001 1.875 11.1751 1.875 10.125V9.375M4.375 6.25L7.5 9.375L10.625 6.25M7.5 9.375V1.875" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconDots() {
  /* dots-horizontal — three filled dots (Figma 5717:1945, 19×19).
     P10: React requires camelCase SVG attribute names — `strokeWidth`, not
     `stroke-width` — and kebab-case attrs trigger console warnings; switched
     to camelCase. Stroke now uses `currentColor` so the parent button's
     `color` (COLOR.iconDimmest var(--text-placeholder)) drives it, instead of a hardcoded
     hex that ignored hover/focus color changes. */
  return (
    <svg width="19" height="19" viewBox="0 0 19 19" fill="none" aria-hidden xmlns="http://www.w3.org/2000/svg">
      <path d="M9.49935 10.2917C9.93657 10.2917 10.291 9.93727 10.291 9.50004C10.291 9.06282 9.93657 8.70837 9.49935 8.70837C9.06212 8.70837 8.70768 9.06282 8.70768 9.50004C8.70768 9.93727 9.06212 10.2917 9.49935 10.2917Z" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
      <path d="M15.041 10.2917C15.4782 10.2917 15.8327 9.93727 15.8327 9.50004C15.8327 9.06282 15.4782 8.70837 15.041 8.70837C14.6038 8.70837 14.2493 9.06282 14.2493 9.50004C14.2493 9.93727 14.6038 10.2917 15.041 10.2917Z" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
      <path d="M3.95768 10.2917C4.39491 10.2917 4.74935 9.93727 4.74935 9.50004C4.74935 9.06282 4.39491 8.70837 3.95768 8.70837C3.52046 8.70837 3.16602 9.06282 3.16602 9.50004C3.16602 9.93727 3.52046 10.2917 3.95768 10.2917Z" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconMessageSquare() {
  /* Figma 5717:2026 message-square-01 — verbatim export. Rounded chat
     bubble with a tail/pointer in the bottom-left corner. The previous
     simpler path I'd drawn from memory was visibly different. */
  return (
    <svg width="15" height="15" viewBox="0 0 15 15" fill="none" aria-hidden>
      <path d="M1.875 4.875C1.875 3.8249 1.875 3.29985 2.07936 2.89877C2.25913 2.54596 2.54596 2.25913 2.89877 2.07936C3.29985 1.875 3.8249 1.875 4.875 1.875H10.125C11.1751 1.875 11.7001 1.875 12.1012 2.07936C12.454 2.25913 12.7409 2.54596 12.9206 2.89877C13.125 3.29985 13.125 3.8249 13.125 4.875V8.25C13.125 9.3001 13.125 9.82515 12.9206 10.2262C12.7409 10.579 12.454 10.8659 12.1012 11.0456C11.7001 11.25 11.1751 11.25 10.125 11.25H6.05234C5.66231 11.25 5.46729 11.25 5.28076 11.2883C5.11527 11.3222 4.95512 11.3784 4.80468 11.4553C4.63511 11.5419 4.48282 11.6637 4.17826 11.9074L2.68735 13.1001C2.42729 13.3082 2.29727 13.4122 2.18784 13.4123C2.09267 13.4124 2.00264 13.3691 1.94327 13.2948C1.875 13.2092 1.875 13.0427 1.875 12.7097V4.875Z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconMaximize() {
  /* Figma 5717:2036 maximize-02 — verbatim export. Four L-shaped corner
     brackets (NOT the four-diagonal-arrows variant I had before). Each
     bracket is the inside corner of a fullscreen / expand glyph. */
  return (
    <svg width="15" height="15" viewBox="0 0 15 15" fill="none" aria-hidden>
      <path d="M5 1.875H4.875C3.8249 1.875 3.29985 1.875 2.89877 2.07936C2.54596 2.25913 2.25913 2.54596 2.07936 2.89877C1.875 3.29985 1.875 3.8249 1.875 4.875V5M5 13.125H4.875C3.8249 13.125 3.29985 13.125 2.89877 12.9206C2.54596 12.7409 2.25913 12.454 2.07936 12.1012C1.875 11.7001 1.875 11.1751 1.875 10.125V10M13.125 5V4.875C13.125 3.8249 13.125 3.29985 12.9206 2.89877C12.7409 2.54596 12.454 2.25913 12.1012 2.07936C11.7001 1.875 11.1751 1.875 10.125 1.875H10M13.125 10V10.125C13.125 11.1751 13.125 11.7001 12.9206 12.1012C12.7409 12.454 12.454 12.7409 12.1012 12.9206C11.7001 13.125 11.1751 13.125 10.125 13.125H10" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconTrash() {
  /* Figma 5717:2030 trash-03 — lid + bin with two vertical lines. */
  return (
    <svg width="15" height="15" viewBox="0 0 15 15" fill="none" aria-hidden>
      <path d="M5.625 1.875H9.375M1.875 3.75H13.125M11.875 3.75L11.4367 10.3246C11.3709 11.311 11.3381 11.8042 11.125 12.1781C10.9374 12.5074 10.6545 12.7721 10.3135 12.9373C9.92623 13.125 9.43193 13.125 8.44334 13.125H6.55666C5.56807 13.125 5.07377 13.125 4.68646 12.9373C4.34547 12.7721 4.06256 12.5074 3.87499 12.1781C3.66194 11.8042 3.62906 11.311 3.5633 10.3246L3.125 3.75M6.25 6.5625V9.6875M8.75 6.5625V9.6875" stroke="currentColor" strokeWidth="1.1" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

export function IconLock({ size = 10 }: { size?: number }) {
  /* Padlock glyph — shown next to the "Built-in" badge so the read-only
     state is immediately legible without reading the label. Sized small
     (10px) to sit inside the 18px badge. */
  return (
    <svg width={size} height={size} viewBox="0 0 12 12" fill="none" aria-hidden>
      <path d="M2.25 5.5h7.5v4.25a.75.75 0 0 1-.75.75h-6a.75.75 0 0 1-.75-.75V5.5Z" stroke="currentColor" strokeWidth="1" strokeLinecap="round" strokeLinejoin="round" />
      <path d="M4 5.5V3.75a2 2 0 0 1 4 0V5.5" stroke="currentColor" strokeWidth="1" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

/* Origin badge — "Built-in" (with Lock glyph) for read-only skills shipped
   with the plugin, "Custom" for user-created entries in /.claude/skills.
   Built-in is tinted dimmer (pill bg + lock) so the lock + label read as a
   single "you can't edit this" affordance. Rendered inline beside the title
   for Custom skills, and in the right-hand action area (where the Install
   pill sits for user skills) for Built-in skills. */
function OriginBadge({ origin }: { origin: SkillListEntry['origin'] }) {
  const { t } = useT();
  const builtin = origin === 'builtin';
  return (
    <span
      title={builtin ? t('skills.origin.builtinTitle') : t('skills.catalog.userCreatedTitle')}
      style={{
        flexShrink: 0,
        display: 'inline-flex',
        alignItems: 'center',
        justifyContent: 'center',
        /* Same width for both labels so the kebab beside it lines up
           across Built-in and Custom rows. */
        minWidth: 68,
        boxSizing: 'border-box',
        gap: 4,
        height: 18,
        padding: '0 6px',
        borderRadius: 4,
        backgroundColor: builtin ? COLOR.pillBg : 'transparent',
        border: `1px solid ${COLOR.pillStroke}`,
        fontFamily: FONT_GEIST,
        fontWeight: 500,
        fontSize: 11,
        lineHeight: '14px',
        color: COLOR.textDim,
        whiteSpace: 'nowrap',
      }}
    >
      {builtin && (
        <span style={{ display: 'inline-flex', alignItems: 'center', color: COLOR.iconDimmest }}>
          <IconLock />
        </span>
      )}
      {builtin ? t('skills.origin.builtin') : t('skills.origin.custom')}
    </span>
  );
}

/* ── Card kebab popover — Figma 5717:2020 (139×107).
   Three actions in a column with 14px gap: Use in chat / See details /
   Remove. The last row is red (var(--accent-red) per Figma fill_OH60B5).
   Built-in skills are read-only, so they pass no `onRemove` and the
   popover renders the two remaining rows at 77px instead of 107px. */
interface KebabMenuProps {
  onClose: () => void;
  onUseInChat: () => void;
  onSeeDetails: () => void;
  /** Omitted for built-in skills — the Remove row is then not rendered. */
  onRemove?: () => void;
}

function KebabMenu({ onClose, onUseInChat, onSeeDetails, onRemove }: KebabMenuProps) {
  const { t } = useT();
  const ref = React.useRef<HTMLDivElement>(null);
  React.useEffect(() => {
    const onDocClick = (e: MouseEvent) => {
      if (ref.current && !ref.current.contains(e.target as Node)) onClose();
    };
    const onEsc = (e: KeyboardEvent) => {
      if (e.key === 'Escape') onClose();
    };
    document.addEventListener('mousedown', onDocClick);
    document.addEventListener('keydown', onEsc);
    return () => {
      document.removeEventListener('mousedown', onDocClick);
      document.removeEventListener('keydown', onEsc);
    };
  }, [onClose]);

  return (
    <div
      ref={ref}
      role="menu"
      /* Keep menu clicks off the card, whose own click toggles the skill. */
      onClick={(e) => e.stopPropagation()}
      style={{
        position: 'absolute',
        /* Anchor the popover to the kebab button: it sits just below
           the icon and aligns its right edge with the icon's right edge
           so it stays inside the panel even when the card is narrow. */
        top: 30,
        insetInlineEnd: 0,
        zIndex: 50,
        width: 139,
        /* 14px top/bottom inset + 14px gaps around 16px rows: three rows
           fill the 107 Figma height, two rows fill 77. */
        height: onRemove ? 107 : 77,
        boxSizing: 'border-box',
        backgroundColor: COLOR.menuBg,
        border: `1px solid ${COLOR.menuStroke}`,
        borderRadius: 8,
        /* Subtle drop shadow so the popover visibly floats above the
           card stack — matches image copy.png where the popover
           clearly sits on top of the cards behind it. Two-tier shadow
           (1px ambient + 12px soft) for an Untitled-UI feel. */
        boxShadow: 'none',
        fontFamily: FONT_GEIST,
        fontSize: 13,
        fontWeight: 500,
        lineHeight: '16px',
        /* Figma 5717:2034 — 14px top/bottom inset + 14px row gap puts
           the 3 rows at y=14 / 45 / 76 inside the 107-tall popover,
           matching the image.png reference. */
        padding: '14px 16px',
        display: 'flex',
        flexDirection: 'column',
        gap: 14,
      }}
    >
      <MenuRow icon={<IconMessageSquare />} label={t('skills.catalog.useInChat')}  onClick={onUseInChat} />
      <MenuRow icon={<IconMaximize />}      label={t('skills.catalog.seeDetails')}  onClick={onSeeDetails} />
      {/* Remove is offered for user-created skills only — built-ins ship
          with the plugin and the backend rejects deleting them (403). */}
      {onRemove && (
        <MenuRow icon={<IconTrash />}       label={t('common.remove')} danger onClick={onRemove} />
      )}
    </div>
  );
}

function MenuRow({
  icon, label, danger, onClick,
}: { icon: React.ReactNode; label: string; danger?: boolean; onClick: () => void }) {
  /* Match MediaGalleryPanel: color is driven from `.ewb-menu-row` /
     `.ewb-menu-row--danger` in globals.css with !important, since WP
     admin's button reset (`button[data-styled] { color: inherit }`)
     overrides inline `color` so React hover state wouldn't paint. */
  return (
    <button
      type="button"
      role="menuitem"
      data-styled
      className={`ewb-menu-row${danger ? ' ewb-menu-row--danger' : ''}`}
      onClick={onClick}
      style={{
        display: 'flex',
        alignItems: 'center',
        gap: 8,
        height: 16,
        padding: 0,
        background: 'transparent',
        border: 'none',
        cursor: 'pointer',
        textAlign: 'start',
      }}
    >
      <span style={{ display: 'inline-flex', width: 15, height: 15, alignItems: 'center', justifyContent: 'center', flexShrink: 0 }}>
        {icon}
      </span>
      <span style={{ whiteSpace: 'nowrap' }}>{label}</span>
    </button>
  );
}

/* Body message — shared loading / error / empty placeholder. Centered
   text inside the scrollable card region, matching the empty-state
   styles the seed-list version used. `tone="danger"` swaps to the
   menu-danger red so error states stand out. */
function BodyMessage({
  children,
  tone = 'normal',
}: { children: React.ReactNode; tone?: 'normal' | 'danger' }) {
  return (
    <div
      style={{
        display: 'flex',
        flexDirection: 'column',
        alignItems: 'center',
        justifyContent: 'center',
        gap: 8,
        height: '100%',
        minHeight: 200,
        padding: '40px 24px',
        textAlign: 'center',
        color: tone === 'danger' ? COLOR.menuDanger : COLOR.textDim,
        fontFamily: FONT_GEIST,
        fontWeight: 500,
        fontSize: 13,
        lineHeight: '16px',
      }}
    >
      <span style={{ color: tone === 'danger' ? COLOR.menuDanger : COLOR.iconDim }}>
        <IconStars />
      </span>
      <span>{children}</span>
    </div>
  );
}

/* ── Skill card. Flex row, 79px tall, B3-DM bg with 1px B6-DM stroke.
   The right-side CTA swaps based on the skill's installed state. */
interface SkillCardProps {
  skill: Skill;
  onRemove?: (skill: Skill) => void;
  onDetails: (skill: Skill) => void;
  /** Card click attaches the skill to the chat box, or removes it when it is
   *  already attached; the card shows the attached state. Off where the
   *  card sits inside a row with its own click (universal search). */
  toggleOnClick?: boolean;
}

// P6: the Install pill (onInstall/installing → skillsApi.duplicate) was wired
// but never rendered — every listed skill is already on disk, so there is no
// Install action. The dead plumbing has been removed.
export function SkillCard({ skill, onRemove, onDetails, toggleOnClick }: SkillCardProps) {
  const [menuOpen, setMenuOpen] = React.useState(false);
  const { t } = useT();
  const { attachSkill, attachedFiles, removeAttachedFile } = useChat();
  /* attachSkill keys the pill by skill name (`skill:<name>`), the same id
     the composer's @-picker uses. */
  const attachedId = `skill:${skill.title}`;
  const attached = attachedFiles.some((f) => f.id === attachedId);
  const toggle = () => (attached ? removeAttachedFile(attachedId) : attachSkill(skill.title, skill.description));

  return (
    <div
      className="ewb-skill-card"
      {...(toggleOnClick ? {
        role: 'button',
        tabIndex: 0,
        'aria-pressed': attached,
        title: attached ? t('skills.catalog.attachedTitle', { name: skill.title }) : t('skills.catalog.attachTitle', { name: skill.title }),
        onClick: toggle,
        onKeyDown: (e: React.KeyboardEvent) => {
          if (e.target === e.currentTarget && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); toggle(); }
        },
      } : {})}
      data-attached={toggleOnClick && attached ? 'true' : undefined}
      style={{
        position: 'relative',
        display: 'flex',
        alignItems: 'center',
        gap: 14,
        /* Figma 5717:1944 — fixed 79px card height. `flexShrink: 0` is
           required because the parent is a flex column with overflow:
           auto, and flex-shrink applies BEFORE overflow scrolls — so
           without this the cards collapse to ~50px to fit the viewport
           instead of overflowing into the scrollable region. */
        height: 79,
        flexShrink: 0,
        /* Figma 5717:1944 — 20px L padding (title at panel x=60, card
           at panel x=40), 20px R padding (kebab at panel x=792, card
           ends at x=920, ~128 right edge). Card is stroke-only with no
           fill — content sits directly on the panel bg. */
        padding: '0 20px',
        boxSizing: 'border-box',
        backgroundColor: toggleOnClick && attached ? COLOR.searchBg : 'transparent',
        border: `1px solid ${toggleOnClick && attached ? COLOR.textBright : COLOR.cardStroke}`,
        borderRadius: 10,
        cursor: toggleOnClick ? 'pointer' : undefined,
        /* Smooth border fade on hover, matching the Connectors tab's
           `transition-colors` so the hover reads the same across tabs (#631). */
        transition: 'border-color 0.15s ease, background-color 0.15s ease',
      }}
    >
      {/* Title + description — column flex, takes the remaining width.
          Figma 5717:1926 title at card-y=20 (h=20), 5717:1935
          description at card-y=42 (h=16) → 2px between them. The
          origin badge (Built-in / Custom) sits next to the title so
          users can tell at a glance whether a skill is read-only. */}
      <div style={{ flex: 1, minWidth: 0, display: 'flex', flexDirection: 'column', gap: 2 }}>
        <div style={{ display: 'flex', alignItems: 'center', gap: 8, minWidth: 0 }}>
          <div
            style={{
              fontFamily: FONT_GEIST,
              fontWeight: 500,
              fontSize: 15,
              lineHeight: '20px',
              color: COLOR.textBright,
              overflow: 'hidden',
              textOverflow: 'ellipsis',
              whiteSpace: 'nowrap',
              minWidth: 0,
              flexShrink: 1,
            }}
          >
            {skill.title}
          </div>
          {toggleOnClick && attached && (
            <span
              style={{
                flexShrink: 0,
                height: 18,
                padding: '0 6px',
                borderRadius: 4,
                backgroundColor: COLOR.pillBg,
                fontFamily: FONT_GEIST,
                fontWeight: 500,
                fontSize: 11,
                lineHeight: '18px',
                color: COLOR.textBright,
                whiteSpace: 'nowrap',
              }}
            >
              {t('skills.catalog.inChat')}
            </span>
          )}
          {/* Origin badge (Built-in / Custom) lives in the right-hand action
              area for BOTH origins now, so the title row stays clean. */}
          {/* Relative mtime — "3d ago" / "2h ago" so the user can scan
              freshness without opening the skill. */}
          {skill.mtime && (
            <span
              style={{
                flexShrink: 0,
                fontFamily: FONT_GEIST,
                fontWeight: 500,
                fontSize: 11,
                lineHeight: '14px',
                color: COLOR.iconDimmest,
                whiteSpace: 'nowrap',
              }}
            >
              {relativeTime(skill.mtime)}
            </span>
          )}
        </div>
        <div
          style={{
            fontFamily: FONT_GEIST,
            fontWeight: 500,
            fontSize: 13,
            lineHeight: '16px',
            color: COLOR.textDim,
            overflow: 'hidden',
            textOverflow: 'ellipsis',
            whiteSpace: 'nowrap',
          }}
          title={skill.description}
        >
          {skill.description}
        </div>
      </div>

      {/* Right side — dots-horizontal kebab + Install/Installed pill.
          The kebab renders on every card (per image.png) so users can
          reach "Use in chat" / "See details" (and "Remove" on
          user-created skills) regardless of install state. The popover
          is anchored to the kebab's OWN relative wrapper (not the row
          wrapper) so it opens directly below the dots with `right: 0`
          matching the kebab's right edge — Figma 5717:2020 places popover_right = kebab_right. */}
      <div style={{ display: 'flex', alignItems: 'center', gap: 12, flexShrink: 0 }}>
        <div style={{ position: 'relative', display: 'inline-flex' }}>
          <button
            type="button"
            data-styled
            className="ewb-skills-kebab"
            aria-label={t('skills.catalog.actions')}
            aria-haspopup="menu"
            aria-expanded={menuOpen}
            onClick={(e) => { e.stopPropagation(); setMenuOpen((v) => !v); }}
            style={{
              width: 24,
              height: 24,
              border: 'none',
              background: 'transparent',
              display: 'flex',
              alignItems: 'center',
              justifyContent: 'center',
              /* Figma 5717:1945 uses G0-DM (var(--text-placeholder)) for the dots stroke,
                 not G1-DM. Match it exactly so the kebab reads as the
                 dimmest interactive element on the card. */
              color: COLOR.iconDimmest,
              cursor: 'pointer',
              borderRadius: 6,
              padding: 0,
            }}
          >
            <IconDots />
          </button>

          {menuOpen && (
            <KebabMenu
              onClose={() => setMenuOpen(false)}
              onUseInChat={() => {
                setMenuOpen(false);
                /* Push a synthetic skill pill into the composer so the
                   user sees the same 262×86 horizontal pill as audio /
                   doc attachments — paints via ChatInput's existing
                   non-image attachment renderer. On send, sendMessage
                   peels the pill off and prepends `@<skill-id>` to the
                   prompt so the AI gets the explicit invocation. */
                attachSkill(skill.title, skill.description);
              }}
              onSeeDetails={() => { setMenuOpen(false); onDetails(skill); }}
              onRemove={
                skill.origin === 'builtin' || !onRemove
                  ? undefined
                  : () => { setMenuOpen(false); onRemove?.(skill); }
              }
            />
          )}
        </div>

        {/* Right-hand status/action. Built-in skills are read-only, so
            instead of an Install action they show the "Built-in" badge here
            (moved from beside the title). User skills keep the visual-only
            Install pill until a real catalog/registry backend lands — then
            swap the click handler back in. */}
        {/* Origin badge for BOTH built-in and custom skills. Every skill in
            this list is already present locally (user-created or shipped), so
            there is NO "Install" action — the badge simply labels the origin
            (Built-in / Custom). */}
        <OriginBadge origin={skill.origin} />
      </div>
    </div>
  );
}

/* ── Main panel ── */
export function SkillsCatalogPanel() {
  /* Handoff sub-permission: browsing and "Use in chat" stay; creating and
     removing skills can be withheld. */
  const canManage = useSubPermission('skills.manage');
  const { t: tr } = useT();
  const [query, setQuery] = React.useState('');
  React.useEffect(() => { prefetchCherry(); }, []);
  /* Show the sticky-header scroll fade ONLY once the list is scrolled
     (matches the Connectors tab) — hidden at the top so it never overlays
     the first card. */
  const stickyHeaderRef = React.useRef<HTMLDivElement>(null);
  const [scrolled, setScrolled] = React.useState(false);
  React.useEffect(() => {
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

  /* Universal-search "open this skill" handoff.
     NewTabLauncher publishes a focus target on the skillFocusBus the
     moment the user clicks a Skills hit; this panel consumes the
     pending target on mount and live-subscribes for the already-open
     case. Setting `query` to the skill's name pins the card list to
     that one row. Same pattern as MediaGalleryPanel's
     mediaFocusBus.consume() block. */
  React.useEffect(() => {
    const apply = (t: SkillFocusTarget) => setQuery(t.name);
    const pending = skillFocusBus.consume();
    if (pending) apply(pending);
    return skillFocusBus.subscribe(apply);
  }, []);

  /* Categories filter (Figma "image copy 6") — Categories chip opens a
     vertical menu of category labels; selecting one filters the cards
     down to skills whose title or description mentions any of that
     category's keywords. Selecting the same label again clears it
     (toggle behaviour). `null` = no filter active. */
  const [categoriesOpen, setCategoriesOpen] = React.useState(false);
  const [selectedCategory, setSelectedCategory] = React.useState<string | null>(null);
  /* List + loading + error come from the shared useSkills cache, so
     re-mounting the panel (tab switch back to Skills) is free — we read
     the existing cache instead of hitting the backend again. */
  const { skills: rawSkills, loading, refreshing, error: cacheError, refresh } = useSkills();
  const skills = React.useMemo<Skill[]>(
    () => (rawSkills || []).map(toSkill),
    [rawSkills],
  );
  /* Action failures (create, remove) go to the banner above the chat input;
     only a failed list load is shown in the list itself. */
  const setError = useSkillErrorBanner();
  const error = cacheError;

  /* "Remove" action wired through the kebab, which offers it for
     user-origin skills only. The built-in branch stays as a defensive
     guard — built-ins return 403 on delete, so surface that as an inline
     error and leave the row alone rather than failing silently.
     User-origin skills delete immediately + the list is refreshed. */
  const handleRemove = React.useCallback(async (skill: Skill) => {
    if (skill.origin === 'builtin') {
      setError(translate('skills.catalog.builtinCantRemove', { name: skill.title }));
      return;
    }
    try {
      await deleteSkill(skill.title);
    } catch (e) {
      setError(e instanceof Error ? e.message : translate('skills.error.delete'));
    }
  }, [setError]);

  /* P6: the Install flow (installingId/handleInstall → duplicateSkill) was
     never reachable from the UI — removed. */

  /* "See details" → open a new right-panel tab keyed by the skill's
     on-disk name. SkillViewerPanel handles the fetch + render; this
     panel just dispatches into ChatContext. (Per Figma 5721:2208 the
     detail view is its OWN pill in the tab strip, not an in-panel
     overlay.) */
  const { openSkillTab } = useChat();
  const openDetails = React.useCallback((skill: Skill) => {
    openSkillTab(skill.title);
  }, [openSkillTab]);

  /* "+ New skill" expands inline into a form so the user can type the
     skill slug (with live SKILL_NAME_RE validation) + an optional
     description, exactly like dev's editor-style SkillsPanel.
     `creatingDraft` null = collapsed row; object = expanded form. */
  const [creatingDraft, setCreatingDraft] = React.useState<
    | null
    | { name: string; description: string; instructions: string }
  >(null);
  const [creating, setCreating] = React.useState(false);
  /* Create failures go to the chat-input banner — writing them to the list's
     empty-state slot replaced every skill with the message. */
  const setCreateError = setError;
  const takenNames = React.useMemo(() => new Set(skills.map((s) => s.title)), [skills]);

  const startNewSkill = React.useCallback(() => {
    /* Pre-fill name with the next available slug so the user can press
       Create immediately if they don't want to type. */
    const taken = new Set(skills.map((s) => s.title));
    let candidate = 'new-skill';
    let suffix = 1;
    while (taken.has(candidate)) {
      candidate = `new-skill-${suffix++}`;
    }
    setCreatingDraft({ name: candidate, description: '', instructions: '' });
  }, [skills]);

  const cancelNewSkill = React.useCallback(() => {
    setCreatingDraft(null);
  }, []);

  const handleCreate = React.useCallback(async () => {
    if (creating || !creatingDraft) return;
    const slug = creatingDraft.name.trim();
    if (!SKILL_NAME_RE.test(slug)) {
      setCreateError(slugHint());
      return;
    }
    if (takenNames.has(slug)) {
      setCreateError(translate('skills.catalog.slugTaken', { slug }));
      return;
    }
    const instructions = creatingDraft.instructions.trim();
    if (!instructions) {
      setCreateError(translate('skills.catalog.instructionsRequired'));
      return;
    }
    const description = creatingDraft.description.trim()
      || 'One-line description of what this skill does.';
    setCreating(true);
    const starter =
      `---\nname: ${slug}\ndescription: ${description}\n---\n\n` +
      `# ${slug}\n\n${instructions}\n`;
    try {
      await createSkill(slug, starter);
      setCreatingDraft(null);
      openSkillTab(slug);
    } catch (e) {
      setCreateError(e instanceof Error ? e.message : translate('skills.catalog.createFailed'));
    } finally {
      setCreating(false);
    }
  }, [creating, creatingDraft, takenNames, openSkillTab, setCreateError]);

  /* Categories come from each skill's SKILL.md `category:` (returned by the
     list API). They used to be keyword matches on the description, which put
     composio-mcp under Forms ("platform") and left most skills in none. */
  const categories = React.useMemo(() => skillCategories(skills), [skills]);
  React.useEffect(() => {
    if (selectedCategory && !categories.includes(selectedCategory)) setSelectedCategory(null);
  }, [categories, selectedCategory]);

  const filtered = React.useMemo(
    () => filterSkills(skills, query, selectedCategory),
    [skills, query, selectedCategory],
  );

  return (
    <div
      className="settings-overlay-scroll"
      style={{
        /* `position: relative` anchors the SkillDetailOverlay's
           `position: absolute` to this container so the scrim covers
           only the Skills panel (not the entire app). */
        position: 'relative',
        fontFamily: FONT_GEIST,
        height: '100%',
        minHeight: 0,
        backgroundColor: COLOR.panelBg,
        scrollbarGutter: 'stable',
        /* Scroll lives on the OUTER panel so the scrollbar lane eats
           equally from the header row AND the card list below it.
           Previously the body had its own `overflowY: auto`, which
           shoved the cards ~12px to the left whenever the list grew
           past the viewport — image copy 7 marked that gap with a
           red line. Sticking the header below + scrolling here keeps
           every row's right edge in lock-step. */
        overflowY: 'auto',
      }}
    >
      {/* ── Header — search + Categories chip ──
          Figma 5717:1914 (search) + 5717:1915 (Categories chip):
            • Search at panel x=40, y=40 — i.e. 40px from panel top
              and 40px from panel left. Height 32, radius 6,
              fill B5-DM (var(--surface-composer)).
            • Categories at panel x=805, y=40, width 115, height 32 —
              same fill + radius. Pinned to the right with an 8px gap.
          Body cards start at panel y=92 → 20px gap below the search
          row. No horizontal divider in this frame, only the implicit
          breathing room from the body's padding-top. */}
      <div
        ref={stickyHeaderRef}
        style={{
          display: 'flex',
          gap: 8,
          padding: '40px 40px 20px',
          backgroundColor: COLOR.panelBg,
          /* Pin the header at the top of the scroll context (the outer
             panel) so it stays in view while the cards scroll behind
             it. Bg matches the panel so the cards don't peek through
             during the scroll. */
          position: 'sticky',
          top: 0,
          zIndex: 2,
        }}
      >
        <div
          style={{
            flex: 1,
            display: 'flex',
            alignItems: 'center',
            gap: 6,
            height: 32,
            padding: '0 9px',
            backgroundColor: COLOR.searchBg,
            borderRadius: 6,
            /* Figma 5717:1919 search-md uses var(--text-placeholder) (G0-DM), not the
               G1-DM I had before. Container color drives the icon's
               `currentColor` stroke. */
            color: COLOR.iconDimmest,
          }}
        >
          <IconSearch />
          <input
            type="text"
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            placeholder={tr('skills.catalog.searchPlaceholder')}
            style={{
              flex: 1,
              minWidth: 0,
              background: 'transparent',
              border: 'none',
              outline: 'none',
              color: COLOR.textDim,
              fontFamily: FONT_GEIST,
              fontWeight: 500,
              fontSize: 13,
              lineHeight: '16px',
              padding: 0,
            }}
          />
        </div>
        <button
          type="button"
          data-styled
          className="ewb-skills-refresh"
          onClick={() => { void refresh(); }}
          disabled={refreshing}
          aria-busy={refreshing}
          title={tr('skills.catalog.reloadTitle')}
          style={{
            flexShrink: 0,
            height: 32,
            padding: '0 10px',
            backgroundColor: COLOR.searchBg,
            borderRadius: 6,
            border: 'none',
            color: COLOR.textDim,
            fontFamily: FONT_GEIST,
            fontWeight: 500,
            fontSize: 13,
            lineHeight: '16px',
            cursor: refreshing ? 'default' : 'pointer',
            whiteSpace: 'nowrap',
          }}
        >
          {refreshing ? tr('skills.catalog.updating') : tr('skills.catalog.refresh')}
        </button>
        <div style={{ flexShrink: 0, position: 'relative' }}>
          <button
            type="button"
            data-styled
            className="ewb-skills-categories"
            onClick={() => setCategoriesOpen((o) => !o)}
            aria-expanded={categoriesOpen}
            aria-haspopup="menu"
            style={{
              display: 'inline-flex',
              alignItems: 'center',
              gap: 8,
              height: 32,
              padding: '0 10px',
              backgroundColor: COLOR.searchBg,
              borderRadius: 6,
              border: 'none',
              /* Chip text + icon share the same dim grey (#797979 / G1-DM)
                 even when a category is active. `currentColor` on
                 IconFilterLines means setting `color` here paints both
                 the label and the icon strokes. */
              color: COLOR.textDim,
              fontFamily: FONT_GEIST,
              fontWeight: 500,
              fontSize: 13,
              lineHeight: '16px',
              cursor: 'pointer',
              whiteSpace: 'nowrap',
            }}
          >
            <IconFilterLines />
            {selectedCategory !== null ? categoryLabel(selectedCategory) : tr('skills.catalog.categories')}
          </button>

          {categoriesOpen && (
            <>
              {/* Click trap — anywhere outside the popover dismisses it.
                  zIndex below the menu so the menu's own clicks land. */}
              <div
                onClick={() => setCategoriesOpen(false)}
                style={{ position: 'fixed', inset: 0, zIndex: 30 }}
              />
              {/* Vertical category list (Figma image copy 6.png) — sits
                  directly below the Categories chip, right-aligned to it.
                  Items stacked top to bottom, no icons, dim-grey labels;
                  the active category highlights brighter so users can
                  see the current filter at a glance. Mirrors the chip's
                  width so the menu reads as a continuation of the chip. */}
              <div
                role="menu"
                style={{
                  position: 'absolute',
                  /* Figma 5717:2201 — dropdown box.
                       • Sits 6px below the chip (chip bottom y=122,
                         dropdown top y=128).
                       • Width 115px, identical to the chip → 100% of
                         the relative wrapper so the menu inherits
                         whatever the chip currently measures.
                       • Fill B6-DM (var(--border-composer)) with a 1px B7-DM stroke,
                         6px corner radius.
                       • 14px top + bottom padding, 14px gap between
                         the four rows. Each row is Geist Medium 13/17
                         (17px tall). 14 + 4×17 + 3×14 + 14 = 138 →
                         matches the Figma height exactly. */
                  top: 'calc(100% + 6px)',
                  insetInlineEnd: 0,
                  /* At least the chip's width, wider when a label needs it —
                     a fixed 100% let long labels run past the edge. */
                  minWidth: '100%',
                  width: 'max-content',
                  paddingInlineEnd: 10,
                  backgroundColor: COLOR.menuBg,
                  border: `1px solid ${COLOR.menuStroke}`,
                  borderRadius: 6,
                  padding: '14px 0',
                  display: 'flex',
                  flexDirection: 'column',
                  gap: 14,
                  zIndex: 31,
                  boxSizing: 'border-box',
                }}
              >
                {/* "All" row — clears the filter. Always shown when a
                    category is currently selected so the user has an
                    obvious off-switch without having to click the same
                    row twice. */}
                {selectedCategory && (
                  <button
                    type="button"
                    data-styled
                    className="ewb-skills-category-row"
                    onClick={() => { setSelectedCategory(null); setCategoriesOpen(false); }}
                    style={{
                      textAlign: 'start',
                      /* Figma rows have 10px left inset, 0 vertical
                         padding — the parent `gap: 14` handles row
                         separation, and the text height itself is the
                         row height (17px). */
                      padding: '0 10px',
                      background: 'transparent',
                      border: 'none',
                      fontFamily: FONT_GEIST,
                      fontWeight: 500,
                      fontSize: 13,
                      lineHeight: '17px',
                      cursor: 'pointer',
                    }}
                  >
                    {tr('skills.catalog.allCategories')}
                  </button>
                )}
                {categories.map((label) => {
                  const isActive = label === selectedCategory;
                  return (
                    <button
                      key={label}
                      type="button"
                      data-styled
                      className="ewb-skills-category-row"
                      role="menuitem"
                      aria-current={isActive ? 'true' : undefined}
                      onClick={() => {
                        setSelectedCategory(isActive ? null : label);
                        setCategoriesOpen(false);
                      }}
                      style={{
                        textAlign: 'start',
                        /* Figma 5717:2202–5 — Geist Medium 13/17, 10px
                           left inset, no vertical padding. Color is
                           pinned via the .ewb-skills-category-row CSS
                           rule (WP admin's button[data-styled] reset
                           would otherwise eat the inline color). */
                        padding: '0 10px',
                        background: 'transparent',
                        border: 'none',
                        fontFamily: FONT_GEIST,
                        fontWeight: 500,
                        fontSize: 13,
                        lineHeight: '17px',
                        cursor: 'pointer',
                        whiteSpace: 'nowrap',
                      }}
                    >
                      {categoryLabel(label)}
                    </button>
                  );
                })}
              </div>
            </>
          )}
        </div>
        {/* Scroll fade — soft panel-bg→transparent gradient just below the
            pinned search row, shown ONLY once scrolled (matches Connectors).
            Hidden at the top so it never overlays the first card. */}
        {scrolled && (
          <div
            aria-hidden
            style={{
              position: 'absolute',
              left: 0,
              right: 0,
              top: '100%',
              height: 24,
              background: `linear-gradient(to bottom, ${COLOR.panelBg} 0%, rgba(23,23,23,0) 100%)`,
              pointerEvents: 'none',
            }}
          />
        )}
      </div>

      {/* ── Card list — Figma 5717:1944+ ──
          Cards start at panel y=92 (search ends at y=72 + 20px gap) and
          run at 40px L/R inset matching the header. Card stride in the
          design is 89px (79 card height + 10 gap), so gap=10px. The
          bottom 40px keeps the last card from butting against the
          Tasks bar. */}
      <div
        style={{
          /* Scrolling now happens on the outer panel — see the parent's
             `overflowY: auto` above. This inner wrapper just lays out
             the cards. Top padding moved into the sticky header's
             bottom-padding so we don't double up the 20px breathing
             room between the search row and the first card. */
          padding: '0 40px 40px',
          display: 'flex',
          flexDirection: 'column',
          gap: 10,
        }}
      >
        {/* Inline "+ New skill" — collapsed: a tappable row that
            expands into a name + description form. The form mirrors
            dev's SkillsPanel new-skill flow with live SKILL_NAME_RE
            validation. Auto-fills the name to the next free slug so
            the user can press Create immediately if they don't care. */}
        {!loading && creatingDraft === null && canManage && (
          <button
            type="button"
            data-styled
            className="ewb-skills-new-row"
            onClick={startNewSkill}
            style={{
              display: 'flex',
              alignItems: 'center',
              gap: 10,
              height: 79,
              flexShrink: 0,
              padding: '0 20px',
              boxSizing: 'border-box',
              backgroundColor: 'transparent',
              border: `1px dashed ${COLOR.cardStroke}`,
              borderRadius: 10,
              color: COLOR.textHeading,
              fontFamily: FONT_GEIST,
              fontWeight: 500,
              fontSize: 15,
              lineHeight: '20px',
              cursor: 'pointer',
              textAlign: 'start',
            }}
            title={tr('skills.catalog.createTitle')}
          >
            <span
              style={{
                width: 32,
                height: 32,
                flexShrink: 0,
                borderRadius: 8,
                backgroundColor: COLOR.pillBg,
                border: `1px solid ${COLOR.pillStroke}`,
                display: 'inline-flex',
                alignItems: 'center',
                justifyContent: 'center',
                color: COLOR.textHeading,
              }}
            >
              <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden>
                <path d="M8 3.333V12.667M3.333 8H12.667" stroke="currentColor" strokeWidth="1.4" strokeLinecap="round" strokeLinejoin="round" />
              </svg>
            </span>
            <span style={{ flex: 1, minWidth: 0 }}>
              {tr('skills.newSkill')}
              <div
                style={{
                  marginTop: 2,
                  fontSize: 13,
                  lineHeight: '16px',
                  color: COLOR.textDim,
                  fontWeight: 500,
                  whiteSpace: 'nowrap',
                  overflow: 'hidden',
                  textOverflow: 'ellipsis',
                }}
              >
                {tr('skills.catalog.newSkillHint')}
              </div>
            </span>
          </button>
        )}

        {!loading && creatingDraft !== null && (
          <NewSkillForm
            draft={creatingDraft}
            creating={creating}
            taken={takenNames}
            onChange={(patch) => setCreatingDraft((d) => (d ? { ...d, ...patch } : d))}
            onCancel={cancelNewSkill}
            onCreate={handleCreate}
          />
        )}

        {loading ? (
          <BodyMessage>{tr('skills.catalog.loading')}</BodyMessage>
        ) : error ? (
          <BodyMessage tone="danger">{error}</BodyMessage>
        ) : filtered.length === 0 ? (
          <BodyMessage>
            {query.trim()
              ? tr('skills.catalog.noSearchMatch')
              : selectedCategory
                ? tr('skills.catalog.noCategoryMatch')
                : tr('skills.catalog.empty')}
          </BodyMessage>
        ) : (
          filtered.map((s) => (
            <SkillCard
              key={s.id}
              skill={s}
              toggleOnClick
              onRemove={canManage ? handleRemove : undefined}
              onDetails={openDetails}
            />
          ))
        )}
      </div>

      {/* Bottom scroll fade — skill cards fade out at the bottom of the list as
          it scrolls, matching the chat input. A sticky 0-height anchor pins it
          to the panel viewport bottom; the gradient overlays upward over the
          last visible cards. pointer-events:none keeps the cards clickable. */}
      <div aria-hidden style={{ position: 'sticky', bottom: 0, height: 0, zIndex: 2, pointerEvents: 'none' }}>
        <div
          style={{
            position: 'absolute',
            left: 0,
            right: 0,
            bottom: 0,
            height: 56,
            background: `linear-gradient(to top, ${COLOR.panelBg} 0%, rgba(23,23,23,0) 100%)`,
            pointerEvents: 'none',
          }}
        />
      </div>

    </div>
  );
}

/* The in-panel overlay used to live here (Figma 5717:1860 detail
   modal). It has been replaced by SkillViewerPanel which mounts as a
   right-panel tab — see openSkillTab() above. */

/* ── New-skill inline form ──
   Mirrors dev's editor-style "new-skill" mode: name + description
   inputs with live kebab-case validation. Sits in the cards list as
   a card-shaped form (same 1px stroke + radius 10 as skill cards). */
interface NewSkillFormProps {
  draft: { name: string; description: string; instructions: string };
  creating: boolean;
  /** Existing skill names — a clash turns the Slug field red. */
  taken: ReadonlySet<string>;
  onChange: (patch: Partial<{ name: string; description: string; instructions: string }>) => void;
  onCancel: () => void;
  onCreate: () => void;
}

/* The form only marks a bad slug (red border); the reason is shown in the
   error banner above the chat input when Create is clicked (handleCreate). */
function NewSkillForm({ draft, creating, taken, onChange, onCancel, onCreate }: NewSkillFormProps) {
  const { t } = useT();
  const trimmed = draft.name.trim();
  const nameInvalid = !!trimmed && (!SKILL_NAME_RE.test(trimmed) || taken.has(trimmed));
  const createDisabled = creating || !trimmed;

  return (
    <div
      style={{
        flexShrink: 0,
        display: 'flex',
        flexDirection: 'column',
        gap: 10,
        padding: 16,
        boxSizing: 'border-box',
        backgroundColor: 'transparent',
        border: `1px dashed ${COLOR.cardStroke}`,
        borderRadius: 10,
        fontFamily: FONT_GEIST,
      }}
    >
      <div style={{ fontSize: 13, fontWeight: 500, color: COLOR.textHeading }}>
        {t('skills.catalog.form.heading')}
      </div>
      {/* Name input — live kebab-case validation. */}
      <div>
        <label
          style={{
            display: 'block',
            marginBottom: 4,
            fontSize: 11,
            fontWeight: 500,
            color: COLOR.textDim,
          }}
        >
          {t('skills.catalog.form.slugLabel')}
        </label>
        <input
          type="text"
          value={draft.name}
          onChange={(e) => onChange({ name: e.target.value })}
          spellCheck={false}
          autoFocus
          placeholder="my-skill"
          style={{
            width: '100%',
            height: 32,
            padding: '0 10px',
            backgroundColor: COLOR.searchBg,
            border: `1px solid ${nameInvalid ? COLOR.menuDanger : COLOR.pillStroke}`,
            borderRadius: 6,
            outline: 'none',
            fontFamily: 'Menlo, Consolas, "Courier New", monospace',
            fontSize: 13,
            color: COLOR.textHeading,
          }}
        />
      </div>
      {/* Description input — optional; fed into SKILL.md frontmatter. */}
      <div>
        <label
          style={{
            display: 'block',
            marginBottom: 4,
            fontSize: 11,
            fontWeight: 500,
            color: COLOR.textDim,
          }}
        >
          {t('skills.catalog.form.descriptionLabel')}
        </label>
        <input
          type="text"
          value={draft.description}
          onChange={(e) => onChange({ description: e.target.value })}
          spellCheck={false}
          placeholder={t('skills.catalog.form.descriptionPlaceholder')}
          style={{
            width: '100%',
            height: 32,
            padding: '0 10px',
            backgroundColor: COLOR.searchBg,
            border: `1px solid ${COLOR.pillStroke}`,
            borderRadius: 6,
            outline: 'none',
            fontFamily: FONT_GEIST,
            fontSize: 13,
            color: COLOR.textHeading,
          }}
        />
      </div>
      {/* Instructions — required. This is the SKILL.md body: what the
          agent should actually do. Without it the skill is created but
          incomplete, so Create stays disabled until this is non-empty. */}
      <div>
        <label
          style={{
            display: 'block',
            marginBottom: 4,
            fontSize: 11,
            fontWeight: 500,
            color: COLOR.textDim,
          }}
        >
          {t('skills.catalog.form.instructionsLabel')}
        </label>
        <textarea
          value={draft.instructions}
          onChange={(e) => onChange({ instructions: e.target.value })}
          spellCheck={false}
          rows={5}
          placeholder={t('skills.catalog.form.instructionsPlaceholder')}
          style={{
            width: '100%',
            minHeight: 90,
            padding: '8px 10px',
            backgroundColor: COLOR.searchBg,
            border: `1px solid ${COLOR.pillStroke}`,
            borderRadius: 6,
            outline: 'none',
            resize: 'vertical',
            fontFamily: FONT_GEIST,
            fontSize: 13,
            lineHeight: '18px',
            color: COLOR.textHeading,
            boxSizing: 'border-box',
          }}
        />
      </div>
      <div style={{ display: 'flex', gap: 6, justifyContent: 'flex-end' }}>
        <button
          type="button"
          data-styled
          onClick={onCancel}
          disabled={creating}
          data-skill-form-action="cancel"
          style={{
            height: 28,
            padding: '0 12px',
            backgroundColor: 'transparent',
            border: `1px solid ${COLOR.pillStroke}`,
            borderRadius: 6,
            fontFamily: FONT_GEIST,
            fontWeight: 500,
            fontSize: 12,
            color: COLOR.textBright,
            cursor: creating ? 'default' : 'pointer',
            /* Hover colours live in globals.css ([data-skill-form-action]):
               inline styles can't express :hover, and WP admin's button
               reset would beat a plain utility class. */
            transition: 'background-color 140ms ease, color 140ms ease',
          }}
        >
          {t('common.cancel')}
        </button>
        <button
          type="button"
          data-styled
          onClick={onCreate}
          disabled={createDisabled}
          aria-busy={creating}
          data-skill-form-action="create"
          style={{
            height: 28,
            padding: '0 12px',
            backgroundColor: COLOR.pillBg,
            border: `1px solid ${COLOR.pillStroke}`,
            borderRadius: 6,
            fontFamily: FONT_GEIST,
            fontWeight: 500,
            fontSize: 12,
            color: COLOR.textHeading,
            cursor: createDisabled ? 'default' : 'pointer',
            opacity: createDisabled ? 0.55 : 1,
            transition: 'background-color 140ms ease, color 140ms ease, opacity 140ms ease',
          }}
        >
          {creating ? t('skills.creating') : t('skills.create')}
        </button>
      </div>
    </div>
  );
}
