/**
 * Which conversation a run belongs to.
 *
 * `isProcessing` and `isStreaming` are single, context-level booleans: they say
 * "the backend is working", not "the backend is working on what you're looking
 * at". Switching conversations deliberately leaves a run in flight — nothing on
 * the switch path stops it, and sendMessage's "Another conversation is still
 * processing" guard exists precisely because running-A-while-viewing-B is a
 * supported state. So every surface that reads run state to describe the
 * CURRENT view has to scope it by the processing conversation first.
 */

/** True when the run the backend is working on is the one on screen.
 *
 *  Both null cases mean "ours": no processing id ⇒ nothing is running (it's
 *  cleared the moment a run ends) or the server hasn't assigned one yet mid
 *  first-send; no viewed conversation ⇒ a brand-new chat, whose own send is
 *  what started the run. Defaulting to owned keeps live UI on screen through
 *  those transitions instead of blinking it off for a frame. */
export function isRunOwnedByView(
  processingConversationId: string | null | undefined,
  viewedConversationId: string | null | undefined,
): boolean {
  if (!processingConversationId) return true;
  if (!viewedConversationId) return true;
  return processingConversationId === viewedConversationId;
}

/** The run-active signal for the conversation on screen — what the Tasks panel
 *  and the todo hooks key off.
 *
 *  It's the gate on restored messages in `collectTodoSnapshots`: a conversation
 *  rehydrated from the DB still carries its last turn's ```todos block, so an
 *  unscoped signal would let conversation B's finished checklist back through
 *  while conversation A is running and repaint a dead plan as "N active". */
export function isRunActiveForView(state: {
  isProcessing: boolean;
  isStreaming: boolean;
  processingConversationId: string | null | undefined;
  viewedConversationId: string | null | undefined;
}): boolean {
  if (!state.isProcessing && !state.isStreaming) return false;
  return isRunOwnedByView(state.processingConversationId, state.viewedConversationId);
}
