import * as React from 'react';
import ReactDOM from 'react-dom';
import { Check, X, FileArchive } from 'lucide-react';
import type { ZipPreview } from '../../utils/zipPreview';
import { ZIP_ACCEPTED_SUMMARY, zipSkipReasonLabel, formatZipEntrySize } from '../../utils/zipPreview';
import { zipExtractErrorMessage } from '../../utils/zipExtractMessage';
import { useT } from '../../i18n/react';

export interface ZipReviewItem {
  file: File;
  preview: ZipPreview;
}

interface ZipContentsDialogProps {
  items: ZipReviewItem[];
  onExtract: (files: File[]) => void;
  onCancel: () => void;
}

/**
 * Shown when .zip files are attached, BEFORE they upload: lists every file in
 * each archive and whether it will be added or skipped, so nothing about the
 * extraction is a surprise. Archives the backend would refuse outright are
 * listed with the reason and left out of "Extract".
 *
 * Same shell as ConfirmDialog (portalled to <body>, .ewb-dialog-btn buttons).
 */
export function ZipContentsDialog({ items, onExtract, onCancel }: ZipContentsDialogProps) {
  const { t } = useT();
  const extractable = items.filter((i) => !i.preview.refusal);
  const confirmRef = React.useRef<HTMLButtonElement>(null);
  React.useEffect(() => {
    confirmRef.current?.focus();
    const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape') onCancel(); };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [onCancel]);

  const title = items.length === 1 ? items[0].file.name : `${items.length} zip files`;

  return ReactDOM.createPortal(
    <div className="ewb-dialog-portal fixed inset-0 flex items-center justify-center p-4" style={{ fontFamily: 'var(--font-geist)', zIndex: 100001 }}>
      <div className="absolute inset-0 bg-black/60" onClick={onCancel} />
      <div
        role="dialog"
        aria-modal="true"
        aria-labelledby="zip-contents-title"
        className="ewb-dialog relative flex w-full max-w-[520px] flex-col rounded-[18px] p-5"
        style={{ background: 'var(--surface-composer)', boxShadow: 'var(--modal-ring)', maxHeight: 'min(640px, 90vh)' }}
      >
        <h3 id="zip-contents-title" className="m-0 text-[15px] font-semibold leading-[22px] break-all" style={{ color: 'var(--text-primary)' }}>
          {title}
        </h3>
        <p className="m-0 mt-1 text-[13px] leading-[20px]" style={{ color: 'var(--text-muted)' }}>
          Accepted inside a zip: {ZIP_ACCEPTED_SUMMARY}. Other files are skipped.
        </p>

        <div className="mt-4 min-h-0 flex-1 overflow-y-auto" data-testid="zip-contents-list">
          {items.map(({ file, preview }) => {
            const kept = preview.entries.filter((e) => e.keep);
            const skipped = preview.entries.filter((e) => !e.keep);
            return (
              <section key={`${file.name}:${file.size}`} className="mb-4 last:mb-0">
                {items.length > 1 && (
                  <div className="mb-2 flex items-center gap-2 text-[13px] font-semibold" style={{ color: 'var(--text-body)' }}>
                    <FileArchive size={14} aria-hidden />
                    <span className="break-all">{file.name}</span>
                  </div>
                )}
                {preview.refusal ? (
                  <p role="alert" className="m-0 rounded-[10px] px-3 py-2 text-[13px] leading-[20px]" style={{ color: 'var(--danger-strong)', background: 'color-mix(in srgb, var(--danger-strong) 10%, transparent)' }}>
                    {zipExtractErrorMessage(file.name, preview.refusal)}
                  </p>
                ) : preview.unreadable ? (
                  <p className="m-0 text-[13px] leading-[20px]" style={{ color: 'var(--text-muted)' }}>
                    {t('composer.zipDialog.unreadable')}
                  </p>
                ) : preview.entries.length === 0 ? (
                  <p className="m-0 text-[13px] leading-[20px]" style={{ color: 'var(--text-muted)' }}>{t('composer.zipDialog.empty')}</p>
                ) : (
                  <>
                    <div className="mb-1 text-[12px] font-medium" style={{ color: 'var(--text-muted)' }}>
                      {kept.length} will be added{skipped.length > 0 ? `, ${skipped.length} skipped` : ''}
                    </div>
                    <ul className="m-0 list-none p-0">
                      {[...kept, ...skipped].map((e) => (
                        <li key={e.name} className="flex items-center gap-2 py-[5px] text-[13px] leading-[18px]">
                          <span
                            className="flex h-[18px] w-[18px] shrink-0 items-center justify-center rounded-full"
                            style={e.keep
                              ? { color: 'var(--success, #22c55e)', background: 'color-mix(in srgb, var(--success, #22c55e) 14%, transparent)' }
                              : { color: 'var(--text-muted)', background: 'var(--bg-elevated)' }}
                            aria-label={e.keep ? 'Will be added' : 'Skipped'}
                          >
                            {e.keep ? <Check size={11} strokeWidth={3} /> : <X size={11} strokeWidth={3} />}
                          </span>
                          <span className="min-w-0 flex-1 truncate" dir="auto" title={e.name} style={{ color: e.keep ? 'var(--text-body)' : 'var(--text-muted)' }}>
                            {e.name}
                          </span>
                          <span className="shrink-0 text-[12px]" style={{ color: 'var(--text-muted)' }}>
                            {e.keep ? formatZipEntrySize(e.size) : zipSkipReasonLabel(e.reason)}
                          </span>
                        </li>
                      ))}
                    </ul>
                  </>
                )}
              </section>
            );
          })}
        </div>

        <div className="mt-5 flex justify-end gap-2">
          <button type="button" data-styled onClick={onCancel} className="ewb-dialog-btn">
            {t('common.cancel')}
          </button>
          {extractable.length > 0 && (
            <button
              type="button"
              data-styled
              ref={confirmRef}
              onClick={() => onExtract(extractable.map((i) => i.file))}
              className="ewb-dialog-btn ewb-dialog-btn--primary"
            >
              {t('composer.zipDialog.extract')}
            </button>
          )}
        </div>
      </div>
    </div>,
    document.body,
  );
}
