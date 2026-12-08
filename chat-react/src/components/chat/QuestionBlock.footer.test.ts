import { describe, expect, it } from 'vitest';
import source from './QuestionBlock.tsx?raw';

/* The Questions-for-you footer must not run past a narrow panel. Its card clips overflow, so a button that did not
   fit was cut ("Su") and the clipped part could not be clicked. The fix is structural, so it is checked in the source:
   both footers (the inline card and the overlay) wrap, and the labels and buttons never break or shrink. */
describe('Questions footer in a narrow panel', () => {
  const footers = source.split('\n').filter((l) => /justify-between/.test(l)).length;

  it('wraps in both footers so the buttons drop to their own row', () => {
    expect((source.match(/flexWrap: 'wrap'/g) ?? []).length).toBeGreaterThanOrEqual(2);
    expect(footers).toBeGreaterThanOrEqual(2);
  });

  it('keeps every button label and the pager text on one line', () => {
    // pager text x2, Auto answer x2, Submit/Next x2
    expect((source.match(/whiteSpace: 'nowrap'/g) ?? []).length).toBeGreaterThanOrEqual(6);
  });

  it('keeps the button group at its natural width and to the right when it wraps', () => {
    expect((source.match(/flexShrink: 0, marginInlineStart: 'auto'/g) ?? []).length).toBe(2);
  });
});
