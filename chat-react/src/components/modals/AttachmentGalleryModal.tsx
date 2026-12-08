import * as React from 'react';
import { X, Play, Music, FileArchive, FileText } from 'lucide-react';
import type { UploadedFile } from '../../types/messages';
import { isFontFile } from '../../utils/fileType';
import { useT } from '../../i18n/react';

interface AttachmentGalleryModalProps {
  files: UploadedFile[];
  /** Omit for a read-only gallery (e.g. attachments on an already-sent
   *  message) — when absent, the per-tile remove (×) button is hidden. */
  onRemove?: (id: string) => void;
  onClose: () => void;
  /** Only images/videos have a full-view lightbox — audio/fonts/other files
   *  have no visual preview to zoom into, so this is a no-op for those. */
  onMediaClick?: (file: UploadedFile) => void;
}

function formatFileSize(size: number): string {
  return size < 1024 ? `${size}b`
    : size < 1024 * 1024 ? `${(size / 1024).toFixed(1)}kb`
      : `${(size / (1024 * 1024)).toFixed(1)}mb`;
}

/* Kanban #828 / #880 — single combined popup gallery for the attachment
   strip's "See more" overflow card. Lists overflow images plus every
   non-image attachment (video/audio/font/doc/zip/...) in one scrollable
   grid, each with its correct type icon (or thumbnail, for images) +
   filename + size, and each removable. Dismissible via X, outside-click, or
   Esc. The caller closes this automatically once nothing is left to show
   (collapse back to the plain inline view per the issue's edge cases).
   Surface + close button match the design system (see CreditsExhaustedModal /
   PermissionModal): B5-DM card, B6-DM hairline, G1/G3-DM text, Geist font. */
