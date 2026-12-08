import * as React from 'react';
import { getArtifactServeUrl } from '../../utils/workspacePath';
import { serveText } from '../../utils/serveFetch';
import { renderMarkdown } from '../../utils/markdown';
import { PdfCanvasViewer, clampZoom, ZOOM_STEP, ZOOM_MIN, ZOOM_MAX } from './PdfCanvasViewer';
import { PreviewMaximizeWrapper } from './PreviewMaximizeWrapper';
import { CookingLoader } from './CookingLoader';
import { useT } from '../../i18n/react';
import { DocFileDropdown, type DocEntry } from './DocFileDropdown';
import { useChat } from '../../context/ChatContext';
import { useWorkspaceFiles } from '../../hooks/useWorkspaceFiles';
import { useSiteMedia } from '../../hooks/useSiteMedia';
import { categorize, categorizeSiteMedia, categorizeByName, flattenWorkspaceFiles, extractUploadTimestamp } from './MediaGalleryPanel';

/**
 * DocViewerPanel — full-pane reader for a single opened doc.
 *
 * Completely independent from ArtifactPanel: the Files-panel "Open file"
 * action routes here via the dedicated `openedDocs` / `activeDocId`
 * state in ChatContext, so opening a doc never collides with code-file
 * artifacts (those still use ArtifactPanel via the Code tab).
 *
 * Renders:
 *   - .md / .txt / .json / .csv / etc. → fetched body with lightweight
 *     markdown formatting (headers, bullets, paragraphs)
 *   - .pdf                              → visual document rendering via
 *     PdfCanvasViewer (pdf.js → canvas; preserves layout, fonts, images,
 *     tables). NOT raw text extraction.
 *   - binary / unknown                   → fallback placeholder
 */

const FONT_GEIST = 'Geist, Inter Tight, ui-sans-serif, system-ui';

/* Single shared geometry for ALL three toolbar background containers — the
   title-filename bar, the left icon-button chips, and the right zoom chip.
   One source of truth so they can never drift to different heights (the
   earlier bug where the zoom chip rendered taller than the title bar).
   Each container uses: height = TOOLBAR_BAR_H, box-sizing: border-box,
   padding-top/bottom = 0, display: flex, align-items: center, and
   border-radius = TOOLBAR_BAR_RADIUS. */
/* Matched to the Preview tab's top bar (PreviewPanelHeader, #476): a 50px-tall
   bar with a 32px pill at 6px radius. The strip's 9px top/bottom padding + this
   32px bar = 50px total, identical to the Preview header height. */
const TOOLBAR_BAR_H = 32;
const TOOLBAR_BAR_RADIUS = 6;

const COLOR = {
  panelBg: 'var(--surface-canvas)',   // B3-DM — surround behind the filename strip
  contentBg: 'var(--bg-elevated)', // B4-DM — Figma 5775:2235 content area fill
  stripBg: 'var(--border-composer)',   // B6-DM — match the right-panel tab pills + Preview URL pill (#476)
  border: 'var(--border-composer)',    // B6-DM — Figma 1px top divider above content
  text: 'var(--text-muted)',      // G2-DM
  /* Was #FFFFFF: white headings on a content area that is white in light
     mode, so every heading in a document disappeared. --text-primary is
     #f2f2f2 in dark, the brightest text token, and near-black in light. */
  heading: 'var(--text-primary)',
  stripText: 'var(--G1-DM)', // #797979 — Figma 5775:2224 centered filename
  iconDim: 'var(--text-placeholder)',   // preview.icon-dim — matches the Preview tab toolbar icons (PreviewPanelHeader)
  filename: 'var(--status-info)', // #6C8DA8 in dark; deeper in light to read on white
} as const;

/* Pill search/chevron glyphs — verbatim from the Preview tab's URL pill
   (PreviewPanelHeader), so the filename pill reads as the same control. */
