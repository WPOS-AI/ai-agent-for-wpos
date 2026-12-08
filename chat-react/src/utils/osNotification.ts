/**
 * An operating-system notification (the Windows toast, the macOS banner) that
 * takes you somewhere when you click it.
 *
 * Both of the app's notifications used to be `new Notification(...)` with the
 * result thrown away: no click handler and no payload. A click on a
 * non-persistent notification with no handler just dismisses the toast, so
 * "Task completed" named a task and then left the user to go and find it.
 *
 * Kept deliberately small. There is no service worker, so this only works
 * while the tab that raised it is still open: a non-persistent notification's
 * handler dies with its page. That is the case this covers, and the reason
 * there is no URL deep link here — with the tab gone there is nothing left to
 * run one.
 */
export interface OsNotificationPayload {
  /** The conversation the notification is about, so a click can open it. */
  conversationId?: string | null;
}

export function showOsNotification(
  title: string,
  options: NotificationOptions,
  payload: OsNotificationPayload,
  onOpen?: (payload: OsNotificationPayload) => void,
): Notification | null {
  if (typeof Notification === 'undefined' || Notification.permission !== 'granted') return null;

  let notification: Notification;
  try {
    /* Merged over, not replacing, any data a caller already passed. */
    const data = { ...(options.data ?? {}), ...payload };
    notification = new Notification(title, { ...options, data });
  } catch {
    return null; // blocked, or an embedded context that refuses it
  }

  notification.onclick = (event) => {
    /* Without preventDefault some browsers also run their own default,
       which can focus a different window than the one that raised this. */
    event.preventDefault();
    try { window.focus(); } catch { /* focus is best effort */ }
    notification.close();
    onOpen?.(payload);
  };

  return notification;
}
