import * as React from 'react';
import { CookingLoader } from './CookingLoader';
import { useChat } from '../../context/ChatContext';
import { usePageSource } from '../../hooks/usePageSource';
import { IconHtml, IconCss, IconJs, IconPhp } from './langChips';
import { useT } from '../../i18n/react';
import { t as translate } from '../../i18n';
import {
  loadCodeSource,
  codeRefKey,
  codeChildren,
  type CodeEntry,
  type CodeRef,
  type CodeFileLang,
} from '../../hooks/useSiteCodeFiles';

/**
 * Code list — the right pane of the Files panel's Code category.
 *
 * Deliberately the SAME behaviour as the Docs list next door: identical row
 * geometry (78px, 38×38 tile, 16/22 name over a 14/20 caption, dim right
 * label), a hover preview card that shows the first lines of the file, and
 * an "Open file" that gives the file its own right-panel tab. The Code
 * category sits in the same nav as Images/Docs/Fonts, and a list that
 * behaved differently would read as a different product bolted on.
 *
 * Only the vocabulary changes: the right label reads Page / Post / Global /
 * Component / Snippet where a document reads Uploaded / Generated.
 */

const FONT_GEIST = 'Geist, Inter Tight, ui-sans-serif, system-ui';
const MONO = 'JetBrains Mono, Geist Mono, monospace';

/* Palette copied from the Files panel rather than exported from it, so this
   file can't drift the shared one. */
const COLOR = {
  /* Hover only. --surface-composer is white in light mode, so on a white
     list the hover showed nothing; --row-hover is the same #1C1C1C in dark. */
  rowBg: 'var(--row-hover)',
  thumbBg: 'var(--bg-elevated)',
  thumbStroke: 'var(--border-composer)',
  divider: 'var(--surface-composer)',
  iconBright: 'var(--text-muted)',
  textBright: 'var(--text-muted)',
  textDim: 'var(--text-placeholder)',
  /* Hover-card chrome — same three tones DocPreviewCard uses. */
  cardContentBg: 'var(--surface-canvas)',
  cardFooterBg: 'var(--surface-composer)',
  cardStroke: 'var(--surface-hover)',
} as const;

const EXT_COLOR: Record<string, string> = {
  HTML: 'var(--syn-string)',
  PHP: 'var(--syn-keyword)',
  JS: 'var(--syn-function)',
  CSS: 'var(--syn-variable)',
  JSON: 'var(--syn-type)',
};

/* ── Preview source cache ──────────────────────────────────────────────
   Hovering a row shouldn't re-fetch a file the cursor has already passed
   over, and moving back and forth along a list would otherwise issue one
   request per pass. Keyed by ref so it survives re-renders and re-listings;
   only the head of the file is kept, which is all the card can show. */
const previewCache = new Map<string, string>();
const previewInflight = new Map<string, Promise<string>>();

const PREVIEW_CHARS = 4096;

function loadPreview(ref: CodeRef): Promise<string> {
  const key = codeRefKey(ref);
  const cached = previewCache.get(key);
  if (cached !== undefined) return Promise.resolve(cached);
  const inflight = previewInflight.get(key);
  if (inflight) return inflight;
  const p = loadCodeSource(ref)
    .then((src) => {
      const head = src.slice(0, PREVIEW_CHARS);
      previewCache.set(key, head);
      previewInflight.delete(key);
      return head;
    })
    .catch((e) => {
      previewInflight.delete(key);
      throw e;
    });
  previewInflight.set(key, p);
  return p;
}

