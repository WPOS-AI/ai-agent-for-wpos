/* Width-fit math for the desktop page preview.

   The preview lays the site out in a fixed desktop viewport (1280px) and
   shrinks that onto the panel with `transform: scale(panelW / layoutW)`.
   The injected preview CSS hides every scrollbar, so a page whose content is
   WIDER than that viewport (a fixed 1440px canvas, a min-width wrapper, a form
   card with a hard width…) could not be scrolled sideways and simply looked
   cut off at the right edge. On the person's own 1536px screen the same page
   fits, which is why it only happened "sometimes" — on the pages built wider
   than 1280.

   `fitLayoutWidth` decides the layout width to render at: the base viewport,
   widened to the page's real content width when the page overflows sideways
   and does not clip that overflow itself (a page that sets `overflow-x:
   hidden` is choosing to clip, exactly as it would in a real browser). The
   result is capped so an unbounded element can't shrink the page to nothing. */

export const MAX_PREVIEW_LAYOUT_W = 1920;

export type FitInput = {
  /** The device viewport the page is normally laid out at (e.g. 1280). */
  baseW: number;
  /** The width the iframe is laid out at right now (base or already widened). */
  currentW: number;
  /** document.documentElement.scrollWidth measured at `currentW`. */
  scrollW: number;
  /** document.documentElement.clientWidth measured at `currentW`. */
  clientW: number;
  /** True when <html> or <body> clips horizontal overflow (hidden / clip). */
  clipsX: boolean;
  maxW?: number;
};

export function fitLayoutWidth({ baseW, currentW, scrollW, clientW, clipsX, maxW = MAX_PREVIEW_LAYOUT_W }: FitInput): number {
  const current = Math.max(baseW, currentW || baseW);
  if (clipsX || !(scrollW > 0) || !(clientW > 0)) return current;
  // 1px of slack: sub-pixel layouts report scrollWidth one over clientWidth.
  if (scrollW <= clientW + 1) return current;
  const needed = Math.ceil(current + (scrollW - clientW));
  return Math.min(Math.max(current, needed), Math.max(maxW, baseW));
}

/** Does this document clip its horizontal overflow (so it never scrolls x)? */
export function documentClipsX(doc: Document): boolean {
  const win = doc.defaultView;
  if (!win) return false;
  const clips = (el: Element | null) => {
    if (!el) return false;
    const ox = win.getComputedStyle(el).overflowX;
    return ox === 'hidden' || ox === 'clip';
  };
  return clips(doc.documentElement) || clips(doc.body);
}
