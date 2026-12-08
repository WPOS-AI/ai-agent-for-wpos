/**
 * The "ask" block contract — structured clarifying questions.
 *
 * AskUserQuestion is unavailable in the backend's headless CLI mode, so the
 * agent instead emits a fenced ```ask block containing the questions JSON and
 * ends its turn. The chat UI parses it here to drive the "Questions for you"
 * panel and strips the raw block from the displayed text. The shape matches
 * AskUserQuestion's own input.
 *
 * Extracted from components/chat/Message.tsx so the contract can be tested
 * without rendering a component: these are the rules the agent side and the UI
 * side have to agree on, and they are worth pinning independently of any
 * particular rendering. Message.tsx imports them from here.
 *
 * Note the deliberate asymmetry with the todos block: a todos block is a
 * SNAPSHOT that the agent re-emits as state changes, so the LAST one wins.
 * An ask block is a single prompt, so the FIRST one wins.
 */

export interface AskBlockQuestion {
  question: string;
  header?: string;
  multiSelect?: boolean;
  options: Array<{ label: string; description?: string }>;
}

/**
 * Remove the ```ask … ``` block from displayed text — including a still-open
 * block mid-stream — so the raw JSON never flashes in the chat.
 */
export function stripAskBlock(content?: string): string {
  if (!content) return content || '';
  return content.replace(/```ask\b[\s\S]*?(?:```|$)/i, '').trim();
}

/**
 * Parse the questions out of a COMPLETE ```ask block. Returns null until the
 * JSON is whole and valid, e.g. while it is still streaming.
 */
export function extractAskBlock(content?: string): AskBlockQuestion[] | null {
  if (!content) return null;
  const m = content.match(/```ask\b\s*\n([\s\S]*?)```/i);
  if (!m) return null;
  let parsed: any;
  try { parsed = JSON.parse(m[1].trim()); } catch { return null; }
  const questions = Array.isArray(parsed?.questions)
    ? parsed.questions
    : (Array.isArray(parsed) ? parsed : null);
  if (!Array.isArray(questions) || !questions.length) return null;
  // Minimal shape guard: each entry needs a question string + options array.
  const valid = questions.filter(
    (q: any) => q && typeof q.question === 'string' && Array.isArray(q.options),
  );
  return valid.length ? (valid as AskBlockQuestion[]) : null;
}

/**
 * Safety net for a model that asks its question as plain assistant text
 * instead of calling AskUserQuestion or emitting a block.
 *
 * Surfaces it through the QuestionBlock panel — but ONLY when the message
 * actually offers a NUMBERED list of choices (e.g. "Which section? 1. Hero
 * 2. Features"). Open-ended or conversational questions ("Want me to fix the
 * broken image?", "How can I help?") stay as plain text: the panel they used to
 * open just duplicated the composer and was pure noise.
 */
export function extractNumberedQuestion(
  content?: string,
): { question: string; options: Array<{ label: string }> } | null {
  if (!content) return null;
  // Strip fenced + inline code so digits inside code can't trigger the panel.
  const noCode = content.replace(/```[\s\S]*?```/g, '').replace(/`[^`]+`/g, '');
  const lines = noCode.split('\n').map((l) => l.trim()).filter(Boolean);
  if (!lines.length) return null;

  const options: Array<{ label: string }> = [];
  let questionLine = '';
  for (const line of lines) {
    // Numbered option row: "1. Foo", "2) Bar", "3 - Baz".
    const m = line.match(/^\d+\s*[.)\-:]\s+(.+)$/);
    if (m) {
      const label = m[1].replace(/[*_~`]+/g, '').trim();
      if (label) options.push({ label });
      continue;
    }
    // Track the latest non-numbered line that reads as a question — it's the
    // prompt that precedes/follows the list ("Which one should I edit?").
    const cleaned = line.replace(/[*_~`>#"')\]\s]+$/, '');
    if (cleaned.endsWith('?')) questionLine = line.replace(/^[#>\-*\s]+/, '').trim();
  }

  // Only open the panel for a genuine numbered choice list (≥2 options) that is
  // actually a question. Anything else → plain text only.
  if (options.length < 2 || !questionLine) return null;
  return { question: questionLine, options };
}

/**
 * True when a closing message ends by asking the user something — its last
 * non-empty line (code fences and markdown emphasis stripped) ends in "?".
 * Used only for the sidebar's "waiting for your answer" hand on a chat the
 * user is not viewing: a turn that ends on a question is waiting, not done.
 */
export function endsWithQuestion(content?: string): boolean {
  if (!content) return false;
  const noCode = content.replace(/```[\s\S]*?```/g, '');
  const lines = noCode.split('\n').map((l) => l.trim()).filter(Boolean);
  const last = lines[lines.length - 1];
  if (!last) return false;
  return /\?[\s*_)"'”’]*$/.test(last);
}
