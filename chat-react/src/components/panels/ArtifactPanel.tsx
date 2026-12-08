import * as React from 'react';
import { Download, Copy, ExternalLink, X, FileText, FileCode, Image as ImageIcon, FileSpreadsheet, File as FileIcon, FileWarning } from 'lucide-react';
import hljs from 'highlight.js/lib/core';
import { renderMarkdown } from '../../utils/markdown';
import { loadMonaco, wposMonacoTheme } from '../../utils/loadMonaco';
import { useT } from '../../i18n/react';
import { classifyArtifact, getArtifactServeUrl, basename, getExtension, type ArtifactFile, type ArtifactKind } from '../../utils/workspacePath';

// markdown.ts has already imported hljs/lib/core (same singleton due to ESM module
// caching) and registered the language packs we need. Re-importing here just gets
// us the configured instance — no extra language code is bundled.

interface ArtifactPanelProps {
  file: ArtifactFile;
  /** Optional close handler — header shows an X when provided. */
  onClose?: () => void;
}

/* ── Kind-specific icon for the header ── */
function HeaderIcon({ kind }: { kind: ArtifactKind }) {
  const size = 16;
  const color = 'var(--text-muted)';
  switch (kind) {
    case 'image': return <ImageIcon size={size} style={{ color }} />;
    case 'code': return <FileCode size={size} style={{ color }} />;
    case 'csv': return <FileSpreadsheet size={size} style={{ color }} />;
    case 'markdown':
    case 'text':
    case 'html':
    case 'pdf': return <FileText size={size} style={{ color }} />;
    case 'unknown': return <FileIcon size={size} style={{ color }} />;
  }
}

/* ── Header button (mirrors the small chip controls in PagePreviewPanel) ── */
function HeaderButton({ title, onClick, children, href, download }: {
  title: string;
  onClick?: (e: React.MouseEvent) => void;
  children: React.ReactNode;
  href?: string;
  download?: string;
}) {
  const baseStyle: React.CSSProperties = {
    width: 32,
    height: 32,
    borderRadius: 6,
    background: 'transparent',
    border: 'none',
    color: 'var(--text-muted)',
    cursor: 'pointer',
    display: 'flex',
    alignItems: 'center',
    justifyContent: 'center',
    transition: 'background-color 120ms, color 120ms',
    textDecoration: 'none',
  };
  const onMouseEnter = (e: React.MouseEvent<HTMLElement>) => {
    e.currentTarget.style.backgroundColor = 'var(--surface-hover)';
    e.currentTarget.style.color = 'var(--text-body)';
  };
  const onMouseLeave = (e: React.MouseEvent<HTMLElement>) => {
    e.currentTarget.style.backgroundColor = 'transparent';
    e.currentTarget.style.color = 'var(--text-muted)';
  };
  if (href) {
    return (
      <a
        href={href}
        download={download}
        target={download ? undefined : '_blank'}
        rel="noopener noreferrer"
        title={title}
        aria-label={title}
        style={baseStyle}
        onClick={onClick}
        onMouseEnter={onMouseEnter}
        onMouseLeave={onMouseLeave}
      >
        {children}
      </a>
    );
  }
  return (
    <button
      type="button"
      title={title}
      aria-label={title}
      style={baseStyle}
      onClick={onClick}
      onMouseEnter={onMouseEnter}
      onMouseLeave={onMouseLeave}
    >
      {children}
    </button>
  );
}

/* ── Loading + error states ── */
function CenteredMsg({ icon, label, sub }: { icon?: React.ReactNode; label: string; sub?: string }) {
  return (
    <div className="h-full flex flex-col items-center justify-center gap-3" style={{ color: '#808080' }}>
      {icon}
      <div className="text-[15px]" style={{ fontFamily: 'var(--font-content)' }}>{label}</div>
      {sub && <div className="text-[13px]" style={{ fontFamily: 'var(--font-content)', color: '#555' }}>{sub}</div>}
    </div>
  );
}

