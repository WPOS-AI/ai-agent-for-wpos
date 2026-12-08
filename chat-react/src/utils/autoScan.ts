/**
 * Shared between ChatContext (fires the synthetic auto-scan prompt) and
 * useConversations (reloads a saved conversation from the DB) — see PR #353
 * review, blocking item 1.
 *
 * The backend has no concept of a `hidden` message: `hidden: true` is set
 * client-side, in memory, the instant the prompt is added, so it never
 * survives a reload — the next time this conversation loads from the DB,
 * the synthetic prompt comes back as an ordinary chat bubble. Both sides
 * need to agree on which messages to hide, and they can't share a flag, so
 * they instead recognise the SAME synthetic prompt by its distinctive, fixed
 * opening text.
 *
 * `.includes(...)`, not `===`: the composer tray can prepend a skill token
 * (`@skill-id …`) ahead of whatever is sent (see ChatContext.sendMessage),
 * so an exact-equality check against the raw prompt can miss even at send
 * time. Matching on the substring is robust to that prefix in both places.
 */
export const AUTO_SCAN_PROMPT_SIGNATURE = 'Give me a FAST status of my site';

export function isAutoScanPrompt(content: string): boolean {
  return typeof content === 'string' && content.includes(AUTO_SCAN_PROMPT_SIGNATURE);
}
