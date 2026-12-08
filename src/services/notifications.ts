// The signed-in account's own notifications (#7), the same calls for every portal.
// Endpoints and event types: docs/NOTIFICATIONS.md.
import apiClient from '@/services/apiClient'

export interface PortalNotification {
  id: string
  type: string
  title: string
  body: string | null
  /** A path inside the application, or null. */
  link: string | null
  subject: { type: string; id: string } | null
  read_at: string | null
  created_at: string
}

export interface NotificationPage {
  items: PortalNotification[]
  nextCursor: string | null
}

export const getUnreadCount = async (): Promise<number> => {
  const response = await apiClient.get<{ data?: { unread?: unknown } }>('/api/notifications/unread-count')
  const unread = response?.data?.data?.unread
  return typeof unread === 'number' && unread > 0 ? unread : 0
}

export const listNotifications = async (cursor?: string): Promise<NotificationPage> => {
  const response = await apiClient.get<{ data?: unknown; meta?: { next_cursor?: string | null } }>('/api/notifications', {
    params: cursor ? { cursor } : undefined,
  })
  const items = response?.data?.data
  // Anything else is a failure, not an empty inbox.
  if (!Array.isArray(items)) throw new Error('Unexpected notifications response')
  return { items: items as PortalNotification[], nextCursor: response.data.meta?.next_cursor ?? null }
}

export const markNotificationRead = async (id: string): Promise<void> => {
  await apiClient.post(`/api/notifications/${id}/read`)
}

export const markAllNotificationsRead = async (): Promise<void> => {
  await apiClient.post('/api/notifications/read-all')
}

export const dismissNotification = async (id: string): Promise<void> => {
  await apiClient.delete(`/api/notifications/${id}`)
}
