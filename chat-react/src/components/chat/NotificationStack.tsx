import * as React from 'react';
import { useT } from '../../i18n/react';

/**
 * Notification stack — Figma 8391:4446 (frame "Chat > tasks"). A column of
 * standalone, individually-rounded banner strips that sit ABOVE the composer,
 * capped by a dim "Tasks" summary row.
 *
 * Every value below is pulled VERBATIM from the Figma node — colors, the
 * 44px strip height, 10px inter-strip gap, 20px L/R insets, 16px icons, the
 * 26px action pills, and the per-variant corner radius (tinted strips are
 * 14, neutral strips 12). The icons are the exact Figma vectors
 * (bezier-curve-02 / stars-01 / info-circle / activity / container) inlined
 * as currentColor SVGs so they match 1:1 — do not substitute lucide.
 *
 *   variant   bg        accent    radius  pill bg    icon (default)
 *   ───────── ───────── ───────── ─────── ───────── ────────────────
 *   success   var(--status-success-bg)   var(--status-success-accent)   14      var(--status-success-pill)   activity
 *   info      var(--surface-composer)   var(--G1-DM)   12      var(--border-composer)   stars
 *   error     var(--status-error-bg-solid)   var(--status-error-accent)   14      var(--status-error-pill)   info-circle
 *   update    var(--status-update-bg)   var(--status-update-accent)   14      var(--status-update-pill)   container
 */

export type NotificationVariant = 'info' | 'success' | 'error' | 'update' | 'critical';
export type NotifIconKey = 'bezier' | 'stars' | 'info' | 'activity' | 'container' | 'spinner' | 'check'
  | 'image' | 'video' | 'audio' | 'font' | 'doc' | 'file';

export interface StackNotification {
  id: string;
  type?: NotificationVariant;
  message: string;
  /** Override the per-variant default icon (Figma exact icon names). */
  iconKey?: NotifIconKey;
  /** Override the icon colour (e.g. orange running spinner on "Compacting…"). */
  iconColor?: string;
  /** Optional right-aligned readout, e.g. compaction's elapsed-time label
   *  ("0:12"). A number renders as a rounded percentage ("N%"); a string
   *  renders verbatim. */
  progress?: number | string;
  actionLabel?: string;
  actionUrl?: string;
  onAction?: () => void;
  secondaryActionLabel?: string;
  onSecondaryAction?: () => void;
  dismissible?: boolean;
  /** Drop the native `title` tooltip on the message. Banners carry one so a
   *  truncated strip can still be read in full on hover; a tips banner
   *  (#1290 B) is a short sentence that already fits, so the tooltip only
   *  duplicated text that was on screen and covered the banner under it. */
  hideTooltip?: boolean;
}

interface VariantStyle {
  bg: string;
  accent: string;
  radius: number;
  pillBg: string;
  defaultIcon: NotifIconKey;
  border?: string;
}

/* Per Figma 8391:4446 the tinted strips are NOT solid: the fill is the base
   colour at 30% opacity and the 1px stroke is the SAME base at 60% — they
   composite over the var(--surface-canvas) composer bg (that's why the rendered banner reads
   far darker than the raw hex). Neutral strips (var(--surface-composer)) are solid with a solid
   var(--border-composer) outline. Hence rgba() below, not flat hex.
     success var(--status-success-bg) → rgb(30,57,43)
     error   var(--status-error-bg-solid) → rgb(57,30,30)
     update  var(--status-update-bg) → rgb(32,58,80)
   Accent (text/icon/pill) stays fully opaque. */
const VARIANTS: Record<NotificationVariant, VariantStyle> = {
  success: { bg: 'var(--status-success-bg)', accent: 'var(--status-success-accent)', radius: 14, pillBg: 'var(--status-success-pill)', defaultIcon: 'activity', border: 'var(--status-success-border)' },
  info: { bg: 'var(--surface-composer)', accent: 'var(--G1-DM)', radius: 12, pillBg: 'var(--border-composer)', defaultIcon: 'stars', border: 'var(--border-composer)' },
  error: { bg: 'var(--status-error-bg)', accent: 'var(--status-error-accent)', radius: 14, pillBg: 'var(--status-error-pill)', defaultIcon: 'info', border: 'var(--status-error-border)' },
  update: { bg: 'var(--status-update-bg)', accent: 'var(--status-update-accent)', radius: 14, pillBg: 'var(--status-update-pill)', defaultIcon: 'container', border: 'var(--status-update-pill)' },
  // Most-urgent credit rung (95% used). Dark red-tinted fill (var(--status-critical-bg)),
  // var(--status-error-pill) border, var(--status-error-accent) text + icon.
  critical: { bg: 'var(--status-critical-bg)', accent: 'var(--status-error-accent)', radius: 14, pillBg: 'var(--status-error-pill)', defaultIcon: 'stars', border: 'var(--status-error-pill)' },
};

const FONT_GEIST = 'Geist, Inter Tight, ui-sans-serif, system-ui';

/* ── Figma-exact icons (16×16, stroke=currentColor) ── */

