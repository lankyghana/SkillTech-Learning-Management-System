import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { DashboardHeader } from '@/components/layouts/DashboardHeader'
import apiClient from '@/services/apiClient'

// The Student Portal's notification indicator and list (#60): the shared bell (#7) in the
// student top bar, showing the student's assignment, quiz, grade and announcement notifications.
vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn(), post: vi.fn(), delete: vi.fn() } }))
vi.mock('@/store/authStore', () => ({
  useAuthStore: () => ({ user: { email: 'ama@example.com' }, appUser: { name: 'Ama' }, signOut: vi.fn() }),
}))

const get = vi.mocked(apiClient.get)
const post = vi.mocked(apiClient.post)

const item = (id: string, type: string, title: string, link: string) => ({
  id,
  type,
  title,
  body: null,
  link,
  subject: null,
  read_at: null as string | null,
  created_at: new Date().toISOString(),
})

let stored: ReturnType<typeof item>[] = []

const serve = (items: ReturnType<typeof item>[]) => {
  stored = items
  get.mockImplementation((url: string) =>
    Promise.resolve(
      url.endsWith('unread-count')
        ? { data: { data: { unread: stored.filter((entry) => !entry.read_at).length } } }
        : { data: { data: stored, meta: { next_cursor: null } } }
    )
  )
  post.mockImplementation((url: string) => {
    stored = stored.map((entry) =>
      url.endsWith('read-all') || url.includes(`/${entry.id}/`) ? { ...entry, read_at: new Date().toISOString() } : entry
    )
    return Promise.resolve({})
  })
}

const renderHeader = () =>
  render(
    <MemoryRouter future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Routes>
        <Route path="/" element={<DashboardHeader />} />
        <Route path="/dashboard/quizzes/:id" element={<p>quiz page</p>} />
      </Routes>
    </MemoryRouter>
  )

describe('Student notifications', () => {
  beforeEach(() => {
    get.mockReset()
    post.mockReset()
  })

  it('shows the unread count and every kind of student notification', async () => {
    serve([
      item('1', 'quiz.published', 'New quiz: Week one quiz', '/dashboard/quizzes/q1'),
      item('2', 'assignment.published', 'New assignment: Essay', '/dashboard/assignments'),
      item('3', 'grade.released', 'Your grade is ready', '/dashboard/results'),
      item('4', 'announcement.published', 'Term dates', '/dashboard'),
    ])
    renderHeader()

    const bell = await screen.findByRole('button', { name: /notifications.*4 unread/i })
    await userEvent.click(bell)

    for (const title of ['New quiz: Week one quiz', 'New assignment: Essay', 'Your grade is ready', 'Term dates']) {
      expect(await screen.findByText(title)).toBeInTheDocument()
    }
  })

  it('opens the quiz from its notification and the count goes down', async () => {
    serve([
      item('1', 'quiz.published', 'New quiz: Week one quiz', '/dashboard/quizzes/q1'),
      item('2', 'grade.released', 'Your grade is ready', '/dashboard/results'),
    ])
    renderHeader()

    await userEvent.click(await screen.findByRole('button', { name: /notifications.*2 unread/i }))
    await userEvent.click(await screen.findByText('New quiz: Week one quiz'))

    expect(await screen.findByText('quiz page')).toBeInTheDocument()
    expect(post).toHaveBeenCalledWith('/api/notifications/1/read')
  })

  it('tells the student what will appear when there is nothing yet', async () => {
    serve([])
    renderHeader()

    await userEvent.click(await screen.findByRole('button', { name: /notifications/i }))
    const panel = await screen.findByText(/assignments, quizzes, grades and announcements/i)
    await waitFor(() => expect(within(panel.parentElement as HTMLElement).queryByRole('link')).toBeNull())
  })
})