function IconPillSearch() {
  return (
    <svg width="14" height="14" viewBox="0 0 14 14" fill="none" aria-hidden>
      <path d="M12.25 12.25L9.7125 9.7125M11.0833 6.41667C11.0833 8.994 8.994 11.0833 6.41667 11.0833C3.83934 11.0833 1.75 8.994 1.75 6.41667C1.75 3.83934 3.83934 1.75 6.41667 1.75C8.994 1.75 11.0833 3.83934 11.0833 6.41667Z" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}
function IconPillChevronDown() {
  return (
    <svg width="14" height="14" viewBox="0 0 14 14" fill="none" aria-hidden>
      <path d="M3.5 5.25L7 8.75L10.5 5.25" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}
function IconPillChevronUp() {
  return (
    <svg width="14" height="14" viewBox="0 0 14 14" fill="none" aria-hidden>
      <path d="M3.5 8.75L7 5.25L10.5 8.75" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

/**
 * Filename header strip — now a Preview-style address bar. The centered
 * label pill became a clickable file-switcher pill (search icon · name ·
 * chevron) that opens DocFileDropdown, listing EVERY doc/PDF file in the
 * workspace (not just already-open tabs — kanban #921 follow-up: the
 * dropdown used to only list `openedDocs`, so after the #906 sibling
 * auto-open was reverted it showed just the one file the user had opened).
 * Picking an already-open doc switches its tab. Picking one that isn't
 * open yet swaps the CURRENT tab's content in place (switchDocFile) rather
 * than stacking a new pill — mirrors the Preview tab's URL dropdown, which
 * swaps pages without adding tabs. The Files-panel "Open file" action is
 * unaffected — it still calls openDocFile, which gives each file its own
 * pill; only this dropdown reuses the active tab.
 */
function FilenameStrip({ name, left, right }: { name: string; left?: React.ReactNode; right?: React.ReactNode }) {
  const { openedDocs, activeDocId, setActiveDocId, switchDocFile } = useChat();
  const { files: workspaceTree } = useWorkspaceFiles();
  const { media: siteMedia } = useSiteMedia();
  const [open, setOpen] = React.useState(false);

  // Every doc/PDF in the workspace, not just the tabs opened so far. Doc
  // entries already open reuse their real tab id (so selecting them just
  // switches tabs); everything else gets a `ws:`-prefixed synthetic id
  // that onSelect below recognizes as "not open yet, open it".
  const allDocs = React.useMemo<DocEntry[]>(() => {
    const openByPath = new Map(openedDocs.map((d) => [d.path, d]));
    // Dedupe by filename (case-insensitive), not path — the same document
    // routinely exists at more than one workspace path (a copy in a
    // subfolder, or an open tab whose path differs from the tree entry),
    // which otherwise lists it two or three times in the picker. Open tabs
    // are folded in FIRST so the active doc always survives dedup with its
    // real, selectable id (a synthetic `ws:` entry would only re-open it).
    const seen = new Set<string>();
    const out: DocEntry[] = [];
    const nameKey = (name: string) => name.trim().toLowerCase();
    // Images/videos/audio share one tab per kind regardless of extension
    // (kanban #119 follow-up: "images" should show every image type, not
    // just .jpg) — docs keep their existing per-extension split (undefined
    // group falls back to docGroupOf's extension logic). Fonts are excluded
    // from this switcher entirely; nothing here can render a font file.
    const groupFor = (cat: ReturnType<typeof categorizeByName>): string | undefined =>
      cat === 'images' || cat === 'videos' || cat === 'audio' ? cat : undefined;
    for (const d of openedDocs) {
      if (categorizeByName(d.name) === 'fonts') continue;
      const k = nameKey(d.name);
      if (seen.has(k)) continue;
      seen.add(k);
      out.push({ ...d, group: groupFor(categorizeByName(d.name)) });
    }
    // Every recognized file kind except fonts — DocViewerPanel's
    // classifyDoc/render already handles image/video/audio content
    // natively (see the 'image' branch above). Restricting this to 'docs'
    // meant the switcher couldn't find any image/video already sitting in
    // the workspace or WP media library, even though opening one via the
    // Files tab uses this exact tab system.
    for (const f of flattenWorkspaceFiles(workspaceTree)) {
      const cat = categorize(f);
      if (!cat || cat === 'fonts') continue;
      const k = nameKey(f.name);
      if (seen.has(k)) continue;
      seen.add(k);
      const openTab = openByPath.get(f.path);
      out.push(openTab ?? { id: `ws:${f.path}`, path: f.path, name: f.name, openedAt: extractUploadTimestamp(f.name) ?? 0, group: groupFor(cat) });
    }
    // Uploaded media/documents are mirrored to the WP media library and
    // HIDDEN from the workspace tree (local copies live in `.docmirror/` /
    // are otherwise not in the tree), so include WP-media items here too
    // (except fonts) — otherwise a just-uploaded file never appears in this
    // switcher until it's opened. useSiteMedia refreshes after an upload,
    // so the list stays current as new files arrive.
    for (const m of siteMedia) {
      if (!m.url) continue;
      const cat = categorizeSiteMedia(m);
      if (cat === 'fonts') continue;
      const k = nameKey(m.filename);
      if (seen.has(k)) continue;
      seen.add(k);
      const openTab = openByPath.get(m.url);
      out.push(openTab ?? { id: `ws:${m.url}`, path: m.url, name: m.filename, openedAt: m.modified || 0, group: groupFor(cat) });
    }
    return out;
  }, [workspaceTree, openedDocs, siteMedia]);

  const handleSelect = (id: string) => {
    if (id.startsWith('ws:')) {
      const entry = allDocs.find((d) => d.id === id);
      if (entry && activeDocId) switchDocFile(activeDocId, entry.path, entry.name);
      return;
    }
    setActiveDocId(id);
  };

  return (
    // Flex row — identical geometry to the Preview header (PreviewPanelHeader):
    // paddingLeft 16 / paddingRight 12, 12px gap between clusters, so the left
    // icons, pill, and right cluster line up exactly with the Preview tab.
    // `position: relative` anchors the dropdown.
    <div style={{ position: 'relative', flexShrink: 0, paddingTop: 9, paddingBottom: 9, paddingInlineStart: 16, paddingInlineEnd: 12, backgroundColor: COLOR.panelBg, display: 'flex', alignItems: 'center', gap: 12 }}>
      {left && (
        // 4px gap between 22×22 buttons = 26px icon-to-icon (Preview parity);
        // marginRight -4 absorbs 4 of the parent's 12px gap so the pill lands
        // at the same x as the Preview tab's URL pill.
        <div style={{ height: TOOLBAR_BAR_H, display: 'flex', alignItems: 'center', gap: 4, marginInlineEnd: -4, flexShrink: 0 }}>
          {left}
        </div>
      )}
      {/* Title pill — flex-grows to fill the column. Click toggles the
          file-picker dropdown (Preview-tab parity). Hidden while the dropdown
          is open since the dropdown's search row sits exactly over it. */}
      <button
        type="button"
        title={name}
        onClick={() => setOpen((v) => !v)}
        aria-haspopup="dialog"
        aria-expanded={open}
        data-styled
        /* `.preview-url-pill` reapplies the #222 pill fill with !important —
           WP admin's button reset strips the inline backgroundColor below, so
           without the class the pill collapses into the bar (same fix the
           Preview tab's URL pill uses). */
        className="preview-url-pill"
        style={{
          flex: '1 1 0',
          minWidth: 0,
          height: TOOLBAR_BAR_H,
          boxSizing: 'border-box',
          borderRadius: TOOLBAR_BAR_RADIUS,
          backgroundColor: COLOR.stripBg,
          display: 'flex',
          alignItems: 'center',
          gap: 6,
          padding: '0 9px',
          border: 'none',
          cursor: 'pointer',
          color: COLOR.iconDim,
          textAlign: 'start',
          /* `undefined`, not 'visible' — an explicit 'visible' overrides the
             `visibility: hidden` the right panel puts on inactive tabs, which
             makes this pill paint over whatever tab is really on screen. */
          visibility: open ? 'hidden' : undefined,
        }}
      >
        <span style={{ display: 'inline-flex', flexShrink: 0, color: COLOR.iconDim }}>
          <IconPillSearch />
        </span>
        <span
          style={{
            flex: 1,
            minWidth: 0,
            fontFamily: FONT_GEIST,
            fontWeight: 500,
            fontSize: 13,
            lineHeight: '16px',
            color: COLOR.stripText,
            whiteSpace: 'nowrap',
            overflow: 'hidden',
            textOverflow: 'ellipsis',
          }}
        >
          {name}
        </span>
        <span style={{ display: 'inline-flex', flexShrink: 0, color: COLOR.iconDim }}>
          {open ? <IconPillChevronUp /> : <IconPillChevronDown />}
        </span>
      </button>

      <DocFileDropdown
        open={open}
        onClose={() => setOpen(false)}
        docs={allDocs}
        activeId={activeDocId}
        onSelect={handleSelect}
      />

      {right && (
        <div style={{ height: TOOLBAR_BAR_H, display: 'flex', alignItems: 'center', flexShrink: 0 }}>
          {right}
        </div>
      )}
    </div>
  );
}

/* ── Header icon button (left cluster) ──
   Plain transparent button (NO chip) with a var(--text-placeholder) glyph, matching the
   Preview tab's nav icons (maximize / external / refresh) which sit bare on
   the bar — only the center pill is filled. A subtle bg appears on hover. */
function HeaderIconButton({
  title,
  onClick,
  children,
}: {
  title: string;
  onClick: () => void;
  children: React.ReactNode;
}) {
  return (
    <button
      type="button"
      title={title}
      aria-label={title}
      onClick={onClick}
      data-styled
      /* `.doc-toolbar-btn` forces the var(--text-placeholder) glyph + hover fill via !important.
         WP admin's button reset strips inline color/background, so the color
         and hover MUST come from the class (mirrors .preview-nav-btn). */
      className="doc-toolbar-btn"
      style={{
        // 22×22 hit target with the 14px glyph centered (+4px inset) — identical
        // to the Preview header's NavButton, so with paddingLeft 16 the first
        // icon lands at x:20, exactly matching the Preview tab's left icons.
        width: 22,
        height: 22,
        boxSizing: 'border-box',
        display: 'flex',
        alignItems: 'center',
        justifyContent: 'center',
        borderRadius: TOOLBAR_BAR_RADIUS,
        cursor: 'pointer',
        paddingTop: 0,
        paddingBottom: 0,
        paddingInlineStart: 0,
        paddingInlineEnd: 0,
        transition: 'background-color 120ms, color 120ms',
      }}
    >
      {children}
    </button>
  );
}

/* Full-preview (maximize) glyph — verbatim SVG from the design.
   Rendered at 14px (viewBox stays 16) to match the Preview tab toolbar icons. */
function IconFullPreview() {
  return (
    <svg width="14" height="14" viewBox="0 0 16 16" fill="none" aria-hidden>
      <path d="M5.33333 2H5.2C4.0799 2 3.51984 2 3.09202 2.21799C2.71569 2.40973 2.40973 2.71569 2.21799 3.09202C2 3.51984 2 4.0799 2 5.2V5.33333M5.33333 14H5.2C4.0799 14 3.51984 14 3.09202 13.782C2.71569 13.5903 2.40973 13.2843 2.21799 12.908C2 12.4802 2 11.9201 2 10.8V10.6667M14 5.33333V5.2C14 4.07989 14 3.51984 13.782 3.09202C13.5903 2.71569 13.2843 2.40973 12.908 2.21799C12.4802 2 11.9201 2 10.8 2H10.6667M14 10.6667V10.8C14 11.9201 14 12.4802 13.782 12.908C13.5903 13.2843 13.2843 13.5903 12.908 13.782C12.4802 14 11.9201 14 10.8 14H10.6667" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

/* Open-in-new-tab (external) glyph — verbatim SVG from the design. */
function IconOpenExternal() {
  return (
    <svg width="14" height="14" viewBox="0 0 16 16" fill="none" aria-hidden>
      <path d="M9.99999 2.00001H14L14 6.00001M14 2.00001L8 8M6.66667 2H5.2C4.0799 2 3.51984 2 3.09202 2.21799C2.71569 2.40973 2.40973 2.71569 2.21799 3.09202C2 3.51984 2 4.07989 2 5.2V10.8C2 11.9201 2 12.4802 2.21799 12.908C2.40973 13.2843 2.71569 13.5903 3.09202 13.782C3.51984 14 4.07989 14 5.2 14H10.8C11.9201 14 12.4802 14 12.908 13.782C13.2843 13.5903 13.5903 13.2843 13.782 12.908C14 12.4802 14 11.9201 14 10.8V9.33333" stroke="currentColor" strokeWidth="1.4" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

/* Download glyph — arrow into a tray, same stroke style as the others. */
function IconDownload() {
  return (
    <svg width="14" height="14" viewBox="0 0 16 16" fill="none" aria-hidden>
      <path d="M14 10v2.667A1.333 1.333 0 0 1 12.667 14H3.333A1.333 1.333 0 0 1 2 12.667V10M4.667 6.667 8 10m0 0 3.333-3.333M8 10V2" stroke="currentColor" strokeWidth="1.4" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

/**
 * Zoom control (− 100% +) — Figma image copy 8/10. Pinned into the
 * filename header (top-right) instead of floating over the document.
 */
function ZoomControl({
  zoom,
  onZoomOut,
  onZoomIn,
}: {
  zoom: number;
  onZoomOut: () => void;
  onZoomIn: () => void;
}) {
  /* Zoom-out / zoom-in buttons sit bare on the bar (like the Preview tab's
     viewport icons) and just tint on hover. The % label sits between them.
     The glyph dims to var(--border-input) at the range ends. Color + hover come from the
     `.doc-toolbar-btn` class because WP admin's button reset strips the inline
     equivalents with !important. */
  const { t } = useT();
  const btn = (kind: 'out' | 'in', onClick: () => void, disabled: boolean) => (
    <button
      type="button"
      title={kind === 'out' ? t('docs.viewer.zoomOut') : t('docs.viewer.zoomIn')}
      aria-label={kind === 'out' ? t('docs.viewer.zoomOut') : t('docs.viewer.zoomIn')}
      onClick={onClick}
      disabled={disabled}
      data-styled
      className="doc-toolbar-btn"
      style={{
        // 32×32 hit target — matches the Preview header's viewport buttons
        // exactly so the right cluster lines up 1:1 with the Preview tab.
        width: 32,
        height: 32,
        display: 'inline-flex',
        alignItems: 'center',
        justifyContent: 'center',
        borderRadius: 6,
        cursor: disabled ? 'default' : 'pointer',
        padding: 0,
        transition: 'color 120ms, background-color 120ms',
      }}
    >
      {kind === 'out' ? (
        <svg width="14" height="14" viewBox="0 0 16 16" fill="none" aria-hidden>
          <path d="M3.33 8H12.67" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" />
        </svg>
      ) : (
        <svg width="14" height="14" viewBox="0 0 16 16" fill="none" aria-hidden>
          <path d="M8 3.33V12.67M3.33 8H12.67" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" />
        </svg>
      )}
    </button>
  );
  return (
    <div
      style={{
        /* No chip background — the zoom cluster sits bare on the bar like the
           Preview tab's right-side viewport icons, so only the center pill is
           filled. Shares TOOLBAR_BAR_H so it stays aligned with the pill. */
        height: TOOLBAR_BAR_H,
        boxSizing: 'border-box',
        display: 'flex',
        alignItems: 'center',
        gap: 2,
        fontFamily: FONT_GEIST,
        backgroundColor: 'transparent',
        borderRadius: TOOLBAR_BAR_RADIUS,
        paddingTop: 0,
        paddingBottom: 0,
        paddingInlineStart: 4,
        paddingInlineEnd: 4,
      }}
    >
      {btn('out', onZoomOut, zoom <= ZOOM_MIN)}
      <span style={{ minWidth: 38, textAlign: 'center', fontSize: 12, fontWeight: 600, color: COLOR.stripText }}>
        {Math.round(zoom * 100)}%
      </span>
      {btn('in', onZoomIn, zoom >= ZOOM_MAX)}
    </div>
  );
}

const TEXT_PREVIEW_EXTS = /\.(txt|md|markdown|html?|json|yaml|yml|xml|csv|js|ts|tsx|jsx|css|scss|sass|less|py|rb|php|sh|bash|zsh|sql|log|ini|toml|env)$/i;
const IMAGE_PREVIEW_EXTS = /\.(png|jpe?g|gif|webp|svg|bmp|avif|ico)$/i;
const VIDEO_PREVIEW_EXTS = /\.(mp4|webm|ogv?|mov|m4v)$/i;
const AUDIO_PREVIEW_EXTS = /\.(mp3|wav|ogg|m4a|flac|aac)$/i;

interface DocViewerPanelProps {
  path: string;
  name: string;
}

/* Doc-like text (prose) renders as rich Markdown via the shared design-system
   renderer. Code/data files render as a fenced code block so they keep their
   raw formatting + syntax highlighting instead of being mangled by Markdown
   (a stray `#` or `*` in JSON/CSV would otherwise become a heading/emphasis). */
const CODE_LIKE_EXTS = /\.(html?|json|ya?ml|xml|csv|jsx?|tsx?|css|s[ca]ss|less|py|rb|php|sh|bash|zsh|sql|ini|toml|env)$/i;
const EXT_TO_LANG: Record<string, string> = {
  js: 'javascript', jsx: 'javascript', ts: 'typescript', tsx: 'typescript',
  py: 'python', rb: 'ruby', sh: 'bash', bash: 'bash', zsh: 'bash',
  yml: 'yaml', htm: 'html',
};

/** Build the design-system Markdown HTML for a doc body. */
function docBodyToHtml(name: string, raw: string): string {
  if (CODE_LIKE_EXTS.test(name)) {
    const ext = (name.split('.').pop() || '').toLowerCase();
    const lang = EXT_TO_LANG[ext] ?? ext;
    // 4-backtick fence so any 3-backtick content inside the file can't close it early.
    return renderMarkdown('````' + lang + '\n' + raw + '\n````');
  }
  return renderMarkdown(raw);
}

interface DocBody {
  text: string | null;
  loading: boolean;
  error: boolean;
}

/**
 * Fetches text-based documents only. PDFs are rendered visually by
 * PdfCanvasViewer (not text-extracted), so this hook no-ops for them.
 */
function useDocBody(url: string | undefined, kind: 'text' | 'pdf' | 'image' | 'video' | 'audio' | 'binary'): DocBody {
  const [state, setState] = React.useState<DocBody>({ text: null, loading: false, error: false });
  React.useEffect(() => {
    if (!url || kind !== 'text') {
      setState({ text: null, loading: false, error: false });
      return;
    }
    let cancelled = false;
    setState({ text: null, loading: true, error: false });

    const controller = new AbortController();
    // The serve endpoint is a remote backend; a single fetch fails permanently
    // on any transient blip (network hiccup, backend 5xx, or a just-written file
    // not yet readable) — which surfaced as the INTERMITTENT "Failed to load
    // this file." (#164, follow-up to #141). serveText retries on 429/5xx with
    // backoff and shares the concurrency gate so opening a doc while the Files
    // grid is previewing others can't trip rate limiting (#197).
    serveText(url, controller.signal)
      .then((bodyText) => {
        if (cancelled) return;
        setState({ text: bodyText, loading: false, error: false });
      })
      .catch((err) => {
        if (cancelled || (err as Error).name === 'AbortError') return;
        setState({ text: null, loading: false, error: true });
      });
    return () => { cancelled = true; controller.abort(); };
  }, [url, kind]);
  return state;
}

function classifyDoc(name: string): 'text' | 'pdf' | 'image' | 'video' | 'audio' | 'binary' {
  if (/\.pdf$/i.test(name)) return 'pdf';
  if (IMAGE_PREVIEW_EXTS.test(name)) return 'image';
  if (VIDEO_PREVIEW_EXTS.test(name)) return 'video';
  if (AUDIO_PREVIEW_EXTS.test(name)) return 'audio';
  if (TEXT_PREVIEW_EXTS.test(name)) return 'text';
  return 'binary';
}

/* Shared header buttons for the image/video/audio viewers below — same
   "open in new tab" + "download" pair the PDF viewer's header uses. */
function MediaHeaderButtons({ url, onDownload }: { url: string | undefined; onDownload: () => void }) {
  const { t } = useT();
  return (
    <>
      <HeaderIconButton
        title={t('docs.viewer.openInNewTab')}
        onClick={() => { if (url) window.open(url, '_blank', 'noopener,noreferrer'); }}
      >
        <IconOpenExternal />
      </HeaderIconButton>
      <HeaderIconButton title={t('docs.viewer.download')} onClick={onDownload}>
        <IconDownload />
      </HeaderIconButton>
    </>
  );
}

export function DocViewerPanel({ path, name }: DocViewerPanelProps) {
  const { t } = useT();
  const url = getArtifactServeUrl(path);
  const kind = classifyDoc(name);
  const body = useDocBody(url, kind);
  const html = React.useMemo(
    () => (body.text ? docBodyToHtml(name, body.text) : ''),
    [name, body.text],
  );
  const [pdfZoom, setPdfZoom] = React.useState(1);
  const [maximized, setMaximized] = React.useState(false);

  // Download the file. The `download` attribute is IGNORED by the browser for
  // cross-origin URLs (the serve endpoint is a remote backend), so a plain
  // anchor just opens the file in a new tab. P4: fetch the bytes as a blob and
  // download via an object URL so the real filename is honoured; fall back to
  // the transient-anchor behaviour if the fetch fails (e.g. CORS/offline).
  const handleDownload = React.useCallback(async () => {
    if (!url) return;
    const anchorDownload = (href: string, revoke?: () => void) => {
      const a = document.createElement('a');
      a.href = href;
      a.download = name;
      a.rel = 'noopener';
      document.body.appendChild(a);
      a.click();
      a.remove();
      revoke?.();
    };
    try {
      const res = await fetch(url);
      if (!res.ok) throw new Error(`HTTP ${res.status}`);
      const blob = await res.blob();
      const objUrl = URL.createObjectURL(blob);
      // Revoke after a tick so the click has been processed.
      anchorDownload(objUrl, () => setTimeout(() => URL.revokeObjectURL(objUrl), 0));
    } catch {
      // Fallback: original direct-anchor behaviour (opens in a tab cross-origin,
      // but at least gives the user the file).
      anchorDownload(url);
    }
  }, [url, name]);

  // PDFs render as real documents (pdf.js → canvas). Use a flex column so the
  // filename header stays pinned and the viewer owns its own scroll region.
  if (kind === 'pdf') {
    return (
      <PreviewMaximizeWrapper maximized={maximized} onClose={() => setMaximized(false)}>
        {/* ph-no-capture on every viewer root below: an opened file (image,
            video, audio, PDF or text) is the customer's own content, so it
            stays out of PostHog session replay. */}
        <div
          className="ph-no-capture"
          style={{
            fontFamily: FONT_GEIST,
            backgroundColor: COLOR.panelBg,
            height: '100%',
            display: 'flex',
            flexDirection: 'column',
            boxSizing: 'border-box',
            color: COLOR.text,
          }}
        >
          <FilenameStrip
            name={name}
            left={
              <>
                <HeaderIconButton
                  title={maximized ? t('docs.viewer.exitFullPreview') : t('docs.viewer.fullPreview')}
                  onClick={() => setMaximized((v) => !v)}
                >
                  <IconFullPreview />
                </HeaderIconButton>
                <HeaderIconButton
                  title={t('docs.viewer.openInNewTab')}
                  onClick={() => { if (url) window.open(url, '_blank', 'noopener,noreferrer'); }}
                >
                  <IconOpenExternal />
                </HeaderIconButton>
                <HeaderIconButton title={t('docs.viewer.downloadPdf')} onClick={handleDownload}>
                  <IconDownload />
                </HeaderIconButton>
              </>
            }
            right={
              <ZoomControl
                zoom={pdfZoom}
                onZoomOut={() => setPdfZoom((z) => clampZoom(z - ZOOM_STEP))}
                onZoomIn={() => setPdfZoom((z) => clampZoom(z + ZOOM_STEP))}
              />
            }
          />
          <div style={{ flex: 1, minHeight: 0, borderTop: `1px solid ${COLOR.border}` }}>
            <PdfCanvasViewer url={url} zoom={pdfZoom} onZoomChange={setPdfZoom} />
          </div>
        </div>
      </PreviewMaximizeWrapper>
    );
  }

  if (kind === 'image') {
    return (
      <div className="ph-no-capture" style={{ fontFamily: FONT_GEIST, backgroundColor: COLOR.panelBg, height: '100%', display: 'flex', flexDirection: 'column', boxSizing: 'border-box', color: COLOR.text }}>
        <FilenameStrip name={name} left={<MediaHeaderButtons url={url} onDownload={handleDownload} />} />
        <div
          style={{
            flex: 1, minHeight: 0, overflow: 'auto', display: 'flex', alignItems: 'center', justifyContent: 'center',
            backgroundColor: COLOR.contentBg, borderTop: `1px solid ${COLOR.border}`, padding: 24, boxSizing: 'border-box',
          }}
        >
          {url && <img src={url} alt={name} style={{ maxWidth: '100%', maxHeight: '100%', objectFit: 'contain' }} />}
        </div>
      </div>
    );
  }

  if (kind === 'video') {
    return (
      <div className="ph-no-capture" style={{ fontFamily: FONT_GEIST, backgroundColor: COLOR.panelBg, height: '100%', display: 'flex', flexDirection: 'column', boxSizing: 'border-box', color: COLOR.text }}>
        <FilenameStrip name={name} left={<MediaHeaderButtons url={url} onDownload={handleDownload} />} />
        <div
          style={{
            flex: 1, minHeight: 0, display: 'flex', alignItems: 'center', justifyContent: 'center',
            backgroundColor: COLOR.contentBg, borderTop: `1px solid ${COLOR.border}`, padding: 24, boxSizing: 'border-box',
          }}
        >
          {url && (
            <video src={url} controls playsInline style={{ maxWidth: '100%', maxHeight: '100%' }} />
          )}
        </div>
      </div>
    );
  }

  if (kind === 'audio') {
    return (
      <div className="ph-no-capture" style={{ fontFamily: FONT_GEIST, backgroundColor: COLOR.panelBg, height: '100%', display: 'flex', flexDirection: 'column', boxSizing: 'border-box', color: COLOR.text }}>
        <FilenameStrip name={name} left={<MediaHeaderButtons url={url} onDownload={handleDownload} />} />
        <div
          style={{
            flex: 1, minHeight: 0, display: 'flex', flexDirection: 'column', alignItems: 'center', justifyContent: 'center', gap: 24,
            backgroundColor: COLOR.contentBg, borderTop: `1px solid ${COLOR.border}`, padding: 24, boxSizing: 'border-box',
          }}
        >
          <div style={{ fontSize: 14, color: COLOR.text }}>{name}</div>
          {url && <audio src={url} controls style={{ width: '100%', maxWidth: 420 }} />}
        </div>
      </div>
    );
  }

  return (
    <div
      className="ph-no-capture"
      style={{
        fontFamily: FONT_GEIST,
        backgroundColor: COLOR.panelBg,
        height: '100%',
        display: 'flex',
        flexDirection: 'column',
        boxSizing: 'border-box',
        color: COLOR.text,
      }}
    >
      {/* Figma filename strip — pinned above the scrolling content. */}
      <FilenameStrip name={name} />

      <div
        style={{
          flex: 1,
          minHeight: 0,
          overflowY: 'auto',
          padding: '16px 32px 48px',
          backgroundColor: COLOR.contentBg,
          borderTop: `1px solid ${COLOR.border}`,
        }}
      >
      {kind === 'binary' && (
        <div style={{ fontSize: 14, color: COLOR.text }}>
          {t('docs.viewer.binary')}
          {url && (
            <>
              {' '}
              <a
                href={url}
                target="_blank"
                rel="noopener noreferrer"
                style={{ color: COLOR.filename }}
              >
                {t('docs.viewer.openInNewTab')}
              </a>
              .
            </>
          )}
        </div>
      )}

      {kind !== 'binary' && body.loading && (
        /* Same Preview "cooking" loader the page/PDF previews use (#476) —
           consistent loading UX instead of a plain "Loading…" line. */
        <CookingLoader
          caption={t('docs.pdf.loadingPreview')}
          style={{ backgroundColor: 'transparent', width: '100%', minHeight: 320, padding: '40px 0' }}
        />
      )}
      {kind !== 'binary' && body.error && (
        <div style={{ fontSize: 14, color: COLOR.text }}>
          {t('docs.viewer.loadFailed')}
        </div>
      )}

      {kind !== 'binary' && body.text && (
        /* Same rich Markdown renderer + `.markdown-content` design-system
           styling the chat uses, so opened docs match the rest of the UI
           (heading sizes, line-heights, lists, tables, code blocks) instead
           of the old hand-rolled header/bullet/paragraph parser (#design).
           P7 (XSS): renderMarkdown() (utils/markdown.ts) runs the output
           through DOMPurify.sanitize with an explicit ALLOWED_TAGS/ATTR
           allowlist before returning, so this innerHTML is already sanitized —
           no extra escaping needed here. */
        <div
          dir="auto"
          className="markdown-content assistant-msg-geist text-[var(--text-body)] font-medium text-[15px] leading-[23px]"
          dangerouslySetInnerHTML={{ __html: html }}
        />
      )}
      </div>
    </div>
  );
}
