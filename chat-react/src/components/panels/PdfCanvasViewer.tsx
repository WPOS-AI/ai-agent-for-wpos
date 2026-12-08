import * as React from 'react';
import { runServeTask } from '../../utils/serveFetch';
import { CookingLoader } from './CookingLoader';
import { useT } from '../../i18n/react';
/* The pdf.js worker, bundled and served from the plugin's own assets — see
   loadPdfjs(). Same `?url` + import.meta.url anchoring CherryMarkdownEditor
   uses for cherry's stylesheet, for the same reason: it has to resolve against
   wherever this module is served from. */
import pdfWorkerUrl from 'pdfjs-dist/build/pdf.worker.min.mjs?url';

/**
 * PdfCanvasViewer — visual, document-fidelity PDF renderer for the Command
 * Center preview panel.
 *
 * Renders the actual PDF (page layout, typography, images, tables, vector
 * graphics) to <canvas> via pdfjs-dist — NOT extracted plain text. Pages are
 * laid out in a scrollable column and painted lazily (IntersectionObserver)
 * so large multi-page PDFs stay responsive. A zoom toolbar fits-to-width by
 * default and supports zoom in/out.
 *
 * If the pdf.js engine fails to load or the document can't be parsed, the
 * viewer falls back to the browser's native PDF rendering (an <iframe> on the
 * raw file URL) so the user still sees the real document rather than nothing.
 *
 * Exports:
 *   - PdfCanvasViewer — full-pane viewer (used by DocViewerPanel)
 *   - PdfThumbnail    — single first-page canvas thumbnail (used by DocPreviewCard)
 */

const GUTTER_BG = 'var(--surface-hover)';   // dark reader gutter behind the white pages
const PAGE_PAD_X = 0;          // no side gutter — page fills the panel width
const PAGE_GAP = 8;            // small gap between stacked pages only
export const ZOOM_MIN = 0.5;
export const ZOOM_MAX = 1.25;   // zoom-in caps at 125%
export const ZOOM_STEP = 0.25;
/** Clamp + round a zoom factor to the viewer's supported range. */
export const clampZoom = (z: number) => Math.min(ZOOM_MAX, Math.max(ZOOM_MIN, +z.toFixed(2)));

/* pdfjs is configured once per session. The worker is the pdf.js rendering
   engine script (not the document); the PDF itself is always parsed and
   rendered in-browser, never sent to an external service.

   It is served from the plugin, NOT from a CDN. pdf.js does not fail loudly
   when it cannot fetch its worker — it falls back to a "fake worker" that runs
   the same parsing and rendering on the MAIN THREAD, and the tab locks up for
   as long as that takes. Any site whose admin blocks the CDN — a
   Content-Security-Policy, a security plugin, a corporate proxy, an ad blocker,
   an intranet install — therefore turned every PDF into a frozen tab, with
   nothing in the console to say why. The package is already a dependency, so
   the worker is a file we ship: same origin as the rest of the bundle, subject
   to no policy the page does not already allow, and no network round trip at
   all. */
let workerConfigured = false;

/* `import.meta.url` is this module's served URL — the Vite origin in dev, the
   plugin's asset path in prod. Resolving against it gives the worker the right
   host either way; a bare `?url` path would resolve against the WP admin's
   origin, which in dev is a different tunnel entirely. */
function workerSrc(): string {
  try {
    return new URL(pdfWorkerUrl, import.meta.url).href;
  } catch {
    return pdfWorkerUrl;
  }
}

// eslint-disable-next-line @typescript-eslint/no-explicit-any
async function loadPdfjs(): Promise<any> {
  const pdfjs = await import('pdfjs-dist');
  if (!workerConfigured) {
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    (pdfjs as any).GlobalWorkerOptions.workerSrc = workerSrc();
    workerConfigured = true;
  }
  return pdfjs;
}

/* How many pages to measure at once when the document opens. */
const PROBE_CONCURRENCY = 8;

