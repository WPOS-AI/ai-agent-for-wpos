import * as React from 'react';
import {
  IconMonitor,
  IconMobile,
  IconTablet,
  ViewportButton,
  type PreviewViewport,
} from './PreviewPanelHeader';
import { useT } from '../../i18n/react';

/**
 * Wraps a preview panel so the maximize button promotes it to a fullscreen
 * popup. Geometry follows Figma node 5086:6622 (Chat > Preview tab > Full
 * preview), 1920×1106:
 *  - Frame fill (B4-DM): var(--bg-elevated) backdrop covering the full viewport.
 *  - Header card (5087:6891 — Rectangle 346913169): inset 12px from top /
 *    left / right, 38px tall, bg var(--surface-composer) (B5-DM), 1px stroke var(--surface-hover)
 *    (B7-DM), borderRadius 6px 6px 0 0 (top corners only).
 *  - "Preview" label (5086:6692): Geist Medium 13/16, color #797979 (G1-DM).
 *  - x-close icon (5087:6901): 16×16, 12px from header card's right edge.
 *
 * Implementation note — the iframe MUST stay in the same DOM position
 * across the maximize toggle. Browsers reload an iframe whenever its
 * parent element changes, so portalling children (or moving them between
 * containers) makes the preview flash blank for ~1s every open/close.
 *
 * Strategy:
 *  1. Wrapper always renders children inside the same stable inner div —
 *     `<div ref=stableHost>{children}</div>`. The DOM parent of the iframe
 *     never changes.
 *  2. When `maximized`, that inner div is restyled with `position:fixed`
 *     to lift itself out of flex flow into the popup body region. Iframe
 *     does not re-mount.
 *  3. Backdrop and header card are rendered as siblings (not parents) of
 *     the inner div, so introducing them does not move the iframe.
 *  4. To beat the WP admin bar (z:99999), we temporarily raise
 *     #wpos-chat-root's z-index to 100000 while maximized.
 */
interface Props {
  maximized: boolean;
  onClose: () => void;
  children: React.ReactNode;
  /* Viewport toggle — rendered in the maximize header so the user can
     switch desktop/mobile/tablet without leaving the popup. Optional:
     when omitted, the header only shows the title + close button. */
  viewport?: PreviewViewport;
  onViewportChange?: (vp: PreviewViewport) => void;
}

const BACKDROP_BG = 'var(--bg-elevated)';
const HEADER_BG = 'var(--surface-composer)';
const HEADER_BORDER = 'var(--surface-hover)';
const PANEL_BG = 'var(--surface-canvas)';
const TITLE_COLOR = 'var(--G1-DM)';
const CLOSE_ICON_DIM = 'var(--G1-DM)';
const CLOSE_ICON_HOVER_BG = 'var(--surface-hover)';
const HEADER_HEIGHT = 38;
const GUTTER = 12;

function IconClose() {
  return (
    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden>
      <path
        d="M12 4L4 12M4 4L12 12"
        stroke="currentColor"
        strokeWidth="1.5"
        strokeLinecap="round"
        strokeLinejoin="round"
      />
    </svg>
  );
}

