/**
 * Questions the person closed with ✕, remembered across page loads.
 *
 * Dismissing only flipped a React state, so a refresh rebuilt the question
 * from history — still unanswered, therefore live — and it popped open again.
 * The key must survive that rebuild: the tool call id for AskUserQuestion,
 * or a hash of the message text for ```ask / numbered questions (message ids
 * are client-side while streaming and differ once reloaded from the DB).
 *
 * Per browser (localStorage), capped so it can't grow without bound. Storage
 * can throw (private mode, blocked site data) — every access is guarded and
 * the question simply shows again if it can't be read.
 */
const STORE_KEY = 'wpos_dismissed_questions';
const MAX_KEYS = 300;

function read(): string[] {
  try {
    const raw = window.localStorage.getItem(STORE_KEY);
    const list = raw ? JSON.parse(raw) : [];
    return Array.isArray(list) ? list.filter((k): k is string => typeof k === 'string') : [];
  } catch {
    return [];
  }
}

export function isQuestionDismissed(key: string | undefined): boolean {
  if (!key) return false;
  return read().includes(key);
}

export function markQuestionDismissed(key: string | undefined): void {
  if (!key) return;
  try {
    const list = read().filter((k) => k !== key);
    list.push(key);
    window.localStorage.setItem(STORE_KEY, JSON.stringify(list.slice(-MAX_KEYS)));
  } catch { /* storage blocked — it will only be dismissed for this load */ }
}

/** Short stable hash (FNV-1a) of the text a question was parsed from. */
export function questionKeyFromText(prefix: string, text: string): string {
  let h = 0x811c9dc5;
  for (let i = 0; i < text.length; i++) {
    h ^= text.charCodeAt(i);
    h = Math.imul(h, 0x01000193);
  }
  return `${prefix}:${(h >>> 0).toString(36)}:${text.length}`;
}
