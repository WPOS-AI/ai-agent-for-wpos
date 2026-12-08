import * as React from 'react';
import { arrowKeyStep, getDirection } from '../../utils/direction';
import { PdfCanvasViewer } from '../panels/PdfCanvasViewer';
import { renderMarkdown } from '../../utils/markdown';
import { X, ChevronLeft, ChevronRight, FileText } from 'lucide-react';
import type { UploadedFile } from '../../types/messages';
import { getArtifactServeUrl } from '../../utils/workspacePath';
import { useT } from '../../i18n/react';

interface ImageLightboxProps {
  images: UploadedFile[];
  index: number;
  onIndexChange: (index: number) => void;
  onClose: () => void;
}

// Design-system icon button — matches the close affordance used by
// CreditsExhaustedModal / PermissionModal (B5-DM surface, B6-DM hairline,
// G1/G3-DM icon color) instead of a bare floating circle. Fixed relative to
// the viewport (not the image) so it never overlaps or clips regardless of
// image size/aspect ratio.
function LightboxIconButton({
  onClick,
  label,
  style,
  children,
}: {
  onClick: (e: React.MouseEvent) => void;
  label: string;
  style: React.CSSProperties;
  children: React.ReactNode;
}) {
  return (
    // absolute, not fixed — see the note on the outer wrapper below.
    <button
      type="button"
      onClick={onClick}
      aria-label={label}
      className="absolute flex items-center justify-center transition-colors"
      style={{
        width: 40,
        height: 40,
        borderRadius: 'var(--radius-md)',
        background: 'var(--surface-composer)',
        border: '1px solid var(--border-composer)',
        cursor: 'pointer',
        color: 'var(--text-muted)',
        zIndex: 61,
        ...style,
      }}
      onMouseEnter={(e) => (e.currentTarget.style.color = 'var(--text-body)')}
      onMouseLeave={(e) => (e.currentTarget.style.color = 'var(--text-muted)')}
    >
      {children}
    </button>
  );
}

/* Kanban #828 follow-up — clicking any attachment thumbnail (inline or inside
   the "See more" gallery) opens the image/video full-size here instead of
   just a small preview or icon card. Videos autoplay with controls. Arrow
   keys / on-screen chevrons step through the other attached files without
   closing. Dismissible via X, outside-click, or Esc. */
/* Fetches a text document and renders it. Its own component because the
   lightbox picks a renderer per file type, and hooks cannot live inside
   that branch. P7 (XSS): renderMarkdown runs DOMPurify.sanitize with an
   explicit allowlist, so this innerHTML is already sanitized. */
function MarkdownPreview({ url }: { url: string }) {
  const { t } = useT();
  const [html, setHtml] = React.useState<string | null>(null);
  const [failed, setFailed] = React.useState(false);

  React.useEffect(() => {
    let live = true;
    setHtml(null);
    setFailed(false);
    fetch(url)
      /* Without this a 404 page renders AS the document, which looks like a
         successful preview of the wrong thing rather than a failure. */
      .then((r) => { if (!r.ok) throw new Error(String(r.status)); return r.text(); })
      .then((text) => { if (live) setHtml(renderMarkdown(text)); })
      .catch(() => { if (live) setFailed(true); });
    return () => { live = false; };
  }, [url]);

  if (failed) return null;
  if (html === null) {
    return (
      <div style={{ color: 'var(--text-muted)', fontSize: 13 }}>{t('modals.lightbox.loadingPreview')}</div>
    );
  }
  return (
    <div
      dir="auto"
      className="markdown-content assistant-msg-geist text-[var(--text-body)] font-medium text-[15px] leading-[23px]"
      dangerouslySetInnerHTML={{ __html: html }}
    />
  );
}