function IconCodeFile() {
  /* file-code — the Docs rows' document outline with `</>` in place of the
     text lines, so a code row reads as code at thumb size. */
  return (
    <svg width="20" height="20" viewBox="0 0 20 20" fill="none" aria-hidden>
      <path d="M11.667 1.667H6.5c-1.4 0-2.1 0-2.635.272a2.5 2.5 0 00-1.093 1.093C2.5 3.567 2.5 4.267 2.5 5.667v8.666c0 1.4 0 2.1.272 2.635a2.5 2.5 0 001.093 1.093c.535.272 1.235.272 2.635.272h7c1.4 0 2.1 0 2.635-.272a2.5 2.5 0 001.093-1.093c.272-.535.272-1.235.272-2.635V6.667l-5-5z" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
      <path d="M11.667 1.667v3.5c0 .466 0 .7.09.878a.833.833 0 00.365.364c.178.091.412.091.878.091h3.5" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
      <path d="M12.083 10.833L13.75 12.5l-1.667 1.667M7.917 14.167L6.25 12.5l1.667-1.667" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function ExternalLinkGlyph({ size = 14 }: { size?: number }) {
  return (
    <svg width={size} height={size} viewBox="0 0 14 14" fill="none" aria-hidden>
      <path d="M5.25 2.917H4.317c-.98 0-1.47 0-1.845.19a1.75 1.75 0 0 0-.765.765c-.19.375-.19.864-.19 1.845v4.083c0 .98 0 1.47.19 1.844.168.33.435.598.765.765.375.191.864.191 1.844.191h4.084c.98 0 1.47 0 1.844-.191a1.75 1.75 0 0 0 .765-.765c.19-.375.19-.864.19-1.844V8.75M11.667 4.083V2.333m0 0H9.917m1.75 0L7 7" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

/* ── Hover preview card — DocPreviewCard's frame (260×293, 16px radius,
   var(--surface-canvas) body over a var(--surface-composer) "Open file" band), with the body showing the
   file's opening lines as code instead of parsed markdown. */
function CodePreviewCard({ entry, lang, onOpenFile }: { entry: CodeEntry; lang?: CodeFileLang; onOpenFile: () => void }) {
  const { t } = useT();
  const key = codeRefKey(entry.ref);
  /* A page's CSS and JS only exist in its RENDERED output, so previewing
     `about.css` means the page-source hook, not the stored post_content.
     It's module-cached by URL and shared with the viewer, so the fetch a
     hover triggers is the same one opening the tab would have made. */
  const isPageLike = entry.ref.source === 'page' || entry.ref.source === 'post';
  const wantsPageSource = isPageLike && (lang === 'css' || lang === 'js');
  const pageUrl = wantsPageSource && 'url' in entry.ref ? entry.ref.url : undefined;
  const page = usePageSource(pageUrl);

  const [text, setText] = React.useState<string | null>(() => (
    wantsPageSource ? null : previewCache.get(key) ?? null
  ));
  const [error, setError] = React.useState(false);

  React.useEffect(() => {
    if (wantsPageSource) return;
    if (text !== null) return;
    let cancelled = false;
    loadPreview(entry.ref)
      .then((src) => { if (!cancelled) setText(src); })
      .catch(() => { if (!cancelled) setError(true); });
    return () => { cancelled = true; };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [key, wantsPageSource]);

  const body = wantsPageSource
    ? (page.error ? null : page.loading ? null : (lang === 'css' ? page.css : page.js))
    : text;
  const failed = error || (wantsPageSource && !!page.error);

  /* Enough lines to overflow the 260px body, so the bottom fade always has
     something to fade — a short file simply ends early. */
  const lines = React.useMemo(
    () => (body ? body.split('\n').slice(0, 60) : []),
    [body],
  );
  /* The card names the file being hovered, so `about.css` doesn't show
     `about.html` in its title. */
  const title = React.useMemo(() => {
    if (!lang) return entry.name;
    return codeChildren(entry).find((c) => c.lang === lang)?.name ?? entry.name;
  }, [entry, lang]);
  const chipExt = lang
    ? (lang === 'js' ? 'JS' : lang.toUpperCase())
    : entry.ext;

  return (
    <div
      style={{
        width: 260,
        /* Compact: 180 content + 33 footer (was 293 / 260) — the card
           floats over the list, so it must stay small. */
        height: 213,
        backgroundColor: COLOR.cardFooterBg,
        border: `1px solid ${COLOR.cardStroke}`,
        boxSizing: 'border-box',
        borderRadius: 16,
        display: 'flex',
        flexDirection: 'column',
        overflow: 'hidden',
        fontFamily: FONT_GEIST,
      }}
    >
      <div
        style={{
          position: 'relative',
          width: 260,
          height: 180,
          overflow: 'hidden',
          flexShrink: 0,
          padding: '12px 12px 0',
          boxSizing: 'border-box',
          backgroundColor: COLOR.cardContentBg,
          borderStartStartRadius: 16,
          borderStartEndRadius: 16,
          borderEndStartRadius: 8,
          borderEndEndRadius: 8,
        }}
      >
        <div
          title={title}
          style={{
            fontSize: 13,
            fontWeight: 700,
            lineHeight: '16px',
            color: 'var(--text-primary)',
            marginBottom: 4,
            display: 'flex',
            overflow: 'hidden',
            whiteSpace: 'nowrap',
          }}
        >
          {title.length <= 16 ? title : (
            <>
              <span style={{ overflow: 'hidden', textOverflow: 'ellipsis', minWidth: 0, flexShrink: 1 }}>
                {title.slice(0, -10)}
              </span>
              <span style={{ flexShrink: 0 }}>{title.slice(-10)}</span>
            </>
          )}
        </div>
        <div
          style={{
            fontFamily: MONO,
            fontSize: 10,
            lineHeight: '14px',
            color: EXT_COLOR[chipExt] ?? COLOR.textDim,
            marginBottom: 8,
          }}
        >
          {chipExt} · {kindLabel(entry.kind)}
        </div>

        {failed ? (
          <div style={{ fontSize: 12, lineHeight: '18px', color: COLOR.textBright }}>{t('code.preview.unavailable')}</div>
        ) : body === null ? (
          <div style={{ fontSize: 12, lineHeight: '18px', color: COLOR.textBright }}>{t('code.preview.loading')}</div>
        ) : (
          <pre
            style={{
              margin: 0,
              fontFamily: MONO,
              fontSize: 11,
              lineHeight: '16px',
              color: COLOR.textBright,
              whiteSpace: 'pre',
              /* No horizontal scrollbar inside a hover card — long lines
                 simply run under the right edge, same as the doc card's
                 clipped paragraphs. */
              overflow: 'hidden',
            }}
          >
            {lines.join('\n')}
          </pre>
        )}

        {/* Bottom fade — identical geometry to the doc card's. */}
        <div
          aria-hidden
          style={{
            position: 'absolute',
            left: 0,
            right: 0,
            bottom: 0,
            height: 90,
            pointerEvents: 'none',
            background: `linear-gradient(180deg, rgba(23,23,23,0) 0%, ${COLOR.cardContentBg} 80%)`,
          }}
        />
      </div>

      <button
        type="button"
        data-styled
        className="ewb-doc-open-file"
        onClick={(e) => { e.stopPropagation(); onOpenFile(); }}
        style={{
          flex: 1,
          minHeight: 0,
          display: 'flex',
          alignItems: 'center',
          gap: 6,
          padding: '0 12px',
          backgroundColor: COLOR.cardFooterBg,
          border: 'none',
          cursor: 'pointer',
          textAlign: 'start',
          fontFamily: FONT_GEIST,
          fontSize: 13,
          fontWeight: 600,
          lineHeight: '20px',
        }}
      >
        <span>{t('code.preview.openFile')}</span>
        <ExternalLinkGlyph size={14} />
      </button>
    </div>
  );
}

function langGlyph(lang: CodeFileLang, size = 20) {
  if (lang === 'css') return <IconCss size={size} />;
  if (lang === 'js') return <IconJs size={size} />;
  if (lang === 'php') return <IconPhp size={size} />;
  return <IconHtml size={size} />;
}

/** Display label for an entry's kind. The kind itself stays English: it is
   what the hook emits and what the search below matches on. */
function kindLabel(kind: CodeEntry['kind']): string {
  return translate(`code.kind.${kind.toLowerCase()}`);
}

/** Right-hand label for a file row — the Code list's Uploaded/Generated. */
function langLabel(lang: CodeFileLang): string {
  return lang === 'css' ? 'CSS' : lang === 'js' ? 'JavaScript' : lang === 'php' ? 'PHP' : 'HTML';
}

/* ── A file row under an expanded entry — the Site tree's nested leaves:
   indented, shorter than the parent, language logo + filename. Same
   indent + tinted background the Files panel gives its extracted-folder
   children, so nesting reads the same in both lists. */
interface ChildRowProps {
  entry: CodeEntry;
  name: string;
  lang: CodeFileLang;
  hovered: boolean;
  onOpen: () => void;
  /** Toggles this file's preview card. */
  onPreviewOpen: () => void;
}

function ChildRow({
  entry, name, lang, hovered, onOpen, onPreviewOpen,
}: ChildRowProps) {
  const [hover, setHover] = React.useState(false);
  /* The card hangs below the row; on a row near the bottom of the window its
     "Open file" button would land off-screen, so flip it above the row. */
  const cardWrapRef = React.useRef<HTMLDivElement>(null);
  const [flipUp, setFlipUp] = React.useState(false);
  React.useLayoutEffect(() => {
    if (!hovered) { setFlipUp(false); return; }
    const wrap = cardWrapRef.current;
    const row = wrap?.parentElement;
    if (!wrap || !row) return;
    const cardH = wrap.offsetHeight;
    const rowRect = row.getBoundingClientRect();
    const spaceBelow = window.innerHeight - (rowRect.top + 58);
    setFlipUp(spaceBelow < cardH + 12 && rowRect.top > cardH + 12);
  }, [hovered]);
  return (
    <div
      role="button"
      tabIndex={0}
      /* Click shows the preview, the same as every other list in Files;
         the card's Open file is what opens it. It used to open on hover,
         so running the pointer down the list flashed a card over each
         row it crossed. Stopping propagation keeps the list's
         click-outside listener from closing the card this click opened. */
      onClick={(e) => { e.stopPropagation(); onPreviewOpen(); }}
      onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); e.stopPropagation(); onPreviewOpen(); } }}
      onMouseEnter={() => setHover(true)}
      onMouseLeave={() => setHover(false)}
      style={{
        position: 'relative',
        /* The parent row's geometry, indented: 78px, 38×38 tile, 16/22 name
           over a 14/20 caption, dim right label. Only the left padding and
           the tinted band mark it as nested — a different row shape here
           would have read as a different kind of thing. */
        borderTop: `1px solid ${COLOR.divider}`,
        paddingBlock: '0 0', paddingInline: '44px 20px',
        height: 78,
        boxSizing: 'border-box',
        backgroundColor: hover ? COLOR.rowBg : 'var(--row-recess)',
        cursor: 'pointer',
        transition: 'background-color 80ms',
      }}
    >
      <div className="flex justify-between items-center" style={{ height: '100%' }}>
        <div className="flex gap-4 items-center" style={{ minWidth: 0, flex: '1 1 auto', overflow: 'hidden' }}>
          <div
            style={{
              flexShrink: 0,
              width: 38,
              height: 38,
              borderRadius: 8,
              backgroundColor: COLOR.thumbBg,
              border: `1px solid ${COLOR.thumbStroke}`,
              display: 'inline-flex',
              alignItems: 'center',
              justifyContent: 'center',
            }}
          >
            {langGlyph(lang)}
          </div>
          <div style={{ minWidth: 0, flex: '1 1 auto' }}>
            <div
              style={{
                width: '100%',
                maxWidth: 160,
                display: 'flex',
                overflow: 'hidden',
                whiteSpace: 'nowrap',
                fontFamily: FONT_GEIST,
                fontWeight: 500,
                fontSize: 16,
                lineHeight: '22px',
                color: COLOR.textBright,
              }}
            >
              {name.length <= 12 ? name : (
                <>
                  <span style={{ overflow: 'hidden', textOverflow: 'ellipsis', minWidth: 0, flexShrink: 1 }}>
                    {name.slice(0, -8)}
                  </span>
                  <span style={{ flexShrink: 0 }}>{name.slice(-8)}</span>
                </>
              )}
            </div>
            {entry.detail && (
              <div
                style={{
                  maxWidth: 220,
                  fontFamily: FONT_GEIST,
                  fontWeight: 400,
                  fontSize: 14,
                  lineHeight: '20px',
                  color: COLOR.textDim,
                  whiteSpace: 'nowrap',
                  overflow: 'hidden',
                  textOverflow: 'ellipsis',
                }}
              >
                {entry.detail}
              </div>
            )}
          </div>
        </div>

        <div
          style={{
            fontFamily: FONT_GEIST,
            fontWeight: 400,
            fontSize: 15,
            lineHeight: '22px',
            color: COLOR.textDim,
            whiteSpace: 'nowrap',
            paddingInlineEnd: 8,
            marginInlineStart: 12,
            flexShrink: 0,
          }}
        >
          {langLabel(lang)}
        </div>
      </div>

      {hovered && (
        <div
          ref={cardWrapRef}
          onClick={(e) => e.stopPropagation()}
          onKeyDown={(e) => e.stopPropagation()}
          /* Hangs just below the row's content, left edge flush with the
             38px tile (row padding-left 44). It used to sit at top:18 —
             directly over the hovered row's own icon/name. Flips above the
             row when there is no room below (see flipUp). */
          style={{
            position: 'absolute',
            ...(flipUp ? { bottom: '100%' } : { top: 58 }),
            insetInlineStart: 44,
            display: 'inline-block',
            zIndex: 5,
          }}
        >
          <CodePreviewCard entry={entry} lang={lang} onOpenFile={onOpen} />
        </div>
      )}
    </div>
  );
}

/* ── One file row — geometry mirrors the Files panel's FileRow exactly so
   the Code list and the Docs list line up row-for-row. */
interface CodeRowProps {
  entry: CodeEntry;
  isFirst: boolean;
  /** Whose card is showing — `<entry id>::<lang>`, the file rows being the
   *  only ones with a card. One value for the whole list so only ever one
   *  card is up at a time. */
  hoveredId: string | null;
  expanded: boolean;
  onToggle: () => void;
  onOpen: (lang?: CodeFileLang) => void;
  onPreviewOpen: (id: string) => void;
}

function CodeRow({
  entry, isFirst, hoveredId, expanded, onToggle, onOpen, onPreviewOpen,
}: CodeRowProps) {
  const [rowHover, setRowHover] = React.useState(false);
  const children = React.useMemo(() => codeChildren(entry), [entry]);
  return (
    <>
    <div
      role="button"
      tabIndex={0}
      aria-expanded={expanded}
      /* Clicking the NAME expands to reveal the entry's files, the way the
         Site tree's rail does — the file rows underneath are what open a
         tab. The hover card's "Open file" is still the one-click path
         straight to the main source. */
      onClick={onToggle}
      onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); onToggle(); } }}
      onMouseEnter={() => setRowHover(true)}
      onMouseLeave={() => setRowHover(false)}
      style={{
        position: 'relative',
        borderTop: isFirst ? 'none' : `1px solid ${COLOR.divider}`,
        padding: '0 20px',
        height: 78,
        boxSizing: 'border-box',
        backgroundColor: rowHover ? COLOR.rowBg : 'transparent',
        cursor: 'pointer',
      }}
    >
      <div className="flex justify-between items-center" style={{ height: '100%' }}>
        {/* No preview card on this row: it names a page, not a file, and its
            click expands rather than opens. The cards belong to the file
            rows underneath, which are the things you'd want to look inside. */}
        <div className="flex gap-4 items-center" style={{ minWidth: 0, flex: '1 1 auto', overflow: 'hidden' }}>
          <span
            aria-hidden
            style={{
              display: 'inline-flex',
              flexShrink: 0,
              color: COLOR.textDim,
              transform: expanded ? 'rotate(90deg)' : 'none',
              transition: 'transform 120ms',
            }}
          >
            <svg width="12" height="12" viewBox="0 0 12 12" fill="none">
              <path d="M4.5 2.5L8 6l-3.5 3.5" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
            </svg>
          </span>
          <div
            style={{
              flexShrink: 0,
              width: 38,
              height: 38,
              borderRadius: 8,
              backgroundColor: COLOR.thumbBg,
              border: `1px solid ${COLOR.thumbStroke}`,
              display: 'inline-flex',
              alignItems: 'center',
              justifyContent: 'center',
              color: COLOR.iconBright,
            }}
          >
            <IconCodeFile />
          </div>
          <div style={{ minWidth: 0, flex: '1 1 auto' }}>
            {/* Head/tail split, like the Docs rows: the extension must
                survive truncation, so only the prefix ellipses. */}
            <div
              style={{
                width: '100%',
                maxWidth: 160,
                display: 'flex',
                overflow: 'hidden',
                whiteSpace: 'nowrap',
                fontFamily: FONT_GEIST,
                fontWeight: 500,
                fontSize: 16,
                lineHeight: '22px',
                color: COLOR.textBright,
              }}
            >
              {entry.name.length <= 12 ? entry.name : (
                <>
                  <span style={{ overflow: 'hidden', textOverflow: 'ellipsis', minWidth: 0, flexShrink: 1 }}>
                    {entry.name.slice(0, -8)}
                  </span>
                  <span style={{ flexShrink: 0 }}>{entry.name.slice(-8)}</span>
                </>
              )}
            </div>
            {entry.detail && (
              <div
                style={{
                  maxWidth: 220,
                  fontFamily: FONT_GEIST,
                  fontWeight: 400,
                  fontSize: 14,
                  lineHeight: '20px',
                  color: COLOR.textDim,
                  whiteSpace: 'nowrap',
                  overflow: 'hidden',
                  textOverflow: 'ellipsis',
                }}
              >
                {entry.detail}
              </div>
            )}
          </div>
        </div>

        {/* Right label — the Code list's Uploaded/Generated. */}
        <div
          style={{
            fontFamily: FONT_GEIST,
            fontWeight: 400,
            fontSize: 15,
            lineHeight: '22px',
            color: COLOR.textDim,
            whiteSpace: 'nowrap',
            paddingInlineEnd: 8,
            marginInlineStart: 12,
            flexShrink: 0,
          }}
        >
          {kindLabel(entry.kind)}
        </div>
      </div>

    </div>
    {expanded && children.map((c) => (
      <ChildRow
        key={c.lang}
        entry={entry}
        name={c.name}
        lang={c.lang}
        hovered={hoveredId === `${entry.id}::${c.lang}`}
        onOpen={() => onOpen(c.lang)}
        onPreviewOpen={() => onPreviewOpen(`${entry.id}::${c.lang}`)}
      />
    ))}
    </>
  );
}

