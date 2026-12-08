import * as React from 'react';
import { useT } from '../../i18n/react';

/**
 * Pull-up handle for the bottom-docked Tasks panel. Draws the panel's top
 * divider as a single FULL-WIDTH line that bumps up into a broad centered
 * notch (matching image.png), with a chevron that points up when collapsed
 * ("click to expand") and rotates 180° to point down when expanded ("click
 * to collapse"). Clicking the hump toggles the panel, which grows/shrinks
 * upward via the region's `min-height`.
 *
 * WHY ONE PATH DRAWS THE WHOLE LINE (left flat + hump + right flat):
 * The divider used to be drawn by TWO renderers — a CSS `borderTop` on the
 * region for the straight part, plus this SVG (only ~25% wide) for the hump.
 * A CSS 1px border and a 1px SVG stroke sit at different sub-pixel Y positions
 * (border-box edge vs. stroke centre) and, critically, ROUND INDEPENDENTLY at
 * fractional browser-zoom / devicePixelRatio — so the two halves landed on
 * different device rows and the line looked uneven / stepped on either side of
 * the notch. Drawing the entire line as one path means there is only ONE
 * baseline: the left and right flats are guaranteed to share the exact same Y
 * and connect smoothly into the symmetric shoulders at every size and zoom.
 * The region itself therefore draws NO `borderTop`.
 *
 * The SVG stretches to the full panel width via `preserveAspectRatio="none"`;
 * `vectorEffect="non-scaling-stroke"` keeps the 1px line crisp and the hump
 * HEIGHT fixed regardless of width. The hump is defined in proportional
 * viewBox units so it stays a constant ~20% of the panel at every size. A
 * separate centered button holds the click target + chevron so only the hump
 * toggles.
 *
 * Mounted inside the Tasks region, which is `position: relative`.
 */

// Path coordinate space (viewBox units — stretched to the FULL rendered width,
// NOT pixels). VB is the whole panel width; the hump is centred within it.
const VB = 1000;
const PEAK = 3.5; // hump top y (raised edge)
const BASE = 21;  // baseline y = the panel's flat top edge

// Hump geometry, centred in VB. Total hump ≈ 20.5% of the panel width
// (shoulder 40 + plateau 125 + shoulder 40 = 205 of 1000), matching the notch
// size the prior 25%-wide SVG produced. Shoulders use a symmetric S-curve
// (controls at the shoulder midpoint x) so left and right mirror exactly.
const L_FLAT = 397.5; // left flat end → left shoulder start
const L_PEAK = 437.5; // left shoulder end → plateau start
const R_PEAK = 562.5; // plateau end → right shoulder start
const R_FLAT = 602.5; // right shoulder end → right flat start
const L_MID = (L_FLAT + L_PEAK) / 2; // 417.5
const R_MID = (R_FLAT + R_PEAK) / 2; // 582.5

const LINE =
  `M0 ${BASE} L${L_FLAT} ${BASE} ` +
  `C${L_MID} ${BASE} ${L_MID} ${PEAK} ${L_PEAK} ${PEAK} ` +
  `L${R_PEAK} ${PEAK} ` +
  `C${R_MID} ${PEAK} ${R_MID} ${BASE} ${R_FLAT} ${BASE} ` +
  `L${VB} ${BASE}`;
// Closed along the baseline so the raised hump interior fills with the panel
// bg (so the hump reads as the Tasks panel poking up, not a hollow outline).
const FILL = `${LINE} Z`;

const BTN_WIDTH = 200; // px — centered click target over the hump
// Place the 1px line's centre 0.5px below the region's top edge, so it reads
// exactly where the old top border sat. baseline(device) = top + BASE.
const TOP = -BASE + 0.5; // -20.5

export function TasksNotchHandle({
  collapsed,
  onToggle,
}: {
  collapsed: boolean;
  onToggle: () => void;
}) {
  const { t } = useT();
  return (
    <>
      {/* The full-width notch line (non-interactive). One path = one baseline,
          so both sides always sit on the exact same Y. */}
      <svg
        aria-hidden
        viewBox={`0 0 ${VB} ${BASE + 2}`}
        preserveAspectRatio="none"
        fill="none"
        style={{
          position: 'absolute',
          top: TOP,
          left: 0,
          width: '100%',
          height: BASE + 2,
          zIndex: 2,
          pointerEvents: 'none',
        }}
      >
        <defs>
          <linearGradient id="ewb-tasks-notch-line" x1="0" y1="0" x2={VB} y2="0" gradientUnits="userSpaceOnUse">
            <stop offset="0" stopColor="var(--border-composer)" />
            <stop offset="0.5" stopColor="var(--border-composer)" />
            <stop offset="1" stopColor="var(--border-composer)" />
          </linearGradient>
        </defs>
        <path d={FILL} fill="var(--surface-canvas)" />
        {/* non-scaling-stroke keeps the line 1px crisp under the horizontal
            stretch; uniform var(--border-composer) so the notch matches the right-panel border
            seam (no brighter hump glow). */}
        <path d={LINE} stroke="url(#ewb-tasks-notch-line)" strokeWidth="1" vectorEffect="non-scaling-stroke" />
      </svg>

      {/* Centered click target over the hump + chevron. */}
      <button
        type="button"
        data-styled
        aria-label={collapsed ? t('panels.tasks.expand') : t('panels.tasks.collapse')}
        aria-expanded={!collapsed}
        onClick={onToggle}
        style={{
          position: 'absolute',
          top: TOP,
          left: '50%',
          transform: 'translateX(-50%)',
          width: BTN_WIDTH,
          height: BASE + 2,
          padding: 0,
          border: 'none',
          background: 'transparent',
          cursor: 'pointer',
          zIndex: 3,
          lineHeight: 0,
        }}
      >
        <span
          aria-hidden
          style={{
            position: 'absolute',
            left: '50%',
            // Sit lower in the hump so there's a clear gap below the notch line.
            top: 18,
            transform: `translate(-50%, -50%) rotate(${collapsed ? 0 : 180}deg)`,
            transition: 'transform 240ms cubic-bezier(0.4, 0, 0.2, 1)',
            display: 'inline-flex',
            color: 'var(--text-muted)',
          }}
        >
          <svg width="12" height="8" viewBox="0 0 12 8" fill="none">
            <path d="M1.5 6L6 1.5L10.5 6" stroke="currentColor" strokeWidth="1.4" strokeLinecap="round" strokeLinejoin="round" />
          </svg>
        </span>
      </button>
    </>
  );
}
