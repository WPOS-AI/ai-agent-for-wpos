/**
 * One line of blurb for a picker row.
 *
 * The source text is written for something other than this row: Composio
 * catalog copy opens by repeating the product name, and a skill's
 * description is trigger text written for the agent. Both run past the
 * width of a row and get cut mid-clause, which reads as broken rather than
 * long. This drops the name the row already shows, keeps the first clause,
 * and breaks on a word so it ends as a phrase.
 */
/* Implementation notes: Composio copy opens by repeating
   the product name ("Calendly is an appointment scheduling tool that
   automates meeting invitations, availability checks, and more."). In a row
   that already shows the name and ends in a button, that ran to the button
   and got cut mid-clause. Drop the name it just repeated, keep the first
   clause, and cap it so it ends as a phrase rather than a truncation.
   First-party blurbs are already short and pass through untouched. */
const MAX_DESC = 52;

export function shortDescription(name: string, description?: string): string {
  const text = (description || '').trim();
  if (!text) return '';

  const lead = new RegExp('^' + name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '\\s+(is|are)\\s+(a|an|the)\\s+', 'i');
  let out = text.replace(lead, '');

  // First clause only: the rest is invariably "and more".
  // A cut that leaves a stub ("Run the brand" from "Run the brand, moodboard,
  // …") reads as broken, so take the first clause boundary past 20 chars and
  // mark the cut with an ellipsis.
  const re = /[,.;]\s/g;
  let cut = -1;
  let m: RegExpExecArray | null;
  while ((m = re.exec(out)) !== null) {
    if (m.index >= 20 || cut < 0) cut = m.index;
    if (m.index >= 20) break;
  }
  if (cut > 0) out = out.slice(0, cut) + '…';

  if (out.length > MAX_DESC) {
    // Break on a word, never mid-word.
    const clipped = out.slice(0, MAX_DESC);
    const space = clipped.lastIndexOf(' ');
    out = (space > 20 ? clipped.slice(0, space) : clipped).trimEnd() + '…';
  }

  return out.charAt(0).toUpperCase() + out.slice(1);
}
