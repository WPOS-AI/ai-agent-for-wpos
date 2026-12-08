import * as React from 'react';
import { t as translate } from '../../i18n';
import { useT } from '../../i18n/react';

/**
 * DocFileDropdown — the file-switcher popover for the DocViewer's filename
 * pill. It mirrors the Preview tab's URL-pill dropdown (PreviewUrlDropdown):
 * a 32px search row over the pill, a tabs strip, and a scrollable file list —
 * same card bg, borders, tab styling, and row treatment.
 *
 * Where the Preview dropdown lists site pages (Pages / Components / Posts),
 * this one lists the open document tabs grouped by file kind:
 *   • Docs  — *.md / *.markdown / *.txt / *.rtf
 *   • PDFs  — *.pdf
 *   • Data  — everything else (json / csv / code / …)
 *
 * Only groups with an open file render a tab, and it opens on the tab that
 * holds the active doc. Hovering a row shows its relative "opened" time on
 * the right of the row (matching the Preview dropdown's "39m ago"). Selecting
 * a row switches the active doc tab (parent calls setActiveDocId).
 */

export interface DocEntry {
  id: string;
  path: string;
  name: string;
  /** Epoch ms when the doc tab was opened — drives the "1h ago" label. */
  openedAt?: number;
  /** Tab this entry belongs to. When set, overrides the per-extension
   *  grouping below — used so every image extension (jpg/png/gif/webp/…)
   *  shares one "Images" tab instead of fragmenting into Jpg/Png/Gif/…,
   *  same for "Videos" and "Audio". Docs (pdf/md/txt/docx/…) still group
   *  per-extension when this is omitted. */
  group?: string;
}

// Docs (pdf/md/txt/docx/csv/…) each get their OWN tab so e.g. a .txt no
// longer hides under a shared "Md" group with .md/.rtf. Images/Videos/Audio
// instead group as a whole kind (via DocEntry.group) — see docGroupOf below.
// 'all' isn't a real file-kind group — it's a pseudo-tab shown first whenever
// 2+ real groups are present, so opening any one doc still reveals every other
// (kanban #906/#909 follow-up: the user should see every doc immediately after
// opening any one of them, not just the ones sharing its file kind).
type TabKey = string; // a lowercase file extension, 'images'/'videos'/'audio', or 'all'

// Preferred left-to-right order; any other extension sorts in after these,
// alphabetically (see groupsPresent).
const GROUP_ORDER = [
  'pdf', 'md', 'markdown', 'txt', 'rtf', 'doc', 'docx',
  'csv', 'xlsx', 'xls', 'ods', 'odt', 'ppt', 'pptx', 'json',
  'images', 'videos', 'audio',
];

/** The tab a file belongs to — `group` when set (images/videos/audio),
 *  else its lowercase extension (or 'file' if none). */
export function docGroupOf(entry: { name: string; group?: string }): string {
  if (entry.group) return entry.group;
  const m = /\.([a-z0-9]+)$/i.exec(entry.name.trim());
  return m ? m[1].toLowerCase() : 'file';
}

/** Tab label — the extension with its first letter capitalised (pdf → Pdf). */
function groupLabel(g: TabKey): string {
  if (g === 'all') return translate('docs.picker.tabAll');
  if (g === 'images') return translate('docs.picker.tabImages');
  if (g === 'videos') return translate('docs.picker.tabVideos');
  if (g === 'audio') return translate('docs.picker.tabAudio');
  return g.charAt(0).toUpperCase() + g.slice(1);
}

/* Colors — verbatim from PreviewUrlDropdown so the two pickers read identical. */
const CARD_BG = 'var(--surface-composer)';
const BORDER = 'var(--surface-hover)';
const ROW_ACTIVE_BG = 'var(--border-composer)';
const TEXT_PRIMARY = 'var(--text-placeholder)';
const TEXT_ACTIVE = 'var(--text-muted)';
const TEXT_INACTIVE = '#797979';
const TEXT_MUTED = 'var(--text-placeholder)';