/* The Files search over the Code list. Exported so the Files nav can count
   exactly the rows this list shows for the same search. */
export function filterCodeEntries(entries: CodeEntry[], query: string): CodeEntry[] {
  const q = query.trim().toLowerCase();
  if (!q) return entries;
  return entries.filter(
    (e) => e.name.toLowerCase().includes(q)
      || e.detail.toLowerCase().includes(q)
      || e.kind.toLowerCase().includes(q)
      || kindLabel(e.kind).toLowerCase().includes(q),
  );
}

interface Props {
  entries: CodeEntry[];
  loading: boolean;
  /** The Files panel's shared search box — filters names and captions. */
  query: string;
}

export function SiteCodeList({ entries, loading, query }: Props) {
  const { t } = useT();
  const { openCodeFile } = useChat();

  const filtered = React.useMemo(() => filterCodeEntries(entries, query), [entries, query]);

  /* Whose preview card is open. One value for the whole list, so only one
     card is ever up; click-driven, as in the other Files lists. */
  const [hoveredId, setHoveredId] = React.useState<string | null>(null);
  /* Which entries are showing their files. Collapsed by default — the same
     starting state the Site tree's rail and the Files panel's extracted
     folders use, so a long list stays scannable. */
  const [expandedIds, setExpandedIds] = React.useState<Set<string>>(new Set());
  const toggle = React.useCallback((id: string) => {
    setExpandedIds((prev) => {
      const next = new Set(prev);
      if (next.has(id)) next.delete(id); else next.add(id);
      return next;
    });
  }, []);
  /* Clicking anywhere else, or Escape, closes the open card. A file row and
     the card both stop their own clicks, so this only ever hears the ones
     outside them. */
  React.useEffect(() => {
    if (hoveredId === null) return;
    const close = () => setHoveredId(null);
    const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape') close(); };
    document.addEventListener('click', close);
    document.addEventListener('keydown', onKey);
    return () => {
      document.removeEventListener('click', close);
      document.removeEventListener('keydown', onKey);
    };
  }, [hoveredId]);

  if (loading && entries.length === 0) {
    return <CookingLoader className="h-full" />;
  }

  if (filtered.length === 0) {
    return (
      <div
        className="flex flex-col items-center justify-center text-center px-6 gap-1"
        style={{ height: '100%' }}
      >
        <p style={{ fontFamily: FONT_GEIST, fontWeight: 500, fontSize: 14, lineHeight: '20px', color: COLOR.textBright }}>
          {query.trim() ? t('code.list.noMatchTitle') : t('code.list.emptyTitle')}
        </p>
        <p style={{ fontFamily: FONT_GEIST, fontWeight: 400, fontSize: 12, lineHeight: '18px', color: COLOR.textDim }}>
          {query.trim()
            ? t('code.list.noMatchBody')
            : t('code.list.emptyBody')}
        </p>
      </div>
    );
  }

  return (
    <>
      {filtered.map((entry, i) => (
        <CodeRow
          key={entry.id}
          entry={entry}
          isFirst={i === 0}
          hoveredId={hoveredId}
          expanded={expandedIds.has(entry.id)}
          onToggle={() => { setHoveredId(null); toggle(entry.id); }}
          onOpen={(lang) => {
            setHoveredId(null);
            openCodeFile({
              ref: entry.ref,
              name: entry.name,
              language: entry.language,
              ext: entry.ext,
              lang,
            });
          }}
          /* The same file again closes it; another file swaps it. */
          onPreviewOpen={(id) => setHoveredId((cur) => (cur === id ? null : id))}
        />
      ))}
    </>
  );
}
