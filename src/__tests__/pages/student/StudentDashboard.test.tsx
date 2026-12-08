import { act, fireEvent, render, screen, within } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { addDays } from 'date-fns'
import apiClient from '@/services/apiClient'
import { useAuthStore } from '@/store/authStore'
import type { User } from '@/types'
import { StudentDashboard } from '@/pages/student/Dashboard'

// Issue #51: the student dashboard, built to the Figma "Student / Dashboard" screen.

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn() } }))

const get = vi.mocked(apiClient.get)

const student = { id: '2', name: 'Ama Owusu', full_name: 'Ama Owusu', email: 'ama@example.com', role: 'student' } as unknown as User

const iso = (days: number) => addDays(new Date(), days).toISOString()

type Responses = { dashboard?: unknown; enrollments?: unknown; assignments?: unknown; announcements?: unknown }

const serve = ({ dashboard, enrollments, assignments, announcements = { data: [] } }: Responses) => {
  get.mockImplementation(async (url: string) => {
    const data = url.endsWith('/student/dashboard') ? dashboard : url.endsWith('/student/enrollments') ? enrollments : url.endsWith('/student/assignments') ? assignments : url.endsWith('/student/announcements') ? announcements : undefined
    if (data instanceof Error) throw data
    return { data }
  })
}

const enrolled = {
  dashboard: {
    enrollments: [
      { course_id: 'c1', progress_percentage: 40 },
      { course_id: 'c2', progress_percentage: 0 },
    ],
    sessions: [{ id: 's1', title: 'CSS Grid in practice', scheduled_at: iso(2), course_id: 'c1', course_title: 'Frontend Foundations' }],
    resources: [{ id: 'r1' }, { id: 'r2' }],
  },
  enrollments: [
    { course_id: 'c1', course_title: 'Frontend Foundations', enrolled_at: iso(-30), payment_status: 'paid' },
    { course_id: 'c2', course_title: 'Data Analytics Basics', enrolled_at: iso(-10), payment_status: 'pending' },
  ],
  assignments: [
    { id: 'a-late', title: 'Long project', due_at: iso(20) },
    { id: 'a-soon', title: 'Portfolio landing page', due_at: iso(3) },
    { id: 'a-past', title: 'Old exercise', due_at: iso(-2) },
    { id: 'a-next', title: 'Usability test plan', due_at: iso(10) },
  ],
}

const open = () =>
  render(
    <MemoryRouter>
      <StudentDashboard />
    </MemoryRouter>
  )

beforeEach(() => {
  get.mockReset()
  useAuthStore.getState().setUser(student)
})

afterEach(() => {
  useAuthStore.getState().setUser(null)
  vi.useRealTimers()
})

