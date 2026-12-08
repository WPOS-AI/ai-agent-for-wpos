import * as React from 'react';
import { getArtifactServeUrl } from '../../utils/workspacePath';
import { serveText } from '../../utils/serveFetch';
import { extractPdfPreview, type PdfPreviewData } from './PdfCanvasViewer';
import { t as translate } from '../../i18n';
import { useT } from '../../i18n/react';

/**
 * Doc preview card — Figma 5420:27936 ("Files > Documents", 260×293).
 * Text formats (.md / .txt / .json / .csv / etc.) flow through a
 * markdown-style line parser. PDFs are parsed in-browser (pdf.js) for their
 * Title/Author metadata, page count, and first-page text, then rendered with
 * the SAME text-card layout as markdown — so .md and .pdf hover previews look
 * and behave identically.
 */

const FONT_GEIST = 'Geist, Inter Tight, ui-sans-serif, system-ui';

const COLOR = {
  /* Content area (top 260px): B3-DM var(--surface-canvas) — slightly darker than the
     footer band so the Open-file row reads as a distinct strip below
     the doc body. */
  contentBg: 'var(--surface-canvas)',
  /* Open file footer (33px): B5-DM var(--surface-composer) — sits below the body with
     a visibly lighter tone to act as a button-band. */
  footerBg: 'var(--surface-composer)',
  /* Card border: B7-DM var(--surface-hover) — 1px ring traced via box-shadow. */
  cardStroke: 'var(--surface-hover)',
  filename: '#6C8DA8',
} as const;

const TEXT_PREVIEW_EXTS = /\.(txt|md|markdown|html?|json|yaml|yml|xml|csv|js|ts|tsx|jsx|css|scss|sass|less|py|rb|php|sh|bash|zsh|sql|log|ini|toml|env)$/i;

/* ── Glyphs ── */

