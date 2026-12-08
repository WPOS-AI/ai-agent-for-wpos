import { useEffect, useRef } from 'react';
import { portalRoot } from '../utils/direction';
import { createPortal } from 'react-dom';
import { useT } from '../i18n/react';

/**
 * The one question this product asks that cannot be taken back.
 *
 * Pressing "Migrate site here" replaces this WordPress with another one: the
 * full clone drops every table, and on the stacks it cannot run (the SQLite
 * drop-in every trial sandbox uses) the entity-level transfer still deletes the
 * pages and posts. So the click opens this, and nothing is sent until it is
 * answered.
 *
 * IT REPLACED A CHECKBOX UNDER THE FIELD, which had the two problems a dialog
 * does not. It was on screen before the user had decided anything, so it read
 * as one more form control and was ticked the way cookie banners are; and it
 * was withheld on the SQLite sandboxes on the grounds that the server's guard
 * never reads the flag there — true, and beside the point, because the transfer
 * that runs instead still empties the site.
 *
 * WHY IT IS INLINE-STYLED AND PORTALLED, like Toast.tsx beside it and unlike
 * every dialog in `modals/`:
 *
 *   portalled   `#wpos-chat-root` is `position: fixed`, which creates a
 *               stacking context — so a z-index set inside it competes only
 *               with this screen's own elements while the whole root still
 *               paints beneath WP admin's chrome (the admin bar is at 99999,
 *               the side menu at 9990). Rendered in place, the scrim dimmed the
 *               page and left the WordPress furniture bright on top of it,
 *               which reads as a panel rather than as a stop.
 *   inline      and being on the body puts it outside every
 *               `#wpos-chat-root` reset in globals.css, with WP admin's own
 *               `button` and `p` rules reaching it instead. Inline styles beat
 *               those on specificity; the two things they cannot do — declare
 *               keyframes, and beat an `!important` — are pinned in globals.css
 *               under ONBOARDING CONFIRM, exactly as the toast's are.
 */
export function MigrateConfirm({
  title,
  message,
  note,
  confirmLabel,
  cancelLabel,
  busy = false,
  onConfirm,
  onCancel,
}: {
  title: string;
  message: string;
  /** The quiet reassurance under the consequence. */
  note?: string;
  confirmLabel: string;
  cancelLabel?: string;
  busy?: boolean;
  onConfirm: () => void;
  onCancel: () => void;
}) {
  const { t } = useT();
  const panelRef = useRef<HTMLDivElement>(null);
  const cancelRef = useRef<HTMLButtonElement>(null);
  /* Where focus was when this opened, so closing puts it back rather than
     dropping it on the body — from where the next Tab starts at the top of the
     WordPress admin menu. */
  const openerRef = useRef<Element | null>(null);

  useEffect(() => {
    openerRef.current = document.activeElement;
    /* CANCEL TAKES FOCUS, NOT CONFIRM. The product's other confirm dialogs
       focus their confirm button, and that is right for deleting a
       conversation. This one empties a WordPress install, so the key that is
       already under the user's finger after pressing Enter on the licence
       field must not be the one that does it. */
    cancelRef.current?.focus();

    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') {
        e.stopPropagation();
        onCancel();
        return;
      }
      /* A MODAL THAT TAB LEAVES IS NOT MODAL. Outside the dialog is a whole
         WordPress admin screen of focusable things, and the one behind this is
         the button that opened it. */
      if (e.key !== 'Tab' || !panelRef.current) return;
      const focusable = panelRef.current.querySelectorAll<HTMLElement>(
        'button:not([disabled]), [href], input, select, textarea, [tabindex]:not([tabindex="-1"])',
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

    /* The page behind must not scroll under the scrim — on a long admin screen
       a wheel over the blur moved the page rather than nothing. Restored to
       whatever it was, not to '', so this cannot clear a value WP admin set. */
    const previousOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';

    return () => {
      document.removeEventListener('keydown', onKey, true);
      document.body.style.overflow = previousOverflow;
      const opener = openerRef.current;
      if (opener instanceof HTMLElement && document.contains(opener)) {
        opener.focus();
      }
    };
  }, [onCancel]);

  if (typeof document === 'undefined') return null;

  return createPortal(
    <div
      style={scrimStyle}
      data-onboarding-confirm=""
      data-wpos-confirm-scrim=""
      /* The scrim is the cancel target, but only the scrim itself — a click
         that started on the panel and drifted onto the backdrop before the
         mouse came up must not be read as "no". */
      onMouseDown={(e) => {
        if (e.target === e.currentTarget && !busy) onCancel();
      }}
    >
      <div
        ref={panelRef}
        role="alertdialog"
        aria-modal="true"
        aria-labelledby="wpos-migrate-confirm-title"
        aria-describedby="wpos-migrate-confirm-body"
        style={panelStyle}
        data-wpos-confirm-panel=""
      >
        <div style={headStyle}>
          {/* THE ONLY RED ABOVE THE BUTTONS, and it is a shape rather than a
              sentence — the same division of labour the toast uses. The mark
              carries the weight; the words stay in the greys the rest of this
              screen is read in, so the sentence that names what dies is read
              rather than skimmed as an alarm. */}
          <span style={markStyle} aria-hidden="true">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none">
              <path
                d="M12 8.5v5"
                stroke="#E5484D"
                strokeWidth="2"
                strokeLinecap="round"
              />
              <circle cx="12" cy="16.75" r="1.15" fill="#E5484D" />
              <path
                d="M10.3 3.9 2.6 17.4a2 2 0 0 0 1.7 3h15.4a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"
                stroke="#E5484D"
                strokeWidth="1.6"
                strokeLinejoin="round"
              />
            </svg>
          </span>
          <h2 id="wpos-migrate-confirm-title" style={titleStyle}>
            {title}
          </h2>
        </div>

        {/* ONE ELEMENT, deliberately. It is the whole consequence — what is
            about to be destroyed, counted, and that it cannot be undone — and
            splitting it across a highlighted span and a quieter line made the
            second half read as a footnote to the first. */}
        <p id="wpos-migrate-confirm-body" style={bodyStyle}>
          {message}
        </p>

        {note ? <p style={noteStyle}>{note}</p> : null}

        <div style={actionsStyle}>
          <button
            ref={cancelRef}
            type="button"
            style={cancelStyle}
            data-wpos-confirm-btn=""
            data-variant="cancel"
            disabled={busy}
            onClick={onCancel}
          >
            {cancelLabel ?? t('common.cancel')}
          </button>
          <button
            type="button"
            style={confirmStyle}
            data-wpos-confirm-btn=""
            data-variant="danger"
            data-onboarding-confirm-yes=""
            disabled={busy}
            onClick={onConfirm}
          >
            {confirmLabel}
          </button>
        </div>
      </div>
    </div>,
    portalRoot(),
  );
}