/* How long a page stays painted after scrolling out of range, before its
   canvas is released. */
const CANVAS_RELEASE_DELAY_MS = 2000;

/** Cap the device-pixel-ratio so huge canvases on hi-DPI screens stay light. */
function dprCap(): number {
  return Math.min(window.devicePixelRatio || 1, 2);
}

interface PageDim {
  /** Intrinsic page width in CSS px at scale 1. */
  w: number;
  /** Intrinsic page height in CSS px at scale 1. */
  h: number;
}

interface PdfCanvasViewerProps {
  /** Backend serve URL for the raw PDF. */
  url: string;
  /** Controlled zoom factor (1 = fit-to-width). When supplied alongside
   *  onZoomChange, the internal floating toolbar is hidden and the parent
   *  owns the zoom UI (e.g. rendered in the filename header). */
  zoom?: number;
  onZoomChange?: (zoom: number) => void;
}

type LoadStatus = 'loading' | 'ready' | 'error';

export function PdfCanvasViewer({ url, zoom: zoomProp, onZoomChange }: PdfCanvasViewerProps) {
  const { t } = useT();
  const scrollRef = React.useRef<HTMLDivElement>(null);
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const [doc, setDoc] = React.useState<any>(null);
  const [dims, setDims] = React.useState<PageDim[]>([]);
  const [status, setStatus] = React.useState<LoadStatus>('loading');
  const [availWidth, setAvailWidth] = React.useState(0);
  // Zoom can be controlled by the parent (header toolbar) or fall back to a
  // local state + the internal floating toolbar when used standalone.
  const [internalZoom, setInternalZoom] = React.useState(1);
  const controlled = zoomProp != null && !!onZoomChange;
  const zoom = controlled ? (zoomProp as number) : internalZoom;
  const setZoom = setInternalZoom;

  // Load the document + probe every page's intrinsic size so the scroll
  // column reserves correct space before any page paints (no scroll jump).
  React.useEffect(() => {
    if (!url) { setStatus('error'); return; }
    let cancelled = false;
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    let loadedDoc: any = null;
    setStatus('loading');
    setDoc(null);
    setDims([]);
    (async () => {
      const pdfjs = await loadPdfjs();
      // Retry transient load failures with backoff — the serve endpoint is a
      // remote backend, so a single getDocument() failing on a network blip /
      // 5xx / not-yet-ready file surfaced as the INTERMITTENT "Failed to load"
      // (#164). Only the final attempt flips to the error state.
      const MAX_ATTEMPTS = 4;
      for (let n = 1; n <= MAX_ATTEMPTS && !cancelled; n++) {
        try {
          loadedDoc = await runServeTask(() => pdfjs.getDocument({ url, withCredentials: false }).promise);
          if (cancelled) { loadedDoc?.destroy?.(); return; }
          /* Every page is measured before any of them paints, so the scroll
             column reserves the right space and never jumps. Done strictly one
             after another, that was a main↔worker round trip per page with
             nothing on screen in the meantime — on a document of a few hundred
             pages the panel sat empty long enough to read as a freeze. Same
             measurements, taken a few at a time. */
          const pageDims: PageDim[] = new Array(loadedDoc.numPages);
          let nextPage = 0;
          const probe = async () => {
            for (;;) {
              const p = ++nextPage;
              if (cancelled || p > loadedDoc.numPages) return;
              const page = await loadedDoc.getPage(p);
              const vp = page.getViewport({ scale: 1 });
              pageDims[p - 1] = { w: vp.width, h: vp.height };
            }
          };
          await Promise.all(
            Array.from({ length: Math.min(PROBE_CONCURRENCY, loadedDoc.numPages) }, probe),
          );
          if (cancelled) { loadedDoc?.destroy?.(); return; }
          if (cancelled) { loadedDoc?.destroy?.(); return; }
          setDoc(loadedDoc);
          setDims(pageDims);
          setStatus('ready');
          return;
        } catch {
          loadedDoc?.destroy?.();
          loadedDoc = null;
          if (cancelled) return;
          if (n < MAX_ATTEMPTS) {
            await new Promise((res) => window.setTimeout(res, 250 * 2 ** (n - 1)));
            continue;
          }
          if (!cancelled) setStatus('error');
        }
      }
    })();
    return () => {
      cancelled = true;
      loadedDoc?.destroy?.();
    };
  }, [url]);

  // Track the scroll container's usable inner width so pages fit-to-width.
  React.useEffect(() => {
    const el = scrollRef.current;
    if (!el) return;
    const measure = () => setAvailWidth(Math.max(0, el.clientWidth - PAGE_PAD_X * 2));
    const ro = new ResizeObserver(measure);
    ro.observe(el);
    measure();
    return () => ro.disconnect();
  }, [status]);

  const zoomIn = React.useCallback(() => setZoom((z) => Math.min(ZOOM_MAX, +(z + ZOOM_STEP).toFixed(2))), []);
  const zoomOut = React.useCallback(() => setZoom((z) => Math.max(ZOOM_MIN, +(z - ZOOM_STEP).toFixed(2))), []);
  const resetZoom = React.useCallback(() => setZoom(1), []);

  // Native browser PDF fallback — used when pdf.js can't render the file.
  if (status === 'error') {
    if (!url) {
      return (
        <div style={{ padding: '24px', color: 'var(--text-muted)', fontSize: 14 }}>
          {t('docs.pdf.loadFailed')}
        </div>
      );
    }
    return (
      <iframe
        src={`${url}#toolbar=1&navpanes=0`}
        title={t('docs.pdf.previewTitle')}
        style={{ width: '100%', height: '100%', border: 'none', background: '#fff' }}
        className="block"
      />
    );
  }

  return (
    <div style={{ position: 'relative', height: '100%', background: GUTTER_BG }}>
      {/* Zoom toolbar — top-right pill. Hidden when the parent controls
          zoom (it renders its own control in the filename header). */}
      {status === 'ready' && !controlled && (
        <div
          style={{
            position: 'absolute',
            top: 12,
            insetInlineEnd: 16,
            zIndex: 2,
            display: 'flex',
            alignItems: 'center',
            gap: 2,
            padding: 4,
            borderRadius: 10,
            background: 'rgba(28,28,28,0.92)',
            border: '1px solid var(--border-composer)',
            backdropFilter: 'blur(8px)',
          }}
        >
          <ZoomButton label="−" onClick={zoomOut} disabled={zoom <= ZOOM_MIN} />
          <button
            type="button"
            onClick={resetZoom}
            title={t('docs.pdf.resetZoom')}
            style={{
              minWidth: 48,
              height: 26,
              fontSize: 12,
              fontWeight: 600,
              color: 'var(--syn-text)',
              background: 'transparent',
              border: 'none',
              cursor: 'pointer',
            }}
          >
            {Math.round(zoom * 100)}%
          </button>
          <ZoomButton label="+" onClick={zoomIn} disabled={zoom >= ZOOM_MAX} />
        </div>
      )}

      <div
        ref={scrollRef}
        style={{
          height: '100%',
          overflow: 'auto',
          padding: PAGE_PAD_X,
          boxSizing: 'border-box',
        }}
      >
        {status === 'loading' && (
          /* Match the Preview page's loading UX (#476) — the shared cooking
             loader instead of plain "Loading PDF…" text. Transparent bg so it
             blends with the viewer; fills the viewport height so it centers. */
          <CookingLoader
            caption={t('docs.pdf.loadingPreview')}
            style={{ backgroundColor: 'transparent', height: '100%', minHeight: 240 }}
          />
        )}

        {status === 'ready' && doc && availWidth > 0 && (
          <div style={{ display: 'flex', flexDirection: 'column', alignItems: 'center', gap: PAGE_GAP }}>
            {dims.map((dim, i) => {
              // Fit each page to the available width, then apply user zoom.
              const fitScale = availWidth / dim.w;
              const scale = +(fitScale * zoom).toFixed(3);
              return (
                <PdfPage
                  key={i}
                  doc={doc}
                  pageNumber={i + 1}
                  dim={dim}
                  scale={scale}
                />
              );
            })}
          </div>
        )}
      </div>
    </div>
  );
}

