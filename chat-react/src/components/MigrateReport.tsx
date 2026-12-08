import { useEffect, useRef, useState } from 'react';
import { portalRoot } from '../utils/direction';
import { createPortal } from 'react-dom';
import { useT } from '../i18n/react';

/**
 * Tell somebody the migration went wrong, from the screen where it went wrong.
 *
 * THE ONE PLACE THE USER COULD NOT REPORT A BUG. The in-app reporter
 * (ReportBugModal) posts to `/tickets` with the site's JWT — and a migration is
 * exactly the moment a site has none: landing the content clears the
 * destination's licence state, so the screen the user is staring at when a
 * migration fails holds no token, no site id and no account. They were left
 * with a red sentence, a half-copied site, and nothing to press.
 *
 * The migration key is the credential instead. It is the one thing this screen
 * still has — it is in the field they just pasted into — and it already names a
 * site and therefore an account, so the report lands in the ordinary support
 * flow under the right customer. See POST /api/tickets/migration.
 *
 * The diagnostics go with it WITHOUT being asked for. What support needs is the
 * engine, the stage it stopped at, the server's own message and whether this
 * install was already emptied — none of which a user can be expected to
 * retype, and all of which this screen is holding at the moment the button is
 * pressed.
 *
 * Styled and portalled exactly like MigrateConfirm beside it; see that file for
 * why this screen's dialogs cannot use the ones in `modals/`.
 */
