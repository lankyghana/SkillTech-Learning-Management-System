// State for the notification bell (#7). The unread count is read on its own, when the portal opens,
// every minute and when the window regains focus; the list only when it is asked for. It lives in
// the component, so signing out discards it with the portal.
import { useCallback, useEffect, useRef, useState } from 'react'
import {
  dismissNotification,
  getUnreadCount,
  listNotifications,
  markAllNotificationsRead,
  markNotificationRead,
  type PortalNotification,
} from '@/services/notifications'

export const NOTIFICATION_REFRESH_MS = 60_000

type ListStatus = 'idle' | 'loading' | 'ready' | 'error'

export const useNotifications = () => {
  const [unread, setUnread] = useState(0)
  const [items, setItems] = useState<PortalNotification[]>([])
  const [nextCursor, setNextCursor] = useState<string | null>(null)
  const [status, setStatus] = useState<ListStatus>('idle')
  const [actionFailed, setActionFailed] = useState(false)
  // Only the newest request of each kind may write, so a slow old answer cannot undo a newer one.
  const countRequest = useRef(0)
  const listRequest = useRef(0)

  const refreshCount = useCallback(async () => {
    const request = ++countRequest.current
    try {
      const count = await getUnreadCount()
      if (request === countRequest.current) setUnread(count)
    } catch {
      // The last known count stays; the next check tries again.
    }
  }, [])

  const load = useCallback(async (cursor?: string) => {
    const request = ++listRequest.current
    setActionFailed(false)
    // Keep what is on screen while reading again.
    setStatus((current) => (current === 'ready' ? current : 'loading'))
    try {
      const page = await listNotifications(cursor)
      if (request !== listRequest.current) return
      setItems((current) => (cursor ? [...current, ...page.items] : page.items))
      setNextCursor(page.nextCursor)
      setStatus('ready')
    } catch {
      if (request !== listRequest.current) return
      if (cursor) setActionFailed(true)
      else setStatus('error')
    }
  }, [])

  /** Runs a change on the server, then shows it. Nothing changes on screen if it is refused. */
  const change = useCallback(
    async (send: () => Promise<void>, show: () => void) => {
      setActionFailed(false)
      try {
        await send()
        show()
      } catch {
        setActionFailed(true)
      }
      await refreshCount()
    },
    [refreshCount]
  )

  const markRead = (notification: PortalNotification) => {
    if (notification.read_at) return
    void change(
      () => markNotificationRead(notification.id),
      () => {
        setItems((current) =>
          current.map((item) => (item.id === notification.id ? { ...item, read_at: new Date().toISOString() } : item))
        )
      }
    )
  }

  const markAllRead = () =>
    void change(markAllNotificationsRead, () => {
      setUnread(0)
      setItems((current) => current.map((item) => ({ ...item, read_at: item.read_at ?? new Date().toISOString() })))
    })

  const dismiss = (notification: PortalNotification) =>
    void change(
      () => dismissNotification(notification.id),
      () => setItems((current) => current.filter((item) => item.id !== notification.id))
    )

  useEffect(() => {
    void refreshCount()
    const onFocus = () => void refreshCount()
    const onVisible = () => {
      if (document.visibilityState === 'visible') void refreshCount()
    }
    window.addEventListener('focus', onFocus)
    document.addEventListener('visibilitychange', onVisible)
    const timer = window.setInterval(() => void refreshCount(), NOTIFICATION_REFRESH_MS)
    return () => {
      window.removeEventListener('focus', onFocus)
      document.removeEventListener('visibilitychange', onVisible)
      window.clearInterval(timer)
    }
  }, [refreshCount])

  return {
    unread,
    items,
    status,
    actionFailed,
    hasMore: nextCursor !== null,
    refresh: () => {
      void refreshCount()
      void load()
    },
    loadMore: () => {
      if (nextCursor) void load(nextCursor)
    },
    markRead,
    markAllRead,
    dismiss,
  }
}
