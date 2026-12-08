/**
 * MCP call validation + run summarisation — the data behind the terminal
 * "Task completed" / "…partly failed" / "…failed" banner above the composer.
 *
 * Why this exists (QA, Ehsan): the completion banner used to be armed ONLY by
 * the todos transition (all TodoWrite items → completed). A short turn that
 * just fires one or two MCP tools ("open the preview", "update this page")
 * writes no plan, so nothing ever armed the banner and the run ended with no
 * visible confirmation at all — including when the MCP call actually failed.
 *
 * A tool_result arriving is NOT proof the work happened: MCP servers routinely
 * answer 200-with-an-error-envelope (`{"success":false,…}`, `{"error":"…"}`,
 * or a plain "Error: …" string) and the transport-level `isError` flag stays
 * unset. So every result gets validated here before a run is called done.
 */

import { formatToolDisplayName } from './toolDisplayName';
import { t as translate } from '../i18n';

export type McpOutcome = 'ok' | 'failed';

export interface McpCallRecord {
  /** tool_use id — used to match the tool_result back to its input. */
  id: string;
  /** Raw tool name, e.g. `mcp__wp-mcp__wp_update_page`. */
  name: string;
  input?: Record<string, unknown>;
  outcome: McpOutcome;
  /** Short human reason a call failed (banner copy / tooltip). */
  detail?: string;
}

export type RunStatus = 'completed' | 'failed';

export interface RunOutcome {
  status: RunStatus;
  message: string;
}

/** Only `mcp__*` tools are validated — built-ins (Read/Bash/Task) aren't
 *  MCP-backed work and shouldn't mint a terminal banner on their own. */
export function isMcpTool(name: string | undefined): boolean {
  return !!name && name.startsWith('mcp__');
}

/** `mcp__ewb-widgets__update_widget_html` → `update_widget_html`. */
function suffixOf(name: string): string {
  const raw = name.startsWith('mcp__') ? name.split('__').pop() || name : name;
  // Server-side prefixes that aren't part of the verb (`wp_update_page`).
  return raw.replace(/^(wp|ewb|wpos)_/, '');
}

/* Verbs that mean "something on the site changed". A run made of nothing but
   reads (list/get/search) still completes, but its banner stays generic —
   there's no side effect worth naming. */
const PAST_TENSE: Record<string, string> = {
  create: 'created',
  add: 'added',
  insert: 'added',
  update: 'updated',
  edit: 'updated',
  patch: 'updated',
  set: 'updated',
  toggle: 'updated',
  replace: 'updated',
  save: 'saved',
  write: 'written',
  delete: 'deleted',
  remove: 'removed',
  publish: 'published',
  upload: 'uploaded',
  sync: 'synced',
  import: 'imported',
  duplicate: 'duplicated',
  clone: 'duplicated',
  activate: 'activated',
  deactivate: 'deactivated',
  install: 'installed',
  uninstall: 'removed',
  rollback: 'rolled back',
  apply: 'applied',
  move: 'moved',
  rename: 'renamed',
  assign: 'assigned',
  enable: 'enabled',
  disable: 'disabled',
  connect: 'connected',
  disconnect: 'disconnected',
};

/** True when the tool's verb implies a side effect we can confirm/name. */
export function isMutatingTool(name: string): boolean {
  const verb = suffixOf(name).split('_')[0];
  return Object.prototype.hasOwnProperty.call(PAST_TENSE, verb);
}

function clip(s: unknown, n = 80): string {
  const str = String(s ?? '').replace(/\s+/g, ' ').trim();
  return str.length > n ? `${str.slice(0, n - 1)}…` : str;
}

function firstLine(s: unknown): string {
  return String(s ?? '').split('\n').find((l) => l.trim()) ?? '';
}

function tryParse(text: string): unknown {
  const t = text.trim();
  if (!t.startsWith('{') && !t.startsWith('[')) return null;
  try {
    return JSON.parse(t);
  } catch {
    return null;
  }
}

function errorText(err: unknown): string {
  if (!err) return '';
  if (typeof err === 'string') return err;
  if (Array.isArray(err)) return err.map(errorText).filter(Boolean).join('; ');
  if (typeof err === 'object') {
    const o = err as Record<string, unknown>;
    return String(o.message ?? o.detail ?? o.description ?? JSON.stringify(o));
  }
  return String(err);
}

/* A result that OPENS with one of these is an error string, not content. The
   anchor matters — a `list_pages` payload may legitimately contain the word
   "error" somewhere inside it. */
const FAIL_PREFIX = /^(error|failed|failure|exception|traceback|unauthorized|forbidden|permission denied|not allowed)\b/i;

/* "No such tool available: mcp__playwright__browser_navigate" — the agent
   reached for a tool this deployment doesn't expose, saw the error, and picked
   a different one (in Atif's run: Preview Page). Nothing on the site failed and
   the work still landed, so this must NOT drag the run's banner off green. */
const UNAVAILABLE_TOOL = /no such tool available/i;