export function MigrateReport({
  migrationKey,
  apiUrl,
  diagnostics,
  failureMessage,
  onClose,
}: {
  migrationKey: string;
  apiUrl: string;
  /** Whatever the screen knows about the run — sent as-is. */
  diagnostics: Record<string, unknown>;
  /** The server's own words, which become the ticket's title. */
  failureMessage: string;
  onClose: () => void;
}) {
  const { t } = useT();
  const [description, setDescription] = useState('');
  const [sending, setSending] = useState(false);
  const [error, setError] = useState('');
  const [sent, setSent] = useState(false);

  const panelRef = useRef<HTMLDivElement>(null);
  const fieldRef = useRef<HTMLTextAreaElement>(null);
  const closeRef = useRef<HTMLButtonElement>(null);
  const openerRef = useRef<Element | null>(null);

  useEffect(() => {
    openerRef.current = document.activeElement;
    /* The field, because the one thing only the user can supply is what they
       were doing — everything else is gathered for them. */
    fieldRef.current?.focus();

    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') {
        e.stopPropagation();
        onClose();
        return;
      }
      if (e.key !== 'Tab' || !panelRef.current) return;
      const focusable = panelRef.current.querySelectorAll<HTMLElement>(
        'button:not([disabled]), textarea, input, [href], [tabindex]:not([tabindex="-1"])',
      );
      if (!focusable.length) return;
      const first = focusable[0];
      const last = focusable[focusable.length - 1];
      if (e.shiftKey && document.activeElement === first) {
        e.preventDefault();
        last.focus();
      } else if (!e.shiftKey && document.activeElement === last) {
        e.preventDefault();
        first.focus();
      }
    };

    document.addEventListener('keydown', onKey, true);
    const previousOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';

    return () => {
      document.removeEventListener('keydown', onKey, true);
      document.body.style.overflow = previousOverflow;
      const opener = openerRef.current;
      if (opener instanceof HTMLElement && document.contains(opener)) opener.focus();
    };
  }, [onClose]);

  const send = async () => {
    setSending(true);
    setError('');
    try {
      const res = await fetch(`${apiUrl}/tickets/migration`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          migrationKey,
          siteUrl: window.location.origin,
          /* The server's sentence is the title, so two reports of the same
             failure are recognisable as the same failure on the board. */
          title: failureMessage
            ? `Migration failed: ${failureMessage}`.slice(0, 200)
            : 'Migration failed',
          description,
          diagnostics,
        }),
      });
      const body = await res.json().catch(() => null);
      if (!res.ok) {
        setError(
          body?.error ||
            t('migrate.report.errorRejected'),
        );
        setSending(false);
        return;
      }
      setSent(true);
      setSending(false);
      /* Focus moves to the only control left, so Enter closes rather than
         landing on a field that is no longer there. */
      setTimeout(() => closeRef.current?.focus(), 0);
    } catch {
      setError(t('migrate.report.errorUnreachable'));
      setSending(false);
    }
  };

  if (typeof document === 'undefined') return null;

  return createPortal(
    <div
      style={scrimStyle}
      data-onboarding-report=""
      data-wpos-confirm-scrim=""
      onMouseDown={(e) => {
        if (e.target === e.currentTarget && !sending) onClose();
      }}
    >
      <div
        ref={panelRef}
        role="dialog"
        aria-modal="true"
        aria-labelledby="wpos-migrate-report-title"
        style={panelStyle}
        data-wpos-confirm-panel=""
      >
        {sent ? (
          <>
            <div style={headStyle}>
              <span style={{ ...markStyle, backgroundColor: 'rgba(48, 164, 108, 0.12)' }} aria-hidden="true">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none">
                  <path d="M5 12.5l4.5 4.5L19 7.5" stroke="#30A46C" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" />
                </svg>
              </span>
              <h2 id="wpos-migrate-report-title" style={titleStyle}>{t('migrate.report.sentTitle')}</h2>
            </div>
            <p style={bodyStyle}>
              {t('migrate.report.sentBody')}
            </p>
            <div style={actionsStyle}>
              <button
                ref={closeRef}
                type="button"
                style={primaryStyle}
                data-wpos-confirm-btn=""
                data-variant="neutral"
                onClick={onClose}
              >
                {t('common.close')}
              </button>
            </div>
          </>
        ) : (
          <>
            <div style={headStyle}>
              <span style={markStyle} aria-hidden="true">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none">
                  <path d="M12 8.5v5" stroke="#E5484D" strokeWidth="2" strokeLinecap="round" />
                  <circle cx="12" cy="16.75" r="1.15" fill="#E5484D" />
                  <path
                    d="M10.3 3.9 2.6 17.4a2 2 0 0 0 1.7 3h15.4a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"
                    stroke="#E5484D"
                    strokeWidth="1.6"
                    strokeLinejoin="round"
                  />
                </svg>
              </span>
              <h2 id="wpos-migrate-report-title" style={titleStyle}>{t('migrate.report.title')}</h2>
            </div>

            {/* WHAT IS ALREADY IN THE BOX, said plainly. A reporter that
                silently attaches diagnostics is a reporter people do not trust;
                one that asks the user to paste them is one they do not use. */}
            <p style={bodyStyle}>
              {t('migrate.report.intro')}
            </p>

            <textarea
              ref={fieldRef}
              value={description}
              onChange={(e) => setDescription(e.target.value)}
              disabled={sending}
              rows={4}
              placeholder={t('migrate.report.placeholder')}
              style={fieldStyle}
              data-styled
              data-wpos-report-field=""
            />

            {error ? (
              <p style={errorStyle} role="alert">{error}</p>
            ) : null}

            <div style={actionsStyle}>
              <button
                type="button"
                style={cancelStyle}
                data-wpos-confirm-btn=""
                data-variant="cancel"
                disabled={sending}
                onClick={onClose}
              >
                {t('common.cancel')}
              </button>
              <button
                type="button"
                style={primaryStyle}
                data-wpos-confirm-btn=""
                data-variant="neutral"
                data-onboarding-report-send=""
                disabled={sending}
                onClick={() => void send()}
              >
                {sending ? t('migrate.report.sending') : t('migrate.report.send')}
              </button>
            </div>
          </>
        )}
      </div>
    </div>,
    portalRoot(),
  );
}

/* ------------------------------------------------------------------ styles */
/* Deliberately the same surface as MigrateConfirm — the two open from the same
   screen, one after the other in the unhappy case, and looking like two
   different products at that moment would be its own small failure. */

