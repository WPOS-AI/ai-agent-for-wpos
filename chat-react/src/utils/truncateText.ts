/**
 * Truncate text to a maximum length without splitting a word in half.
 *
 * Returns the text unchanged when it is within `maxLength`. Otherwise it
 * cuts at `maxLength`, backs up to the previous word boundary if the cut
 * would land mid-word, and appends `ellipsis`.
 *
 *   truncateText('This is a very long description that goes on', 20)
 *   // → 'This is a very long…'
 */
export function truncateText(text: string, maxLength = 100, ellipsis = '…'): string {
  if (text.length <= maxLength) return text;

  let end = maxLength;
  // If the character at the cut point isn't whitespace we're slicing through
  // a word — back up to the last space so the ellipsis never lands mid-word.
  if (!/\s/.test(text[maxLength])) {
    const lastSpace = text.lastIndexOf(' ', maxLength);
    if (lastSpace > 0) end = lastSpace;
  }

  return text.slice(0, end).trimEnd() + ellipsis;
}

/**
 * Truncate text to a maximum number of words.
 *
 * Returns the text unchanged when it has `maxWords` or fewer words.
 * Otherwise it keeps the first `maxWords` words and appends `ellipsis`.
 * Any trailing punctuation left dangling on the last kept word (e.g. a
 * comma) is stripped so the ellipsis reads cleanly.
 *
 *   truncateWords('Jotform is an online form builder that allows users to create', 8)
 *   // → 'Jotform is an online form builder that allows…'
 */
export function truncateWords(text: string, maxWords = 8, ellipsis = '…'): string {
  const words = text.trim().split(/\s+/);
  if (words.length <= maxWords) return text;

  return words.slice(0, maxWords).join(' ').replace(/[.,;:]+$/, '') + ellipsis;
}
