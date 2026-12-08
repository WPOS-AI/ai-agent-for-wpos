/**
 * Which tab becomes active when the active one is closed: the one to its
 * right, or, when it was the last, the one to its left. Chrome's rule, and
 * the one people already expect from a row of tabs.
 *
 * The right panel used to fall back to the FIRST tab whatever was closed, so
 * closing the fourth of four threw the user back to the start of the bar
 * instead of onto the third, the tab right beside the one they closed.
 *
 * Inert pills (a panel the agency has withheld from this handover) are
 * skipped: they cannot be clicked, so they should not be landed on either.
 */
export function tabNeighbour(
  tabs: ReadonlyArray<{ id: string; disabled?: boolean }>,
  closedId: string,
): string | undefined {
  const i = tabs.findIndex((t) => t.id === closedId);
  if (i === -1) return undefined;
  for (let j = i + 1; j < tabs.length; j++) if (!tabs[j].disabled) return tabs[j].id;
  for (let j = i - 1; j >= 0; j--) if (!tabs[j].disabled) return tabs[j].id;
  return undefined;
}