/* ── Hook: fetch a workspace file as text. ── */
function useArtifactText(url: string, enabled: boolean, reloadKey?: number) {
  const [state, setState] = React.useState<{ text?: string; error?: string; loading: boolean }>({ loading: enabled });
  React.useEffect(() => {
    if (!enabled || !url) {
      setState({ loading: false });
      return;
    }
    let cancelled = false;
    setState({ loading: true });
    // /api/upload/serve/:siteId/:path is unauthenticated and returns
    // Access-Control-Allow-Origin:* — combining `*` with `credentials:'include'`
    // makes the browser hard-fail the request, so omit credentials here.
    fetch(url)
      .then(async (r) => {
        if (!r.ok) throw new Error(`HTTP ${r.status}`);
        return r.text();
      })
      .then((text) => { if (!cancelled) setState({ text, loading: false }); })
      .catch((e) => { if (!cancelled) setState({ error: String(e?.message || e), loading: false }); });
    return () => { cancelled = true; };
  }, [url, enabled, reloadKey]);
  return state;
}

/* ── Renderers ── */

function MarkdownRenderer({ url, reloadKey }: { url: string; reloadKey?: number }) {
  const { text, error, loading } = useArtifactText(url, true, reloadKey);
  const { t } = useT();
  if (loading) return <CenteredMsg label={t('common.loading')} />;
  if (error) return <CenteredMsg icon={<FileWarning size={28} />} label={t('artifact.couldNotLoad')} sub={error} />;
  return (
    // Outer h-full + overflow-auto so long markdown bodies scroll inside the panel.
    // The parent body div has `overflow-hidden` to clip header bleed, so the
    // scroll container has to live here, not on the parent.
    <div className="h-full overflow-auto" style={{ background: 'var(--bg-panel)' }}>
      <div
        dir="auto"
        className="markdown-content text-[var(--text-body)] font-medium text-[15px] leading-[25px] px-8 py-6 max-w-[820px] mx-auto"
        style={{ fontFamily: 'var(--font-content)' }}
        dangerouslySetInnerHTML={{ __html: renderMarkdown(text || '') }}
      />
    </div>
  );
}

function ImageRenderer({ url }: { url: string }) {
  // Checkered bg so transparent PNGs read correctly.
  const checker: React.CSSProperties = {
    backgroundImage:
      'linear-gradient(45deg, var(--bg-elevated) 25%, transparent 25%), linear-gradient(-45deg, var(--bg-elevated) 25%, transparent 25%), linear-gradient(45deg, transparent 75%, var(--bg-elevated) 75%), linear-gradient(-45deg, transparent 75%, var(--bg-elevated) 75%)',
    backgroundSize: '20px 20px',
    backgroundPosition: '0 0, 0 10px, 10px -10px, -10px 0',
  };
  return (
    <div className="h-full flex items-center justify-center p-6 overflow-auto" style={checker}>
      <img
        src={url}
        alt={basename(url)}
        style={{ maxWidth: '100%', maxHeight: '100%', objectFit: 'contain', boxShadow: '0 0 0 1px var(--border-input)' }}
      />
    </div>
  );
}

/* Monaco comes from the shared loader (utils/loadMonaco), not a private
   copy: this panel kept an older copy of it that never registered the app's
   editor themes, and two loaders meant two singletons racing to inject the
   same AMD script. */