export function PreviewMaximizeWrapper({
  maximized,
  onClose,
  children,
  viewport,
  onViewportChange,
}: Props) {
  const { t } = useT();
  // Esc-to-close
  React.useEffect(() => {
    if (!maximized) return;
    const handle = (e: KeyboardEvent) => {
      if (e.key === 'Escape') onClose();
    };
    window.addEventListener('keydown', handle);
    return () => window.removeEventListener('keydown', handle);
  }, [maximized, onClose]);

  /* Raise the chat plugin's mount root above the WP admin bar (z:99999)
     while maximized — chat-root is `position:fixed; z-index:auto`, which
     creates a stacking context that otherwise loses to the admin bar.
     With chat-root at z:100000, our internal popup layers (z:100001+)
     all visually beat the admin bar without portalling the iframe out. */
  React.useEffect(() => {
    if (!maximized) return;
    const root =
      document.getElementById('wpos-chat-root') ??
      document.getElementById('wpchat-next-root');
    if (!root) return;
    const prevZ = root.style.zIndex;
    root.style.zIndex = '100000';
    return () => {
      root.style.zIndex = prevZ;
    };
  }, [maximized]);

  /* Stable host — children render here in BOTH states. The element is the
     same React node across the toggle, so the iframe inside `children`
     keeps its DOM identity (no reload). Style toggles between "normal flex
     panel" and "fixed-position popup body".

     Maximized: 12px gutter on ALL four sides (top/left/right/bottom) so the
     popup body is a centered card with the same backdrop bleed everywhere.
     Bottom corners are rounded (6px) to mirror the header card's top
     corners — together they form one unified rounded card with a
     continuous 1px stroke around the perimeter. */
  const hostStyle: React.CSSProperties = maximized
    ? {
        position: 'fixed',
        top: GUTTER + HEADER_HEIGHT,
        left: GUTTER,
        right: GUTTER,
        bottom: GUTTER,
        zIndex: 100002,
        /* Popup body — Figma 5086:6685 "Rectangle 346913082" fills the
           full popup card with B5-DM (var(--surface-composer)). When maximized + a
           device-frame variant (iPhone/iPad), the SVG bezel sits on top
           of this bg, so the gap around the device matches the header
           card colour for one continuous popup surface. */
        backgroundColor: 'var(--surface-composer)',
        display: 'flex',
        flexDirection: 'column',
        overflow: 'hidden',
        borderRadius: '0 0 6px 6px',
        border: `2px solid ${HEADER_BORDER}`,
        borderTop: 'none',
      }
    : { backgroundColor: PANEL_BG };

  const hostClass = maximized ? '' : 'flex flex-col h-full';

  /* Keys are CRITICAL — without them, React reconciles by index. Toggling
     `maximized` changes which siblings exist (1 vs 3), and React would
     re-purpose the host div as the backdrop, unmounting the iframe and
     causing a reload. With explicit keys, each element keeps its identity. */
  return (
    <>
      {/* Backdrop — sibling overlay, only when maximized. */}
      {maximized && (
        <div
          key="backdrop"
          style={{
            position: 'fixed',
            inset: 0,
            zIndex: 100001,
            backgroundColor: BACKDROP_BG,
          }}
        />
      )}

      {/* Header card (Figma 5087:6891) — sibling overlay, only when maximized.
          z-index above the host so it visually sits "on top" if the iframe
          ever shifts; in practice the host starts below the header so they
          don't overlap. */}
      {maximized && (
        <div
          key="header"
          style={{
            position: 'fixed',
            top: GUTTER,
            left: GUTTER,
            right: GUTTER,
            height: HEADER_HEIGHT,
            zIndex: 100003,
            backgroundColor: HEADER_BG,
            border: `1px solid ${HEADER_BORDER}`,
            borderRadius: '6px 6px 0 0',
            display: 'flex',
            alignItems: 'center',
            paddingInlineStart: 12,
            paddingInlineEnd: 12,
          }}
        >
          <span
            style={{
              fontFamily: 'Geist, Inter Tight, ui-sans-serif, system-ui',
              fontWeight: 500,
              fontSize: 13,
              lineHeight: '16px',
              color: TITLE_COLOR,
              userSelect: 'none',
            }}
          >
            {t('preview.title')}
          </span>
          <div style={{ flex: 1 }} />
          {/* Viewport toggle — desktop / mobile / tablet. Identical to the
              cluster in PreviewPanelHeader so the in-panel and maximized
              experiences feel like the same control surface. */}
          {viewport && onViewportChange && (
            <div
              style={{
                display: 'inline-flex',
                alignItems: 'center',
                gap: 2,
                marginInlineEnd: 8,
              }}
            >
              <ViewportButton
                active={viewport === 'desktop'}
                onClick={() => onViewportChange('desktop')}
                title={t('preview.viewport.desktop')}
                ariaLabel={t('preview.viewport.desktopAria')}
              >
                <IconMonitor />
              </ViewportButton>
              <ViewportButton
                active={viewport === 'mobile'}
                onClick={() => onViewportChange('mobile')}
                title={t('preview.viewport.mobile')}
                ariaLabel={t('preview.viewport.mobileAria')}
              >
                <IconMobile />
              </ViewportButton>
              <ViewportButton
                active={viewport === 'tablet'}
                onClick={() => onViewportChange('tablet')}
                title={t('preview.viewport.tablet')}
                ariaLabel={t('preview.viewport.tabletAria')}
              >
                <IconTablet />
              </ViewportButton>
            </div>
          )}
          <button
            type="button"
            onClick={onClose}
            title={t('preview.maximize.close')}
            aria-label={t('preview.maximize.closeAria')}
            data-styled
            className="preview-maximize-close"
            style={{
              width: 24,
              height: 24,
              display: 'inline-flex',
              alignItems: 'center',
              justifyContent: 'center',
              border: 'none',
              background: 'transparent',
              color: CLOSE_ICON_DIM,
              borderRadius: 4,
              cursor: 'pointer',
              padding: 0,
              marginInlineEnd: -4,
              transition: 'background-color 120ms, color 120ms',
            }}
            onMouseEnter={(e) => {
              e.currentTarget.style.backgroundColor = CLOSE_ICON_HOVER_BG;
              e.currentTarget.style.color = 'var(--text-body)';
            }}
            onMouseLeave={(e) => {
              e.currentTarget.style.backgroundColor = 'transparent';
              e.currentTarget.style.color = CLOSE_ICON_DIM;
            }}
          >
            <IconClose />
          </button>
        </div>
      )}

      {/* Stable host — children (incl. the iframe) NEVER change DOM parent. */}
      <div key="host" className={hostClass} style={hostStyle}>
        {children}
      </div>
    </>
  );
}
