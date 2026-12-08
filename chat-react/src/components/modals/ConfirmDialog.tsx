import * as React from 'react';
import { portalRoot } from '../../utils/direction';
import ReactDOM from 'react-dom';
import { AlertTriangle } from 'lucide-react';
import { useT } from '../../i18n/react';

interface ConfirmDialogProps {
  title: string;
  /** Plain text, or a node when part of it needs its own layout (e.g. a
   *  middle-truncated file name). */
  message: React.ReactNode;
  confirmLabel?: string;
  cancelLabel?: string;
  variant?: 'danger' | 'default';
  onConfirm: () => void;
  onCancel: () => void;
}

/**
 * Confirm dialog on the design-system modal: the "What's new" card
 * (--surface-composer, 18px radius, --modal-ring edge over a 60% black scrim).
 * Buttons are real <button>s painted by the .ewb-dialog-btn classes in
 * globals.css: WP admin's `button { background: none !important }` reset
 * strips any Tailwind/inline fill, which is why they used to show as bare
 * white text. Every colour is a token, so light and dark both follow the theme.
 *
 * Portalled to <body>, above the WP admin bar (z 99999): #wpos-chat-root
 * is itself `position: fixed` and sized to stop at the admin bar and the
 * left menu, so a modal inside it could only dim the chat and left those WP
 * strips bright. The theme tokens live on <html>, so they still apply.
 */
export function ConfirmDialog({
  title,
  message,
  confirmLabel,
  cancelLabel,
  variant = 'danger',
  onConfirm,
  onCancel,
}: ConfirmDialogProps) {
  const { t } = useT();
  // P3 (a11y): focus the confirm action on mount and close on Escape.
  const confirmRef = React.useRef<HTMLButtonElement>(null);
  React.useEffect(() => {
    confirmRef.current?.focus();
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') onCancel();
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [onCancel]);

  return ReactDOM.createPortal(
    <div className="ewb-dialog-portal fixed inset-0 flex items-center justify-center p-4" style={{ fontFamily: 'var(--font-geist)', zIndex: 100001 }}>
      <div className="absolute inset-0 bg-black/60" onClick={onCancel} />
      {/* P3 (a11y): labelled modal dialog. */}
      <div
        role="dialog"
        aria-modal="true"
        aria-labelledby="confirm-dialog-title"
        aria-describedby="confirm-dialog-message"
        className="ewb-dialog relative w-full max-w-[400px] rounded-[18px] p-5"
        style={{ background: 'var(--surface-composer)', boxShadow: 'var(--modal-ring)' }}
      >
        <div className="flex items-start gap-3">
          {variant === 'danger' && (
            <div
              className="flex h-9 w-9 shrink-0 items-center justify-center rounded-full"
              style={{ background: 'color-mix(in srgb, var(--danger-strong) 12%, transparent)', color: 'var(--danger-strong)' }}
              aria-hidden
            >
              <AlertTriangle size={17} strokeWidth={2} />
            </div>
          )}
          <div className="min-w-0 pt-[2px]">
            <h3
              id="confirm-dialog-title"
              className="m-0 text-[15px] font-semibold leading-[22px]"
              style={{ color: 'var(--text-primary)' }}
            >
              {title}
            </h3>
            <p
              id="confirm-dialog-message"
              className="m-0 mt-1 text-[13px] leading-[20px] [overflow-wrap:anywhere]"
              style={{ color: 'var(--text-muted)' }}
            >
              {message}
            </p>
          </div>
        </div>
        <div className="mt-5 flex justify-end gap-2">
          <button
            type="button"
            data-styled
            onClick={onCancel}
            className="ewb-dialog-btn"
          >
            {cancelLabel ?? t('common.cancel')}
          </button>
          <button
            type="button"
            data-styled
            ref={confirmRef}
            onClick={onConfirm}
            className={`ewb-dialog-btn ${variant === 'danger' ? 'ewb-dialog-btn--danger' : 'ewb-dialog-btn--primary'}`}
          >
            {confirmLabel ?? t('common.delete')}
          </button>
        </div>
      </div>
    </div>,
    portalRoot(),
  );
}