export function ImageLightbox({ images, index, onIndexChange, onClose }: ImageLightboxProps) {
  const { t } = useT();
  const hasMultiple = images.length > 1;

  const goPrev = React.useCallback(() => {
    onIndexChange((index - 1 + images.length) % images.length);
  }, [index, images.length, onIndexChange]);

  const goNext = React.useCallback(() => {
    onIndexChange((index + 1) % images.length);
  }, [index, images.length, onIndexChange]);

  React.useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') onClose();
      else if (hasMultiple && arrowKeyStep(e.key, getDirection()) === -1) goPrev();
      else if (hasMultiple && arrowKeyStep(e.key, getDirection()) === 1) goNext();
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [onClose, goPrev, goNext, hasMultiple]);

  const file = images[index];
  if (!file) return null;
  const isVideo = file.type?.startsWith('video/') ?? false;
  // Only raster/vector images can render in an <img>. Other files (audio,
  // zip, docs…) have no inline preview here — they get a "ready to use" card.
  const isImage = file.type?.startsWith('image/') ?? false;
  /* PDFs DO have one: the same canvas viewer the Doc panel uses. Without
     this branch a PDF fell through to "Preview not available" even though
     the composer had just shown a thumbnail of its first page, which read
     as the preview having broken rather than never existing. */
  const isPdf = file.type === 'application/pdf'
    || /\.pdf$/i.test(file.name || '');
  /* Markdown renders as markdown, not as a "ready to use" card: these are
     the notes and command lists people attach to read them back. */
  const isMarkdown = /\.(md|markdown)$/i.test(file.name || '')
    || file.type === 'text/markdown';
  // Images get a previewUrl (blob: URL) at attach time; videos don't (see
  // ChatContext addAttachedFiles), so fall back to the workspace serve URL
  // built from the upload's relative path — same mechanism the Files panel
  // uses to play workspace videos.
  // Documents that live in the WP media library (e.g. a PDF or .md pulled
  // out of a zip) have no workspace path: preview from their media URL.
  const src = file.previewUrl || (file.path ? getArtifactServeUrl(file.path) : file.wpUrl);
  const ext = file.name.includes('.') ? file.name.split('.').pop()!.toUpperCase() : '';
  const typeLabel = isVideo ? 'Video'
    : isImage ? 'Image'
    : isPdf ? 'PDF'
    : isMarkdown ? 'Markdown'
    : (ext || 'File');

  return (
    // absolute (not fixed) — portalled into #wpos-chat-root, which is
    // itself position:fixed and already scoped to the visible chat area.
    // `fixed` here would size against the true browser viewport instead,
    // so content could overflow past the actual visible area (same fix as
    // AttachmentGalleryModal — see its comment for the full reasoning).
    <div className="absolute inset-0 z-[60] flex items-center justify-center px-4" style={{ fontFamily: 'var(--font-geist)' }}>
      <div className="absolute inset-0" style={{ background: 'rgba(0,0,0,0.85)' }} onClick={onClose} />

      {/* Prev/next live on the dark backdrop, outside the dialog card. */}
      {hasMultiple && (
        <>
          <LightboxIconButton
            onClick={(e) => { e.stopPropagation(); goPrev(); }}
            label={t('common.previous')}
            style={{ insetInlineStart: 20, top: '50%', transform: 'translateY(-50%)' }}
          >
            <ChevronLeft size={20} />
          </LightboxIconButton>
          <LightboxIconButton
            onClick={(e) => { e.stopPropagation(); goNext(); }}
            label={t('common.next')}
            style={{ insetInlineEnd: 20, top: '50%', transform: 'translateY(-50%)' }}
          >
            <ChevronRight size={20} />
          </LightboxIconButton>
        </>
      )}

      <div
        role="dialog"
        aria-modal="true"
        aria-label={file.name}
        onClick={(e) => e.stopPropagation()}
        className="relative flex flex-col w-[960px] max-w-[88vw] h-[86vh] overflow-hidden shadow-2xl"
        style={{ background: 'var(--surface-composer)', border: '3px solid var(--border-composer)', borderRadius: 'var(--radius-xl)' }}
      >
        {/* Header — filename + type on the left, Close on the right. */}
        <div className="flex items-start justify-between gap-4 px-5 pt-5 shrink-0">
          <div className="min-w-0">
            <div className="text-[16px] font-semibold truncate" style={{ color: 'var(--text-body)' }}>{file.name}</div>
            {/* <div className="text-[13px]" style={{ color: 'var(--G1-DM)' }}>{typeLabel}</div> */}
          </div>
          <div className="flex items-center gap-2 shrink-0">
            <button
              type="button"
              onClick={onClose}
              aria-label={t('common.close')}
              className="flex items-center justify-center transition-colors"
              style={{ width: 36, height: 36, borderRadius: 'var(--radius-md)', background: 'transparent', border: 'none', color: 'var(--G1-DM)', cursor: 'pointer' }}
              onMouseEnter={(e) => (e.currentTarget.style.color = 'var(--text-body)')}
              onMouseLeave={(e) => (e.currentTarget.style.color = 'var(--G1-DM)')}
            >
              <X size={16} />
            </button>
          </div>
        </div>

        {/* Media area — letterboxed on black, fills the remaining height. */}
        <div className="relative flex-1 min-h-0  flex items-center justify-center ">
          {isVideo && src ? (
            <video
              src={src}
              controls
              autoPlay
              draggable={false}
              onDragStart={(e) => e.preventDefault()}
              className="max-w-full max-h-full  px-5 py-5 rounded-[30px] object-contain"
            />
          ) : isMarkdown && src ? (
            <div
              className="w-full h-full overflow-auto px-8 py-6"
              style={{ maxWidth: 900, margin: '0 auto' }}
            >
              <MarkdownPreview url={src} />
            </div>
          ) : isPdf && src ? (
            <div className="w-full h-full overflow-auto px-5 py-5">
              <PdfCanvasViewer url={src} />
            </div>
          ) : isImage && src ? (
            <img
              src={src}
              alt={file.name}
              draggable={false}
              onDragStart={(e) => e.preventDefault()}
              className="max-w-full max-h-full rounded-[30px] px-5 py-5 object-contain"
            />
          ) : (
            /* No inline preview for this file type. */
            <div className="flex flex-col items-center justify-center gap-3  h-full text-center px-8 py-16">
              <div
                className="flex items-center justify-center rounded-[16px]"
                style={{ width: 64, height: 64, background: 'var(--bg-elevated)', border: '1px solid var(--border-composer)', color: 'var(--text-muted)' }}
              >
                <FileText size={30} strokeWidth={1.6} />
              </div>
              <div className="text-[16px] font-semibold" style={{ color: 'var(--text-body)' }}>{t('modals.lightbox.previewUnavailable')}</div>
              <div className="text-[13px]" style={{ color: 'var(--G1-DM)' }}>{t('modals.lightbox.readyToUse')}</div>
            </div>
          )}
          {hasMultiple && (
            <div
              className="absolute left-1/2 -translate-x-1/2 text-[12px] font-medium px-2 py-1 rounded-full"
              style={{ bottom: 30, color: 'var(--text-body)', background: 'rgba(0,0,0,0.55)' }}
            >
              {index + 1} / {images.length}
            </div>
          )}
        </div>
      </div>
    </div>
  );
}