function CodeRenderer({ url, language, reloadKey }: { url: string; language?: string; reloadKey?: number }) {
  const { text, error, loading } = useArtifactText(url, true, reloadKey);
  const { t } = useT();
  const containerRef = React.useRef<HTMLDivElement>(null);
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const editorRef = React.useRef<any>(null);
  const [monacoReady, setMonacoReady] = React.useState<boolean>(() => Boolean((window as unknown as { monaco?: unknown }).monaco));
  const [monacoFailed, setMonacoFailed] = React.useState<string | null>(null);

  // Typewriter animation: when a fresh `text` arrives, reveal it gradually
  // (chars-per-frame scales with file length so total reveal time is bounded).
  const [displayText, setDisplayText] = React.useState<string>('');
  React.useEffect(() => {
    if (text === undefined) { setDisplayText(''); return; }
    if (!text) { setDisplayText(''); return; }
    const full = text;
    // Aim for ~1.2s total reveal; clamp chars/frame so big files don't stall
    // (max 400/frame keeps a 100KB file under ~4s) and small files still feel
    // like typing (min 2/frame).
    const targetMs = 1200;
    const expectedFrames = (targetMs / 1000) * 60;
    const charsPerFrame = Math.min(400, Math.max(2, Math.ceil(full.length / expectedFrames)));
    let pos = 0;
    let raf = 0;
    let cancelled = false;
    const tick = () => {
      if (cancelled) return;
      pos = Math.min(pos + charsPerFrame, full.length);
      setDisplayText(full.slice(0, pos));
      if (pos < full.length) raf = requestAnimationFrame(tick);
    };
    setDisplayText('');
    raf = requestAnimationFrame(tick);
    return () => { cancelled = true; cancelAnimationFrame(raf); };
  }, [text]);

  React.useEffect(() => {
    if (monacoReady) return;
    let cancelled = false;
    loadMonaco()
      .then(() => { if (!cancelled) setMonacoReady(true); })
      .catch((e) => { if (!cancelled) setMonacoFailed(String(e?.message || e)); });
    return () => { cancelled = true; };
  }, [monacoReady]);

  // Mount / update the editor. The container <div> stays mounted across
  // url switches (see render path below) so the editor instance held in
  // editorRef.current always points at a live DOM node — without that, a
  // mid-switch loading=true would unmount the container, orphan the editor,
  // and the next setValue would write into a detached node leaving the
  // panel visually blank.
  React.useEffect(() => {
    if (!monacoReady || !containerRef.current) return;
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    const monaco = (window as any).monaco;
    if (!editorRef.current) {
      // Code reads left-to-right even in an RTL admin.
      containerRef.current.dir = 'ltr';
      editorRef.current = monaco.editor.create(containerRef.current, {
        value: displayText,
        language: language || 'plaintext',
        /* The app's theme. Monaco's theme is global, so stock 'vs-dark' here
           turned every editor on the page dark whenever an artifact opened. */
        theme: wposMonacoTheme(),
        readOnly: true,
        domReadOnly: true,
        automaticLayout: true,
        minimap: { enabled: false },
        scrollBeyondLastLine: false,
        fontSize: 13,
        lineNumbers: 'on',
        renderLineHighlight: 'none',
        wordWrap: 'on',
        smoothScrolling: true,
        padding: { top: 12, bottom: 12 },
      });
      return;
    }
    // While a new file is fetching, blank the editor so we don't flash the
    // previous file's content under the new file's chip header.
    if (text === undefined) {
      editorRef.current.setValue('');
      return;
    }
    // Push the latest animation frame into Monaco. Auto-scroll to bottom so
    // newly-typed lines stay visible as the reveal progresses.
    editorRef.current.setValue(displayText);
    const model = editorRef.current.getModel();
    if (model) {
      monaco.editor.setModelLanguage(model, language || 'plaintext');
      if (displayText.length < (text?.length ?? 0)) {
        const lineCount = model.getLineCount();
        editorRef.current.revealLine(lineCount);
      }
    }
  }, [monacoReady, text, displayText, language]);

  // Dispose only on unmount.
  React.useEffect(() => () => {
    if (editorRef.current) { editorRef.current.dispose(); editorRef.current = null; }
  }, []);

  // Monaco failed entirely — fall back to highlight.js. We still ship a
  // usable view, and the container ref is intentionally not used here so
  // that a recovery (page reload, etc.) restores the Monaco path cleanly.
  if (monacoFailed) {
    if (loading) return <CenteredMsg label={t('common.loading')} />;
    if (error) return <CenteredMsg icon={<FileWarning size={28} />} label={t('artifact.couldNotLoad')} sub={error} />;
    let html = '';
    try {
      html = language && hljs.getLanguage(language)
        ? hljs.highlight(displayText, { language, ignoreIllegals: true }).value
        : hljs.highlightAuto(displayText).value;
    } catch { html = escapeHtml(displayText); }
    return (
      <div className="h-full overflow-auto" style={{ background: 'var(--bg-panel)' }}>
        <pre style={{ margin: 0, padding: '16px 20px', fontSize: 13, lineHeight: '20px', fontFamily: '"SF Mono", "Monaco", "Inconsolata", "Roboto Mono", monospace' }}>
          <code className={`hljs language-${language || ''}`} dangerouslySetInnerHTML={{ __html: html }} />
        </pre>
      </div>
    );
  }

  // Monaco path: container stays mounted always. Loading / error / editor-
  // not-ready states render as overlays on top so editorRef.current's DOM
  // host is never torn down mid-switch.
  const overlayLabel =
    error ? null
    : !monacoReady ? t('artifact.loadingEditor')
    : loading ? t('common.loading')
    : null;
  return (
    <div className="relative h-full" style={{ background: 'var(--surface-composer)' }}>
      <div ref={containerRef} className="absolute inset-0" />
      {(overlayLabel || error) && (
        <div className="absolute inset-0 flex items-center justify-center" style={{ background: 'var(--surface-composer)' }}>
          {error
            ? <CenteredMsg icon={<FileWarning size={28} />} label={t('artifact.couldNotLoad')} sub={error} />
            : <CenteredMsg label={overlayLabel!} />}
        </div>
      )}
    </div>
  );
}

