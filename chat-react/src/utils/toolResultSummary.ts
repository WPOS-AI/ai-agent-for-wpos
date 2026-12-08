/**
 * Turns a raw tool result into the structured shape the result pane renders:
 * a status, an action headline, the file it touched, the key facts about the
 * call, a human summary, and whatever is left over for the details section.
 *
 * Every MCP tool answers differently. Rather than special-casing servers, this
 * classifies on the two things every call has: the tool NAME (which verb was
 * run, on what kind of thing) and the INPUT (which file or record). The result
 * body is only ever used for the summary line, the metadata and the details
 * block, so a server that answers in an unexpected shape degrades to
 * "headline + raw text" instead of losing information.
 *
 * Pure and synchronous. All the rendering lives in ToolResultPane.
 */

import { basename } from './workspacePath';
import { getLanguage, t as translate } from '../i18n';

export type ToolAction =
  | 'read'
  | 'write'
  | 'update'
  | 'delete'
  | 'screenshot'
  | 'preview'
  | 'diagnose'
  | 'test'
  | 'sync'
  | 'search'
  | 'list'
  | 'run'
  | 'other';

/** Four states, because "not an error" is not the same as "fine". */
export type ResultStatus = 'success' | 'warning' | 'error' | 'running';

/** One key fact about the call, shown apart from the log body. */
export interface MetaRow {
  label: string;
  value: string;
}

export interface ToolResultSummary {
  status: ResultStatus;
  action: ToolAction;
  /** Headline, e.g. "Page preview ready" or "Widget update failed". */
  title: string;
  /** The file or record the call touched, shown in a code block. */
  path?: string;
  /** Key facts (Page, Viewport, Results, Errors), shown as label/value rows. */
  meta: MetaRow[];
  /** One human-readable line about what happened. */
  summary?: string;
  /** Parsed JSON body, when the result is JSON. */
  json?: unknown;
  /** True when the body was cut off and only part of it could be recovered. */
  jsonTruncated?: boolean;
  /** Leftover plain text for the details block, when the result is not JSON. */
  text?: string;
}

/** Past tense, its failure twin, and the present participle for a live call.
 *  Sentence case on purpose: the headline is a status line, and Title Case
 *  ("Page Created") made it read as a button label. */
/* Values are catalog keys, translated when the headline is built. */
const HEADLINE: Record<ToolAction, { done: string; failed: string; running: string }> = {
  read: { done: 'chat.toolResult.headline.read.done', failed: 'chat.toolResult.headline.read.failed', running: 'chat.toolResult.headline.read.running' },
  write: { done: 'chat.toolResult.headline.write.done', failed: 'chat.toolResult.headline.write.failed', running: 'chat.toolResult.headline.write.running' },
  update: { done: 'chat.toolResult.headline.update.done', failed: 'chat.toolResult.headline.update.failed', running: 'chat.toolResult.headline.update.running' },
  delete: { done: 'chat.toolResult.headline.delete.done', failed: 'chat.toolResult.headline.delete.failed', running: 'chat.toolResult.headline.delete.running' },
  screenshot: { done: 'chat.toolResult.headline.screenshot.done', failed: 'chat.toolResult.headline.screenshot.failed', running: 'chat.toolResult.headline.screenshot.running' },
  preview: { done: 'chat.toolResult.headline.preview.done', failed: 'chat.toolResult.headline.preview.failed', running: 'chat.toolResult.headline.preview.running' },
  diagnose: { done: 'chat.toolResult.headline.diagnose.done', failed: 'chat.toolResult.headline.diagnose.failed', running: 'chat.toolResult.headline.diagnose.running' },
  test: { done: 'chat.toolResult.headline.test.done', failed: 'chat.toolResult.headline.test.failed', running: 'chat.toolResult.headline.test.running' },
  sync: { done: 'chat.toolResult.headline.sync.done', failed: 'chat.toolResult.headline.sync.failed', running: 'chat.toolResult.headline.sync.running' },
  search: { done: 'chat.toolResult.headline.search.done', failed: 'chat.toolResult.headline.search.failed', running: 'chat.toolResult.headline.search.running' },
  list: { done: 'chat.toolResult.headline.list.done', failed: 'chat.toolResult.headline.list.failed', running: 'chat.toolResult.headline.list.running' },
  run: { done: 'chat.toolResult.headline.run.done', failed: 'chat.toolResult.headline.run.failed', running: 'chat.toolResult.headline.run.running' },
  other: { done: 'chat.toolResult.headline.other.done', failed: 'chat.toolResult.headline.other.failed', running: 'chat.toolResult.headline.other.running' },
};

