/**
 * "Image source" question helpers.
 *
 * When a task needs images the agent asks ONCE (AskUserQuestion, header
 * "Image source") where they should come from. The labels are a contract with
 * the backend prompt: Shutterstock (description starts "query: <search>"),
 * Connect Shutterstock (when not connected), AI-generated, Free web images.
 */
import type { Question, QuestionOption } from '../components/chat/QuestionBlock';

export const IMAGE_SOURCE_HEADER = 'Image source';
export const IMAGE_SOURCE_PREF_KEY = 'wpos.imageSource.always';
const WEB_DISCLAIMER_KEY = 'wpos.imageSource.webDisclaimerAccepted';

export type ImageSourceChoice = 'shutterstock' | 'ai' | 'web';
export type ImageSourceKind = ImageSourceChoice | 'connect';

export const WEB_IMAGES_ANSWER = 'Free web images - disclaimer accepted';

export function isImageSourceQuestion(questions: Question[] | undefined): boolean {
  return !!questions && questions.length === 1
    && (questions[0].header || '').trim().toLowerCase() === IMAGE_SOURCE_HEADER.toLowerCase();
}

/** Map an option label to what it means; null for anything else (e.g. "Other"). */
export function classifyOption(label: string): ImageSourceKind | null {
  const l = (label || '').trim().toLowerCase();
  if (l.startsWith('connect shutterstock')) return 'connect';
  if (l === 'shutterstock') return 'shutterstock';
  if (/^ai[\s-]*generated/.test(l)) return 'ai';
  if (/^free\b.*\bweb\b/.test(l)) return 'web';
  return null;
}

export function findOption(q: Question, kind: ImageSourceKind): QuestionOption | undefined {
  return q.options.find((o) => classifyOption(o.label) === kind);
}

/** The agent's suggested search, from the Shutterstock option's description. */
export function parseSuggestedQuery(option: QuestionOption | undefined): string {
  const m = /^\s*query:\s*(.+)$/im.exec(option?.description || '');
  return m ? m[1].trim() : '';
}

/**
 * The agent sometimes drifts from the label contract (e.g. the query text or the
 * disclaimer as an option label). The three sources are fixed, so rebuild the
 * options from scratch and only keep the agent's suggested search words.
 */
export function canonicalizeImageSourceQuestion(q: Question): Question {
  let query = '';
  for (const o of q.options) {
    for (const text of [o.description, o.label]) {
      const m = /^\s*query:\s*(.+)$/im.exec(text || '');
      if (m) { query = m[1].trim(); break; }
    }
    if (query) break;
  }
  return {
    ...q,
    options: [
      { label: 'Shutterstock', description: query ? `query: ${query}` : '' },
      { label: 'AI-generated', description: 'A custom photo made for your site (uses credits)' },
      { label: 'Free web images', description: 'May not be licensed for commercial use' },
    ],
  };
}

export function buildShutterstockAnswer(attachmentIds: Array<number | string>): string {
  return `Shutterstock - use these Media Library attachment IDs: ${attachmentIds.join(', ')} `
    + '(already licensed, in the Media Library with licence meta; use them via attachment ID, never preview URLs)';
}

/* ── "Always use this source" preference (per browser) ─────────────── */

function store(): Storage | null {
  try { return window.localStorage; } catch { return null; }
}

export function getImageSourcePref(): ImageSourceChoice | null {
  const v = store()?.getItem(IMAGE_SOURCE_PREF_KEY);
  return v === 'shutterstock' || v === 'ai' || v === 'web' ? v : null;
}

export function setImageSourcePref(choice: ImageSourceChoice, opts: { webDisclaimerAccepted?: boolean } = {}): void {
  const s = store();
  if (!s) return;
  try {
    s.setItem(IMAGE_SOURCE_PREF_KEY, choice);
    if (choice === 'web' && opts.webDisclaimerAccepted) s.setItem(WEB_DISCLAIMER_KEY, '1');
  } catch { /* storage full / blocked: the question just keeps asking */ }
}

export function clearImageSourcePref(): void {
  const s = store();
  if (!s) return;
  try {
    s.removeItem(IMAGE_SOURCE_PREF_KEY);
    s.removeItem(WEB_DISCLAIMER_KEY);
  } catch { /* ignore */ }
}

export function isWebDisclaimerRemembered(): boolean {
  return store()?.getItem(WEB_DISCLAIMER_KEY) === '1';
}
