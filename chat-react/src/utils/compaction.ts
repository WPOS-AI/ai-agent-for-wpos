import type { CompactResultMessage } from '../types/messages';
import { t as translate } from '../i18n';

/** The runtime command the backend hands to the agent unchanged. */
export const COMPACT_COMMAND = '/compact';

/** 455000 → "455k", 1200000 → "1.2M", 950 → "950". */
export function formatTokenCount(n: number): string {
  if (n >= 1_000_000) return `${+(n / 1_000_000).toFixed(1)}M`;
  if (n >= 1_000) return `${Math.round(n / 1_000)}k`;
  return String(Math.round(n));
}

export type CompactOutcome =
  | { ok: true; summary: string; postTokens: number | null }
  | { ok: false; message: string };

const isCount = (v: unknown): v is number => typeof v === 'number' && Number.isFinite(v) && v >= 0;

/** What the compaction strip says for a backend `compact_result` frame. */
export function compactOutcome(msg: CompactResultMessage): CompactOutcome {
  if (!msg.ok) {
    return { ok: false, message: msg.message || translate('errors.compactFailed') };
  }
  const pre = isCount(msg.preTokens) ? msg.preTokens : null;
  const post = isCount(msg.postTokens) ? msg.postTokens : null;
  const summary = pre != null && post != null
    ? translate('notify.compact.summaryTokens', { pre: formatTokenCount(pre), post: formatTokenCount(post) })
    : translate('notify.compact.summary');
  return { ok: true, summary, postTokens: post };
}

/** Why Compact can't run right now, or null when it can. */
export function compactBlockedReason(state: { busy: boolean; hasConversation: boolean; connected: boolean }): string | null {
  if (!state.connected) return translate('notify.compact.notConnected');
  if (state.busy) return translate('notify.compact.busy');
  if (!state.hasConversation) return translate('notify.compact.nothingYet');
  return null;
}
