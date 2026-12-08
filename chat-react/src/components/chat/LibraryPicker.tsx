import * as React from 'react';
import { ScrollFadeList } from './ScrollFadeList';
import { PickerCollapseButton } from './PickerCollapseButton';
import { useDismissOnOutside } from './useDismissOnOutside';
import { Check, FileText, Film, Search, Type as TypeIcon } from 'lucide-react';
import { useSiteMedia, type SiteMedia } from '../../hooks/useSiteMedia';
import { useT } from '../../i18n/react';

/* Newest first, and capped PER SECTION: this is a quick pick above the
   composer, not the library. Capping the whole list instead let one crowded
   kind bury every other: 45 images ate the entire budget and the single font
   below them was not dropped from its row, it lost the whole row. A cap per
   section cannot do that - the rarest kind still gets its own space.
   One file per row and the strip scrolls down, so this keeps a crowded
   section to a sensible length. */
const MAX_PER_SECTION = 24;

type Kind = 'image' | 'video' | 'audio' | 'doc' | 'font';

const FONT_RE = /\.(woff2?|ttf|otf|eot)$/i;
/* The only documents with a page to show. Everything else keeps its glyph. */
const PREVIEWABLE_DOC_RE = /\.(pdf|md|markdown)$/i;
const MARKDOWN_RE = /\.(md|markdown)$/i;

function kindOf(m: SiteMedia): Kind {
  const mime = m.mimeType || '';
  if (mime.startsWith('image/')) return 'image';
  if (mime.startsWith('video/')) return 'video';
  if (mime.startsWith('audio/')) return 'audio';
  if (mime.startsWith('font/') || FONT_RE.test(m.filename || '')) return 'font';
  return 'doc';
}

const SECTIONS: readonly { kind: Kind; labelKey: string }[] = [
  { kind: 'image', labelKey: 'composer.library.sectionLibrary' },
  { kind: 'doc', labelKey: 'composer.library.sectionDocuments' },
  /* No video row, and no audio row: both are things you play, not things
     you hand to the model, and a 18MB mp4 on a message is a bad accident
     to make one click away. Both stay reachable from the media panel. */
  { kind: 'font', labelKey: 'composer.library.sectionFonts' },
];

const GLYPH: Record<Exclude<Kind, 'image'>, React.ReactNode> = {
  video: <Film size={18} strokeWidth={1.75} />,
  audio: <FileText size={18} strokeWidth={1.75} />,
  font: <TypeIcon size={18} strokeWidth={1.75} />,
  doc: <FileText size={18} strokeWidth={1.75} />,
};

/* The second line of a row: the file's type, and its size when WP knows it
   (0 before WP 5.9 or with no metadata), e.g. "PNG · 240 KB". */
function detailOf(m: SiteMedia): string {
  const ext = (m.filename || '').split('.').pop() || '';
  const type = ext && ext !== m.filename ? ext.toUpperCase() : (m.mimeType.split('/')[1] || '').toUpperCase();
  const b = m.filesize;
  const size = !b ? '' : b < 1024 ? `${b} B` : b < 1024 * 1024 ? `${Math.round(b / 1024)} KB` : `${(b / (1024 * 1024)).toFixed(1)} MB`;
  return [type, size].filter(Boolean).join(' · ');
}

/**
 * The library strip above the composer: the actual files, one per row, rather
 * than a list of categories to drill into. Each row has a small preview (the
 * image, a document's page, or a glyph when there is no useful picture), the
 * filename, and its type and size.
 *
 * Clicking one fetches the asset and hands it to the composer's normal file
 * ingest, the same path the Files panel "Use in chat" takes, so the pill, the
 * de-dup and the upload behaviour are all the existing ones.
 */
/* Markdown has no server-rendered page image the way a PDF does, so the
   preview is the file's own first lines, set small enough to read as a page
   of text rather than as a caption. Falls back to whatever the tile would
   have shown while it loads, and for good if the fetch fails, so a missing
   preview is never worse than no preview. */
function MarkdownThumb({ url, children }: { url: string; children: React.ReactNode }) {
  const [text, setText] = React.useState('');

  React.useEffect(() => {
    let live = true;
    fetch(url)
      .then((r) => r.text())
      /* Only the opening: the tile is 72px and the rest would never be
         painted, so there is no reason to hold the whole file in memory. */
      .then((t) => { if (live) setText(t.slice(0, 400)); })
      .catch(() => { /* leave the fallback in place */ });
    return () => { live = false; };
  }, [url]);

  if (!text.trim()) return <>{children}</>;
  return (
    <div
      aria-hidden
      style={{
        width: '100%',
        height: '100%',
        /* A page, not a chip: the PDFs beside it render as white sheets and
           a dark tile in that row read as a different kind of thing. */
        background: '#ffffff',
        color: '#1a1a1a',
        padding: 4,
        overflow: 'hidden',
        fontFamily: 'var(--font-system)',
        fontSize: 4,
        lineHeight: '5px',
        whiteSpace: 'pre-wrap',
        wordBreak: 'break-word',
      }}
    >
      {text}
    </div>
  );
}