function ZoomButton({ label, onClick, disabled }: { label: string; onClick: () => void; disabled?: boolean }) {
  return (
    <button
      type="button"
      onClick={onClick}
      disabled={disabled}
      style={{
        width: 26,
        height: 26,
        fontSize: 16,
        lineHeight: '20px',
        color: disabled ? '#5A5A5A' : 'var(--syn-text)',
        background: 'transparent',
        border: 'none',
        borderRadius: 6,
        cursor: disabled ? 'default' : 'pointer',
      }}
    >
      {label}
    </button>
  );
}

interface PdfPageProps {
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  doc: any;
  pageNumber: number;
  dim: PageDim;
  /** CSS-px render scale relative to the page's intrinsic size. */
  scale: number;
}

/**
 * A single PDF page. Reserves its layout box immediately (from the known
 * intrinsic dimensions) and paints to canvas only once it scrolls near the
 * viewport, so a 200-page PDF doesn't rasterize every page up front.
 */
function PdfPage({ doc, pageNumber, dim, scale }: PdfPageProps) {
  const wrapRef = React.useRef<HTMLDivElement>(null);
  const canvasRef = React.useRef<HTMLCanvasElement>(null);
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const renderTaskRef = React.useRef<any>(null);
  const [visible, setVisible] = React.useState(false);

  const cssW = Math.round(dim.w * scale);
  const cssH = Math.round(dim.h * scale);

  /* Visible when the page nears the viewport (600px lookahead, so it is
     painted by the time the reader scrolls to it) — and not visible once it
     has been out of range for a moment, which is what frees its canvas below.

     This used to be a one-way latch: `setVisible(true)` with nothing that ever
     set it back. Every page the reader passed kept a full-resolution bitmap for
     as long as the panel stayed open, and at the capped 2× DPR one Letter page
     is around 14 MB of canvas — so a long PDF walked the tab into memory
     exhaustion and froze it, and the further you read the worse it got.

     The delay is hysteresis: fast scrolling flickers pages in and out of the
     margin, and dropping a bitmap that is about to be wanted again only buys a
     repaint. */
  React.useEffect(() => {
    const el = wrapRef.current;
    if (!el) return;
    let releaseTimer = 0;
    const io = new IntersectionObserver(
      (entries) => {
        window.clearTimeout(releaseTimer);
        if (entries.some((e) => e.isIntersecting)) {
          setVisible(true);
        } else {
          releaseTimer = window.setTimeout(() => setVisible(false), CANVAS_RELEASE_DELAY_MS);
        }
      },
      { rootMargin: '600px 0px' },
    );
    io.observe(el);
    return () => { window.clearTimeout(releaseTimer); io.disconnect(); };
  }, []);

  // Paint (or repaint on scale change) once visible.
  React.useEffect(() => {
    if (!visible || !doc || scale <= 0) return;
    let cancelled = false;
    (async () => {
      try {
        const page = await doc.getPage(pageNumber);
        if (cancelled) return;
        const dpr = dprCap();
        const viewport = page.getViewport({ scale: scale * dpr });
        const canvas = canvasRef.current;
        const ctx = canvas?.getContext('2d');
        if (!canvas || !ctx) return;
        if (renderTaskRef.current) {
          try { renderTaskRef.current.cancel(); } catch { /* already done */ }
        }
        canvas.width = Math.floor(viewport.width);
        canvas.height = Math.floor(viewport.height);
        canvas.style.width = `${Math.round(viewport.width / dpr)}px`;
        canvas.style.height = `${Math.round(viewport.height / dpr)}px`;
        const task = page.render({ canvasContext: ctx, viewport });
        renderTaskRef.current = task;
        await task.promise;
      } catch { /* cancelled render or transient page error — ignore */ }
    })();
    return () => {
      cancelled = true;
      if (renderTaskRef.current) {
        try { renderTaskRef.current.cancel(); } catch { /* already done */ }
        renderTaskRef.current = null;
      }
      /* Give the pixels back. The wrapper and the canvas element both keep
         their CSS box (sized from `dim`), so the scroll column does not move —
         only the bitmap goes. It repaints from `doc` if the reader returns. */
      const canvas = canvasRef.current;
      if (canvas) {
        canvas.width = 0;
        canvas.height = 0;
      }
    };
  }, [visible, doc, pageNumber, scale]);

  return (
    <div
      ref={wrapRef}
      style={{
        width: cssW,
        height: cssH,
        background: '#FFFFFF',
        boxShadow: '0 1px 6px rgba(0,0,0,0.4)',
        flexShrink: 0,
      }}
    >
      <canvas ref={canvasRef} style={{ display: 'block', width: cssW, height: cssH }} />
    </div>
  );
}