/* Mirrors PagePreviewPanel.relativeTime / PreviewUrlDropdown's label style. */
function relativeTime(ts: number): string | undefined {
  if (!Number.isFinite(ts) || ts <= 0) return undefined;
  const diff = Math.max(0, Date.now() - ts);
  const m = Math.floor(diff / 60000);
  if (m < 1) return translate('docs.picker.justNow');
  if (m < 60) return translate('docs.picker.minutesAgo', { n: m });
  const h = Math.floor(m / 60);
  if (h < 24) return translate('docs.picker.hoursAgo', { n: h });
  const d = Math.floor(h / 24);
  if (d < 7) return translate('docs.picker.daysAgo', { n: d });
  const w = Math.floor(d / 7);
  if (w < 4) return translate('docs.picker.weeksAgo', { n: w });
  const mo = Math.floor(d / 30);
  if (mo < 12) return translate('docs.picker.monthsAgo', { n: mo });
  return translate('docs.picker.yearsAgo', { n: Math.floor(d / 365) });
}

function IconSearch() {
  return (
    <svg width="14" height="14" viewBox="0 0 14 14" fill="none" aria-hidden>
      <path d="M12.25 12.25L9.7125 9.7125M11.0833 6.41667C11.0833 8.994 8.994 11.0833 6.41667 11.0833C3.83934 11.0833 1.75 8.994 1.75 6.41667C1.75 3.83934 3.83934 1.75 6.41667 1.75C8.994 1.75 11.0833 3.83934 11.0833 6.41667Z" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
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

function IconFile() {
  return (
    <svg width="14" height="14" viewBox="0 0 14 14" fill="none" aria-hidden>
      <path d="M3.5 1.75h4.083l3.21 3.5v6.417a.875.875 0 0 1-.876.875H3.5a.875.875 0 0 1-.875-.875V2.625A.875.875 0 0 1 3.5 1.75z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
      <path d="M7.583 1.75v3.208a.292.292 0 0 0 .292.292h2.918" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function useDismiss(open: boolean, onClose: () => void, ref: React.RefObject<HTMLElement>) {
  React.useEffect(() => {
    if (!open) return;
    const onMouseDown = (e: MouseEvent) => {
      if (ref.current && !ref.current.contains(e.target as Node)) onClose();
    };
    const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape') onClose(); };
    document.addEventListener('mousedown', onMouseDown);
    document.addEventListener('keydown', onKey);
    return () => {
      document.removeEventListener('mousedown', onMouseDown);
      document.removeEventListener('keydown', onKey);
    };
  }, [open, onClose, ref]);
}

interface Props {
  open: boolean;
  onClose: () => void;
  docs: DocEntry[];
  activeId: string | null;
  onSelect: (id: string) => void;
}

export function DocFileDropdown({ open, onClose, docs, activeId, onSelect }: Props) {
  const { t } = useT();
  const rootRef = React.useRef<HTMLDivElement>(null);
  const inputRef = React.useRef<HTMLInputElement>(null);
  const [tab, setTab] = React.useState<TabKey>('all');
  const [query, setQuery] = React.useState('');
  const [hoveredId, setHoveredId] = React.useState<string | null>(null);
  useDismiss(open, onClose, rootRef);

  /* Which extensions actually have a file → only those get a tab. Common kinds
     lead in GROUP_ORDER; anything else follows, alphabetically. */
  const groupsPresent = React.useMemo<string[]>(() => {
    const present = [...new Set(docs.map((d) => docGroupOf(d)))];
    return present.sort((a, b) => {
      const ia = GROUP_ORDER.indexOf(a);
      const ib = GROUP_ORDER.indexOf(b);
      if (ia !== -1 && ib !== -1) return ia - ib;
      if (ia !== -1) return -1;
      if (ib !== -1) return 1;
      return a.localeCompare(b);
    });
  }, [docs]);

  /* Tab strip: "All" only earns a slot once there's actually more than one
     kind to combine — a single-group case (e.g. every doc opened so far is
     a .md) would make "All" a pointless duplicate of the one real tab. */
  const tabsPresent = React.useMemo<TabKey[]>(
    () => (groupsPresent.length > 1 ? ['all', ...groupsPresent] : [...groupsPresent]),
    [groupsPresent],
  );

  /* On open: reset search, default to "All" whenever it's available so
     every doc across every kind is visible immediately — falls back to
     the active doc's own group (or the first present tab) when there's
     only one kind open, same as before. */
  React.useEffect(() => {
    if (!open) return;
    setQuery('');
    setHoveredId(null);
    setTab(tabsPresent.includes('all') ? 'all' : (tabsPresent[0] ?? 'all'));
    requestAnimationFrame(() => inputRef.current?.focus());
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open]);

  const filtered = React.useMemo(
    () => docs
      .filter((d) => tab === 'all' || docGroupOf(d) === tab)
      .filter((d) => d.name.toLowerCase().includes(query.toLowerCase())),
    [docs, tab, query],
  );

  const selected = docs.find((d) => d.id === activeId) ?? filtered[0] ?? docs[0];
  /* Hovered row drives the right-pane preview, falling back to the selected
     doc — exactly like the Preview dropdown's highlight-follows-cursor. */
  const previewDoc = (hoveredId && docs.find((d) => d.id === hoveredId)) || selected;

  return (
    <>
      <div
        aria-hidden
        style={{
          position: 'fixed',
          inset: 0,
          backgroundColor: 'rgba(0, 0, 0, 0.38)',
          zIndex: 55,
          opacity: open ? 1 : 0,
          transition: open ? 'opacity 220ms cubic-bezier(.2,.8,.2,1)' : 'opacity 160ms ease',
          pointerEvents: open ? 'auto' : 'none',
        }}
      />
      <div
        ref={rootRef}
        role="dialog"
        aria-label={t('docs.picker.label')}
        aria-hidden={!open}
        style={{
          position: 'absolute',
          // Anchor under the filename pill — strip's 9px top / 12px side
          // padding, mirroring PreviewUrlDropdown's top:9 / left:12 / right:12.
          top: 9,
          left: 12,
          right: 12,
          zIndex: 60,
          backgroundColor: CARD_BG,
          border: open ? `1px solid ${BORDER}` : '1px solid transparent',
          borderRadius: 6,
          overflow: 'hidden',
          display: 'flex',
          flexDirection: 'column',
          height: open ? `min(337px, calc(100dvh - 80px))` : 32,
          maxHeight: open ? `min(337px, calc(100dvh - 80px))` : 32,
          opacity: open ? 1 : 0,
          transform: open ? 'translateY(0) scale(1)' : 'translateY(-2px) scale(0.985)',
          transformOrigin: 'top',
          transition: open
            ? 'height 320ms cubic-bezier(.2,.8,.2,1), max-height 320ms cubic-bezier(.2,.8,.2,1), opacity 180ms ease 40ms, transform 280ms cubic-bezier(.2,.8,.2,1), border-color 200ms ease'
            : 'height 220ms cubic-bezier(.4,0,.2,1), max-height 220ms cubic-bezier(.4,0,.2,1), opacity 140ms ease, transform 220ms cubic-bezier(.4,0,.2,1), border-color 160ms ease',
          pointerEvents: open ? 'auto' : 'none',
          fontFamily: 'Geist, Inter Tight, ui-sans-serif, system-ui',
        }}
      >
        {/* Search row — overlays / replaces the pill. */}
        <div
          style={{
            height: 32,
            display: 'flex',
            alignItems: 'center',
            gap: 6,
            padding: '0 9px',
            flexShrink: 0,
            borderBottom: `1px solid ${BORDER}`,
          }}
        >
          <span style={{ display: 'inline-flex', flexShrink: 0, color: TEXT_INACTIVE }}>
            <IconSearch />
          </span>
          <input
            ref={inputRef}
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            placeholder={selected?.name || t('docs.picker.searchPlaceholder')}
            className="preview-url-dropdown-input"
            style={{
              flex: 1,
              minWidth: 0,
              background: 'transparent',
              border: 'none',
              outline: 'none',
              color: TEXT_PRIMARY,
              fontFamily: 'inherit',
              fontWeight: 500,
              fontSize: 13,
              lineHeight: '16px',
              padding: 0,
            }}
          />
          <button
            type="button"
            data-styled
            onClick={onClose}
            aria-label={t('docs.picker.close')}
            style={{
              display: 'inline-flex',
              alignItems: 'center',
              justifyContent: 'center',
              width: 18,
              height: 18,
              background: 'transparent',
              border: 'none',
              padding: 0,
              cursor: 'pointer',
              color: TEXT_PRIMARY,
              flexShrink: 0,
            }}
          >
            <IconChevronUp />
          </button>
        </div>

        {/* Body — single-column file list. */}
        <div style={{ flex: 1, display: 'flex', minHeight: 0 }}>
          <div
            style={{
              flex: '1 1 0',
              display: 'flex',
              flexDirection: 'column',
              minWidth: 0,
            }}
          >
            {/* Tabs strip — "All" (when 2+ kinds are open) plus one per
                present group (Docs / PDFs / Data). */}
            <div
              style={{
                height: 32,
                display: 'flex',
                alignItems: 'center',
                gap: 18,
                paddingInlineStart: 18,
                flexShrink: 0,
                borderBottom: `1px solid ${BORDER}`,
              }}
            >
              {tabsPresent.map((g) => {
                const active = tab === g;
                return (
                  <button
                    key={g}
                    type="button"
                    data-styled
                    onClick={() => { setTab(g); setQuery(''); setHoveredId(null); }}
                    /* `.preview-tab` forces the tab color + active underline via
                       !important — inline color is stripped by WP admin's button
                       reset (same fix the Preview dropdown's tabs use). */
                    className={`preview-tab ${active ? 'preview-tab--active' : ''}`}
                    style={{
                      cursor: 'pointer',
                      padding: 0,
                      // Auto-width — tabs are now per-extension and dynamic, so
                      // a fixed width can't be pre-baked for every kind.
                      flex: '0 0 auto',
                      whiteSpace: 'nowrap',
                      textAlign: 'start',
                      fontFamily: 'inherit',
                      fontSize: 13,
                      lineHeight: '16px',
                      fontWeight: 500,
                      transition: 'color 120ms',
                    }}
                  >
                    {groupLabel(g)}
                  </button>
                );
              })}
            </div>

            {/* File list. */}
            <div
              className="preview-page-list"
              style={{
                flex: 1,
                overflowY: 'auto',
                padding: '14px 9px',
                display: 'flex',
                flexDirection: 'column',
                gap: 4,
                minHeight: 0,
                WebkitMaskImage:
                  'linear-gradient(to bottom, transparent 0, #000 18px, #000 calc(100% - 18px), transparent 100%)',
                maskImage:
                  'linear-gradient(to bottom, transparent 0, #000 18px, #000 calc(100% - 18px), transparent 100%)',
              }}
            >
              {filtered.length === 0 && (
                <div style={{ color: TEXT_MUTED, fontSize: 13, padding: '6px 9px' }}>
                  {query ? t('docs.picker.noMatches') : t('docs.picker.noFiles')}
                </div>
              )}
              {filtered.map((d) => {
                /* Active/hover treatment travels with the cursor (matches the
                   Preview dropdown). The relative "opened" time shows on that
                   row, right-aligned — NOT a close icon. */
                const isActive = !!previewDoc && d.id === previewDoc.id;
                const time = d.openedAt ? relativeTime(d.openedAt) : undefined;
                const showTime = isActive && !!time;
                return (
                  <button
                    key={d.id}
                    type="button"
                    data-styled
                    className="preview-page-row"
                    onClick={(e) => { onSelect(d.id); e.currentTarget.blur(); onClose(); }}
                    onMouseEnter={() => setHoveredId(d.id)}
                    onFocus={() => setHoveredId(d.id)}
                    onMouseLeave={() => setHoveredId((prev) => (prev === d.id ? null : prev))}
                    data-active={isActive ? 'true' : undefined}
                    style={{
                      display: 'flex',
                      alignItems: 'center',
                      gap: 6,
                      height: 28,
                      padding: '0 9px',
                      borderRadius: 5,
                      cursor: 'pointer',
                      textAlign: 'start',
                      fontFamily: 'inherit',
                      fontSize: 13,
                      lineHeight: '16px',
                      fontWeight: 500,
                      flexShrink: 0,
                      minWidth: 0,
                      background: isActive ? ROW_ACTIVE_BG : 'transparent',
                      border: 'none',
                      color: isActive ? TEXT_ACTIVE : TEXT_INACTIVE,
                      transition: 'background-color 120ms, color 120ms',
                    }}
                  >
                    <span style={{ display: 'inline-flex', flexShrink: 0, color: 'currentColor' }}>
                      <IconFile />
                    </span>
                    <span
                      style={{
                        flex: 1,
                        minWidth: 0,
                        whiteSpace: 'nowrap',
                        overflow: 'hidden',
                        textOverflow: 'ellipsis',
                      }}
                    >
                      {d.name}
                    </span>
                    {showTime && (
                      <span
                        style={{
                          color: TEXT_MUTED,
                          fontSize: 11,
                          lineHeight: '16px',
                          fontWeight: 500,
                          flexShrink: 0,
                        }}
                      >
                        {time}
                      </span>
                    )}
                  </button>
                );
              })}
            </div>
          </div>
        </div>
      </div>
    </>
  );
}
