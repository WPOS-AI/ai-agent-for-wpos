import * as React from 'react';
import { useT } from '../../i18n/react';

/**
 * Shared "cooking" loader — Figma 5227:17519 ("preview cooking").
 *
 * Pixel-perfect contract:
 *  - bg                  var(--surface-canvas) (B3.5-DM)
 *  - spinner             loading-02 icon, 56.27×56.27, stroke #797979 / 2.5
 *  - gap (spinner→text)  8.73 px (Figma: 322 − (257 + 56.27))
 *  - caption             Geist Medium 12 / line-height 16, #797979, centered
 *
 * Wrapper is `flex flex-col items-center justify-center` and bakes in the
 * var(--surface-canvas) bg + gap. Pass `className` / `style` to control positioning
 * (e.g. `flex-1` for in-flow use, `absolute inset-0` + `borderRadius` for
 * iframe-overlay use). Override the caption via the `caption` prop.
 *
 * Used by:
 *  - PreviewPendingPanel        (no preview source yet)
 *  - PagePreviewPanel           (iframe `isUpdating` overlay)
 *  - WidgetPreviewPanel         (iframe `isUpdating` overlay)
 */
export function CookingLoader({
  caption,
  className = '',
  style,
  ariaHidden,
}: {
  caption?: string;
  className?: string;
  style?: React.CSSProperties;
  /** Suppress the caption from screen readers. Set when many instances
   *  may render concurrently (e.g. per-thumbnail in PreviewUrlDropdown)
   *  so SR users aren't blasted with repeated "Cooking preview". */
  ariaHidden?: boolean;
}) {
  const { t } = useT();
  return (
    <div
      aria-hidden={ariaHidden}
      className={`flex flex-col items-center justify-center ${className}`.trim()}
      style={{ backgroundColor: 'var(--surface-canvas)', gap: '8.73px', ...style }}
    >
      <span
        className="inline-block"
        style={{ width: 56.27, height: 56.27 }}
        aria-hidden
      >
        {/* Figma 5227:17508 — loading-02 spokes, animated as a sequential
            sweep (Lottie "loading-gray" pattern). Each spoke fades from
            full → faded with a 1/8-cycle delay around the clock, so the
            "lit" spoke chases its tail rather than the whole shape
            rotating in place. Keep stroke #797979 / 2.5. */}
        <style>{`
          @keyframes ewb-cooking-spoke {
            0%   { opacity: 1; }
            100% { opacity: 0.15; }
          }
          .ewb-cooking-spoke {
            animation: ewb-cooking-spoke 1s linear infinite;
            transform-origin: 28.135px 28.135px;
          }
        `}</style>
        <svg
          width="56.27"
          height="56.27"
          viewBox="0 0 56.27 56.27"
          fill="none"
          xmlns="http://www.w3.org/2000/svg"
        >
          <g
            stroke="#797979"
            strokeWidth="2.5"
            strokeLinecap="round"
            strokeLinejoin="round"
          >
            {/* 12 o'clock */}
            <line className="ewb-cooking-spoke" x1="28.135" y1="4.68921" x2="28.135" y2="14.0675" style={{ animationDelay: '0s' }} />
            {/* 1:30 */}
            <line className="ewb-cooking-spoke" x1="44.7309" y1="11.7228" x2="38.0994" y2="18.3543" style={{ animationDelay: '-0.875s' }} />
            {/* 3 o'clock */}
            <line className="ewb-cooking-spoke" x1="51.5808" y1="28.135" x2="42.2024" y2="28.135" style={{ animationDelay: '-0.75s' }} />
            {/* 4:30 */}
            <line className="ewb-cooking-spoke" x1="44.7309" y1="44.7309" x2="38.0994" y2="38.0994" style={{ animationDelay: '-0.625s' }} />
            {/* 6 o'clock */}
            <line className="ewb-cooking-spoke" x1="28.135" y1="42.2024" x2="28.135" y2="51.5808" style={{ animationDelay: '-0.5s' }} />
            {/* 7:30 */}
            <line className="ewb-cooking-spoke" x1="11.5391" y1="44.7309" x2="18.1705" y2="38.0994" style={{ animationDelay: '-0.375s' }} />
            {/* 9 o'clock */}
            <line className="ewb-cooking-spoke" x1="14.0675" y1="28.135" x2="4.68921" y2="28.135" style={{ animationDelay: '-0.25s' }} />
            {/* 10:30 */}
            <line className="ewb-cooking-spoke" x1="11.5391" y1="11.7228" x2="18.1705" y2="18.3543" style={{ animationDelay: '-0.125s' }} />
          </g>
        </svg>
      </span>
      <span
        style={{
          fontFamily: 'Geist, Inter Tight, ui-sans-serif, system-ui',
          fontWeight: 500,
          fontSize: 12,
          lineHeight: '16px',
          color: '#797979',
          textAlign: 'center',
        }}
      >
        {caption ?? t('preview.cooking')}
      </span>
    </div>
  );
}
