import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { act, render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { NotificationBell } from '@/components/notifications/NotificationBell'
import { NOTIFICATION_REFRESH_MS } from '@/hooks/useNotifications'
import apiClient from '@/services/apiClient'

// The shared indicator and list (#7), driven through the real service with the HTTP client faked.
vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn(), post: vi.fn(), delete: vi.fn() } }))

const get = vi.mocked(apiClient.get)
const post = vi.mocked(apiClient.post)
const remove = vi.mocked(apiClient.delete)

const notification = (id: string, over: Record<string, unknown> = {}) => ({
  id,
  type: 'admin.message',
  title: `Title ${id}`,
  body: null,
  link: null,
  subject: null,
  read_at: null as string | null,
  created_at: new Date().toISOString(),
  ...over,
})

/** A tiny server: the count always agrees with what has been read or dismissed. */
let stored: ReturnType<typeof notification>[] = []

const serve = (items: ReturnType<typeof notification>[]) => {
  stored = items
  get.mockImplementation((url: string) =>
    Promise.resolve(
      url.endsWith('unread-count')
        ? { data: { data: { unread: stored.filter((item) => !item.read_at).length } } }
        : { data: { data: stored, meta: { next_cursor: null } } }
    )
  )
  post.mockImplementation((url: string) => {
    stored = stored.map((item) =>
      url.endsWith('read-all') || url.includes(`/${item.id}/`) ? { ...item, read_at: new Date().toISOString() } : item
    )
    return Promise.resolve({})
  })
  remove.mockImplementation((url: string) => {
    stored = stored.filter((item) => !url.endsWith(`/${item.id}`))
    return Promise.resolve({})
  })
}

const renderBell = () =>
  render(
    <MemoryRouter future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Routes>
        <Route
          path="/"
          element={<NotificationBell id="bell" buttonClassName="relative" icon={<span />} emptyHint="Nothing so far." />}
        />
        <Route path="/dashboard/assignments" element={<p>assignments page</p>} />
      </Routes>
    </MemoryRouter>
  )

describe('Notification bell', () => {
  beforeEach(() => {
    get.mockReset()
    post.mockReset()
    remove.mockReset()
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('shows the unread count without fetching the list', async () => {
    serve([notification('1'), notification('2')])
    renderBell()

    expect(await screen.findByRole('button', { name: 'Notifications, 2 unread' })).toHaveTextContent('2')
    expect(get).toHaveBeenCalledTimes(1)
    expect(get).toHaveBeenCalledWith('/api/notifications/unread-count')
  })

  it('marks one as read and lowers the count', async () => {
    serve([notification('1'), notification('2')])
    renderBell()
    await userEvent.click(await screen.findByRole('button', { name: 'Notifications, 2 unread' }))

    await userEvent.click(await screen.findByRole('button', { name: /^Unread: Title 1/ }))

    expect(post).toHaveBeenCalledWith('/api/notifications/1/read')
    expect(await screen.findByRole('button', { name: 'Notifications, 1 unread' })).toBeInTheDocument()
  })

  it('marks all as read', async () => {
    serve([notification('1'), notification('2')])
    renderBell()
    await userEvent.click(await screen.findByRole('button', { name: 'Notifications, 2 unread' }))

    await userEvent.click(await screen.findByRole('button', { name: 'Mark all as read' }))

    expect(post).toHaveBeenCalledWith('/api/notifications/read-all')
    expect(await screen.findByRole('button', { name: 'Notifications' })).toBeInTheDocument()
    expect(screen.queryByText('Unread:')).not.toBeInTheDocument()
  })

  it('dismisses a notification', async () => {
    serve([notification('1')])
    renderBell()
    await userEvent.click(await screen.findByRole('button', { name: 'Notifications, 1 unread' }))

    await userEvent.click(await screen.findByRole('button', { name: 'Dismiss: Title 1' }))

    expect(remove).toHaveBeenCalledWith('/api/notifications/1')
    expect(await screen.findByText('No notifications yet')).toBeInTheDocument()
  })

  it('follows a link inside the application, reading it on the way', async () => {
    serve([notification('1', { link: '/dashboard/assignments' })])
    renderBell()
    await userEvent.click(await screen.findByRole('button', { name: 'Notifications, 1 unread' }))

    await userEvent.click(await screen.findByRole('link', { name: /Title 1/ }))

    expect(await screen.findByText('assignments page')).toBeInTheDocument()
    expect(post).toHaveBeenCalledWith('/api/notifications/1/read')
  })

  it('never links outside the application', async () => {
    serve([notification('1', { link: '//evil.example' })])
    renderBell()
    await userEvent.click(await screen.findByRole('button', { name: 'Notifications, 1 unread' }))

    expect(await screen.findByRole('button', { name: /^Unread: Title 1/ })).toBeInTheDocument()
    expect(screen.queryByRole('link')).not.toBeInTheDocument()
  })

  it('keeps the notification and says so when a change fails', async () => {
    serve([notification('1')])
    remove.mockRejectedValue(new Error('network'))
    renderBell()
    await userEvent.click(await screen.findByRole('button', { name: 'Notifications, 1 unread' }))

    await userEvent.click(await screen.findByRole('button', { name: 'Dismiss: Title 1' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('That didn’t work')
    expect(screen.getByRole('button', { name: 'Dismiss: Title 1' })).toBeInTheDocument()
  })

  it('does not call a failed load an empty list, and reloads', async () => {
    get.mockRejectedValue(new Error('network'))
    renderBell()
    await userEvent.click(screen.getByRole('button', { name: 'Notifications' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('couldn’t be loaded')
    expect(screen.queryByText('No notifications yet')).not.toBeInTheDocument()

    serve([notification('1')])
    await userEvent.click(screen.getByRole('button', { name: 'Reload' }))

    expect(await screen.findByRole('button', { name: 'Dismiss: Title 1' })).toBeInTheDocument()
  })

  it('loads older notifications with the cursor', async () => {
    get.mockImplementation((url: string, config?: { params?: unknown }) => {
      if (url.endsWith('unread-count')) return Promise.resolve({ data: { data: { unread: 2 } } })
      const older = (config?.params as { cursor?: string } | undefined)?.cursor === 'next'
      return Promise.resolve({
        data: { data: [notification(older ? 'old' : 'new')], meta: { next_cursor: older ? null : 'next' } },
      })
    })
    renderBell()
    await userEvent.click(await screen.findByRole('button', { name: 'Notifications, 2 unread' }))

    await userEvent.click(await screen.findByRole('button', { name: 'Show older' }))

    expect(await screen.findByRole('button', { name: 'Dismiss: Title old' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Dismiss: Title new' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Show older' })).not.toBeInTheDocument()
  })

  it('checks the count again every minute', async () => {
    vi.useFakeTimers()
    serve([])
    renderBell()
    await act(() => vi.advanceTimersByTimeAsync(0))

    serve([notification('1')])
    await act(() => vi.advanceTimersByTimeAsync(NOTIFICATION_REFRESH_MS))

    expect(screen.getByRole('button', { name: 'Notifications, 1 unread' })).toBeInTheDocument()
  })

  it('closes with Escape and returns focus to the bell', async () => {
    serve([])
    renderBell()
    const bell = screen.getByRole('button', { name: 'Notifications' })
    await userEvent.click(bell)
    await userEvent.keyboard('{Escape}')

    await waitFor(() => expect(bell).toHaveAttribute('aria-expanded', 'false'))
    expect(bell).toHaveFocus()
  })
})