describe('Student dashboard (#51)', () => {
  it('loads everything with four requests, not one per course', async () => {
    serve(enrolled)
    open()

    await screen.findByRole('region', { name: /my courses/i })
    expect(get.mock.calls.map(([url]) => url).sort()).toEqual(['/api/student/announcements', '/api/student/assignments', '/api/student/dashboard', '/api/student/enrollments'])
  })

  it('shows announcements as plain text, with long ones folded', async () => {
    const long = `${'Read this carefully. '.repeat(20)}The end.`
    serve({
      ...enrolled,
      announcements: {
        data: [
          { id: 'n1', title: 'Holiday', content: '<b>Closed</b> on Friday.', audience: 'platform', audience_name: null, published_at: iso(-1) },
          { id: 'n2', title: 'Timetable', content: long, audience: 'cohort', audience_name: 'January web', published_at: iso(-2) },
        ],
      },
    })
    open()

    const card = await screen.findByRole('region', { name: /announcements/i })
    expect(await within(card).findByText('<b>Closed</b> on Friday.')).toBeInTheDocument()
    expect(within(card).getByText(/January web/)).toBeInTheDocument()
    expect(within(card).queryByText(/The end\./)).not.toBeInTheDocument()

    fireEvent.click(within(card).getByRole('button', { name: 'Read more' }))
    expect(within(card).getByText(/The end\./)).toBeInTheDocument()
  })

  it('keeps the dashboard when only the announcements fail', async () => {
    serve({ ...enrolled, announcements: new Error('offline') })
    open()

    const card = await screen.findByRole('region', { name: /announcements/i })
    expect(await within(card).findByRole('alert')).toHaveTextContent('We couldn’t load your announcements.')
    expect(screen.getByRole('region', { name: /my courses/i })).toBeInTheDocument()
  })

  it('shows only the student’s enrolled courses with their progress', async () => {
    serve(enrolled)
    open()

    const courses = await screen.findByRole('region', { name: /my courses/i })
    expect(within(courses).getByText('Frontend Foundations')).toBeInTheDocument()
    expect(within(courses).getByText('Data Analytics Basics')).toBeInTheDocument()
    expect(within(courses).getByText('In progress')).toBeInTheDocument()
    expect(within(courses).getByText('Not started')).toBeInTheDocument()
    expect(screen.getByRole('img', { name: 'Average progress 20%' })).toBeInTheDocument()
  })

  it('lists upcoming deadlines in date order within the next two weeks', async () => {
    serve(enrolled)
    open()

    const due = await screen.findByRole('region', { name: /due soon/i })
    const titles = within(due).getAllByRole('link').map((link) => link.textContent)
    expect(titles[0]).toBe('View all')
    expect(titles.slice(1).map((t) => t?.replace(/Due.*/, ''))).toEqual(['Portfolio landing page', 'Usability test plan'])
  })

  it('shows the next live session with a link to join it', async () => {
    serve(enrolled)
    open()

    const next = await screen.findByRole('region', { name: /next up/i })
    expect(within(next).getByText(/CSS Grid in practice/)).toBeInTheDocument()
    expect(within(next).getByRole('link', { name: /join session/i })).toHaveAttribute('href', '/dashboard/courses/c1/session/s1')
  })

  it('points out an outstanding balance', async () => {
    serve(enrolled)
    open()

    const banner = await screen.findByText(/outstanding balance/i)
    expect(banner.closest('[role="status"]')).toHaveTextContent('Data Analytics Basics')
    expect(screen.getByRole('link', { name: /pay balance/i })).toHaveAttribute('href', '/pay-balance/c2')
  })

  it('shows a clear empty state to a student with no enrolments', async () => {
    serve({ dashboard: { enrollments: [], sessions: [], resources: [] }, enrollments: [], assignments: [] })
    open()

    expect(await screen.findByRole('heading', { name: /not enrolled in a course yet/i })).toBeInTheDocument()
    expect(screen.queryByRole('alert')).not.toBeInTheDocument()
  })

  it('shows an error with a retry, not an empty state, when loading fails', async () => {
    serve({ ...enrolled, enrollments: new Error('Network Error') })
    open()

    expect(await screen.findByRole('alert')).toHaveTextContent(/couldn.t load your courses/i)
    expect(screen.queryByText(/not enrolled/i)).not.toBeInTheDocument()

    serve(enrolled)
    fireEvent.click(screen.getByRole('button', { name: /try again/i }))
    expect(await screen.findByRole('region', { name: /my courses/i })).toBeInTheDocument()
  })

  it('still shows courses when only the deadlines fail to load', async () => {
    serve({ ...enrolled, assignments: new Error('Network Error') })
    open()

    const due = await screen.findByRole('region', { name: /due soon/i })
    expect(within(due).getByRole('alert')).toHaveTextContent(/couldn.t load your deadlines/i)
    expect(screen.getByRole('region', { name: /my courses/i })).toBeInTheDocument()
  })

  it('runs, pauses and resets the focus timer', async () => {
    serve(enrolled)
    open()
    await screen.findByRole('region', { name: /focus timer/i })
    vi.useFakeTimers()

    const timer = screen.getByRole('timer')
    expect(timer).toHaveTextContent('00:25:00')

    fireEvent.click(screen.getByRole('button', { name: /start focus timer/i }))
    act(() => vi.advanceTimersByTime(3000))
    expect(timer).toHaveTextContent('00:24:57')

    fireEvent.click(screen.getByRole('button', { name: /pause focus timer/i }))
    act(() => vi.advanceTimersByTime(3000))
    expect(timer).toHaveTextContent('00:24:57')

    fireEvent.click(screen.getByRole('button', { name: /stop and reset/i }))
    expect(timer).toHaveTextContent('00:25:00')
  })
})