export function AttachmentGalleryModal({ files, onRemove, onClose, onMediaClick }: AttachmentGalleryModalProps) {
  const { t } = useT();
  React.useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') onClose();
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [onClose]);

  return (
    // absolute (not fixed) — this is portalled into #wpos-chat-root, which
    // is itself position:fixed and already scoped to exactly the visible chat
    // area (excludes the WP admin bar/menu). A `fixed` child here sizes against
    // the true browser viewport instead, so 80vh could exceed the actual
    // visible area and content would overflow past it uncontrolled (see
    // CreditsExhaustedModal for the same reasoning).
    <div className="absolute inset-0 z-50 flex items-center justify-center px-4" style={{ fontFamily: 'var(--font-geist)' }}>
      <div className="absolute inset-0" style={{ background: 'rgba(0,0,0,0.6)', backdropFilter: 'blur(2px)' }} onClick={onClose} />
      <div
        role="dialog"
        aria-modal="true"
        aria-labelledby="attachment-gallery-title"
        className="relative w-full max-w-[640px] max-h-[90vh] flex flex-col shadow-2xl"
        // overflow:hidden clips the header/scroll-area's square edges to this
        // container's own border-radius — without it, those flush child
        // backgrounds squared off the bottom corners despite the radius
        // being set here (kanban #904, problem 1).
        style={{ background: 'var(--surface-composer)', border: '1px solid var(--border-composer)', borderRadius: 'var(--radius-lg)', overflow: 'hidden' }}
      >
        <div
          className="flex items-center justify-between px-5 py-4 shrink-0"
          // Subtler than the modal's own outer border (--B6-DM is a solid
          // var(--border-composer), too heavy for an internal divider) — matches the
          // var(--border-composer) convention used for internal dividers
          // elsewhere (kanban #904, problem 2).
          style={{ borderBottom: '1px solid var(--border-composer)' }}
        >
          <h3 id="attachment-gallery-title" style={{ fontSize: 15, fontWeight: 600, color: 'var(--text-body)' }}>
            {t('modals.attachmentGallery.title', { count: files.length })}
          </h3>
          {/* Close (X) — same affordance as CreditsExhaustedModal's top-right close. */}
          <button
            type="button"
            onClick={onClose}
            aria-label={t('common.close')}
            className="flex items-center justify-center transition-colors"
            style={{ width: 28, height: 28, borderRadius: 'var(--radius-sm)', background: 'transparent', border: 'none', cursor: 'pointer', color: 'var(--G1-DM)' }}
            onMouseEnter={(e) => (e.currentTarget.style.color = 'var(--text-body)')}
            onMouseLeave={(e) => (e.currentTarget.style.color = 'var(--G1-DM)')}
          >
            <X size={18} />
          </button>
        </div>

        {/* Scroll fade — top/bottom gradients over the scrollable grid so
            content cutting off mid-scroll doesn't read as a hard edge.
            Fixed max-height (~2 rows) rather than a viewport-relative one
            (was max-h-80vh on the dialog) — the box should stay the same
            size regardless of screen height and just start scrolling past
            a handful of files, not keep growing taller first. */}
        <div className="relative min-h-0">
          <div
            className="absolute top-0 start-0 end-0 h-6 pointer-events-none z-10"
            style={{ background: 'linear-gradient(to bottom, var(--surface-composer), transparent)' }}
          />
          <div
            className="absolute bottom-0 start-0 end-0 h-6 pointer-events-none z-10"
            style={{ background: 'linear-gradient(to top, var(--surface-composer), transparent)' }}
          />
          <div className="p-5 overflow-y-auto scrollbar-none" style={{ maxHeight: 400 }}>
            <div className="grid grid-cols-3 sm:grid-cols-4 gap-3">
              {files.map((file) => {
                const ext = file.name.split('.').pop()?.toUpperCase() || '';
                const isImage = file.type?.startsWith('image/') ?? false;
                const isVideo = file.type?.startsWith('video/') ?? false;
                const isAudio = file.type?.startsWith('audio/') ?? false;
                const isFont = isFontFile(file.name, file.type);
                const isZip = file.type === 'application/zip' || file.type === 'application/x-zip-compressed';
                // Everything else (docs, csv, code, txt, ...) gets a generic
                // file icon so the tile is never blank.
                const isOther = !isImage && !isVideo && !isAudio && !isFont && !isZip;
                // Every file is clickable when a handler is provided — media
                // opens its full preview, other files a "ready to use" card.
                const clickable = !!onMediaClick;
                return (
                  <div
                    key={file.id}
                    role={clickable ? 'button' : undefined}
                    tabIndex={clickable ? 0 : undefined}
                    onClick={clickable ? () => onMediaClick!(file) : undefined}
                    onKeyDown={clickable ? (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); onMediaClick!(file); } } : undefined}
                    className={`relative aspect-square overflow-hidden group${clickable ? ' cursor-pointer' : ''}`}
                    style={{ borderRadius: 'var(--radius-sm)', border: '1px solid var(--border-composer)' }}
                  >
                    {isImage && file.previewUrl ? (
                      <img src={file.previewUrl} alt={file.name} className="w-full h-full object-cover" />
                    ) : (
                      <div className="w-full h-full flex items-center justify-center" style={{ background: 'var(--bg-elevated)' }}>
                        {isVideo && <Play size={22} color="var(--icon-muted)" />}
                        {isAudio && <Music size={22} color="var(--icon-muted)" />}
                        {isFont && (
                          <span style={{ fontFamily: 'Georgia, serif', fontWeight: 700, fontSize: 20, color: 'var(--icon-muted)' }}>Aa</span>
                        )}
                        {isZip && <FileArchive size={22} color="var(--icon-muted)" />}
                        {isOther && <FileText size={22} color="var(--icon-muted)" />}
                      </div>
                    )}
                    {isImage ? (
                      ext && (
                        <div
                          className="absolute bottom-[6px] start-[6px] rounded-[5px] px-[5px] py-px"
                          style={{ backgroundColor: 'var(--overlay-chip-bg)', boxShadow: '0 0 0 1px var(--overlay-chip-ring)', backdropFilter: 'blur(100px)' }}
                        >
                          <span className="text-[12px] font-semibold leading-none" style={{ color: 'var(--text-body)', fontFamily: 'var(--font-system)' }}>{ext}</span>
                        </div>
                      )
                    ) : (
                      /* Non-image files show filename + size instead of just
                         an extension badge (kanban #880 acceptance criteria). */
                      <div className="absolute bottom-0 start-0 end-0 px-[6px] py-[4px]" style={{ background: 'var(--overlay-chip-bg-strong)', boxShadow: '0 0 0 1px var(--overlay-chip-ring)' }}>
                        <div className="text-[11px] font-medium truncate" style={{ color: 'var(--text-body)', fontFamily: 'var(--font-system)' }}>{file.name}</div>
                        <div className="text-[10px]" style={{ color: 'var(--G1-DM)', fontFamily: 'var(--font-system)' }}>{formatFileSize(file.size)}</div>
                      </div>
                    )}
                    {onRemove && (
                      <button
                        type="button"
                        onClick={(e) => { e.stopPropagation(); onRemove(file.id); }}
                        className="absolute top-[6px] end-[6px] flex items-center justify-center opacity-0 group-hover:opacity-100 transition-opacity"
                        style={{ width: 22, height: 22, borderRadius: '50%', background: 'var(--overlay-close-bg)', boxShadow: '0 0 0 1px var(--overlay-chip-ring)', border: 'none', cursor: 'pointer' }}
                        aria-label={t('modals.attachmentGallery.remove', { name: file.name })}
                      >
                        <X size={12} color="var(--text-body)" />
                      </button>
                    )}
                  </div>
                );
              })}
            </div>
          </div>
        </div>
      </div>
    </div>
  );
}
