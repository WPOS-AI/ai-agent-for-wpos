import * as React from 'react';
import { X, Check } from 'lucide-react';
import { useT } from '../../i18n/react';

/**
 * Notification banner — Figma 5291:25064 (error / red), 6402:29605 (update /
 * blue), 5291:25199 (info / grey), 5291:25289 (success / green).
 *
 * Each variant is a self-contained 38px strip that sits ABOVE the chat
 * prompt bubble inside the same rounded card (the wrapper applies the
 * border-radius top corners; only the banner directly above the prompt
 * carries the variant background through to the edge). Colors are pulled
 * verbatim from the Figma frames — do not substitute.
 *
 *   variant   bg         message color   action style + colors
 *   ───────── ────────── ─────────────── ─────────────────────────────────
 *   error     var(--status-error-bg-solid)    var(--status-error-accent)         link "add new" / clear color var(--text-faint)
 *   update    var(--status-update-bg)    var(--status-update-accent)         pill bg var(--status-update-accent), text var(--status-update-bg)
 *   info      var(--border-input)    #797979         pill bg var(--text-faint), text var(--border-input)
 *   success   var(--status-success-bg)    var(--status-success-accent)         x-close only (no action)
 */
export type NotificationVariant = 'info' | 'success' | 'error' | 'update' | 'critical';

export interface Notification {
  id: string;
  /** Visual treatment per Figma. `info` (grey) is the default for plain
   *  system messages; `error` paints red for credits / process crashes;
   *  `update` paints blue for upgrade flows; `success` paints green when
   *  a long-running task wraps. */
  type?: NotificationVariant;
  /** Optional leading glyph. `check` prepends a green check mark — used by the
   *  zip file-restore banner to read as "done" at a glance. The file-type keys
   *  (`image`/`video`/`audio`/`font`/`doc`/`file`) let a file-related banner
   *  lead with a glyph matching what was attached. Left unset for every other
   *  banner (task-complete success banners included) so the icon stays specific
   *  to that one notification. */
  icon?: 'check' | 'image' | 'video' | 'audio' | 'font' | 'doc' | 'file';
  message: string;
  actionLabel?: string;
  actionStyle?: 'link' | 'button';
  actionUrl?: string;
  onAction?: () => void;
  /** Optional second pill (e.g. "Dismiss" next to "Continue"). */
  secondaryActionLabel?: string;
  onSecondaryAction?: () => void;
  dismissible?: boolean;
  /** When set, the banner auto-dismisses itself after this many ms (in
   *  addition to the manual X). Upload-related notices use 5000 so they
   *  clear on their own instead of lingering above the composer. */
  autoDismissMs?: number;
}

interface NotificationBannerProps {
  notification: Notification;
  onDismiss: (id: string) => void;
}

interface VariantStyle {
  bg: string;
  text: string;
  /** Link-style action label color (used when actionStyle === 'link'). */
  linkColor: string;
  /** Pill-style action bg + text (used when actionStyle === 'button'). */
  pillBg: string;
  pillText: string;
  /** X-close icon color. Defaults to `text` when omitted; the update
   *  variant overrides it to neutral grey per Figma 6402:29605. */
  closeColor?: string;
  /** Message font-weight. Defaults to 400; update uses 500 per Figma. */
  textWeight?: number;
}

/* Variant→bg lookup exposed for ChatInput so the outer prompt-bubble
   wrapper can paint the same color as the topmost banner — that creates
   the unified rounded card the Figma frames show (banner bg "peeks out"
   above the inset prompt bubble at the same radius). */
export function notificationVariantBg(type: NotificationVariant | undefined): string {
  return VARIANTS[type ?? 'info'].bg;
}

const VARIANTS: Record<NotificationVariant, VariantStyle> = {
  /* Figma 5291:25064. Red used both for "credits exhausted" and any
     unrecoverable process error like the "Claude process exited
     unexpectedly (code 143)" string surfaced by the WS shutdown handler. */
  error: {
    bg: 'var(--status-error-bg-solid)',
    text: 'var(--status-error-accent)',
    linkColor: 'var(--text-faint)',
    pillBg: 'var(--text-faint)',
    pillText: 'var(--status-error-bg-solid)',
  },
  /* Figma 6402:29605 — used by the plugin-update banner. Message is Geist
     500 var(--status-update-accent); "Update Now" pill is var(--status-update-accent) on var(--status-update-bg); X-close is a
     neutral grey (var(--text-muted)), NOT the blue message colour. */
  update: {
    bg: 'var(--status-update-bg)',
    text: 'var(--status-update-accent)',
    linkColor: 'var(--status-update-accent)',
    pillBg: 'var(--status-update-accent)',
    pillText: 'var(--status-update-bg)',
    closeColor: 'var(--text-muted)',
    textWeight: 500,
  },
  /* Figma 5291:25199 — neutral / opt-in (e.g. "want to be notified when
     task completes?"). */
  info: {
    bg: 'var(--border-input)',
    text: '#797979',
    linkColor: 'var(--text-faint)',
    pillBg: 'var(--text-faint)',
    pillText: 'var(--border-input)',
  },
  /* Figma 5291:25289 — success / task complete. No action pill in the
     design — the banner is purely informational. */
  success: {
    bg: 'var(--status-success-bg)',
    text: 'var(--status-success-accent)',
    linkColor: 'var(--status-success-accent)',
    pillBg: 'var(--status-success-accent)',
    pillText: 'var(--status-success-bg)',
  },
  /* Most-urgent credit-usage rung (95% used). Dark red-tinted fill (var(--status-critical-bg)),
     var(--status-error-pill) border/pill, var(--status-error-accent) text. */
  critical: {
    bg: 'var(--status-critical-bg)',
    text: 'var(--status-error-accent)',
    linkColor: 'var(--text-faint)',
    pillBg: 'var(--status-error-pill)',
    pillText: 'var(--status-error-accent)',
  },
};

