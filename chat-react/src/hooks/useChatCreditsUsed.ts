import * as React from 'react';
import { conversationsApi } from '../services/api';

/** "1,240 credits used" — the context indicator's spend line (1 credit = $0.01). */
export function formatCreditsUsed(credits: number): string {
  const n = Math.max(0, Math.round(credits));
  return `${n.toLocaleString('en-US')} ${n === 1 ? 'credit' : 'credits'} used`;
}

// The turn's final reconciliation can land just after the usage_update that
// triggered the first read, so read once more shortly after.
const SETTLE_REREAD_MS = 3000;

/**
 * Credits charged so far in one chat, read from the backend's credit ledger.
 * Re-read on chat switch and whenever `refreshKey` changes (a new
 * usage_update at the end of a turn). null until the first read lands.
 */
export function useChatCreditsUsed(conversationId: string | null | undefined, refreshKey: unknown): number | null {
  const [credits, setCredits] = React.useState<number | null>(null);

  React.useEffect(() => { setCredits(null); }, [conversationId]);

  React.useEffect(() => {
    if (!conversationId) return;
    let alive = true;
    const read = () => {
      conversationsApi.creditsUsed(conversationId)
        .then((n) => { if (alive) setCredits(n); })
        .catch(() => { /* keep the last known figure */ });
    };
    read();
    const t = setTimeout(read, SETTLE_REREAD_MS);
    return () => { alive = false; clearTimeout(t); };
  }, [conversationId, refreshKey]);

  return credits;
}