function DocFileGlyph({ size = 18 }: { size?: number }) {
  return (
    <svg width={size} height={size} viewBox="0 0 20 20" fill="none" aria-hidden>
      <path d="M11.667 1.667h-5c-.92 0-1.667.747-1.667 1.666v13.334c0 .92.747 1.666 1.667 1.666h6.666c.92 0 1.667-.746 1.667-1.666v-9.167m-3.333-5.833 3.333 5.833m-3.333-5.833v3.5c0 1.4 1.4 2.333 2.333 2.333h1" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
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

/* ── Line parser ── */

type DocLine =
  | { kind: 'header'; text: string }
  | { kind: 'bullet'; text: string }
  | { kind: 'text'; text: string };

function parseDocLines(raw: string): DocLine[] {
  const out: DocLine[] = [];
  for (const line of raw.split('\n')) {
    const t = line.trimEnd();
    let m = /^\s*(#{1,3})\s+(.+)$/.exec(t);
    if (m) { out.push({ kind: 'header', text: m[2] }); continue; }
    m = /^\s*[-*]\s+(.+)$/.exec(t);
    if (m) { out.push({ kind: 'bullet', text: m[1] }); continue; }
    out.push({ kind: 'text', text: t });
  }
  while (out.length && !out[out.length - 1].text.trim()) out.pop();
  return out;
}

/* ── Hooks ── */

interface DocPreviewState {
  text: string | null;
  loading: boolean;
  error: boolean;
}

// A text preview is immutable for a given URL, so cache the (already-sliced)
// body. Re-hovering a doc then serves instantly with no network call, and a
// StrictMode double-mount can't fire a second request. serveText itself also
// de-dupes concurrent in-flight reads of the same URL.
const textPreviewCache = new Map<string, string>();

function useTextPreview(url: string | undefined, enabled: boolean): DocPreviewState {
  const [state, setState] = React.useState<DocPreviewState>({ text: null, loading: false, error: false });
  React.useEffect(() => {
    if (!enabled || !url) { setState({ text: null, loading: false, error: false }); return; }
    const cached = textPreviewCache.get(url);
    if (cached !== undefined) { setState({ text: cached, loading: false, error: false }); return; }
    const controller = new AbortController();
    setState({ text: null, loading: true, error: false });
    // serveText is concurrency-limited, deduped, and retries on 429/5xx so a
    // folder full of docs can't fan out into a rate-limited burst (#197).
    serveText(url, controller.signal)
      .then((body) => {
        const sliced = body.slice(0, 4096);
        textPreviewCache.set(url, sliced);
        if (controller.signal.aborted) return;
        setState({ text: sliced, loading: false, error: false });
      })
      .catch((err) => {
        if (controller.signal.aborted || (err as Error).name === 'AbortError') return;
        setState({ text: null, loading: false, error: true });
      });
    return () => { controller.abort(); };
  }, [url, enabled]);
  return state;
}

/**
 * Warm the preview caches for one doc WITHOUT mounting a card. Called when the
 * Docs folder is opened so every row's hover preview is already in memory —
 * a subsequent hover then fires ZERO network requests, it just reads the cache
 * (the user's ask: fetch on open, not on hover; #197 follow-up).
 *
 *   - PDFs fill extractPdfPreview's own per-URL cache.
 *   - Text docs fill textPreviewCache with the same 4096-char slice
 *     useTextPreview reads, so the hook resolves synchronously on hover.
 *
 * Both paths go through the serveFetch / runServeTask concurrency gate (max 4
 * in flight, retry-on-429), so warming a whole folder can't burst past the
 * backend rate limit. Fire-and-forget: failures are swallowed and a later
 * hover will retry and surface the error state itself.
 */
export function prefetchDocPreview(name: string, url: string | undefined): void {
  if (!url) return;
  if (/\.pdf$/i.test(name)) {
    void extractPdfPreview(url).catch(() => { /* hover retries */ });
    return;
  }
  if (!TEXT_PREVIEW_EXTS.test(name)) return; // binary doc — nothing to preview
  if (textPreviewCache.has(url)) return;     // already warm
  void serveText(url)
    .then((body) => { textPreviewCache.set(url, body.slice(0, 4096)); })
    .catch(() => { /* hover retries + surfaces the error */ });
}

interface PdfPreviewState {
  data: PdfPreviewData | null;
  loading: boolean;
  error: boolean;
}

/* Parse a PDF (in-browser via pdf.js) for its metadata + first-page text so the
   card can render a text-style preview matching the markdown doc card. */
function usePdfPreview(url: string | undefined, enabled: boolean): PdfPreviewState {
  const [state, setState] = React.useState<PdfPreviewState>({ data: null, loading: false, error: false });
  React.useEffect(() => {
    if (!enabled || !url) { setState({ data: null, loading: false, error: false }); return; }
    let cancelled = false;
    setState({ data: null, loading: true, error: false });
    extractPdfPreview(url)
      .then((data) => { if (!cancelled) setState({ data, loading: false, error: false }); })
      .catch(() => { if (!cancelled) setState({ data: null, loading: false, error: true }); });
    return () => { cancelled = true; };
  }, [url, enabled]);
  return state;
}

/* Build the same DocLine[] shape the markdown parser emits, so PDF previews
   reuse the identical HeaderLine / ParaLine / BulletLine renderers:
     • bold title  (PDF Title metadata, else the first text line)
     • description (the next few first-page lines)
     • "Details" section with page count + author bullets. */
function buildPdfDocLines(d: PdfPreviewData): DocLine[] {
  const out: DocLine[] = [];
  const lines = d.textLines;

  // Title: prefer PDF metadata; fall back to the first non-empty text line.
  const titleFromText = !d.title ? (lines[0] ?? null) : null;
  const title = d.title || titleFromText;
  if (title) out.push({ kind: 'header', text: title });

  // Description: the next few first-page lines (excluding the title line).
  const body = lines.filter((l) => l !== title);
  for (const l of body.slice(0, 4)) out.push({ kind: 'text', text: l });

  // Metadata section.
  out.push({ kind: 'header', text: translate('docs.preview.details') });
  if (d.pageCount > 0) {
    out.push({ kind: 'bullet', text: translate('docs.preview.pageCount', { count: d.pageCount }) });
  }
  if (d.author) out.push({ kind: 'bullet', text: translate('docs.preview.author', { author: d.author }) });

  return out;
}

/* ── Line renderers ── */

function HeaderLine({ text, first }: { text: string; first: boolean }) {
  /* Section headers in the screenshot read ~11-12px Bold white. We use
     11/14 weight 700 #FFFFFF — readable on the black card bg. */
  return (
    <div style={{
      fontSize: 11,
      fontWeight: 700,
      lineHeight: '14px',
      color: 'var(--text-primary)',
      marginTop: first ? 0 : 10,
      marginBottom: 4,
    }}>{text}</div>
  );
}

function BulletLine({ text }: { text: string }) {
  /* Bullet items in the screenshot read ~10-11px G2-DM. */
  return (
    <div style={{
      fontSize: 10,
      fontWeight: 500,
      lineHeight: '14px',
      paddingInlineStart: 10,
      position: 'relative',
      marginBottom: 2,
      color: 'var(--text-muted)',
    }}>
      <span style={{ position: 'absolute', insetInlineStart: 0 }}>-</span>
      {text}
    </div>
  );
}

function ParaLine({ text }: { text: string }) {
  /* Body paragraphs: 10/14 medium var(--text-muted) — matches the screenshot. */
  return (
    <div style={{
      fontSize: 10,
      fontWeight: 500,
      lineHeight: '14px',
      marginBottom: 2,
      color: 'var(--text-muted)',
    }}>{text}</div>
  );
}

/* ── Title (middle-truncated filename) ── */

function DocTitle({ alt }: { alt: string }) {
  /* Title reads ~13-14px Bold white in the screenshot. `title` shows the
     untruncated name on hover — fine inside the card (the cursor is
     already here), unlike on the file row where it doubled the name. */
  return (
    <div
      title={alt}
      style={{
        fontSize: 13,
        fontWeight: 700,
        lineHeight: '16px',
        color: 'var(--text-primary)',
        marginBottom: 12,
        display: 'flex',
        overflow: 'hidden',
        whiteSpace: 'nowrap',
      }}
    >
      {alt.length <= 16 ? alt : (
        <>
          <span style={{
            overflow: 'hidden',
            textOverflow: 'ellipsis',
            minWidth: 0,
            flexShrink: 1,
          }}>
            {alt.slice(0, -10)}
          </span>
          <span style={{ flexShrink: 0 }}>{alt.slice(-10)}</span>
        </>
      )}
    </div>
  );
}

/* ── Open file footer (33px band) ── */

function OpenFileFooter({ url, onOpenFile }: { url?: string; onOpenFile?: () => void }) {
  const { t } = useT();
  const handleClick = (e: React.MouseEvent) => {
    e.stopPropagation();
    if (onOpenFile) { onOpenFile(); return; }
    if (!url) return;
    window.open(url, '_blank', 'noopener,noreferrer');
  };
  return (
    <button
      type="button"
      data-styled
      className="ewb-doc-open-file"
      onClick={handleClick}
      disabled={!url && !onOpenFile}
      style={{
        /* Open file footer — bg var(--surface-composer) (B5-DM), visibly lighter than
           the content bg above so the strip reads as a distinct band. */
        flex: 1,
        minHeight: 0,
        display: 'flex',
        alignItems: 'center',
        gap: 6,
        padding: '0 12px',
        backgroundColor: 'var(--surface-composer)',
        border: 'none',
        cursor: url || onOpenFile ? 'pointer' : 'default',
        textAlign: 'start',
        fontFamily: FONT_GEIST,
        fontSize: 13,
        fontWeight: 600,
        lineHeight: '20px',
      }}
    >
      <span>{t('docs.preview.openFile')}</span>
      <ExternalLinkGlyph size={14} />
    </button>
  );
}

/* ── Public props ── */

interface DocPreviewCardProps {
  /** Card width — matches the parent variant (260 per Figma for doc). */
  width: number;
  /** Filename to show as the card title. */
  alt: string;
  /** Serve URL for the file body. */
  url?: string;
  /** Invoked when the "Open file" button is clicked. */
  onOpenFile?: () => void;
}

/* ── Main card ── */

export function DocPreviewCard({ width, alt, url, onOpenFile }: DocPreviewCardProps) {
  const { t } = useT();
  const isPdf = /\.pdf$/i.test(alt);
  const isTextable = !!url && TEXT_PREVIEW_EXTS.test(alt);
  // Text formats are fetched + parsed; PDFs are parsed in-browser via pdf.js.
  // Both end up as DocLine[] rendered by the same line renderers below.
  const preview = useTextPreview(url, !isPdf && isTextable);
  const pdf = usePdfPreview(url, isPdf && !!url);
  const canPreview = isPdf || isTextable;

  // Unified loading/error/lines across both formats so the markup is identical.
  const loading = isPdf ? pdf.loading : preview.loading;
  const error = isPdf ? pdf.error : preview.error;
  const docLines = isPdf
    ? (pdf.data ? buildPdfDocLines(pdf.data) : [])
    : (preview.text ? parseDocLines(preview.text) : []);

  return (
    <div
      style={{
        width,
        /* Compact: 180 content + 33 footer (was 293 with a 260 content
           area — too tall for a hover card floating over the list). */
        height: 213,
        /* Outer fill = footer bg (var(--surface-composer)) so the content area's rounded
           bottom corners reveal this lighter band behind the curves,
           giving the bottom of the content a visible inset notch. */
        backgroundColor: COLOR.footerBg,
        /* Real CSS border instead of `box-shadow: 0 0 0 1px ${stroke}`.
           Browsers sometimes anti-alias the inner edge of a 1px outset
           shadow against a rounded clipped box, producing a faint
           secondary curve just inside the visible card edge — exactly
           the "double curve" artifact at the top-left corner. A plain
           border sits perfectly on the borderRadius path. */
        border: `1px solid ${COLOR.cardStroke}`,
        boxSizing: 'border-box',
        borderRadius: 16,
        display: 'flex',
        flexDirection: 'column',
        overflow: 'hidden',
        fontFamily: FONT_GEIST,
      }}
    >
      {/* CONTENT — 260×260 with bottom fade gradient. Bg var(--surface-canvas)
          (B3-DM, darker than the footer below). All four corners need
          matching radius so the outer card's var(--surface-composer) bg never peeks
          through as a visible arc between the rounded outer edge and a
          square content edge. Top 16 mirrors the outer; bottom 8
          curves inward to reveal var(--surface-composer) as an inset notch. */}
      <div
        style={{
          position: 'relative',
          width,
          height: 180,
          overflow: 'hidden',
          flexShrink: 0,
          padding: '12px 12px 0',
          boxSizing: 'border-box',
          backgroundColor: COLOR.contentBg,
          borderStartStartRadius: 16,
          borderStartEndRadius: 16,
          borderEndStartRadius: 8,
          borderEndEndRadius: 8,
        }}
      >
        <DocTitle alt={alt} />
        <div style={{ color: 'var(--text-muted)', wordBreak: 'break-word', overflow: 'hidden' }}>
          {!canPreview ? (
            <div style={{ display: 'flex', flexDirection: 'column', alignItems: 'center', gap: 8, padding: '32px 0', color: 'var(--text-muted)' }}>
              <DocFileGlyph size={28} />
              <span style={{ fontSize: 11, fontWeight: 500, textAlign: 'center' }}>
                {t('docs.preview.binary')}
              </span>
            </div>
          ) : loading ? (
            <ParaLine text={t('docs.preview.loading')} />
          ) : error ? (
            <ParaLine text={t('docs.preview.unavailable')} />
          ) : (
            docLines.map((line, i) => {
              if (!line.text.trim()) return <div key={i} style={{ height: 8 }} />;
              if (line.kind === 'header') return <HeaderLine key={i} text={line.text} first={i === 0} />;
              if (line.kind === 'bullet') return <BulletLine key={i} text={line.text} />;
              return <ParaLine key={i} text={line.text} />;
            })
          )}
        </div>

        {/* Bottom fade gradient — 130px tall, fades transparent → cardBg.
            Applies to both .md and .pdf since both now render as text. */}
        <div
          aria-hidden
          style={{
            position: 'absolute',
            left: 0,
            right: 0,
            bottom: 0,
            height: 90,
            pointerEvents: 'none',
            background: `linear-gradient(180deg, rgba(23,23,23,0) 0%, ${COLOR.contentBg} 80%)`,
          }}
        />
      </div>

      <OpenFileFooter url={url} onOpenFile={onOpenFile} />
    </div>
  );
}
