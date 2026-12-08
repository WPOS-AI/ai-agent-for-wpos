import { useCallback, useEffect, useRef, useState } from 'react';
import { portalRoot } from '../utils/direction';
import { createPortal } from 'react-dom';

/**
 * The bottom-right message box — the same one the WPOS dashboard raises for a
 * connector action, brought over so this screen can answer a click in the
 * corner instead of in the middle of the form.
 *
 * WHY IT IS NOT A LINE UNDER THE FIELD ANY MORE. The onboarding screen is a
 * single centred column, and every sentence it had to say — a server refusal,
 * a WAF's block page, what a migration did and did not carry — was rendered
 * between the field and the button, in red. Three problems, all of them the
 * same problem: it moved the button, it painted the screen with an alarm
 * colour for things that were merely news, and it had to be trimmed to two
 * lines to stop doing the first two. The corner has none of those
 * constraints — nothing under it moves, it can be as tall as the sentence
 * needs, and it goes away on its own.
 *
 * Portalled onto document.body: this screen's own container is
 * `position: absolute; inset: 0` with `overflow-y: auto`, so a box declared
 * inside it either scrolls away with the content or is clipped by it.
 *
 * Everything is inline-styled. globals.css protects the plugin's controls with
 * rules keyed off `#wpos-chat-root`, and a portal on `body` is outside all
 * of them — inline is what survives WP admin's own resets out here.
 */

export type ToastVariant = 'success' | 'error';

export interface ToastItem {
  id: number;
  variant: ToastVariant;
  /** The sentence. One text node, so it reads as one thing. */
  title: string;
  /** The quieter half — the consequence, or what to do about it. */
  body?: string;
  /** The way out of the message, when there is one (buy a site, connect anyway). */
  action?: { label: string; onClick: () => void };
  /** 0 keeps it up until it is clicked. Errors default to that. */
  durationMs?: number;
}

/** How many are on screen at once. Past three the stack is taller than the
 *  thing it is commenting on, and the oldest of them is already stale. */
const MAX_STACK = 3;

export function useToasts() {
  const [toasts, setToasts] = useState<ToastItem[]>([]);
  const nextId = useRef(1);

  const dismiss = useCallback((id: number) => {
    setToasts((prev) => prev.filter((t) => t.id !== id));
  }, []);

  /* The same sentence twice is one sentence. A poll that answers with the same
     refusal every 1.2s must not build a column of identical boxes. */
  const push = useCallback((toast: Omit<ToastItem, 'id'>) => {
    const id = nextId.current++;
    setToasts((prev) =>
      [
        ...prev.filter((t) => !(t.title === toast.title && t.body === toast.body)),
        { ...toast, id },
      ].slice(-MAX_STACK),
    );
    return id;
  }, []);

  const clear = useCallback(() => setToasts([]), []);

  return { toasts, push, dismiss, clear };
}

export function ToastStack({
  toasts,
  onDismiss,
  compact,
  above,
}: {
  toasts: ToastItem[];
  onDismiss: (id: number) => void;
  /** Smaller type and padding, for a message that comments on one control. */
  compact?: boolean;
  /** Sit just above this element (right-aligned to it) instead of in the window corner. */
  above?: HTMLElement | null;
}) {
  /* No DOM to portal into on the server, and no hydration pass to disagree
     with either — a toast is only ever rendered in answer to something the
     user did. */
  if (typeof document === 'undefined' || toasts.length === 0) return null;

  const rect = above?.getBoundingClientRect();
  const placed: React.CSSProperties = rect
    ? { insetInlineEnd: Math.max(8, window.innerWidth - rect.right), bottom: Math.max(8, window.innerHeight - rect.top + 8) }
    : {};
  return createPortal(
    <div style={{ ...stackStyle, ...placed }} data-wpos-toast-stack="">
      {toasts.map((t) => (
        <Toast key={t.id} toast={t} onDismiss={onDismiss} compact={compact} />
      ))}
    </div>,
    portalRoot(),
  );
}

