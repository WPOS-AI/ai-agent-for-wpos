/**
 * Figma: git-branch-01 (Tasks header icon, node 161:511) — 16x16.
 * Source: src/assets/figma/task-git-branch.svg.
 * Stroke 1.1px, round caps. Color defaults to var(--text-body) (Figma stroke).
 */
export function TaskGitBranchIcon({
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
        d="M3 3V8.66667C3 9.60009 3 10.0668 3.18166 10.4233C3.34144 10.7369 3.59641 10.9919 3.91002 11.1517C4.26654 11.3333 4.73325 11.3333 5.66667 11.3333H9.66667M9.66667 11.3333C9.66667 12.2538 10.4129 13 11.3333 13C12.2538 13 13 12.2538 13 11.3333C13 10.4129 12.2538 9.66667 11.3333 9.66667C10.4129 9.66667 9.66667 10.4129 9.66667 11.3333ZM3 5.77778L9.66667 5.77778M9.66667 5.77778C9.66667 6.69825 10.4129 7.44444 11.3333 7.44444C12.2538 7.44444 13 6.69825 13 5.77778C13 4.8573 12.2538 4.11111 11.3333 4.11111C10.4129 4.11111 9.66667 4.8573 9.66667 5.77778Z"
        stroke={color}
        strokeWidth="1.1"
        strokeLinecap="round"
        strokeLinejoin="round"
      />
    </svg>
  );
}
