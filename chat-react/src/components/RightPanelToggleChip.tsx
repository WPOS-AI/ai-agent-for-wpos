import * as React from 'react';
import { isRtl } from '../utils/direction';
import { useLayout } from '../context/LayoutContext';
import { useChat } from '../context/ChatContext';
import { CreditsIndicator } from './CreditsIndicator';
import { useT } from '../i18n/react';
import { useTheme } from '../hooks/useTheme';

/* panel-right glyph (verbatim SVG, stroke→currentColor so it keeps the
   existing #797979 toggle color instead of black).
   The right-panel collapse/expand toggle glyph. */
export function FlexAlignLeftIcon({ size = 16 }: { size?: number }) {
  return (
    <svg width={size} height={size} viewBox="0 0 24 24" fill="none" aria-hidden>
      <path
        d="M17.5 17.5L17.5 6.5M7.8 3H16.2C17.8802 3 18.7202 3 19.362 3.32698C19.9265 3.6146 20.3854 4.07354 20.673 4.63803C21 5.27976 21 6.11984 21 7.8V16.2C21 17.8802 21 18.7202 20.673 19.362C20.3854 19.9265 19.9265 20.3854 19.362 20.673C18.7202 21 17.8802 21 16.2 21H7.8C6.11984 21 5.27976 21 4.63803 20.673C4.07354 20.3854 3.6146 19.9265 3.32698 19.362C3 18.7202 3 17.8802 3 16.2V7.8C3 6.11984 3 5.27976 3.32698 4.63803C3.6146 4.07354 4.07354 3.6146 4.63803 3.32698C5.27976 3 6.11984 3 7.8 3Z"
        stroke="currentColor"
        strokeWidth="2"
        strokeLinecap="round"
        strokeLinejoin="round"
      />
    </svg>
  );
}

/**
 * The quick light / dark flip, beside the panel toggle (the same 32px chip). The three-way choice with System stays in Settings; this
 * is "make it the other one, now". It goes through the same preference as Settings (useTheme), so the pick is saved on the account and
 * Workspace and Creators follow it, exactly as a theme picked in Workspace reaches this page.
 */
export function ThemeToggleButton() {
  const { t } = useT();
  const { theme, setPreference } = useTheme();
  const next = theme === 'dark' ? 'light' : 'dark';
  const label = next === 'light' ? t('shell.themeToggle.toLight') : t('shell.themeToggle.toDark');
  return (
    <button
      type="button"
      data-styled
      className="ewb-panel-toggle ewb-theme-toggle"
      data-testid="theme-toggle"
      onClick={() => setPreference(next)}
      aria-label={label}
      title={label}
      style={{ width: 32, height: 32, display: 'inline-flex', alignItems: 'center', justifyContent: 'center', border: 'none', borderRadius: 8, cursor: 'pointer', padding: 0, flexShrink: 0 }}
    >
      {theme === 'dark' ? (
        /* it is dark: the sun offers light */
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden>
          <circle cx="12" cy="12" r="4" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" />
          <path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M4.93 19.07l1.41-1.41M17.66 6.34l1.41-1.41" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" />
        </svg>
      ) : (
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden>
          <path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" />
        </svg>
      )}
    </button>
  );
}

/**
 * Right-panel collapse / expand toggle button — Figma "Chat > opening"
 * node 6686:3716 (32×32 B5-DM var(--surface-composer) chip, 8px radius) with the
 * flex-align-left glyph. Sits next to the credits readout in the
 * right-panel tabs bar; also used standalone in the chat area to
 * re-expand the panel once it's collapsed.
 */
