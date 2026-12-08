export type AttentionKind = 'question' | 'done' | 'running' | 'error';

/** Next sidebar flag for a chat. A finished or asking turn replaces an earlier
 *  'error': red must only show while the latest turn actually failed. */
export function nextAttention(
  prev: Record<string, AttentionKind>,
  id: string,
  kind: 'question' | 'done' | 'error',
): Record<string, AttentionKind> {
  return prev[id] === kind ? prev : { ...prev, [id]: kind };
}

/** A turn that completed clears a stale 'error' for that chat (only 'error'). */
export function clearAttentionError(prev: Record<string, AttentionKind>, id: string): Record<string, AttentionKind> {
  if (prev[id] !== 'error') return prev;
  const { [id]: _drop, ...rest } = prev;
  return rest;
}