/* ------------------------------------------------------------------ styles */

const scrimStyle: React.CSSProperties = {
  position: 'fixed',
  inset: 0,
  /* ABOVE THE ADMIN BAR, which is at 99999 and is the highest thing WordPress
     puts on an admin screen. One more than the toast stack's 100001, so a
     refusal raised by the attempt this dialog authorised cannot land on top of
     the dialog that is still open. */
  zIndex: 100002,
  display: 'flex',
  alignItems: 'center',
  justifyContent: 'center',
  padding: 24,
  boxSizing: 'border-box',
  /* Dark enough to take the page out of the reading order, light enough that
     the user can still see which site they are about to empty. The blur is
     what separates the two planes — without it a flat scrim over a dark admin
     screen reads as the page having dimmed rather than as something in
     front of it. Saturation lifts the colour the blur washes out. */
  backgroundColor: 'rgba(5, 5, 5, 0.62)',
  backdropFilter: 'blur(14px) saturate(130%)',
  WebkitBackdropFilter: 'blur(14px) saturate(130%)',
  animation: 'wpos-confirm-scrim-in 180ms ease both',
};

const panelStyle: React.CSSProperties = {
  width: 'min(440px, 100%)',
  boxSizing: 'border-box',
  padding: '26px 28px 22px',
  borderRadius: 18,
  /* The screen's own surface tokens — B5-DM on the border just above B6-DM —
     so this reads as a piece of the plugin rather than as a browser prompt.
     The inset highlight is the one-pixel lift that keeps a dark panel from
     dissolving into a dark blur behind it. */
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
  /* The danger colour at a tenth, which is how the rest of the product draws a
     destructive mark — loud enough to be the first thing seen, quiet enough
     that the sentence under it is the second. */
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

const noteStyle: React.CSSProperties = {
  margin: '10px 0 0',
  padding: 0,
  fontFamily: '"Geist", "Inter", system-ui, sans-serif',
  fontWeight: 400,
  fontSize: 12,
  lineHeight: '17px',
  color: '#6E6E6E',
};

const actionsStyle: React.CSSProperties = {
  display: 'flex',
  justifyContent: 'flex-end',
  gap: 8,
  marginTop: 22,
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

const confirmStyle: React.CSSProperties = {
  ...buttonBase,
  /* SOLID, and the only solid thing on the panel. A destructive confirm drawn
     as a tinted ghost beside a ghost cancel makes the pair look like two ways
     of saying no. */
  backgroundColor: '#E5484D',
  borderColor: '#E5484D',
  color: '#FFFFFF',
};