function Toast({ toast, onDismiss, compact }: { toast: ToastItem; onDismiss: (id: number) => void; compact?: boolean }) {
  const { id, variant, title, body, action } = toast;

  /* An error stays until it is read. It is the answer to a click the user is
     still waiting on, and one that took itself away after five seconds would
     be the original complaint about the red line, moved into the corner. */
  const durationMs = toast.durationMs ?? (variant === 'error' ? 0 : 6000);

  /* Held in a ref so a parent's inline arrow — a new function every render —
     cannot restart the countdown on each re-render. This screen re-renders on
     every progress poll, which is once a second for the length of a
     migration. */
  const dismissRef = useRef(onDismiss);
  useEffect(() => {
    dismissRef.current = onDismiss;
  }, [onDismiss]);

  useEffect(() => {
    if (!durationMs) return;
    const t = setTimeout(() => dismissRef.current(id), durationMs);
    return () => clearTimeout(t);
  }, [durationMs, id]);

  return (
    <div
      style={compact ? { ...boxStyle, ...compactBoxStyle } : boxStyle}
      data-wpos-toast=""
      data-variant={variant}
      /* An error is announced assertively: it is the outcome of something the
         user just did and may need acting on, unlike a success they can catch
         on the next paint. */
      role={variant === 'error' ? 'alert' : 'status'}
      aria-live={variant === 'error' ? 'assertive' : 'polite'}
      onClick={() => onDismiss(id)}
    >
      {/* THE ONLY RED ON THE BOX, and it is a shape rather than a sentence.
          The mark carries whether the news was good; the words stay in the
          same two greys the rest of this screen is read in. */}
      <svg
        width={compact ? 14 : 20}
        height={compact ? 14 : 20}
        viewBox="0 0 22 22"
        fill="none"
        aria-hidden="true"
        style={markStyle}
      >
        <circle cx="11" cy="11" r="11" fill={variant === 'error' ? '#E5484D' : '#30A46C'} />
        {variant === 'error' ? (
          <path d="M7.5 7.5l7 7M14.5 7.5l-7 7" stroke="#fff" strokeWidth="2" strokeLinecap="round" />
        ) : (
          <path
            d="M7 11.5l2.5 2.5 5.5-5.5"
            stroke="#fff"
            strokeWidth="2"
            strokeLinecap="round"
            strokeLinejoin="round"
          />
        )}
      </svg>

      <div style={textStyle}>
        {/* `title` carries the same sentence the box is already showing in
            full. Nothing here is trimmed any more — that was the line under
            the field — but a long server message still meets the stack's
            400px, and the hover text is what a user chasing one reaches for
            out of habit. */}
        <span style={compact ? { ...titleStyle, ...compactTitleStyle } : titleStyle} title={title}>{title}</span>
        {body && <span style={bodyStyle} title={body}>{body}</span>}
        {action && (
          <button
            type="button"
            data-styled
            data-wpos-toast-action=""
            onClick={(e) => {
              /* The box dismisses on click; the action inside it must not be
                 swallowed by that on the way up. */
              e.stopPropagation();
              onDismiss(id);
              action.onClick();
            }}
            style={actionStyle}
          >
            {action.label}
          </button>
        )}
      </div>
    </div>
  );
}

const stackStyle: React.CSSProperties = {
  position: 'fixed',
  insetInlineEnd: 24,
  /* 24 CLEAR OF THE CORNER PILL, not of the window.
     The onboarding screen — the only screen that raises these — now keeps its
     "Migrate a site" / "Connect a site" control in this exact corner, 44px tall
     at bottom: 24. A stack sitting at 24 lands on top of it, and the box that
     lands there is usually the refusal explaining why the user is about to
     press that very button. 24 + 44 + 12. */
  bottom: 36,
  zIndex: 100001,
  display: 'flex',
  flexDirection: 'column',
  gap: 10,
  /* The stack must not swallow clicks on the page through the gaps between
     boxes; each box turns pointer events back on for itself. */
  pointerEvents: 'none',
  maxWidth: 'min(400px, calc(100vw - 48px))',
};

const boxStyle: React.CSSProperties = {
  pointerEvents: 'auto',
  display: 'flex',
  alignItems: 'flex-start',
  gap: 12,
  boxSizing: 'border-box',
  padding: '9px 14px',
  borderRadius: 14,
  /* The screen's own surface tokens — B5-DM on B6-DM — so the box reads as a
     piece of this plugin rather than as a browser notification. */
  backgroundColor: '#1C1C1C',
  border: '1px solid #2A2A2A',
  boxShadow: '0 10px 30px rgba(0, 0, 0, 0.45)',
  cursor: 'pointer',
  textAlign: 'start',
  animation: 'wpos-toast-in 260ms ease',
};

const markStyle: React.CSSProperties = {
  flex: 'none',
  /* Aligned to the first line of the title, not to the middle of a paragraph
     that may run to three. */
  marginTop: 1,
};

const textStyle: React.CSSProperties = {
  display: 'flex',
  flexDirection: 'column',
  gap: 3,
  minWidth: 0,
};

const titleStyle: React.CSSProperties = {
  fontFamily: '"Geist", "Inter", system-ui, sans-serif',
  fontWeight: 600,
  fontSize: 12.5,
  lineHeight: '19px',
  color: '#D9D9D9', // G3-DM
  /* Long server text wraps rather than being trimmed — the corner has the room
     the line under the field never had. */
  wordBreak: 'break-word',
};

const bodyStyle: React.CSSProperties = {
  fontFamily: '"Geist", "Inter", system-ui, sans-serif',
  fontWeight: 400,
  fontSize: 12,
  lineHeight: '17px',
  color: '#8A8A8A',
  wordBreak: 'break-word',
};

const actionStyle: React.CSSProperties = {
  alignSelf: 'flex-start',
  marginTop: 5,
  padding: 0,
  border: 'none',
  background: 'none',
  fontFamily: '"Geist", "Inter", system-ui, sans-serif',
  fontWeight: 600,
  fontSize: 12,
  lineHeight: '17px',
  color: 'var(--link)',
  textDecoration: 'underline',
  textUnderlineOffset: 2,
  cursor: 'pointer',
};

const compactBoxStyle: React.CSSProperties = { gap: 8, padding: '6px 10px', borderRadius: 10 };
const compactTitleStyle: React.CSSProperties = { fontSize: 11, lineHeight: '15px', fontWeight: 500 };
