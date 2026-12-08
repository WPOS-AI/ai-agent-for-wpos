import * as React from 'react';

/**
 * WPOS avatar — the cursor chip (var(--surface-canvas) fill / var(--surface-hover) border,
 * var(--text-body) glyph; Figma). Rendered next to the "working…" status
 * (WaitingMessage), the tool-status row, AND alongside every assistant
 * response (issue #143) so the brand mark stays attached to the whole answer
 * — every task step — not just the initial thinking phase. Single source of
 * truth so the icon is identical as "working…" hands off to the rendered
 * response (no visual jump).
 *
 * Renders at 30px by default (issue #433 — the prior 34px sat a touch large
 * next to the 15px/26px message text). The artwork keeps its 34-unit viewBox
 * so it just scales down proportionally. All call sites share this default, so
 * the left gutter (avatar + 12px gap → 42px text column) stays consistent
 * across the response avatar, the Thinking indicator, and the tool-status row.
 */
export function WposAvatar({
  className,
  style,
  size = 30,
  /** False renders just the glyph — no chip backdrop/border square. Default
   *  true preserves every existing call site (message avatar, Thinking
   *  indicator, tool-status row); SiteScanningScreen opts out since it
   *  already sits on the bare chat background with no other boxed chrome. */
  chip = true,
}: {
  className?: string;
  style?: React.CSSProperties;
  size?: number;
  chip?: boolean;
}) {
  return (
    <svg
      width={size}
      height={size}
      viewBox="0 0 34 34"
      fill="none"
      xmlns="http://www.w3.org/2000/svg"
      className={className}
      style={style}
      aria-hidden
    >
      {chip && <rect x="0.5" y="0.5" width="33" height="33" rx="10.5" fill="var(--surface-canvas)" stroke="var(--surface-hover)" />}
      <path d="M24.3468 18.1443C24.7874 17.9071 25.0077 17.7885 25.0634 17.6458C25.1117 17.5219 25.0981 17.3825 25.0266 17.2703C24.9443 17.1411 24.7052 17.0675 24.227 16.9202L14.8704 14.038C14.4798 13.9177 14.2845 13.8575 14.1525 13.9059C14.0376 13.9481 13.9471 14.0386 13.9049 14.1535C13.8565 14.2854 13.9167 14.4807 14.037 14.8714L16.9192 24.228C17.0665 24.7062 17.1401 24.9453 17.2693 25.0276C17.3814 25.0991 17.5209 25.1127 17.6448 25.0644C17.7875 25.0087 17.9061 24.7884 18.1433 24.3479L20.2197 20.4916C20.255 20.4262 20.2726 20.3934 20.2953 20.3648C20.3154 20.3393 20.3384 20.3163 20.3638 20.2962C20.3925 20.2736 20.4252 20.256 20.4907 20.2207L24.3468 18.1443Z" fill="var(--text-body)" />
      <path d="M14.4993 9.91699V8.66699M11.2166 11.2175L10.3327 10.3337M11.2166 17.8337L10.3327 18.7175M17.8327 11.2175L18.7166 10.3337M9.91602 14.5003H8.66602M20.2197 20.4916L18.1433 24.3479C17.9061 24.7884 17.7875 25.0087 17.6448 25.0644C17.5209 25.1127 17.3814 25.0991 17.2693 25.0276C17.1401 24.9453 17.0665 24.7062 16.9192 24.228L14.037 14.8714C13.9167 14.4807 13.8565 14.2854 13.9049 14.1535C13.9471 14.0386 14.0376 13.9481 14.1525 13.9059C14.2845 13.8575 14.4798 13.9177 14.8704 14.038L24.227 16.9202C24.7052 17.0675 24.9443 17.1411 25.0266 17.2703C25.0981 17.3825 25.1117 17.5219 25.0634 17.6458C25.0077 17.7885 24.7874 17.9071 24.3468 18.1443L20.4907 20.2207C20.4252 20.256 20.3925 20.2736 20.3638 20.2962C20.3384 20.3163 20.3154 20.3393 20.2953 20.3648C20.2726 20.3934 20.255 20.4262 20.2197 20.4916Z" stroke="var(--text-body)" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}