export function PanelToggleButton({ onToggle, expanded }: { onToggle?: () => void; expanded?: boolean } = {}) {
  const { t } = useT();
  const { rightPanelCollapsed, toggleRightPanelCollapsed } = useLayout();
  // The collapse/expand toggle is ALWAYS visible — even before credits hydrate
  // (license activating, or the WS `credits_info` event not yet arrived) — so
  // the user can always hide/show the panel. The credits readout, which only
  // exists post-activation, is gated separately in RightPanelToggleChip below.
  // With an explicit onToggle (the persistent chat-area chip), the caller owns
  // the open/closed truth via `expanded` — the rightPanelCollapsed flag alone
  // can't tell open from closed on the welcome screen (it's false there even
  // though the panel isn't visible).
  const handleClick = onToggle ?? toggleRightPanelCollapsed;
  const isShowAction = onToggle ? !expanded : rightPanelCollapsed;

  /* Hover tooltip, styled like the left sidebar's ("Open sidebar" /
     "Close sidebar"): says what a click does. Fixed-positioned below
     the button and right-aligned to it, since the button sits on the
     screen's right edge. Hidden on press so the click that toggles the panel
     never leaves the old label up. Replaces the slow native `title`. */
  const [tip, setTip] = React.useState<{ top: number; left?: number; right?: number } | null>(null);
  const showTip = (e: React.MouseEvent<HTMLButtonElement>) => {
    const r = e.currentTarget.getBoundingClientRect();
    setTip(isRtl(e.currentTarget)
      ? { top: r.bottom + 8, left: r.left }
      : { top: r.bottom + 8, right: window.innerWidth - r.right });
  };
  const hideTip = () => setTip(null);

  return (
    <>
    <button
      type="button"
      data-styled
      className="ewb-panel-toggle"
      onClick={handleClick}
      onMouseEnter={showTip}
      onMouseLeave={hideTip}
      onMouseDown={hideTip}
      aria-label={isShowAction ? t('shell.panelToggle.showRightPanel') : t('shell.panelToggle.hideRightPanel')}
      aria-pressed={!isShowAction}
      style={{
        width: 32,
        height: 32,
        display: 'inline-flex',
        alignItems: 'center',
        justifyContent: 'center',
        /* bg + color live in globals.css (.ewb-panel-toggle) with !important
           so WP admin's `button { background: transparent !important }`
           reset can't strip the var(--surface-composer) chip / #797979 glyph. */
        border: 'none',
        borderRadius: 8,
        cursor: 'pointer',
        padding: 0,
        flexShrink: 0,
      }}
    >
      <FlexAlignLeftIcon size={16} />
    </button>
    {tip && (
      <div
        role="tooltip"
        className="fixed px-[10px] py-[6px] rounded-[6px] whitespace-nowrap pointer-events-none z-[99999]"
        style={{
          top: tip.top, left: tip.left, right: tip.right,
          background: 'var(--bg-panel)', border: 'none',
          fontFamily: 'var(--font-geist)', fontSize: 12, color: 'var(--text-body)', lineHeight: 'normal',
        }}
      >
        {isShowAction ? t('shell.panelToggle.openPanel') : t('shell.panelToggle.closePanel')}
      </div>
    )}
    </>
  );
}

/**
 * Full credits chip — Figma "Chat > opening" (node 6686:3711): credits
 * readout (stars + count) + 12px gap + the panel toggle button. Shown in
 * the chat area ONLY while the right panel is collapsed, since the in-panel
 * credits+toggle disappear with the panel. While expanded, the same pairing
 * lives in the right-panel tabs bar instead (no duplicate).
 */
export function RightPanelToggleChip({ onToggle, expanded }: { onToggle?: () => void; expanded?: boolean } = {}) {
  const { credits } = useChat();
  // The collapse/expand toggle is ALWAYS shown. The credits readout only
  // appears once the license is activated (credits hydrate via the WS
  // `credits_info` event) — before that we render the toggle on its own.
  return (
    <div style={{ display: 'inline-flex', alignItems: 'center', gap: 12 }}>
      {credits && <CreditsIndicator />}
      <ThemeToggleButton />
      <PanelToggleButton onToggle={onToggle} expanded={expanded} />
    </div>
  );
}
