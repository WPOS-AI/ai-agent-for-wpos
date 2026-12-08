/**
 * Figma: menu-03 icon (20x20).
 * Three horizontal lines — top two full width, bottom shorter.
 * Stroke: 1.6px, round caps. Color: #999 (hardcoded to bypass WP admin !important override).
 */
export function MenuIcon({ color = '#999999' }: { color?: string }) {
  return (
    <svg width="20" height="20" viewBox="0 0 20 20" fill="none">
      <path
        d="M2.5 10H17.5M2.5 5H17.5M2.5 15H12.5"
        stroke={color}
        strokeWidth="1.6"
        strokeLinecap="round"
        strokeLinejoin="round"
      />
    </svg>
  );
}