interface PdfThumbnailProps {
  url: string;
  /** Target render width in CSS px (height derives from page aspect). */
  width: number;
  /** Max height in CSS px; the canvas is cropped (top-anchored) beyond it. */
  maxHeight?: number;
}

/**
 * PdfThumbnail — renders just the first page of a PDF to a canvas for use in
 * compact preview cards. Crops to maxHeight (top-anchored) so the card shows
 * the document header at a glance instead of raw text.
 */
export function PdfThumbnail({ url, width, maxHeight }: PdfThumbnailProps) {
  const { t } = useT();
  const canvasRef = React.useRef<HTMLCanvasElement>(null);
  const [status, setStatus] = React.useState<LoadStatus>('loading');
  const [cssH, setCssH] = React.useState(0);

  React.useEffect(() => {
    if (!url || width <= 0) { setStatus('error'); return; }
    let cancelled = false;
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    let loadedDoc: any = null;
    setStatus('loading');
    (async () => {
      try {
        const pdfjs = await loadPdfjs();
        loadedDoc = await runServeTask(() => pdfjs.getDocument({ url, withCredentials: false }).promise);
        if (cancelled) { loadedDoc?.destroy?.(); return; }
        const page = await loadedDoc.getPage(1);
        if (cancelled) { loadedDoc?.destroy?.(); return; }
        const base = page.getViewport({ scale: 1 });
        const scale = width / base.width;
        const dpr = dprCap();
        const viewport = page.getViewport({ scale: scale * dpr });
        const canvas = canvasRef.current;
        const ctx = canvas?.getContext('2d');
        if (!canvas || !ctx) { setStatus('error'); return; }
        canvas.width = Math.floor(viewport.width);
        canvas.height = Math.floor(viewport.height);
        canvas.style.width = `${width}px`;
        canvas.style.height = `${Math.round(viewport.height / dpr)}px`;
        setCssH(Math.round(viewport.height / dpr));
        await page.render({ canvasContext: ctx, viewport }).promise;
        if (cancelled) return;
        setStatus('ready');
      } catch {
        if (!cancelled) setStatus('error');
      } finally {
        // Keep the doc alive only as long as needed for the single render.
        if (cancelled) loadedDoc?.destroy?.();
      }
    })();
    return () => {
      cancelled = true;
      loadedDoc?.destroy?.();
    };
  }, [url, width]);

  if (status === 'error') {
    return <span style={{ fontSize: 11, color: 'var(--text-muted)' }}>{t('docs.pdf.previewUnavailable')}</span>;
  }

  return (
    <div
      style={{
        width,
        maxHeight,
        overflow: 'hidden',
        borderRadius: 4,
        background: '#FFFFFF',
      }}
    >
      {status === 'loading' && (
        <span style={{ fontSize: 11, color: 'var(--text-muted)' }}>{t('common.loading')}</span>
      )}
      <canvas ref={canvasRef} style={{ display: 'block', width, height: cssH || undefined }} />
    </div>
  );
}

