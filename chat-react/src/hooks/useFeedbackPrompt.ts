import * as React from 'react';
import { getWebSocketService } from '../services/websocket';
import { feedbackApi, type FeedbackPrompt } from '../services/feedbackApi';

/*
 * The one feedback card the chat can show.
 *
 * State lives at module level so a remount (switching conversation, the
 * welcome screen and a conversation each render their own card slot) neither
 * loses the card nor shows two. A prompt that arrives while one is already
 * open is ignored: the backend keeps an unanswered deliverable and asks again
 * later, so nothing is lost by waiting.
 *
 * Sources:
 *  - the backend's `feedback_request` frame, pushed when a deliverable lands;
 *  - GET /feedback-pending, once per page load after the socket connects, to
 *    pick up a follow-up that came due while the user was away.
 */

type Listener = () => void;

let current: FeedbackPrompt | null = null;
let pendingFetched = false;
const listeners = new Set<Listener>();

function emit() {
  listeners.forEach((l) => l());
}

export function showFeedbackPrompt(prompt: FeedbackPrompt | null | undefined): void {
  if (!prompt || !prompt.deliverableId || current) return;
  current = prompt;
  emit();
}

export function clearFeedbackPrompt(deliverableId?: string): void {
  if (!current) return;
  if (deliverableId && current.deliverableId !== deliverableId) return;
  current = null;
  emit();
}

/** Test helper: forget everything, as a fresh page load would. */
export function resetFeedbackPromptStore(): void {
  current = null;
  pendingFetched = false;
  emit();
}

export function useFeedbackPrompt(connected: boolean): FeedbackPrompt | null {
  const prompt = React.useSyncExternalStore(
    (cb) => { listeners.add(cb); return () => { listeners.delete(cb); }; },
    () => current,
    () => null,
  );

  React.useEffect(() => {
    if (!connected) return;
    let off: (() => void) | undefined;
    try {
      off = getWebSocketService().on<{ type: 'feedback_request'; prompt?: FeedbackPrompt }>(
        'feedback_request',
        (msg) => showFeedbackPrompt(msg.prompt),
      );
    } catch (_) { /* service not ready; the pending fetch below still runs */ }

    if (!pendingFetched) {
      pendingFetched = true;
      feedbackApi.pending()
        .then((r) => showFeedbackPrompt(r?.prompt))
        .catch(() => { /* never block chat; the next page load retries */ });
    }
    return () => { off?.(); };
  }, [connected]);

  return prompt;
}
