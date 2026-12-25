import { useCallback, useEffect, useState } from 'react'
import { announceNotificationsChanged, onNotificationsChanged } from '../../lib/notificationsSync'
import { useNavigate } from 'react-router-dom'
import { api, ApiError } from '../../lib/api'
import type { NotificationRow } from '../../lib/types'
import { formatKathmandu } from '../../lib/datetime'
import { Alert, Button, EmptyState, ErrorState, PageHeader, SkeletonText } from '../../components/ui'

export function NotificationsTab() {
  const navigate = useNavigate()
  const [notifications, setNotifications] = useState<NotificationRow[]>([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)
  // A failed load must not look like an empty list ("No ... yet").
  const [loadFailed, setLoadFailed] = useState(false)

  const unreadCount = notifications.filter((n) => !n.read_at).length

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const data = await api.get<{ notifications: NotificationRow[] }>('/me/notifications')
      setNotifications(data.notifications)
      setError(null)
      setLoadFailed(false)
    } catch (err) {
      setError(err instanceof ApiError ? err.message : 'Could not load notifications.')
      setLoadFailed(true)
    } finally {
      setLoading(false)
    }
  }, [])

  useEffect(() => {
    load()
    return onNotificationsChanged(() => void load())
  }, [load])

  async function handleSelect(n: NotificationRow) {
    if (!n.read_at) {
      setNotifications((prev) => prev.map((row) => (row.id === n.id ? { ...row, read_at: new Date().toISOString() } : row)))
      // Best effort: a failed "mark as read" only leaves it unread until the next refresh.
      api.post(`/me/notifications/${n.id}/read`).then(announceNotificationsChanged, () => {})
    }
    if (n.link_path) navigate(n.link_path)
  }

  const [markingAll, setMarkingAll] = useState(false)
  // Waits for the server before showing everything as read (and the button can't send it twice meanwhile).
  async function handleMarkAllRead() {
    if (markingAll) return
    setMarkingAll(true)
    try {
      await api.post('/me/notifications/read-all')
      setNotifications((prev) => prev.map((n) => ({ ...n, read_at: n.read_at ?? new Date().toISOString() })))
      announceNotificationsChanged()
    } catch {
      await load()
    } finally {
      setMarkingAll(false)
    }
  }

  return (
    <div className="mt-6 max-w-2xl">
      <PageHeader
        title="Notifications"
        actions={
          <Button type="button" variant="link" onClick={handleMarkAllRead} disabled={unreadCount === 0} loading={markingAll}>
            Mark all read
          </Button>
        }
      />

      {error && !loadFailed ? <Alert variant="danger">{error}</Alert> : null}

      {loading ? (
        <SkeletonText lines={4} className="mt-4" />
      ) : loadFailed ? (
        <div className="mt-4 rounded-lg border border-border bg-surface">
          <ErrorState message={error ?? 'Could not load notifications.'} onRetry={load} />
        </div>
      ) : notifications.length === 0 ? (
        <div className="mt-4 rounded-lg border border-dashed border-border bg-surface">
          <EmptyState title="No notifications yet." />
        </div>
      ) : (
        <ul className="mt-4 divide-y divide-border rounded-lg border border-border bg-surface">
          {notifications.map((n) => (
            <li key={n.id}>
              <button
                type="button"
                onClick={() => handleSelect(n)}
                className={`block w-full px-4 py-3 text-left hover:bg-surface-muted ${n.read_at ? '' : 'bg-brand/5'}`}
              >
                <div className="flex items-start justify-between gap-2">
                  <span className={`text-sm font-medium ${n.read_at ? 'text-text-muted' : 'text-text'}`}>{n.title}</span>
                  <span className="shrink-0 text-xs text-text-muted">{formatKathmandu(n.created_at)}</span>
                </div>
                {n.body ? <p className="mt-1 text-sm text-text-muted">{n.body}</p> : null}
              </button>
            </li>
          ))}
        </ul>
      )}
    </div>
  )
}
