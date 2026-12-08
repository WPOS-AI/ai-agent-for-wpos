/**
 * Figma 5132:15046 / 5203:17244 — "activity" heartbeat icon used in
 * the Tasks-panel header. 16×16, stroke 1.4, verbatim path data from
 * the Figma export (slightly taller peaks than the older 1.3-stroke
 * version we had before). Color defaults to var(--text-body) (G3-DM); flips to
 * #86DA9A (green) while any task is in_progress.
 */
export function TaskActivityIcon({
  size = 16,
  color = 'var(--text-body)',
}: {
  size?: number;
  color?: string;
}) {
  return (
    <svg
      width={size}
      height={size}
      viewBox="0 0 16 16"
      fill="none"
      xmlns="http://www.w3.org/2000/svg"
      aria-hidden
    >
      <path
        d="M14.6667 8H12L10 14L6.00004 2L4.00004 8H1.33337"
        stroke={color}
        strokeWidth="1.4"
        strokeLinecap="round"
        strokeLinejoin="round"
      />
    </svg>
  );
}