function escapeHtml(s: string): string {
  return s.replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]!));
}

function PdfRenderer({ url, reloadKey }: { url: string; reloadKey?: number }) {
  const { t } = useT();
  return (
    <iframe
      key={`${url}::${reloadKey ?? 0}`}
      src={url}
      title={t('docs.pdf.previewTitle')}
      className="w-full h-full"
      style={{ border: 0, background: 'var(--bg-elevated)' }}
    />
  );
}

function CsvRenderer({ url, reloadKey }: { url: string; reloadKey?: number }) {
  const { text, error, loading } = useArtifactText(url, true, reloadKey);
  const { t } = useT();
  const rows = React.useMemo(() => {
    if (!text) return [] as string[][];
    // Tiny RFC-4180-ish parser: handles quoted cells and embedded commas/quotes.
    const out: string[][] = [];
    let row: string[] = [];
    let cell = '';
    let inQuotes = false;
    for (let i = 0; i < text.length; i++) {
      const c = text[i];
      if (inQuotes) {
        if (c === '"' && text[i + 1] === '"') { cell += '"'; i++; }
        else if (c === '"') { inQuotes = false; }
        else { cell += c; }
      } else {
        if (c === '"') { inQuotes = true; }
        else if (c === ',') { row.push(cell); cell = ''; }
        else if (c === '\n') { row.push(cell); out.push(row); row = []; cell = ''; }
        else if (c === '\r') { /* skip — \n will close row */ }
        else { cell += c; }
      }
    }
    if (cell.length || row.length) { row.push(cell); out.push(row); }
    return out;
  }, [text]);
  if (loading) return <CenteredMsg label={t('common.loading')} />;
  if (error) return <CenteredMsg icon={<FileWarning size={28} />} label={t('artifact.couldNotLoad')} sub={error} />;
  if (rows.length === 0) return <CenteredMsg label={t('artifact.emptyCsv')} />;
  const MAX_ROWS = 1000;
  const truncated = rows.length > MAX_ROWS;
  const display = truncated ? rows.slice(0, MAX_ROWS) : rows;
  const [header, ...body] = display;
  return (
    <div className="h-full overflow-auto" style={{ background: 'var(--bg-panel)' }}>
      <table style={{ borderCollapse: 'collapse', fontSize: 13, fontFamily: 'var(--font-content)', width: '100%' }}>
        <thead style={{ position: 'sticky', top: 0, background: 'var(--surface-hover)', zIndex: 1 }}>
          <tr>
            {header?.map((h, i) => (
              <th key={i} style={{ padding: '10px 12px', textAlign: 'start', color: 'var(--text-body)', fontWeight: 500, borderBottom: '1px solid var(--border-input)', whiteSpace: 'nowrap' }}>{h}</th>
            ))}
          </tr>
        </thead>
        <tbody>
          {body.map((r, ri) => (
            <tr key={ri} style={{ background: ri % 2 ? 'var(--bg-panel)' : 'var(--surface-canvas)' }}>
              {r.map((c, ci) => (
                <td key={ci} style={{ padding: '8px 12px', color: 'var(--data-cell-fg)', borderBottom: '1px solid var(--border)', whiteSpace: 'pre' }}>{c}</td>
              ))}
            </tr>
          ))}
        </tbody>
      </table>
      {truncated && (
        <div className="px-4 py-3 text-[12px]" style={{ color: '#808080', borderTop: '1px solid var(--border)', background: 'var(--bg-panel)' }}>
          {t('artifact.csvTruncated', { max: MAX_ROWS, total: rows.length })}
        </div>
      )}
    </div>
  );
}