/** A subject mid-sentence: "widget", but an acronym like "PDF" or "PDFs" keeps its caps. */
/* Languages that capitalise every noun, so a subject keeps its case
   mid-sentence ("Wird aktualisiert: Seite", not "seite"). */
const KEEPS_NOUN_CASE = new Set(['de', 'lb']);

function midSentence(word: string): string {
  if (KEEPS_NOUN_CASE.has(getLanguage().split('-')[0])) return word;
  return /^[A-Z0-9]+s?$/.test(word) ? word : word.toLowerCase();
}

/** Action verbs, most specific first. Order matters: `sync_widgets` must not
 *  match "write" just because a generic token also appears. */
const ACTION_RULES: Array<[ToolAction, RegExp]> = [
  ['screenshot', /screenshot|screen_shot|capture/],
  ['preview', /preview|open_page|render_page/],
  ['diagnose', /diagnos|health|debug|validate|verify|lint|audit|check/],
  ['test', /test|dry_run/],
  ['sync', /sync|publish|deploy/],
  ['search', /search|grep|glob|find|query|lookup|scrape/],
  ['list', /list|index|tree|catalog/],
  ['delete', /delete|remove|destroy|trash/],
  ['update', /update|edit|patch|modify|set_|rename|move|_to_page/],
  ['write', /write|create|new_|add_|upload|generate|init|save/],
  ['read', /read|get_|fetch|view|inspect|snapshot|convert|show/],
  ['run', /bash|exec|run|command|eval/],
];

/** What the call acted ON, for the headline noun. */
const SUBJECT_RULES: Array<[string, RegExp]> = [
  ['Screenshot', /screenshot|screen_shot/],
  ['Widget', /widget/],
  ['Page', /page/],
  ['Post', /post/],
  ['Snippet', /snippet/],
  ['Theme', /theme/],
  ['Component', /component/],
  ['Template', /template/],
  ['Media', /media|image/],
  ['PDF', /pdf/],
  ['Menu', /menu/],
  ['Field', /acf|field/],
  ['Setting', /option|setting/],
  ['Command', /bash|exec|command/],
  ['Playbook', /^get_playbook$/],
  ['File', /file|workspace|glob|fs_/],
];

/** "1 match" / "3 matches" / "2 files", from the catalog's plural forms of
 *  `chat.toolResult.count.<word>`. */
function plural(n: number, word: string): string {
  return translate(`chat.toolResult.count.${word}`, { count: n });
}

/** A subject counted mid-sentence ("3 widgets"), or `fallback` without one. */
function pluralSubject(n: number, subject: string, fallback: string): string {
  return subject ? plural(n, `subject.${subject.toLowerCase()}`) : plural(n, fallback);
}

/** Strip the MCP prefix so `mcp__ewb-widgets__update_widget` reads as the verb. */
function actionKey(name: string): string {
  const lower = String(name || '').toLowerCase();
  return lower.startsWith('mcp__') ? lower.split('__').slice(2).join('__') || lower : lower;
}

export function classifyAction(name: string): ToolAction {
  const key = actionKey(name);
  for (const [action, re] of ACTION_RULES) {
    if (re.test(key)) return action;
  }
  return 'other';
}

function classifySubject(name: string, action: ToolAction): string {
  const key = actionKey(name);
  for (const [subject, re] of SUBJECT_RULES) {
    if (re.test(key)) return subject;
  }
  // A bare verb with no noun still needs one. "Search"/"List" read fine alone.
  if (action === 'search' || action === 'list' || action === 'run' || action === 'other') return '';
  return 'File';
}