function Icon({ k, color }: { k: NotifIconKey; color: string }) {
  /* Color the SVG directly (not an ancestor button) — the chat-root reset
     `#wpos-chat-root button { color: inherit !important }` beats a button's
     inline color and would force currentColor back to the inherited grey. */
  const common = {
    width: 16,
    height: 16,
    viewBox: '0 0 16 16',
    fill: 'none',
    xmlns: 'http://www.w3.org/2000/svg',
    'aria-hidden': true,
    style: { flexShrink: 0, color },
  } as const;
  switch (k) {
    case 'bezier': // bezier-curve-02 — Google stitch connecter installed
      return (

        <svg  {...common}>
          <g clip-path="url(#clip0_8497_1771)">
            {/* stroke was hardcoded to var(--status-success-accent) (green) — always rendered
                green regardless of the notification's actual variant/accent
                color, so a disconnect banner's icon stayed green even after
                its background/text correctly turned red (kanban #908
                follow-up). currentColor lets it follow `color` like every
                other icon in this switch. */}
            <path d="M6.66621 13.509C4.6076 13.0125 2.98721 11.3921 2.49075 9.33346M13.5087 9.3335C13.0122 11.3921 11.3919 13.0125 9.33327 13.509M9.33314 2.49121C11.3918 2.98769 13.0122 4.60812 13.5087 6.66676M2.49089 6.66683C2.98736 4.60816 4.60781 2.9877 6.66647 2.49121M2.39967 9.3335H2.93301C3.30638 9.3335 3.49306 9.3335 3.63567 9.26083C3.76111 9.19692 3.8631 9.09493 3.92701 8.96949C3.99967 8.82688 3.99967 8.6402 3.99967 8.26683V7.7335C3.99967 7.36013 3.99967 7.17344 3.92701 7.03084C3.8631 6.90539 3.76111 6.80341 3.63567 6.73949C3.49306 6.66683 3.30638 6.66683 2.93301 6.66683H2.39967C2.02631 6.66683 1.83962 6.66683 1.69701 6.73949C1.57157 6.80341 1.46959 6.90539 1.40567 7.03084C1.33301 7.17344 1.33301 7.36013 1.33301 7.7335V8.26683C1.33301 8.6402 1.33301 8.82688 1.40567 8.96949C1.46959 9.09493 1.57157 9.19692 1.69701 9.26083C1.83962 9.3335 2.02631 9.3335 2.39967 9.3335ZM13.0663 9.3335H13.5997C13.973 9.3335 14.1597 9.3335 14.3023 9.26083C14.4278 9.19692 14.5298 9.09493 14.5937 8.96949C14.6663 8.82688 14.6663 8.6402 14.6663 8.26683V7.7335C14.6663 7.36013 14.6663 7.17344 14.5937 7.03084C14.5298 6.90539 14.4278 6.80341 14.3023 6.73949C14.1597 6.66683 13.973 6.66683 13.5997 6.66683H13.0663C12.693 6.66683 12.5063 6.66683 12.3637 6.73949C12.2382 6.80341 12.1363 6.90539 12.0723 7.03084C11.9997 7.17344 11.9997 7.36013 11.9997 7.7335V8.26683C11.9997 8.6402 11.9997 8.82688 12.0723 8.96949C12.1363 9.09493 12.2382 9.19692 12.3637 9.26083C12.5063 9.3335 12.693 9.3335 13.0663 9.3335ZM7.73301 4.00016H8.26634C8.63971 4.00016 8.82639 4.00016 8.969 3.9275C9.09444 3.86358 9.19643 3.7616 9.26035 3.63616C9.33301 3.49355 9.33301 3.30686 9.33301 2.9335V2.40016C9.33301 2.02679 9.33301 1.84011 9.26035 1.6975C9.19643 1.57206 9.09444 1.47007 8.969 1.40616C8.82639 1.3335 8.63971 1.3335 8.26634 1.3335H7.73301C7.35964 1.3335 7.17296 1.3335 7.03035 1.40616C6.90491 1.47007 6.80292 1.57206 6.739 1.6975C6.66634 1.84011 6.66634 2.02679 6.66634 2.40016V2.9335C6.66634 3.30686 6.66634 3.49355 6.739 3.63616C6.80292 3.7616 6.90491 3.86358 7.03035 3.9275C7.17296 4.00016 7.35964 4.00016 7.73301 4.00016ZM7.73301 14.6668H8.26634C8.63971 14.6668 8.82639 14.6668 8.969 14.5942C9.09444 14.5303 9.19643 14.4283 9.26035 14.3028C9.33301 14.1602 9.33301 13.9735 9.33301 13.6002V13.0668C9.33301 12.6935 9.33301 12.5068 9.26035 12.3642C9.19643 12.2387 9.09444 12.1367 8.969 12.0728C8.82639 12.0002 8.63971 12.0002 8.26634 12.0002H7.73301C7.35964 12.0002 7.17296 12.0002 7.03035 12.0728C6.90491 12.1367 6.80292 12.2387 6.739 12.3642C6.66634 12.5068 6.66634 12.6935 6.66634 13.0668V13.6002C6.66634 13.9735 6.66634 14.1602 6.739 14.3028C6.80292 14.4283 6.90491 14.5303 7.03035 14.5942C7.17296 14.6668 7.35964 14.6668 7.73301 14.6668Z" stroke="currentColor" stroke-width="1.2" stroke-linecap="round" stroke-linejoin="round" />
          </g>
          <defs>
            <clipPath id="clip0_8497_1771">
              <rect width="16" height="16" fill="white" />
            </clipPath>
          </defs>
        </svg>

      );
    case 'stars': // stars-01 — credit usage
      return (
        <svg {...common}>
          <path d="M4.33398 8.66634L4.85696 9.71229C5.03395 10.0663 5.12245 10.2433 5.24067 10.3966C5.34558 10.5327 5.46759 10.6547 5.60369 10.7597C5.75706 10.8779 5.93405 10.9664 6.28804 11.1434L7.33398 11.6663L6.28804 12.1893C5.93405 12.3663 5.75706 12.4548 5.60369 12.573C5.46759 12.6779 5.34558 12.7999 5.24067 12.936C5.12245 13.0894 5.03395 13.2664 4.85696 13.6204L4.33398 14.6663L3.81101 13.6204C3.63402 13.2664 3.54552 13.0894 3.4273 12.936C3.32239 12.7999 3.20038 12.6779 3.06428 12.573C2.91091 12.4548 2.73391 12.3663 2.37993 12.1893L1.33398 11.6663L2.37993 11.1434C2.73391 10.9664 2.91091 10.8779 3.06428 10.7597C3.20038 10.6547 3.32239 10.5327 3.4273 10.3966C3.54552 10.2433 3.63402 10.0663 3.81101 9.71228L4.33398 8.66634Z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
          <path d="M10.0006 1.33301L10.7864 3.37595C10.9744 3.86477 11.0684 4.10918 11.2146 4.31477C11.3442 4.49698 11.5033 4.65617 11.6856 4.78573C11.8911 4.93191 12.1356 5.02592 12.6244 5.21393L14.6673 5.99967L12.6244 6.78542C12.1356 6.97343 11.8911 7.06743 11.6856 7.21362C11.5033 7.34318 11.3442 7.50237 11.2146 7.68458C11.0684 7.89017 10.9744 8.13458 10.7864 8.6234L10.0007 10.6663L9.2149 8.62339C9.02689 8.13458 8.93289 7.89017 8.78671 7.68458C8.65715 7.50237 8.49795 7.34318 8.31575 7.21362C8.11016 7.06743 7.86575 6.97343 7.37693 6.78542L5.33398 5.99967L7.37693 5.21393C7.86575 5.02592 8.11016 4.93191 8.31574 4.78573C8.49795 4.65617 8.65715 4.49698 8.78671 4.31477C8.93289 4.10918 9.02689 3.86477 9.2149 3.37595L10.0006 1.33301Z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
        </svg>
      );
    case 'info': // info-circle — server time out
      return (
        <svg {...common}>
          <path d="M7.99967 5.33317V7.99984M7.99967 10.6665H8.00634M14.6663 7.99984C14.6663 4.31794 11.6816 1.33317 7.99967 1.33317C4.31778 1.33317 1.33301 4.31794 1.33301 7.99984C1.33301 11.6817 4.31778 14.6665 7.99967 14.6665C11.6816 14.6665 14.6663 11.6817 14.6663 7.99984Z" stroke="currentColor" strokeWidth="1.4" strokeLinecap="round" strokeLinejoin="round" />
        </svg>
      );
    case 'container': // container — plugin update
      return (
        <svg {...common}>
          <path d="M13.6666 4.85221L7.99998 8.00036M7.99998 8.00036L2.33331 4.85221M7.99998 8.00036L8 14.3337M14 10.7061V5.29468C14 5.06625 14 4.95204 13.9663 4.85017C13.9366 4.76005 13.8879 4.67733 13.8236 4.60754C13.7509 4.52865 13.651 4.47318 13.4514 4.36224L8.51802 1.6215C8.32895 1.51646 8.23442 1.46395 8.1343 1.44336C8.0457 1.42513 7.95431 1.42513 7.8657 1.44336C7.76559 1.46395 7.67105 1.51646 7.48198 1.6215L2.54865 4.36225C2.34896 4.47318 2.24912 4.52865 2.17642 4.60754C2.11211 4.67733 2.06343 4.76005 2.03366 4.85017C2 4.95204 2 5.06625 2 5.29468V10.7061C2 10.9345 2 11.0487 2.03366 11.1506C2.06343 11.2407 2.11211 11.3234 2.17642 11.3932C2.24912 11.4721 2.34897 11.5276 2.54865 11.6385L7.48198 14.3793C7.67105 14.4843 7.76559 14.5368 7.8657 14.5574C7.95431 14.5756 8.0457 14.5756 8.1343 14.5574C8.23442 14.5368 8.32895 14.4843 8.51802 14.3793L13.4514 11.6385C13.651 11.5276 13.7509 11.4721 13.8236 11.3932C13.8879 11.3234 13.9366 11.2407 13.9663 11.1506C14 11.0487 14 10.9345 14 10.7061Z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
        </svg>
      );
    case 'spinner': // running indicator — dim base ring + sweeping arc (orange on "Compacting…")
      return (
        <>
          <style>{`@keyframes ewb-notif-spin{to{transform:rotate(360deg)}}.ewb-notif-arc{transform-origin:8px 8px;animation:ewb-notif-spin .9s linear infinite}`}</style>
          <svg {...common}>
            <circle cx="8" cy="8" r="6" fill="none" stroke="currentColor" strokeOpacity="0.28" strokeWidth="1.6" />
            <g className="ewb-notif-arc">
              <circle cx="8" cy="8" r="6" fill="none" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" strokeDasharray="10 28" />
            </g>
          </svg>
        </>
      );
    case 'check': // checkmark — compaction finished / completed success state
      return (
        <svg {...common}>
          <path d="M13.3337 4L6.00033 11.3333L2.66699 8" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round" />
        </svg>
      );
    case 'image': // picture — attached image file
      return (
        <svg {...common}>
          <rect x="1.83" y="1.83" width="12.33" height="12.33" rx="2.5" stroke="currentColor" strokeWidth="1.2" />
          <circle cx="5.67" cy="5.67" r="1.17" stroke="currentColor" strokeWidth="1.2" />
          <path d="M14 10L10.67 7.33C10.06 6.83 9.2 6.86 8.63 7.4L2.5 13" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
        </svg>
      );
    case 'video': // film + play — attached video file
      return (
        <svg {...common}>
          <rect x="1.83" y="3.5" width="12.33" height="9" rx="2" stroke="currentColor" strokeWidth="1.2" />
          <path d="M6.67 6.33L9.83 8L6.67 9.67V6.33Z" stroke="currentColor" strokeWidth="1.2" strokeLinejoin="round" />
        </svg>
      );
    case 'audio': // music note — attached audio file
      return (
        <svg {...common}>
          <path d="M5.67 12V4.33L12.33 3V10.67" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
          <circle cx="4.33" cy="12" r="1.33" stroke="currentColor" strokeWidth="1.2" />
          <circle cx="11" cy="10.67" r="1.33" stroke="currentColor" strokeWidth="1.2" />
        </svg>
      );
    case 'font': // "A" glyph — attached font file
      return (
        <svg {...common}>
          <path d="M4 13L8 3L12 13M5.4 9.67H10.6" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
        </svg>
      );
    case 'doc': // document with lines — attached doc/pdf
      return (
        <svg {...common}>
          <path d="M9 1.5H4.5C3.67 1.5 3 2.17 3 3V13C3 13.83 3.67 14.5 4.5 14.5H11.5C12.33 14.5 13 13.83 13 13V5.5L9 1.5Z" stroke="currentColor" strokeWidth="1.2" strokeLinejoin="round" />
          <path d="M8.83 1.5V5.5H13" stroke="currentColor" strokeWidth="1.2" strokeLinejoin="round" />
          <path d="M5.67 8.83H10.33M5.67 11.17H9" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" />
        </svg>
      );
    case 'file': // generic file — attached other file
      return (
        <svg {...common}>
          <path d="M9 1.5H4.5C3.67 1.5 3 2.17 3 3V13C3 13.83 3.67 14.5 4.5 14.5H11.5C12.33 14.5 13 13.83 13 13V5.5L9 1.5Z" stroke="currentColor" strokeWidth="1.2" strokeLinejoin="round" />
          <path d="M8.83 1.5V5.5H13" stroke="currentColor" strokeWidth="1.2" strokeLinejoin="round" />
        </svg>
      );
    case 'activity': // activity — tasks completed / Tasks row
    default:
      return (
        <svg {...common}>
          <path d="M14.6663 8H11.9997L9.99967 14L5.99967 2L3.99967 8H1.33301" stroke="currentColor" strokeWidth="1.4" strokeLinecap="round" strokeLinejoin="round" />
        </svg>
      );
  }
}