function TextRenderer({ url, reloadKey }: { url: string; reloadKey?: number }) {
  const { text, error, loading } = useArtifactText(url, true, reloadKey);
  const { t } = useT();
  if (loading) return <CenteredMsg label={t('common.loading')} />;
  if (error) return <CenteredMsg icon={<FileWarning size={28} />} label={t('artifact.couldNotLoad')} sub={error} />;
  return (
    <div className="h-full overflow-auto" style={{ background: 'var(--bg-panel)' }}>
      <pre style={{ margin: 0, padding: '16px 20px', fontSize: 13, lineHeight: '20px', color: 'var(--text-body)', fontFamily: '"SF Mono", "Monaco", "Inconsolata", "Roboto Mono", monospace', whiteSpace: 'pre-wrap', wordBreak: 'break-word' }}>
        {text}
      </pre>
    </div>
  );
}

function UnknownRenderer({ url, name }: { url: string; name: string }) {
  const { t } = useT();
  return (
    <div className="h-full flex items-center justify-center px-8">
      <div className="flex flex-col items-center gap-4 text-center" style={{ color: '#808080' }}>
        <FileIcon size={48} style={{ color: '#444' }} />
        <div>
          <div className="text-[15px]" style={{ color: 'var(--text-body)', fontFamily: 'var(--font-content)' }}>{t('artifact.previewNotSupported')}</div>
          <div className="text-[13px] mt-1" style={{ color: '#808080', fontFamily: 'var(--font-content)' }}>
            <code style={{ background: 'var(--bg-elevated)', padding: '1px 6px', borderRadius: 4 }}>{name}</code>
          </div>
        </div>
        <a
          href={url}
          download={name}
          className="flex items-center gap-2 px-4 h-9 rounded-md transition-colors no-underline"
          style={{ background: 'var(--surface-composer)', color: 'var(--text-body)', fontSize: 13, fontWeight: 500, fontFamily: 'var(--font-content)' }}
        >
          <Download size={14} />
          {t('docs.viewer.download')}
        </a>
      </div>
    </div>
  );
}

/* ── Main panel ── */

