/**
 * The header bell and the Notifications page each keep their own list. When one of them marks something read (after
 * the server confirmed it), the other re-reads its list, so the unread count never disagrees between the two until
 * the bell's next poll.
 */
export const NOTIFICATIONS_CHANGED_EVENT = 'cms:notifications-changed'

export function announceNotificationsChanged(): void {
  if (typeof window !== 'undefined') window.dispatchEvent(new Event(NOTIFICATIONS_CHANGED_EVENT))
}

export function onNotificationsChanged(listener: () => void): () => void {
  window.addEventListener(NOTIFICATIONS_CHANGED_EVENT, listener)
  return () => window.removeEventListener(NOTIFICATIONS_CHANGED_EVENT, listener)
}