/** Figma x-close — 12×12 cross. Color the SVG directly (see Icon note). */
function XClose({ color }: { color: string }) {
  return (
    <svg width="12" height="12" viewBox="0 0 12 12" fill="none" aria-hidden style={{ flexShrink: 0, color }}>
      <path d="M9 3L3 9M3 3L9 9" stroke="currentColor" strokeWidth="1.4" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function BannerInner({ n, onDismiss }: { n: StackNotification; onDismiss: (id: string) => void }) {
  const { t } = useT();
  const v = VARIANTS[n.type ?? 'info'];
  const iconKey = n.iconKey ?? v.defaultIcon;
  /* Errors wrap instead of truncating: they are the one message the reader
     must act on, and an ellipsis hid the reason (QA ISS-1604, WooCommerce). */
  const wraps = n.type === 'error';

  const handleAction = () => {
    if (n.onAction) n.onAction();
    else if (n.actionUrl) window.open(n.actionUrl, '_blank', 'noopener');
  };

  return (
    <div
      className="flex items-center justify-between"
      style={{
        // Per-variant bg over a backdrop blur, so the chat behind shows through
        // as frosted glass. Each variant supplies its own colour (info →
        // neutral var(--surface-composer), success/error/update tinted) — do NOT hardcode a
        // single `background` here: a `background` shorthand overrides
        // `backgroundColor` and forces every banner to one colour (the bug that
        // turned the neutral info banner blue).
        backgroundColor: v.bg,
        backdropFilter: 'blur(16px)',
        WebkitBackdropFilter: 'blur(16px)',
        height: wraps ? undefined : 44,
        minHeight: 44,
        borderRadius: v.radius,
        padding: wraps ? '12px 20px' : '0 20px',
        border: v.border ? `1px solid ${v.border}` : undefined,
        boxSizing: 'border-box',
      }}
    >
      {/* Left: icon + message */}
      <div className="flex items-center min-w-0" style={{ gap: 6 }}>
        <Icon k={iconKey} color={n.iconColor ?? v.accent} />
        <p
          className={wraps ? undefined : 'truncate'}
          /* title = full text on hover (the strip truncates), and
             userSelect/cursor make the message selectable + copyable even
             when embedded in wp-admin (#copy-banner-text). Opt-out for
             banners whose message already fits — see `hideTooltip`. */
          title={n.hideTooltip ? undefined : n.message}
          style={{ fontFamily: FONT_GEIST, fontSize: 14, lineHeight: '18px', fontWeight: 500, color: v.accent, userSelect: 'text', WebkitUserSelect: 'text', cursor: 'text' }}
        >
          {n.message}
        </p>
      </div>

      {/* Right: progress readout (% or elapsed-time label) + action pill + close */}
      <div className="flex items-center shrink-0" style={{ gap: 12, paddingInlineStart: 16 }}>
        {typeof n.progress !== 'undefined' && (
          <span
            style={{
              fontFamily: FONT_MONO,
              fontSize: 13,
              fontWeight: 500,
              lineHeight: 'normal',
              // Progress % uses the banner's neutral grey accent
              // (--G1-DM #797979) during the ramp, but goes white on the
              // finished 'success' banner so the "100%" reads as done —
              // not purple and not the icon's accent colour.
              color: n.type === 'success' ? 'var(--status-success-accent)' : 'var(--G1-DM)',
              whiteSpace: 'nowrap',
            }}
          >
            {typeof n.progress === 'number' ? `${Math.round(n.progress)}%` : n.progress}
          </span>
        )}
        {n.secondaryActionLabel && (
          <button
            onClick={n.onSecondaryAction}
            data-styled
            className="ewb-notif-pill flex items-center whitespace-nowrap transition-opacity hover:opacity-80"
            style={
              {
                '--ewb-pill-bg': 'transparent',
                '--ewb-pill-fg': v.accent,
                height: 26,
                borderRadius: 6,
                padding: '0 10px',
                fontFamily: FONT_GEIST,
                fontSize: 13,
                fontWeight: 500,
                lineHeight: 'normal',
                border: `1px solid ${v.pillBg}`,
              } as React.CSSProperties
            }
          >
            {n.secondaryActionLabel}
          </button>
        )}
        {n.actionLabel && (
          <button
            onClick={handleAction}
            data-styled
            className="ewb-notif-pill flex items-center whitespace-nowrap transition-opacity hover:opacity-80"
            style={
              {
                '--ewb-pill-bg': v.pillBg,
                '--ewb-pill-fg': v.accent,
                height: 26,
                borderRadius: 6,
                padding: '0 10px',
                fontFamily: FONT_GEIST,
                fontSize: 13,
                fontWeight: 500,
                lineHeight: 'normal',
              } as React.CSSProperties
            }
          >
            {n.actionLabel}
          </button>
        )}

        {n.dismissible !== false && (
          <button
            onClick={() => onDismiss(n.id)}
            /* Hover filter is a token: brightening lifts the X toward the
               foreground in dark and washes it out in light (globals.css). */
            className="ewb-notif-close flex items-center justify-center shrink-0 transition-[filter]"
            style={{ padding: 2 }}
            aria-label={t('chat.notifications.dismiss')}
          >
            <XClose color={v.accent} />
          </button>
        )}
      </div>
    </div>
  );
}

// CC8: memoize so a banner only re-renders when its OWN notification object (or
// onDismiss) changes identity. ChatInput now keeps every banner's object stable
// across the per-tick compaction-% update except the compacting entry, so with
// this memo only that one banner repaints its backdrop-filter blur each tick
// instead of the entire stack.
const Banner = React.memo(BannerInner);

export interface TaskSubStep {
  text: string;
  status: 'completed' | 'running' | 'queued';
  /** Optional right-aligned mono duration (e.g. "2s"), like the old panel. */
  durationLabel?: string;
}
export interface TaskItem {
  text: string;
  status: 'running' | 'completed' | 'pending';
  /** Status-pill subtitle — the old panel's `activeForm`, e.g. running →
   *  "23 of 23 steps · started 3m ago", completed → "Finished in N minutes".
   *  Falls back to the plain status label when absent. */
  subtitle?: string;
  /** Running tasks can carry sub-steps that expand inline (right-panel parity). */
  subSteps?: TaskSubStep[];
}

/* Sub-step colors — same as the right-panel card (SUBSTEP_RING / text). The
   greys are tokens so light can invert them by role (globals.css); the green
   and amber hues read on both grounds as they are. */
const SUBSTEP_RING: Record<TaskSubStep['status'], string> = {
  completed: '#179336',
  running: '#A9663A',
  queued: 'var(--substep-queued)',
};
const SUBSTEP_FG: Record<TaskSubStep['status'], string> = {
  completed: 'var(--substep-done-fg)',
  running: 'var(--text-body)',
  queued: 'var(--substep-queued)',
};
export interface TasksSummary {
  active: number;
  running: number;
  onClick?: () => void;
  /** When present, clicking the row expands the list of tasks (Figma 8425:1604). */
  items?: TaskItem[];
}

/* Status-dot ring colors — match the old right-panel task card + Figma 8425:1604
   row ellipses (verified): running/in-progress = AMBER #936344, completed = GREEN
   #36864A, pending = grey var(--text-placeholder). Stroke 1.5px. (Earlier this was flipped.) */
const TASK_DOT: Record<TaskItem['status'], string> = {
  running: 'var(--fill_IBCZ5K)',
  completed: 'var(--fill_D3Q1CJ)',
  pending: 'var(--text-placeholder)',
};

/* Status labels — same wording as the right-panel task card (STATUS_SUBTITLE):
   shown on hover at the right of each row. */
const TASK_STATUS_LABEL: Record<TaskItem['status'], string> = {
  running: 'chat.task.status.inProgress',
  completed: 'chat.task.status.completed',
  pending: 'chat.task.status.pending',
};

/* Status PILL fg/bg — ported verbatim from the old right-panel card
   (InlineTaskCard STATUS_PILL_*): amber on faint amber / green on faint green /
   grey on var(--surface-hover). Shown on hover. Same tokens InlineTaskCard uses. */
const STATUS_PILL_FG: Record<TaskItem['status'], string> = {
  running: 'var(--fill_IBCZ5K)',
  completed: 'var(--fill_D3Q1CJ)',
  pending: 'var(--G1-DM)',
};
const STATUS_PILL_BG: Record<TaskItem['status'], string> = {
  running: 'rgba(147, 99, 68, 0.07)',
  completed: 'rgba(54, 134, 74, 0.07)',
  pending: 'var(--surface-hover)',
};

const FONT_MONO = 'JetBrains Mono, ui-monospace, monospace';

/* Keyframes for the running spinner arc + the running sub-step pulse — same
   as the old panel (PulseKeyframes), namespaced so they can't clash. */
function TaskKeyframes() {
  return (
    <style>{`
      @keyframes ewb-ns-spin { to { transform: rotate(360deg); } }
      .ewb-ns-arc { transform-origin: 6px 6px; animation: ewb-ns-spin 0.95s linear infinite; }
      @keyframes ewb-ns-pulse { 0% { transform: scale(1); opacity: 0.55; } 70% { transform: scale(1.6); opacity: 0; } 100% { transform: scale(1.6); opacity: 0; } }
      .ewb-ns-scroll { scrollbar-width: none; -ms-overflow-style: none; }
      .ewb-ns-scroll::-webkit-scrollbar { width: 0; height: 0; display: none; }
      .ewb-ns-thinscroll { scrollbar-width: thin; scrollbar-color: var(--border-composer) transparent; }
      .ewb-ns-thinscroll::-webkit-scrollbar { width: 6px; }
      .ewb-ns-thinscroll::-webkit-scrollbar-thumb { background: var(--border-composer); border-radius: 3px; }
      .ewb-ns-thinscroll::-webkit-scrollbar-track { background: transparent; }
    `}</style>
  );
}

/* Running spinner — dim base ring + bright sweeping arc (old TaskRow spinner),
   sized 12px to match the Figma 8425 row dot. */
function Spinner({ color }: { color: string }) {
  return (
    <svg aria-hidden width={12} height={12} viewBox="0 0 12 12" style={{ flexShrink: 0, overflow: 'visible' }}>
      <circle cx={6} cy={6} r={4.9} fill="none" stroke={color} strokeOpacity={0.28} strokeWidth={1.5} />
      <g className="ewb-ns-arc">
        <circle cx={6} cy={6} r={4.9} fill="none" stroke={color} strokeWidth={1.5} strokeLinecap="round" strokeDasharray="7.7 23" />
      </g>
    </svg>
  );
}

function CheckIcon({ color }: { color: string }) {
  return (
    <svg width="10" height="7" viewBox="0 0 10 7" fill="none" aria-hidden style={{ color }}>
      <path d="M1 3.5L3.8 6L9 1" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function PillChevron({ open }: { open: boolean }) {
  return (
    <svg width="14" height="14" viewBox="0 0 16 16" fill="none" aria-hidden style={{ transform: open ? 'rotate(180deg)' : undefined, transition: 'transform 150ms ease' }}>
      <path d="M4 6L8 10L12 6" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

/* Sub-step row (the running task's MCP tools) — a 10px ring (filled + pulsing
   when running, a check when completed), the step text (12/500), and a
   right-aligned mono duration. NO vertical connector line — matches the old
   MCP tool list (Atif's image.png). */
function SubStepRow({ step }: { step: TaskSubStep }) {
  const isRunning = step.status === 'running';
  const isCompleted = step.status === 'completed';
  return (
    <div style={{ position: 'relative', display: 'flex', alignItems: 'center', height: 30, gap: 10, paddingInlineStart: 24, paddingInlineEnd: 16 }}>
      <span aria-hidden style={{ position: 'relative', width: 10, height: 10, flexShrink: 0, display: 'inline-flex', alignItems: 'center', justifyContent: 'center', color: SUBSTEP_RING[step.status], borderRadius: '50%', zIndex: 1 }}>
        {isCompleted ? (
          <CheckIcon color={SUBSTEP_RING.completed} />
        ) : (
          <>
            <span style={{ width: 10, height: 10, borderRadius: '50%', border: `1.5px solid ${SUBSTEP_RING[step.status]}`, backgroundColor: isRunning ? SUBSTEP_RING[step.status] : 'transparent' }} />
            {isRunning && <span style={{ position: 'absolute', inset: -3, borderRadius: '50%', border: `1.5px solid ${SUBSTEP_RING[step.status]}`, opacity: 0.5, animation: 'ewb-ns-pulse 1.4s ease-out infinite' }} />}
          </>
        )}
      </span>
      <span style={{ flex: 1, minWidth: 0, fontFamily: FONT_GEIST, fontSize: 12, fontWeight: 500, color: SUBSTEP_FG[step.status], whiteSpace: 'nowrap', overflow: 'hidden', textOverflow: 'ellipsis', textAlign: 'start' }}>{step.text}</span>
      {step.durationLabel && (
        <span style={{ fontFamily: FONT_MONO, fontSize: 12, fontWeight: 500, color: isRunning ? '#A9663A' : 'var(--G1-DM)', textAlign: 'end', flexShrink: 0, minWidth: 44 }}>{step.durationLabel}</span>
      )}
    </div>
  );
}

/** The Tasks panel's expand state: the header's open/closed flag plus which
 *  rows have their sub-steps expanded. */
export interface TasksPanelState {
  open: boolean;
  setOpen: React.Dispatch<React.SetStateAction<boolean>>;
  openRows: Set<number>;
  setOpenRows: React.Dispatch<React.SetStateAction<Set<number>>>;
}

/** Owns the Tasks panel's expand state OUTSIDE the panel.
 *
 *  ChatInput unmounts TasksBlock the moment every task reads completed, and
 *  mid-run a plan can read all-complete for a beat before the agent appends
 *  more (see utils/tasksPanel). Held inside TasksBlock, that remount silently
 *  collapsed an expanded task list and every open sub-step row; held by the
 *  caller — which outlives the blink — the panel comes back exactly as the
 *  user left it.
 *
 *  `questionActive` lives here too: when a "Questions for you" pill appears the
 *  panel auto-collapses so the question takes focus in the stack (Atif's
 *  request). Keeping the effect with the state means it still lands while the
 *  panel happens to be unmounted, instead of the panel popping back open. */
export function useTasksPanelState(questionActive?: boolean): TasksPanelState {
  const [open, setOpen] = React.useState(false);
  const [openRows, setOpenRows] = React.useState<Set<number>>(new Set());
  React.useEffect(() => {
    if (questionActive) setOpen(false);
  }, [questionActive]);
  return { open, setOpen, openRows, setOpenRows };
}

/* Tasks block — collapsed it's the "Tasks · N active · N running" pill;
   when it has items, clicking expands into the task list (Figma 8425:1604):
   a var(--surface-composer) / r14 / var(--border-composer) card, each row 46px r14 var(--task-row-bg) border var(--surface-composer)
   with a 12px status-dot ring + 14/18 w400 var(--G1-DM) text. The card takes
   the composer's elevation (--composer-shadow: none in dark), so in light it
   lifts off the canvas the same way the composer under it does. */
function TasksBlock({ summary, state }: { summary: TasksSummary; state: TasksPanelState }) {
  const { t } = useT();
  const { open, setOpen, openRows, setOpenRows } = state;
  const toggleRow = (i: number) => setOpenRows((s) => { const n = new Set(s); n.has(i) ? n.delete(i) : n.add(i); return n; });
  const items = summary.items ?? [];
  const canExpand = items.length > 0;
  /* There is no SETTLED treatment any more: ChatInput unmounts this panel the
     moment every task is completed, so the only state it is ever rendered in is
     a plan with work left. That means one header look for its whole life — the
     var(--text-muted) Figma 8425 label and the green activity icon — instead of dimming
     to var(--text-placeholder) / "N completed" as the last task lands. */
  const headFg = 'var(--text-muted)';
  return (
    <div style={{ backgroundColor: 'var(--surface-composer)', borderRadius: 14, border: '1px solid var(--border-composer)', boxShadow: 'var(--composer-shadow)', boxSizing: 'border-box', overflow: 'hidden' }}>
      {canExpand && <TaskKeyframes />}
      <button
        type="button"
        data-styled
        onClick={() => { if (canExpand) setOpen((o) => !o); summary.onClick?.(); }}
        className="ewb-task-pill group flex items-center justify-between w-full"
        style={{ backgroundColor: 'var(--surface-composer)', height: 44, padding: '0 20px', border: 'none', boxSizing: 'border-box', outline: 'none', cursor: canExpand ? 'pointer' : 'default' }}
      >
        {/* left: activity + "Tasks". leaves coloured directly — the chat-root
            button{color:inherit!important} reset would otherwise override an
            inherited color. */}
        <div className="flex items-center min-w-0" style={{ gap: 6 }}>
          {/* Activity icon stays green the whole time the panel is on screen —
              the running signal, same as the old right-panel TaskActivityIcon
              (#86DA9A). It never flips to grey: the panel is gone before the
              checklist settles, and an all-pending first snapshot rendered grey
              read as "disabled" for its first beat. */}
          <Icon k="activity" color="var(--status-activity)" />
          <span style={{ fontFamily: FONT_GEIST, fontSize: 14, lineHeight: '18px', fontWeight: 500, color: headFg }}>{t('chat.task.tasks')}</span>
        </div>
        {/* right: the active/running counts, with the expand/collapse chevron
            that fades+slides in on hover (nudging the counts left). */}
        <div className="flex items-center" style={{ flexShrink: 0 }}>
          <span style={{ fontFamily: FONT_GEIST, fontSize: 12, lineHeight: '16px', fontWeight: 500, color: headFg, whiteSpace: 'nowrap' }}>
            {/* A flagged step → the full "N active · N running". Nothing flagged
                yet → just "N active"; printing "· 0 running" there read as an
                idle/disabled row rather than a plan that's about to start. */}
            {summary.running > 0
              ? t('chat.task.activeRunning', { active: summary.active, running: summary.running })
              : t('chat.task.active', { active: summary.active })}
          </span>
          {canExpand && (
            <span className="flex w-0 overflow-hidden opacity-0 transition-all duration-150 group-hover:ms-2 group-hover:w-4 group-hover:opacity-100" style={{ color: headFg, flexShrink: 0 }} aria-hidden>
              <svg width="16" height="16" viewBox="0 0 16 16" fill="none">
                <path d={open ? 'M4 10L8 6L12 10' : 'M4 6L8 10L12 6'} stroke="currentColor" strokeWidth="1.4" strokeLinecap="round" strokeLinejoin="round" />
              </svg>
            </span>
          )}
        </div>
      </button>
      {/* expanded list — grid-rows 0fr→1fr smooth height animation */}
      {canExpand && (
        <div className="grid" style={{ transition: 'grid-template-rows 240ms cubic-bezier(0.16, 1, 0.3, 1)', gridTemplateRows: open ? '1fr' : '0fr' }}>
          <div style={{ overflow: 'hidden' }}>
            {/* Fits the rows naturally; past ~4 tasks (4×46 + 3×3 gaps + 10 pad
                ≈ 204px) it caps and scrolls inside the panel. */}
            <div className="ewb-task-list ewb-ns-scroll" style={{ display: 'flex', flexDirection: 'column', gap: 3, padding: '2px 8px 8px', maxHeight: 204, overflowY: 'auto' }}>
              {items.map((it, i) => {
                // Running tool floats to the top, then queued, then completed
                // (same active-on-top order as the task list). Stable within
                // each status so each group keeps its original order.
                const subRank = (s: TaskSubStep['status']) => (s === 'running' ? 0 : s === 'queued' ? 1 : 2);
                const subs = [...(it.subSteps ?? [])].sort((a, b) => subRank(a.status) - subRank(b.status));
                const expandable = it.status === 'running' && subs.length > 0;
                const rowOpen = openRows.has(i);
                return (
                  <div
                    key={i}
                    className="group/row"
                    style={{ borderRadius: 14, backgroundColor: 'var(--task-row-bg)', border: '1px solid var(--surface-composer)', boxSizing: 'border-box' }}
                  >
                    <div
                      className="flex items-center"
                      onClick={expandable ? () => toggleRow(i) : undefined}
                      style={{ gap: 10, minHeight: 46, padding: '0 16px', cursor: expandable ? 'pointer' : 'default' }}
                    >
                      {/* Status indicator: running → animated spinner (old TaskRow),
                          completed/pending → hollow ring. 12px to match Figma 8425. */}
                      {it.status === 'running' ? (
                        <Spinner color={TASK_DOT.running} />
                      ) : (
                        <span style={{ width: 12, height: 12, borderRadius: '50%', border: `1.5px solid ${TASK_DOT[it.status]}`, boxSizing: 'border-box', flexShrink: 0 }} />
                      )}
                      {/* Running task title is brighter (var(--text-body)) so it stands
                          out from completed/pending (var(--G1-DM)) — old panel parity. */}
                      <span className="truncate" style={{ flex: 1, fontFamily: FONT_GEIST, fontSize: 14, lineHeight: '18px', fontWeight: 400, color: it.status === 'running' ? 'var(--text-body)' : 'var(--G1-DM)', minWidth: 0, textAlign: 'start' }}>{it.text}</span>
                      {/* Status pill — old right-panel design (amber/green/grey bg
                          pill + label + chevron for expandable), fades in on hover. */}
                      <div
                        /* Pill shows on hover, and stays visible while the row is
                           expanded (so the running task's "X of Y steps…" subtitle
                           is always readable) — old panel parity. */
                        className={rowOpen ? 'transition-opacity duration-200' : 'opacity-0 transition-opacity duration-200 group-hover/row:opacity-100'}
                        style={{ flexShrink: 0, display: 'inline-flex', alignItems: 'center', gap: 4, padding: '2px 8px', borderRadius: 4, backgroundColor: STATUS_PILL_BG[it.status], color: STATUS_PILL_FG[it.status], fontFamily: FONT_GEIST, fontSize: 13, lineHeight: '20px', fontWeight: 500, whiteSpace: 'nowrap' }}
                      >
                        <span>{it.subtitle || t(TASK_STATUS_LABEL[it.status])}</span>
                        {expandable && <PillChevron open={rowOpen} />}
                      </div>
                    </div>
                    {/* sub-steps (the running task's tools) — old SubStepRow design:
                        connector line + ring/check/pulse + mono duration. */}
                    {expandable && (
                      <div className="grid" style={{ transition: 'grid-template-rows 240ms cubic-bezier(0.16, 1, 0.3, 1)', gridTemplateRows: rowOpen ? '1fr' : '0fr' }}>
                        <div style={{ overflow: 'hidden' }}>
                          {/* MCP tool calls scroll inside a bounded area — 4 rows
                              visible (14 top pad + 4×30 + 3×6 gap = 152, + half-row
                              peek = 168) so the rest scroll, with a thin visible
                              scrollbar like the old panel (Atif's image copy 2/3). */}
                          <div className="ewb-ns-thinscroll" style={{ display: 'flex', flexDirection: 'column', gap: 6, padding: '14px 0 16px', maxHeight: 168, overflowY: 'auto' }}>
                            {subs.map((s, si) => (
                              <SubStepRow key={si} step={s} />
                            ))}
                          </div>
                        </div>
                      </div>
                    )}
                  </div>
                );
              })}
            </div>
          </div>
        </div>
      )}
    </div>
  );
}

export interface NotificationStackProps {
  notifications: StackNotification[];
  onDismiss: (id: string) => void;
  tasks?: TasksSummary;
  /** Expand state for the Tasks panel, hoisted out so it survives the panel
   *  being unmounted mid-run (see `useTasksPanelState`). Callers that don't
   *  care get an internally-owned one. */
  tasksState?: TasksPanelState;
  /** True while a "Questions for you" pill is showing — collapses the Tasks panel. */
  questionActive?: boolean;
}

/* Below-each skirt: a small var(--surface-canvas) (chat-bg) band tucked under EACH stacked
   item, filling the 6px gap to the next item / the composer so scrolled message
   text can't bleed through (kanban #632). Inset 14px L/R with rounded corners
   (Atif's spec). Sits at top:100% of its relative wrapper. */
function StackSkirt() {
  return <div aria-hidden className="wpc-stack-skirt" style={{ position: 'absolute', left: 14, right: 14, top: '100%', height: 6, borderRadius: 6, backgroundColor: 'var(--surface-canvas)' }} />;
}

export function NotificationStack({ notifications, onDismiss, tasks, tasksState, questionActive }: NotificationStackProps) {
  // Unconditional (hooks rules) — the fallback is only read when the caller
  // doesn't own the panel state itself.
  const ownState = useTasksPanelState(questionActive);
  const panelState = tasksState ?? ownState;
  if (notifications.length === 0 && !tasks) return null;
  return (
    <div className="flex flex-col mb-[6px]" style={{ gap: 6 }}>
      {notifications.map((n) => (
        <div key={n.id} style={{ position: 'relative' }}>
          <Banner n={n} onDismiss={onDismiss} />
          <StackSkirt />
        </div>
      ))}
      {tasks && (
        <div style={{ position: 'relative' }}>
          <TasksBlock summary={tasks} state={panelState} />
          <StackSkirt />
        </div>
      )}
    </div>
  );
}
