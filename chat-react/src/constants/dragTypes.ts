/**
 * In-page drag payload types.
 *
 * A chat dragged from the sidebar (ConversationsPanel) onto the composer
 * (ChatInput's window-level drop handler) becomes a reference chip; the next
 * message carries its id and the backend loads that conversation as context.
 * Payload: JSON `{ id, title }`.
 *
 * Deliberately NOT text/plain: dropping onto the textarea would also paste the
 * JSON into the prompt through the browser's native text drop.
 */
export const CHAT_REF_DRAG_TYPE = 'application/x-wpos-conversation';

/** How many chats one message can reference — mirrors the backend cap. */
export const MAX_REFERENCED_CONVERSATIONS = 3;