/* ── PDF text / metadata extraction (for text-style preview cards) ── */

export interface PdfPreviewData {
  /** Document Title from the PDF metadata (info.Title), if present. */
  title: string | null;
  /** Document Author from the PDF metadata (info.Author), if present. */
  author: string | null;
  /** Total page count. */
  pageCount: number;
  /** First-page text, reconstructed into lines (whitespace-collapsed). */
  textLines: string[];
}

/** Reconstruct visual lines from pdf.js text items using the `hasEOL` flag. */
// eslint-disable-next-line @typescript-eslint/no-explicit-any
function reconstructLines(items: any[]): string[] {
  const lines: string[] = [];
  let current = '';
  for (const it of items) {
    // Skip TextMarkedContent items (no `str`); only TextItems carry text.
    if (!it || typeof it.str !== 'string') continue;
    current += it.str;
    if (it.hasEOL) {
      lines.push(current);
      current = '';
    }
  }
  if (current.trim()) lines.push(current);
  return lines.map((l) => l.replace(/\s+/g, ' ').trim()).filter(Boolean);
}

// A parsed PDF preview is immutable for a given URL, so cache the result and
// share any in-flight parse. This stops a hover from firing the fetch twice
// (React.StrictMode double-invokes effects in dev) and stops a re-hover from
// re-downloading + re-parsing the same PDF (#197).
const pdfPreviewCache = new Map<string, PdfPreviewData>();
const pdfPreviewInflight = new Map<string, Promise<PdfPreviewData>>();