const scrimStyle: React.CSSProperties = {
  position: 'fixed',
  inset: 0,
  zIndex: 100002,
  display: 'flex',
  alignItems: 'center',
  justifyContent: 'center',
  padding: 24,
  boxSizing: 'border-box',
  backgroundColor: 'rgba(5, 5, 5, 0.62)',
  backdropFilter: 'blur(14px) saturate(130%)',
  WebkitBackdropFilter: 'blur(14px) saturate(130%)',
  animation: 'wpos-confirm-scrim-in 180ms ease both',
};

const panelStyle: React.CSSProperties = {
  width: 'min(460px, 100%)',
  boxSizing: 'border-box',
  padding: '26px 28px 22px',
  borderRadius: 18,
  backgroundColor: '#1C1C1C',
  border: '1px solid #2E2E2E',
  boxShadow: '0 24px 70px rgba(0, 0, 0, 0.6), inset 0 1px 0 rgba(255, 255, 255, 0.04)',
  textAlign: 'start',
  animation: 'wpos-confirm-panel-in 220ms cubic-bezier(0.16, 1, 0.3, 1) both',
};

const headStyle: React.CSSProperties = {
  display: 'flex',
  alignItems: 'center',
  gap: 11,
  marginBottom: 12,
};

const markStyle: React.CSSProperties = {
  flex: 'none',
  width: 38,
  height: 38,
  borderRadius: '50%',
  display: 'flex',
  alignItems: 'center',
  justifyContent: 'center',
  backgroundColor: 'rgba(229, 72, 77, 0.12)',
};

const titleStyle: React.CSSProperties = {
  margin: 0,
  padding: 0,
  fontFamily: '"Geist", "Inter", system-ui, sans-serif',
  fontWeight: 600,
  fontSize: 17,
  lineHeight: '24px',
  letterSpacing: '-0.01em',
  color: '#EDEDED',
};

const bodyStyle: React.CSSProperties = {
  margin: 0,
  padding: 0,
  fontFamily: '"Geist", "Inter", system-ui, sans-serif',
  fontWeight: 400,
  fontSize: 13.5,
  lineHeight: '20px',
  color: '#9A9A9A',
  textWrap: 'pretty' as const,
};

const fieldStyle: React.CSSProperties = {
  width: '100%',
  boxSizing: 'border-box',
  marginTop: 14,
  padding: '11px 13px',
  borderRadius: 10,
  backgroundColor: '#161616',
  border: '1px solid #2E2E2E',
  fontFamily: '"Geist", "Inter", system-ui, sans-serif',
  fontWeight: 400,
  fontSize: 13,
  lineHeight: '19px',
  color: '#EDEDED',
  resize: 'vertical' as const,
  outline: 'none',
};

const errorStyle: React.CSSProperties = {
  margin: '12px 0 0',
  padding: '9px 11px',
  borderRadius: 8,
  backgroundColor: 'rgba(229, 72, 77, 0.1)',
  border: '1px solid rgba(229, 72, 77, 0.35)',
  fontFamily: '"Geist", "Inter", system-ui, sans-serif',
  fontSize: 12,
  lineHeight: '17px',
  color: '#E5848A',
};

const actionsStyle: React.CSSProperties = {
  display: 'flex',
  justifyContent: 'flex-end',
  gap: 8,
  marginTop: 20,
};

const buttonBase: React.CSSProperties = {
  height: 40,
  padding: '0 16px',
  borderRadius: 10,
  border: '1px solid transparent',
  fontFamily: '"Geist", "Inter", system-ui, sans-serif',
  fontWeight: 600,
  fontSize: 13.5,
  lineHeight: '20px',
  cursor: 'pointer',
  transition: 'background-color 150ms ease, border-color 150ms ease, color 150ms ease',
};

const cancelStyle: React.CSSProperties = {
  ...buttonBase,
  backgroundColor: 'transparent',
  borderColor: '#333333',
  color: '#B4B4B4',
};

/* NOT the danger red. Sending a report is the helpful thing to do, and the red
   on this screen is reserved for what destroys a site. */
const primaryStyle: React.CSSProperties = {
  ...buttonBase,
  backgroundColor: '#E8E8E8',
  borderColor: '#E8E8E8',
  color: '#1C1C1C',
};