/**
 * A role restriction is a decision, not a fault: the WordPress MCP server marks it "PERMISSION DENIED BY WORDPRESS (not a system error)" and
 * tells the model to relay it ("Sorry, I'm not able to ... ask your site admin"). The chat already says so in words, so it must not ALSO turn
 * the turn's banner red as "Failed". Same judgement as above: a false red reads as a problem where there isn't one.
 */
const PERMISSION_DENIED = /PERMISSION DENIED BY WORDPRESS \(not a system error\)/;

/**
 * What to say about a failed call. Many servers answer with pretty-printed JSON ({ "error": "..." }), whose first LINE is just "{": the banner
 * read "Failed: list Users — {". So a JSON error is read for its message first; a plain error keeps its first line.
 */
function failureDetail(result: unknown): string {
  const text = String(result ?? '').trim();
  const data = tryParse(text);
  if (data && typeof data === 'object' && !Array.isArray(data)) {
    const o = data as Record<string, unknown>;
    const msg = errorText(o.error ?? o.errors ?? o.error_message ?? o.errorMessage) || String(o.message ?? '');
    if (msg.trim()) return clip(firstLine(msg));
  }
  return clip(firstLine(result));
}

/**
 * Decide whether an MCP tool_result actually represents completed work.
 *
 * Checks, in order: the transport error flag → a JSON error envelope → an
 * error string. Anything else is treated as success, an empty body included.
 */
export function validateToolResult(
  name: string,
  result: string | undefined,
  isError?: boolean,
): { ok: boolean; detail?: string } {
  const text = String(result ?? '').trim();
  if (UNAVAILABLE_TOOL.test(text)) return { ok: true };
  if (PERMISSION_DENIED.test(text)) return { ok: true };
  if (isError) return { ok: false, detail: failureDetail(result) || 'the tool returned an error' };

  if (!text) {
    /* An empty body is NOT read as failure, on any tool.
     *
     * It was, on mutating calls, on the reasoning that a create/update
     * confirming nothing had confirmed no side effect. But an empty body is
     * ambiguous and plenty of servers answer a successful delete or toggle
     * with one — and because summarizeMcpRun only goes red when EVERY call
     * failed, the turns where that guess is load-bearing are exactly the short
     * ones this feature was added for: a single tool call, no body, and a red
     * "Failed" banner over work that landed. (Review, Atif.)
     *
     * Nothing is lost by dropping it. A real failure arrives as isError, an
     * error envelope, or an error string, and all three are still caught. This
     * is the same judgement the banner already makes elsewhere — a false red
     * reads as a problem where there isn't one. */
    return { ok: true };
  }

  const data = tryParse(text);
  if (data && typeof data === 'object' && !Array.isArray(data)) {
    const o = data as Record<string, unknown>;
    const explicitFail =
      o.success === false ||
      o.ok === false ||
      o.isError === true ||
      (typeof o.status === 'string' && /^(error|failed|failure)$/i.test(o.status));
    const err = o.error ?? o.errors ?? o.error_message ?? o.errorMessage;
    const hasErr = Array.isArray(err) ? err.length > 0 : err != null && err !== false && err !== '';
    if (explicitFail || hasErr) {
      const detail = errorText(err) || String(o.message ?? '') || 'the tool reported an error';
      return { ok: false, detail: clip(detail) };
    }
    return { ok: true };
  }

  if (FAIL_PREFIX.test(text)) return { ok: false, detail: clip(firstLine(text)) };
  return { ok: true };
}

/** "creating page “Home”" — the failed step named inside a failure banner. */
function failedLabel(rec: McpCallRecord): string {
  const label = formatToolDisplayName(rec.name, rec.input) || translate('notify.run.theMcpCall');
  return label.charAt(0).toLowerCase() + label.slice(1);
}

/**
 * Fold a turn's validated MCP calls into the single terminal banner.
 *
 * One banner per run, never one per call.
 *
 * Two endings only, per Atif after seeing this live: a run that got its work
 * done ends in the plain green "Task completed" strip, and a run where EVERY
 * MCP call failed ends in red. There is deliberately no amber middle state —
 * a task that did 6 of 7 things has done the job, and the one step that
 * errored is already visible as a red tool row in the transcript, so a warning
 * banner just reads as a problem where there isn't one.
 */
export function summarizeMcpRun(records: McpCallRecord[]): RunOutcome {
  const total = records.length;
  if (total === 0) return { status: 'completed', message: translate('notify.taskCompleted') };

  const failed = records.filter((r) => r.outcome === 'failed');
  if (failed.length < total) return { status: 'completed', message: translate('notify.taskCompleted') };

  const first = failed[0];
  const reason = first.detail ? ` — ${first.detail}` : '';
  const message = failed.length === 1
    ? `${translate('notify.run.failedOne', { label: failedLabel(first) })}${reason}`
    : `${translate('notify.run.allFailed', { n: failed.length })}${reason}`;
  return { status: 'failed', message };
}