async function parsePdfPreview(url: string): Promise<PdfPreviewData> {
  const pdfjs = await loadPdfjs();
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const doc: any = await runServeTask(() => pdfjs.getDocument({ url, withCredentials: false }).promise);
  try {
    const pageCount: number = doc.numPages ?? 0;

    let title: string | null = null;
    let author: string | null = null;
    try {
      const meta = await doc.getMetadata();
      // eslint-disable-next-line @typescript-eslint/no-explicit-any
      const info: any = meta?.info || {};
      title = (typeof info.Title === 'string' ? info.Title.trim() : '') || null;
      author = (typeof info.Author === 'string' ? info.Author.trim() : '') || null;
    } catch { /* metadata is optional */ }

    let textLines: string[] = [];
    try {
      const page = await doc.getPage(1);
      const tc = await page.getTextContent();
      textLines = reconstructLines(tc.items);
    } catch { /* first-page text is optional */ }

    return { title, author, pageCount, textLines };
  } finally {
    doc?.destroy?.();
  }
}

/**
 * extractPdfPreview — parse a PDF (in-browser, never uploaded) and return its
 * Title/Author metadata, page count, and first-page text so a compact card can
 * render a text-style preview (matching the markdown doc card) instead of a
 * rendered page image. Cached + de-duped per URL; throws on load/parse failure
 * so callers can show an error state.
 */
export function extractPdfPreview(url: string): Promise<PdfPreviewData> {
  const cached = pdfPreviewCache.get(url);
  if (cached) return Promise.resolve(cached);

  let inflight = pdfPreviewInflight.get(url);
  if (!inflight) {
    inflight = parsePdfPreview(url);
    pdfPreviewInflight.set(url, inflight);
    inflight
      .then((data) => { pdfPreviewCache.set(url, data); })
      .catch(() => { /* don't cache failures — let a later hover retry */ })
      .finally(() => {
        if (pdfPreviewInflight.get(url) === inflight) pdfPreviewInflight.delete(url);
      });
  }
  return inflight;
}