/** The file or record the call touched, taken from the input. */
export function extractPath(input?: Record<string, unknown>): string | undefined {
  if (!input || typeof input !== 'object') return undefined;
  const i = input as Record<string, unknown>;
  for (const key of ['file_path', 'path', 'filename', 'file', 'target', 'output_path', 'outputPath']) {
    const v = i[key];
    if (typeof v === 'string' && v.trim()) return v.trim();
  }
  const url = i.url ?? i.source;
  if (typeof url === 'string' && /^https?:\/\//i.test(url)) return url;
  return undefined;
}

/** Absolute Windows or POSIX path with a file extension. */
const ABS_PATH_RE = /(?:[A-Za-z]:)?[\\/](?:[^\s"'`<>|]+[\\/])+[^\s"'`<>|]+\.[A-Za-z0-9]{1,8}/;

/**
 * Pull the path out of the RESULT body, for the many servers that name the
 * file they touched in prose but take an id rather than a path as input
 * ("The file D:\...\script.js has been updated"). Without this the File block
 * stays empty and the path is left cluttering the summary sentence.
 */
export function extractPathFromText(body: string): string | undefined {
  const m = ABS_PATH_RE.exec(body || '');
  return m ? m[0] : undefined;
}

/* ── Metadata ──────────────────────────────────────────────────────────── */

/** Input keys worth surfacing as their own row, and what to call them. */
const META_FROM_INPUT: Array<[string, string]> = [
  ['viewport', 'Viewport'],
  ['device', 'Device'],
  ['page_id', 'Page'],
  ['pageId', 'Page'],
  ['post_id', 'Post'],
  ['widget_id', 'Widget'],
  ['widgetId', 'Widget'],
  ['title', 'Title'],
  ['name', 'Name'],
  ['slug', 'Slug'],
  ['url', 'URL'],
  ['type', 'Type'],
  ['format', 'Format'],
  ['query', 'Query'],
  ['pattern', 'Pattern'],
];

/** Result keys worth surfacing. Counts and outcome flags, not payloads. */
const META_FROM_RESULT: Array<[string, string]> = [
  ['status', 'Status'],
  ['state', 'State'],
  ['count', 'Results'],
  ['total', 'Total'],
  ['synced', 'Synced'],
  ['created', 'Created'],
  ['updated', 'Updated'],
  ['deleted', 'Deleted'],
  ['duration_ms', 'Duration'],
];

/** Labels whose values are enum-ish, so Title Case reads as an answer.
 *  Everything else (slugs, names, queries) is shown exactly as it was given,
 *  because "nova-x1" is the slug and "Nova X1" is not. */
const TITLE_CASE_LABELS = new Set(['Viewport', 'Device', 'Type', 'Format', 'Status', 'State']);

/** "desktop" reads as a value, "Desktop" reads as a label's answer. */
function titleCase(s: string): string {
  return s.length <= 24 && /^[a-z][a-z0-9_-]*$/.test(s)
    ? s.replace(/[_-]/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase())
    : s;
}

/** Render a primitive for a metadata row, or '' if it does not belong in one. */
function metaValue(v: unknown, label: string): string {
  if (typeof v === 'number') return String(v);
  if (typeof v === 'boolean') return v ? translate('common.yes') : translate('common.no');
  if (typeof v !== 'string') return '';
  const s = v.trim();
  if (!s || s.length > 80 || s.includes('\n')) return '';
  return TITLE_CASE_LABELS.has(label) ? titleCase(s) : s;
}

const MAX_META_ROWS = 6;

/** The row label as shown; `label` stays the English id the logic keys on. */
const metaLabel = (label: string) => translate(`chat.toolResult.meta.${label.toLowerCase()}`);

function buildMeta(
  input: Record<string, unknown> | undefined,
  json: unknown,
  path: string | undefined,
): MetaRow[] {
  const rows: MetaRow[] = [];
  const seen = new Set<string>();
  const push = (label: string, value: string) => {
    if (!value || seen.has(label) || rows.length >= MAX_META_ROWS) return;
    seen.add(label);
    rows.push({ label: metaLabel(label), value });
  };

  for (const [key, label] of META_FROM_INPUT) {
    const v = input?.[key];
    // The path has its own block; never repeat it as a row.
    if (typeof v === 'string' && path && v.trim() === path) continue;
    push(label, metaValue(v, label));
  }

  if (json && typeof json === 'object' && !Array.isArray(json)) {
    const o = json as Record<string, unknown>;
    for (const [key, label] of META_FROM_RESULT) push(label, metaValue(o[key], label));
    // Outcome counts are the whole point of a diagnostic result.
    for (const [key, label] of [['errors', 'Errors'], ['warnings', 'Warnings'], ['issues', 'Issues']] as const) {
      const v = o[key];
      if (Array.isArray(v) && v.length > 0) push(label, String(v.length));
    }
  }
  return rows;
}

/* ── Status ────────────────────────────────────────────────────────────── */

/** Non-empty array at `key`, for the warning signals below. */
function countOf(json: unknown, key: string): number {
  if (!json || typeof json !== 'object' || Array.isArray(json)) return 0;
  const v = (json as Record<string, unknown>)[key];
  if (Array.isArray(v)) return v.length;
  if (typeof v === 'number') return v;
  return 0;
}

/**
 * A call that returned 200 with a bag of warnings is not a clean success, and
 * showing it as one is how a half-finished job reads as a finished one.
 */
function resolveStatus(
  toolStatus: string | undefined,
  isError: boolean | undefined,
  json: unknown,
): ResultStatus {
  if (toolStatus === 'running' || toolStatus === 'pending') return 'running';
  if (isError) return 'error';
  if (countOf(json, 'errors') > 0) return 'error';
  if (countOf(json, 'warnings') > 0 || countOf(json, 'issues') > 0) return 'warning';
  if (json && typeof json === 'object' && !Array.isArray(json)) {
    const o = json as Record<string, unknown>;
    if (o.success === false || o.ok === false) return 'error';
  }
  return 'success';
}

/* ── Summary ───────────────────────────────────────────────────────────── */

/**
 * Salvage the complete top-level pairs from a JSON object that was cut off.
 *
 * Results are truncated in two places (the backend clips a persisted result to
 * 600 chars, and long bodies are clipped for display), and a truncated JSON
 * body fails `JSON.parse` outright. Falling back to raw text then prints an
 * escaped one-line blob, which is the worst way to show a result that is
 * mostly structured. Cutting back to the last complete pair usually recovers
 * the fields that matter, because the field that overflowed is the big one:
 * `{"success":true,"has_errors":false,"output":"<style>…` yields
 * `{"success":true,"has_errors":false}`.
 */
function completePrefixOf(src: string): string | undefined {
  let depth = 0;
  let inString = false;
  let escaped = false;
  let lastTopComma = -1;

  for (let i = 0; i < src.length; i++) {
    const c = src[i];
    if (inString) {
      if (escaped) escaped = false;
      else if (c === '\\') escaped = true;
      else if (c === '"') inString = false;
      continue;
    }
    if (c === '"') inString = true;
    else if (c === '{' || c === '[') depth++;
    else if (c === '}' || c === ']') depth--;
    else if (c === ',' && depth === 1) lastTopComma = i;
  }
  return lastTopComma > 0 ? src.slice(0, lastTopComma) + '}' : undefined;
}

export interface ParsedBody {
  value?: unknown;
  /** True when only part of the body could be recovered. */
  truncated: boolean;
}

/** Strict parse first; on failure, recover what arrived before the cut. */
export function parseJsonLoose(text: string): ParsedBody {
  const strict = parseJsonBody(text);
  if (strict !== undefined) return { value: strict, truncated: false };

  const trimmed = (text || '').trim();
  if (!trimmed.startsWith('{')) return { truncated: false };
  const prefix = completePrefixOf(trimmed);
  if (!prefix) return { truncated: false };
  try {
    const parsed = JSON.parse(prefix);
    return parsed && typeof parsed === 'object'
      ? { value: parsed, truncated: true }
      : { truncated: false };
  } catch {
    return { truncated: false };
  }
}

/**
 * Strip `cat -n` style line numbering, returning undefined when the body is
 * not numbered.
 *
 * File reads come back numbered ("  1\t{"), which means a .json file read this
 * way fails `JSON.parse` on its first character and renders as a numbered text
 * dump summarised by its byte count. Stripping the gutter lets it be seen for
 * what it is: an object.
 */
export function stripLineNumbers(body: string): string | undefined {
  const lines = (body || '').split('\n');
  if (lines.length < 2) return undefined;
  const gutter = /^\s*\d+(?:\t|\s{2,})/;
  const numbered = lines.filter((l) => gutter.test(l)).length;
  // Most lines must carry a gutter, so prose that happens to open with a
  // figure ("3 files changed") is never mangled.
  if (numbered < Math.max(2, Math.ceil(lines.length * 0.6))) return undefined;
  return lines.map((l) => l.replace(gutter, '')).join('\n');
}

/** Parse a result body as JSON, but only when it is an object or an array.
 *  A bare `"true"` or `"42"` is prose as far as the reader is concerned. */
export function parseJsonBody(text: string): unknown | undefined {
  const trimmed = (text || '').trim();
  if (!trimmed) return undefined;
  const first = trimmed[0];
  if (first !== '{' && first !== '[') return undefined;
  try {
    const parsed = JSON.parse(trimmed);
    return parsed && typeof parsed === 'object' ? parsed : undefined;
  } catch {
    return undefined;
  }
}

/** Markdown noise the summary line should not inherit. */
function cleanLine(line: string): string {
  return line
    .replace(/^#{1,6}\s*/, '')
    .replace(/^[-*+]\s+/, '')
    .replace(/\[([^\]]+)\]\([^)]*\)/g, '$1')
    .replace(/[*_`]/g, '')
    .trim();
}

/**
 * Asides the agent writes to itself. They are true but useless to the reader
 * and, being long, they crowd out the part of the sentence that matters.
 */
const AGENT_ASIDE_RE = /\s*\((?:file state|no need to|note:)[^)]*\)\s*/gi;

/**
 * Collapse an absolute path down to its filename. The full path already has
 * its own block above the summary, so spelling it out again buries the verb in
 * sixty characters of directory.
 */
function shortenPaths(line: string): string {
  return line.replace(new RegExp(ABS_PATH_RE.source, 'g'), (match) => basename(match) || match);
}

/** Tidy one raw line into the sentence shown as the summary. */
function polish(line: string): string {
  const out = shortenPaths(line.replace(AGENT_ASIDE_RE, ' ')).replace(/\s+/g, ' ').trim();
  return out.length > 180 ? out.slice(0, 179) + '…' : out;
}

/**
 * Is this line worth showing as a sentence?
 *
 * A tool that returns FILE CONTENT has no summary sentence to give: its first
 * line is `---`, or `<!doctype html>`, or `  1  import x`. Quoting that in the
 * summary slot is worse than useless, so anything that does not read as prose
 * is rejected and the body gets described instead of quoted.
 */
function isProse(line: string): boolean {
  const s = line.trim();
  if (s.length < 3) return false;
  if (!/[A-Za-z]{3}/.test(s)) return false;              // needs actual words
  if (/^\d+\s*[\t|:→]/.test(s)) return false;            // "12→ const x"
  if (/^[-=_*#~`|[\]{}<>\\/()]+$/.test(s)) return false; // "---", "```", "{"
  if (/^<[a-z!/]/i.test(s)) return false;                // markup
  return true;
}

/** Human size, shared by the body and structure descriptions. */
function humanSize(bytes: number): string {
  return bytes >= 1024
    ? translate('chat.toolResult.sizeKb', { n: (bytes / 1024).toFixed(1) })
    : translate('chat.toolResult.sizeBytes', { n: bytes });
}

/** Human size for a body we are describing rather than quoting. */
function describeBody(body: string): string {
  const lines = body.split('\n').length;
  return translate('chat.toolResult.bodyDescription', { count: plural(lines, 'line'), size: humanSize(body.length) });
}

/**
 * What a structured body IS, for the many servers that answer with data and no
 * sentence. "6 fields, 613 bytes" beats both an empty summary and a line count
 * that describes the transport rather than the content.
 */
function describeJson(json: unknown, bytes: number): string {
  const shape = Array.isArray(json)
    ? plural(json.length, 'item')
    : plural(Object.keys(json as Record<string, unknown>).length, 'field');
  return translate('chat.toolResult.bodyDescription', { count: shape, size: humanSize(bytes) });
}

export interface ExtractedSummary {
  /** The sentence to show, already tidied. */
  line?: string;
  /** True when that sentence IS the whole body, so Details would only echo it. */
  consumedAll: boolean;
}

/**
 * First meaningful sentence of the result, for the summary line. Skips
 * headings that carry no information of their own ("Result", "Output") and
 * stops before a fenced code block, which belongs in the details section.
 */
export function extractSummary(text: string): ExtractedSummary {
  const body = (text || '').trim();
  if (!body) return { consumedAll: true };
  const SKIP = /^(result|output|response|success|done|ok)$/i;
  const meaningful: string[] = [];
  let sawFence = false;
  for (const raw of body.split('\n')) {
    if (raw.trim().startsWith('```')) {
      sawFence = true;
      break;
    }
    const line = cleanLine(raw);
    if (!line || SKIP.test(line)) continue;
    meaningful.push(line);
  }
  if (meaningful.length === 0) return { consumedAll: false };
  // Content, not prose. Leave the line out so the caller describes the body.
  if (!isProse(meaningful[0])) return { consumedAll: false };
  return {
    line: polish(meaningful[0]),
    consumedAll: meaningful.length === 1 && !sawFence,
  };
}

/** A human line pulled from a JSON envelope, when the server sends one. */
function summaryFromJson(json: unknown): string | undefined {
  if (!json || typeof json !== 'object' || Array.isArray(json)) return undefined;
  const o = json as Record<string, unknown>;
  for (const key of ['message', 'summary', 'detail', 'description', 'error']) {
    const v = o[key];
    if (typeof v === 'string' && v.trim()) return v.trim();
  }
  return undefined;
}

/**
 * What the reader actually wants to know about an outcome: did anything go
 * wrong, and how much came back. Built from the counts a server reports rather
 * than restating the action, so the line adds something the headline did not.
 */
function outcomeSentence(
  action: ToolAction,
  status: ResultStatus,
  json: unknown,
  subject: string,
): string | undefined {
  const errors = countOf(json, 'errors');
  const warnings = countOf(json, 'warnings') || countOf(json, 'issues');
  if (errors > 0) return translate('chat.toolResult.finishedWithErrors', { errors: plural(errors, 'error') });
  if (warnings > 0) return translate('chat.toolResult.finishedWithWarnings', { warnings: plural(warnings, 'warning') });

  if (status === 'success') {
    if (action === 'preview') return translate('chat.toolResult.previewOk');
    if (action === 'diagnose') return translate('chat.toolResult.diagnoseOk');
    if (action === 'test') return translate('chat.toolResult.testOk');
    if (action === 'sync') {
      const n = countOf(json, 'synced');
      return n > 0
        ? translate('chat.toolResult.syncedCount', { items: pluralSubject(n, subject, 'item') })
        : translate('chat.toolResult.syncedAll');
    }
    if (action === 'list' || action === 'search') {
      const n = countOf(json, 'count') || countOf(json, 'total');
      if (n > 0) return translate('chat.toolResult.found', { items: pluralSubject(n, subject, 'result') });
    }
  }
  return undefined;
}

/**
 * What a search actually returned.
 *
 * Grep answers with one `path:line: text` per hit and Glob with one path per
 * line, so the generic "first line" summary quotes an arbitrary match and the
 * generic fallback counts bytes. Neither tells the reader the one thing they
 * want: how much was found, and across how many files.
 */
export function searchOutcome(body: string): string | undefined {
  const lines = (body || '').split('\n').map((l) => l.trim()).filter(Boolean);
  if (lines.length === 0) return undefined;
  const files = new Set<string>();
  let matches = 0;
  for (const line of lines) {
    const hit = /^(.+?):(\d+):/.exec(line);
    if (hit) {
      files.add(hit[1]);
      matches++;
      continue;
    }
    // A bare path, as Glob and "files with matches" mode return.
    if (/^[^\s:]+\.[A-Za-z0-9]{1,8}$/.test(line) || /^(?:[A-Za-z]:)?[\\/][^\s:]+$/.test(line)) {
      files.add(line);
    }
  }
  if (matches > 0) {
    return translate('chat.toolResult.foundMatches', { matches: plural(matches, 'match'), files: plural(files.size, 'file') });
  }
  if (files.size > 1) return translate('chat.toolResult.found', { items: plural(files.size, 'file') });
  return undefined;
}

/** "Widget" reads wrong on a listing; "Widgets" is what came back. `subject`
 *  is the English id from SUBJECT_RULES; the label comes from the catalog. */
function subjectLabel(subject: string, plural: boolean): string {
  if (!subject) return '';
  return translate(`chat.toolResult.${plural ? 'subjectPlural' : 'subject'}.${subject.toLowerCase()}`);
}

export interface SummarizeInput {
  name: string;
  displayName?: string;
  input?: Record<string, unknown>;
  result?: string;
  isError?: boolean;
  /** The tool's own lifecycle state, so a live call reads as Running. */
  status?: string;
}

/** Build the structured view of one tool result. */
export function summarizeToolResult(tool: SummarizeInput): ToolResultSummary {
  const body = tool.result || '';
  // A file read arrives line-numbered, so try again without the gutter before
  // giving up on a body that is really JSON.
  let parsed = parseJsonLoose(body);
  if (parsed.value === undefined) {
    const unnumbered = stripLineNumbers(body);
    if (unnumbered) parsed = parseJsonLoose(unnumbered);
  }
  const json = parsed.value;
  const status = resolveStatus(tool.status, tool.isError, json);
  const action = classifyAction(tool.name);
  const subject = classifySubject(tool.name, action);
  const words = HEADLINE[action];
  // A listing returns many of the thing, so the headline says so.
  const headSubject = subjectLabel(subject, action === 'list');

  const title = status === 'running'
    ? (headSubject
      ? translate('chat.toolResult.titleRunning', { verb: translate(words.running), subject: midSentence(headSubject) })
      : translate(words.running))
    : (() => {
        const head = translate(status === 'error' ? words.failed : words.done);
        return headSubject ? translate('chat.toolResult.titleDone', { subject: headSubject, outcome: head.toLowerCase() }) : head;
      })();

  const extracted = json !== undefined ? undefined : extractSummary(body);
  // A search's own hit list beats its first line, which is only one arbitrary
  // match. Otherwise prefer the server's own sentence, then a sentence about
  // the outcome, then a description of the body when it is content, not prose.
  const searchLine = json === undefined && (action === 'search' || action === 'list')
    ? searchOutcome(body)
    : undefined;
  const summary = json !== undefined
    ? summaryFromJson(json)
      ?? outcomeSentence(action, status, json, subject)
      ?? describeJson(json, body.length)
    : searchLine
      ?? extracted?.line
      ?? outcomeSentence(action, status, json, subject)
      ?? (body.trim() ? describeBody(body) : undefined);

  // Many servers name the file in prose rather than taking it as input.
  const path = extractPath(tool.input) ?? extractPathFromText(body);

  return {
    status,
    action,
    title,
    path,
    meta: buildMeta(tool.input, json, path),
    summary,
    json,
    jsonTruncated: parsed.truncated || undefined,
    // When the body is JSON the tree renders it. Plain text is only worth
    // keeping when it says more than the summary line already did, otherwise
    // Details is just the same sentence a second time.
    // A search summary COUNTS the hits, so the hits themselves must survive
    // into Details even when the body was a single line.
    text: json !== undefined || !body || (extracted?.consumedAll && !searchLine) ? undefined : body,
  };
}
export { midSentence as midSentenceForTests };