export function ArtifactPanel({ file, onClose }: ArtifactPanelProps) {
  const { t } = useT();
  const url = getArtifactServeUrl(file.path);
  const name = file.name || basename(file.path);
  const ext = getExtension(file.path);
  const { kind, language } = classifyArtifact(file.path, file.mimeType);

  // Tasks panel was removed from this component — it lives in the
  // Preview tab. No `useChat` / `useTodosWithSubSteps` needed here.

  const handleCopy = (e: React.MouseEvent) => {
    e.preventDefault();
    if (url) navigator.clipboard.writeText(url);
  };

  // Cross-origin fetch + blob download. The native `<a download>` attribute is
  // ignored when href is on a different origin (the upload-serve endpoint lives
  // on the WPOS API host), so without this the browser just navigates to the
  // file instead of saving it.
  const [downloading, setDownloading] = React.useState(false);
  const handleDownload = async (e: React.MouseEvent) => {
    e.preventDefault();
    if (!url || downloading) return;
    setDownloading(true);
    try {
      const res = await fetch(url);
      if (!res.ok) throw new Error(`HTTP ${res.status}`);
      const blob = await res.blob();
      const blobUrl = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = blobUrl;
      a.download = name;
      document.body.appendChild(a);
      a.click();
      a.remove();
      URL.revokeObjectURL(blobUrl);
    } catch {
      window.open(url, '_blank', 'noopener,noreferrer');
    } finally {
      setDownloading(false);
    }
  };

  const renderer = (() => {
    if (!url) return <CenteredMsg icon={<FileWarning size={28} />} label={t('artifact.backendUnreachable')} />;
    switch (kind) {
      case 'markdown': return <MarkdownRenderer url={url} reloadKey={file.reloadKey} />;
      // HTML is treated as code: open straight into Monaco source view (no
      // iframe Preview/Source toggle). The user explicitly opted to view
      // workspace HTML as code, same as .js/.css/.json — iframe-rendering of
      // HTML artifacts is no longer surfaced through this panel.
      case 'html': return <CodeRenderer url={url} language="html" reloadKey={file.reloadKey} />;
      case 'image': return <ImageRenderer url={url} />;
      case 'code': return <CodeRenderer url={url} language={language} reloadKey={file.reloadKey} />;
      case 'pdf': return <PdfRenderer url={url} reloadKey={file.reloadKey} />;
      case 'csv': return <CsvRenderer url={url} reloadKey={file.reloadKey} />;
      case 'text': return <TextRenderer url={url} reloadKey={file.reloadKey} />;
      case 'unknown':
      default: return <UnknownRenderer url={url} name={name} />;
    }
  })();

  return (
    <div className="flex flex-col h-full bg-[var(--bg-panel)]">
      {/* Header — 48px tall, same border treatment as PagePreviewPanel.
          Layout: close on the LEFT + file chip flex-grows across the rest.
          Right padding 12px so the chip reaches near the panel edge. */}
      <div
        className="relative flex items-center shrink-0 gap-1 bg-[var(--surface-canvas)]"
        style={{ height: 48, borderBottom: '1px solid var(--border)', paddingBlock: '0 0', paddingInline: '8px 12px' }}
      >
        {/* Left: optional close button. */}
        {onClose && (
          <HeaderButton title={t('common.close')} onClick={onClose}>
            <X size={16} />
          </HeaderButton>
        )}

        {/* Left: action buttons — Copy URL, Open URL, Download. */}
        {/* <div className="flex items-center gap-1">
          <HeaderButton title={t('artifact.copyUrl')} onClick={handleCopy}>
            <Copy size={14} />
          </HeaderButton>
          <HeaderButton title={t('artifact.openUrl')} href={url}>
            <ExternalLink size={14} />
          </HeaderButton>
          <HeaderButton title={t('docs.viewer.download')} onClick={handleDownload}>
            <Download size={14} />
          </HeaderButton>
        </div> */}

        {/* File chip — flex-grows to fill the remaining header width
            between the close button (left) and the credits gutter
            (header's right padding). Matches the full-width "script.js"
            pill from the design reference. */}
        <div
          className="flex items-center gap-2 rounded-lg"
          style={{
            flex: 1,
            minWidth: 0,
            marginInlineStart: onClose ? 8 : 0,
            backgroundColor: 'var(--surface-composer)',
            border: '1px solid var(--surface-hover)',
            height: 32,
            padding: '0 12px',
            justifyContent: 'center',
          }}
          title={file.path}
        >
          {/* <HeaderIcon kind={kind} /> */}
          <span
            className="truncate"
            style={{
              fontFamily: 'Geist, Inter Tight, ui-sans-serif, system-ui',
              fontWeight: 500,
              fontSize: 13,
              lineHeight: '18px',
              color: 'var(--G1-DM)',
            }}
          >
            {name}
          </span>
          {/* {ext && (
            <span
              style={{
                fontFamily: 'Geist, Inter Tight, ui-sans-serif, system-ui',
                fontWeight: 600,
                fontSize: 10,
                lineHeight: '14px',
                color: '#808080',
                background: 'var(--surface-hover)',
                padding: '2px 6px',
                borderRadius: 4,
                textTransform: 'uppercase',
                flexShrink: 0,
              }}
            >
              {ext}
            </span>
          )} */}
        </div>
      </div>

      {/* Body — artifact renderer only. Tasks panel intentionally not
          rendered here; it lives in the Preview tab. Mirroring it under
          every artifact pushed Tasks into the Code/Files tabs (and
          anywhere ArtifactPanel mounts), which the user wanted gone. */}
      <div className="flex-1 flex flex-col min-h-0">
        <div className="flex-1 min-h-0 overflow-hidden">
          {renderer}
        </div>
      </div>
    </div>
  );
}