export function LibraryPicker({
  open,
  onClose,
  onAttach,
  onDetach,
  attached,
  boundary,
}: {
  open: boolean;
  onClose: () => void;
  /** The prompt box. A press outside it puts the strip away; there is no
   *  close button of its own. Escape still closes it. */
  boundary?: React.RefObject<HTMLElement | null>;
  /** Hand the chosen library item over. The composer attaches the copy WP
   *  already hosts, so there is nothing to fetch or upload here. */
  onAttach: (item: SiteMedia) => void;
  /** Take a file back off the message, by its attachment id. */
  onDetach: (attachedId: string) => void;
  /** What is already on the message, so a tile can show as picked and a
   *  second click can take it back off. */
  attached: ReadonlyArray<{ id: string; name: string; wpMediaId?: number }>;
}) {
  const { t } = useT();
  const { media, loading } = useSiteMedia();
  useDismissOnOutside(open, boundary, onClose);

  const [query, setQuery] = React.useState('');
  /* readOnly until focused: a bare text field next to an upload flow is a
     target for the browser's saved-username autofill, which then reads as a
     search nobody typed. Same guard the Connectors search carries. */
  const [searchFocused, setSearchFocused] = React.useState(false);
  React.useEffect(() => { if (!open) { setQuery(''); setSearchFocused(false); } }, [open]);

  const [brokenThumbs, setBrokenThumbs] = React.useState<ReadonlySet<number>>(new Set());

  const attachedOf = React.useCallback(
    (m: SiteMedia) => attached.find((f) => (
      (f.wpMediaId != null && f.wpMediaId === m.id) || (!!m.filename && f.name === m.filename)
    )),
    [attached],
  );

  const items = React.useMemo(
    () => [...media].sort((a, b) => b.modified - a.modified),
    [media],
  );

  const groups = React.useMemo(() => {
    const q = query.trim().toLowerCase();
    const matching = q
      ? items.filter((m) => (m.filename || m.title || '').toLowerCase().includes(q))
      : items;
    return SECTIONS
      .map((s) => ({
        ...s,
        files: matching.filter((m) => kindOf(m) === s.kind).slice(0, MAX_PER_SECTION),
      }))
      .filter((g) => g.files.length > 0);
  }, [items, query]);

  React.useEffect(() => {
    if (!open) return;
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') { e.preventDefault(); onClose(); }
    };
    document.addEventListener('keydown', onKey, true);
    return () => document.removeEventListener('keydown', onKey, true);
  }, [open, onClose]);

  const pick = React.useCallback((m: SiteMedia) => {
    /* Already on the message: this click takes it back off. The strip stays
       open either way, because picking several in a row is the normal case
       and closing after each one made that four extra clicks. */
    const already = attachedOf(m);
    if (already) { onDetach(already.id); return; }
    onAttach(m);
  }, [onAttach, attachedOf, onDetach]);

  const emptyStyle: React.CSSProperties = {
    gridColumn: '1 / -1',
    padding: '14px 4px',
    fontFamily: 'var(--font-geist)',
    fontSize: 13,
    color: 'var(--text-muted)',
  };
  const tile = (m: SiteMedia) => {
    const kind = kindOf(m);
    const picked = !!attachedOf(m);
    /* Images always; PDFs and markdown when WP generated a page image.
       Video and audio deliberately do not preview here. */
    const isMarkdown = MARKDOWN_RE.test(m.filename || '') || m.mimeType === 'text/markdown';
    const previewable = kind === 'image'
      || (kind === 'doc' && (m.mimeType === 'application/pdf' || PREVIEWABLE_DOC_RE.test(m.filename || '')));
    const thumb = previewable && !brokenThumbs.has(m.id)
      ? (m.thumbnailUrl || (kind === 'image' ? m.url : ''))
      : '';
    const glyph = kind === 'image' ? <FileText size={16} strokeWidth={1.75} /> : GLYPH[kind];
    return (
      <div
        key={m.id}
        role="option"
        aria-selected={picked}
        tabIndex={0}
        title={m.filename || m.title}
        onClick={() => pick(m)}
        onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); pick(m); } }}
        data-testid="library-item"
        className="flex items-center cursor-pointer transition-colors"
        /* One file per row, the same card the Skills list uses: a small
           preview, the name, and what kind of file it is. */
        style={{
          position: 'relative',
          width: '100%',
          borderRadius: 10,
          backgroundColor: 'var(--surface-composer)',
          border: '1px solid var(--border-composer)',
          paddingBlock: '6px 6px', paddingInline: '6px 12px',
          gap: 10,
          /* Inset, not a border: an outline would change the row's size
             and shuffle the list every time one was picked. */
          boxShadow: picked ? 'inset 0 0 0 2px var(--status-update-accent)' : 'none',
          transition: 'box-shadow 140ms ease',
        }}
      >
        <span
          aria-hidden={!thumb}
          className="shrink-0 flex items-center justify-center"
          style={{
            width: 40,
            height: 40,
            borderRadius: 8,
            overflow: 'hidden',
            backgroundColor: 'var(--border-input)',
            color: 'var(--text-muted)',
          }}
        >
          {thumb ? (
            <img
              src={thumb}
              alt={m.title || m.filename}
              loading="lazy"
              onError={() => setBrokenThumbs((prev) => {
                const next = new Set(prev);
                next.add(m.id);
                return next;
              })}
              style={{ width: '100%', height: '100%', objectFit: 'cover', display: 'block' }}
            />
          ) : isMarkdown && m.url ? (
            <MarkdownThumb url={m.url}>{glyph}</MarkdownThumb>
          ) : glyph}
        </span>

        <span className="flex flex-col min-w-0" style={{ flex: 1, gap: 2 }}>
          <span
            className="truncate"
            data-testid="library-name"
            style={{
              fontFamily: 'var(--font-geist)',
              fontWeight: 500,
              fontSize: 12,
              lineHeight: '16px',
              color: 'var(--text-body)',
            }}
          >
            {m.filename || m.title}
          </span>
          <span
            className="truncate"
            style={{
              fontFamily: 'var(--font-geist)',
              fontSize: 11,
              lineHeight: '14px',
              color: 'var(--text-muted)',
            }}
          >
            {detailOf(m)}
          </span>
        </span>

        {picked && (
          <span
            aria-hidden
            className="shrink-0 flex items-center justify-center"
            style={{
              width: 16,
              height: 16,
              borderRadius: '50%',
              background: 'var(--status-update-accent)',
              color: 'var(--bg-base)',
            }}
          >
            <Check size={11} strokeWidth={3} />
          </span>
        )}
      </div>
    );
  };

  return (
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
          aria-label={t('composer.attach.library')}
          /* ph-no-capture: the customer's library (thumbnails, titles, file
             names) stays out of session replay. On this inner list, not the
             outer grid, which stays mounted at zero height while closed. */
          className="relative ph-no-capture"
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
          {/* Same search chrome as the Connectors tab (Figma 5506:1771). No
              close button: a press outside the prompt box, or Escape, puts
              the strip away. */}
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
                placeholder={t('composer.library.searchPlaceholder')}
                aria-label={t('composer.library.searchPlaceholder')}
                data-testid="library-search"
                name="wpos-library-picker-search"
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
            {loading && items.length === 0 && (
              <span style={emptyStyle}>{t('composer.library.loading')}</span>
            )}
            {!loading && items.length === 0 && (
              <span style={emptyStyle}>{t('composer.library.empty')}</span>
            )}
            {!loading && items.length > 0 && groups.length === 0 && (
              <span style={emptyStyle}>{t('composer.library.noMatches')}</span>
            )}

            {groups.map((g) => (
              <div key={g.kind} data-testid={`library-section-${g.kind}`}>
                {/* A section only exists when it has files, so the heading is
                    never a promise of an empty row. */}
                <div
                  style={{
                    /* Flush left with the first tile, and stated rather than
                       inherited: the row it labels centres its own contents,
                       and the heading was picking that up. */
                    textAlign: 'start',
                    padding: '0 2px 6px',
                    fontFamily: 'var(--font-geist)',
                    fontWeight: 500,
                    fontSize: 11,
                    lineHeight: '14px',
                    letterSpacing: '0.02em',
                    color: 'var(--text-muted)',
                  }}
                >
                  {t(g.labelKey)}
                </div>
                {/* One file per row, and the strip scrolls down, like the
                    Skills and Connectors lists. */}
                <div style={{ display: 'flex', flexDirection: 'column', gap: 6 }}>
                  {g.files.map(tile)}
                </div>
              </div>
            ))}
          </ScrollFadeList>
        </div>
      </div>
    </div>
  );
}