export function NotificationBanner({ notification, onDismiss }: NotificationBannerProps) {
  const { t } = useT();
  const v = VARIANTS[notification.type ?? 'info'];

  const handleAction = () => {
    if (notification.onAction) {
      notification.onAction();
    } else if (notification.actionUrl) {
      window.open(notification.actionUrl, '_blank', 'noopener');
    }
  };

  return (
    <div
      className="flex items-center justify-between min-h-[38px]"
      style={{
        backgroundColor: v.bg,
        /* Banner interior padding: 8px top/bottom, 20px left/right. */
        padding: '8px 20px',
      }}
    >
      {/* Message — banners that opt in with `icon: 'check'` (the zip file-restore
          notification) lead with a check mark so the result reads as "done" at a
          glance. NOTE: the composer actually renders these through
          <NotificationStack> (which maps `icon: 'check'` → its own `iconKey`);
          this legacy <NotificationBanner> honours the same flag for parity if it
          ever renders. NOT tied to the success variant. */}
      {notification.icon === 'check' ? (
        <div className="flex items-center gap-2 min-w-0 me-4">
          <Check size={16} strokeWidth={2.5} className="shrink-0" style={{ color: v.text }} aria-hidden />
          <p
            className="text-[14px] leading-[18px] truncate"
            style={{ fontFamily: 'Geist, var(--font-content)', color: v.text, fontWeight: v.textWeight ?? 400 }}
          >
            {notification.message}
          </p>
        </div>
      ) : (
        <p
          className="text-[14px] leading-[18px] truncate me-4"
          style={{ fontFamily: 'Geist, var(--font-content)', color: v.text, fontWeight: v.textWeight ?? 400 }}
        >
          {notification.message}
        </p>
      )}

      {/* Right side: action + close */}
      <div className="flex items-center gap-[10px] shrink-0">
        {notification.actionLabel && notification.actionStyle === 'button' ? (
          /* data-styled: opt out of the global `button:not([data-styled])`
             reset injected in main.tsx, which forces
             `background-color: transparent !important` and would otherwise
             strip this pill's inline var(--status-update-accent) fill (making "Update Now" look
             like plain text). */
          <button
            onClick={handleAction}
            data-styled
            className="ewb-notif-pill text-[13px] font-semibold leading-[normal] px-[10px] py-[4.5px] rounded-[6px] whitespace-nowrap transition-opacity hover:opacity-80"
            /* Colours come from CSS vars consumed by an !important rule in
               ReactChatPage.php — a plain inline backgroundColor/color is
               overridden by that file's `#wpos-chat-root button {
               background-color: transparent !important; color: inherit
               !important }` reset, so the var+class rule (higher specificity)
               is the only thing that wins. */
            style={{ '--ewb-pill-bg': v.pillBg, '--ewb-pill-fg': v.pillText } as React.CSSProperties}
          >
            {notification.actionLabel}
          </button>
        ) : notification.actionLabel ? (
          /* data-styled: same reset would force `color: inherit !important`
             and kill the link colour. */
          <button
            onClick={handleAction}
            data-styled
            className="ewb-notif-link text-[14px] font-medium leading-[18px] underline whitespace-nowrap transition-opacity hover:opacity-80"
            /* Colour via CSS var + !important rule in ReactChatPage.php — see
               the pill button above for why inline color can't win. */
            style={{ '--ewb-link-fg': v.linkColor } as React.CSSProperties}
          >
            {notification.actionLabel}
          </button>
        ) : null}

        {notification.dismissible !== false && (
          <button
            onClick={() => onDismiss(notification.id)}
            /* Equal padding so the X has balanced breathing room on both sides
               instead of being jammed against the banner's tighter right inset. */
            /* Close icon shares the message text colour; hover lifts it a
               touch brighter (not dimmer) for a subtle affordance. Colour the
               SVG directly, NOT the <button>: the chat-root reset
               `#wpos-chat-root button { color: inherit !important }` beats
               an inline button colour and would force the X back to white. */
            className="flex items-center justify-center shrink-0 rounded-[4px] p-[4px] transition-[filter] hover:brightness-125"
            aria-label={t('chat.notifications.dismiss')}
          >
            <X size={16} style={{ color: v.closeColor ?? v.text }} />
          </button>
        )}
      </div>
    </div>
  );
}
