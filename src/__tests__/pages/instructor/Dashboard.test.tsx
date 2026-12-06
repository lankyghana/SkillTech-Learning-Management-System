import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { AxiosError, type AxiosResponse } from 'axios'
import { format } from 'date-fns'
import { InstructorDashboard } from '@/pages/instructor/Dashboard'
import apiClient from '@/services/apiClient'
import type { InstructorDashboardData } from '@/services/instructorDashboard'

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn() } }))

const get = vi.mocked(apiClient.get)

const day = (offset: number) => {
  const date = new Date()
  date.setDate(date.getDate() + offset)
  return date
}
const iso = (date: Date) => date.toISOString()
const ymd = (date: Date) => format(date, 'yyyy-MM-dd')

const dashboard = (overrides: Partial<InstructorDashboardData> = {}): InstructorDashboardData => ({
  courses: [
    {
      id: 'c1', title: 'Web Development', slug: 'web', short_description: null, thumbnail_url: null, status: 'published',
      start_date: null, end_date: null, modules_count: 4, students_count: 42,
      assignment: { role: 'lead', starts_on: '2026-09-14', ends_on: null },
    },
    {
      id: 'c2', title: 'UX Basics', slug: 'ux', short_description: null, thumbnail_url: null, status: 'draft',
      start_date: null, end_date: null, modules_count: 1, students_count: 1,
      assignment: { role: 'assistant', starts_on: '2026-09-14', ends_on: null },
    },
  ],
  stats: { courses: 2, students: 43, waiting_to_grade: 7, submitted_today: 3, due_this_week: 2 },
  submissions_this_week: [0, 1, 2, 3, 4, 5, 6].map((i) => ({ date: ymd(day(i - 3)), count: i })),
  marking: { marked: 3, waiting: 1 },
  next_session: {
    id: 's1', title: 'CSS Grid in practice', course_id: 'c1', course_title: 'Web Development',
    scheduled_at: iso(day(2)), duration_minutes: 90, status: 'scheduled', meeting_link: 'https://meet.example.com/grid',
  },
  deadlines: [{ id: 'a1', title: 'Portfolio landing page', course_id: 'c1', course_title: 'Web Development', due_at: iso(day(1)), submissions_count: 5 }],
  grading_queue: [
    { submission_id: 's-1', assignment_id: 'a0', assignment_title: 'Semantic HTML page', course_title: 'Web Development', student: { id: 1, name: 'Akosua Mensah', avatar_url: null }, submitted_at: iso(day(-1)), late_by_minutes: 0 },
    { submission_id: 's-2', assignment_id: 'a0', assignment_title: 'Semantic HTML page', course_title: 'Web Development', student: { id: 2, name: 'Nana Ama Ofori', avatar_url: null }, submitted_at: iso(day(-1)), late_by_minutes: 125 },
  ],
  ...overrides,
})

const renderPage = () =>
  render(
    <MemoryRouter future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <InstructorDashboard />
    </MemoryRouter>
  )

describe('Instructor dashboard', () => {
  beforeEach(() => {
    get.mockReset()
  })

  it('loads from the instructor dashboard endpoint and shows a loading state first', () => {
    get.mockReturnValue(new Promise(() => {}) as never)
    renderPage()

    expect(get.mock.calls[0][0]).toBe('/api/instructor/dashboard')
    expect(screen.getByLabelText('Loading your dashboard')).toBeInTheDocument()
    expect(screen.queryByText(/not teaching any courses/)).not.toBeInTheDocument()
  })

  it('shows the workload: grading first, then students, courses and deadlines', async () => {
    get.mockResolvedValue({ data: dashboard() } as never)
    renderPage()

    expect(await screen.findByText('Waiting to grade')).toBeInTheDocument()
    expect(screen.getByText('3 came in today')).toBeInTheDocument()
    expect(screen.getByText('43')).toBeInTheDocument()
    expect(screen.getByText('Across 2 courses')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Open waiting to grade' })).toHaveAttribute('href', '/instructor/assignments')
    expect(screen.getByRole('link', { name: 'Create assignment' })).toHaveAttribute('href', '/instructor/assignments/new')
  })

  it('lists each assigned course with its student count', async () => {
    get.mockResolvedValue({ data: dashboard() } as never)
    renderPage()

    const courses = await screen.findByRole('region', { name: 'My courses' })
    const [web, ux] = within(courses).getAllByRole('listitem')
    expect(web).toHaveTextContent('Web Development')
    expect(web).toHaveTextContent('42 students · Lead instructor')
    expect(ux).toHaveTextContent('1 student · Assistant')
    expect(within(ux).getByText('Draft')).toBeInTheDocument()
  })

  it('marks the grading queue as needing action, with lateness for each submission', async () => {
    get.mockResolvedValue({ data: dashboard() } as never)
    renderPage()

    const queue = await screen.findByRole('region', { name: 'Grading queue' })
    expect(within(queue).getByText('Needs your action')).toBeInTheDocument()
    const [onTime, late] = within(queue).getAllByRole('listitem')
    expect(onTime).toHaveTextContent('Akosua Mensah')
    expect(onTime).toHaveTextContent('Submitted Semantic HTML page')
    expect(onTime).toHaveTextContent('On time')
    expect(late).toHaveTextContent('Late, 2h')
    expect(within(late).getByRole('link')).toHaveAttribute('href', '/instructor/assignments/a0')
    expect(within(queue).getByText('5 more submissions waiting.')).toBeInTheDocument()
  })

  it('shows the next session and deadlines as information, with the meeting link', async () => {
    get.mockResolvedValue({ data: dashboard() } as never)
    renderPage()

    const session = await screen.findByRole('region', { name: 'Next session' })
    expect(session).toHaveTextContent('Live session: CSS Grid in practice')
    expect(within(session).getByRole('link', { name: /Start session/ })).toHaveAttribute('href', 'https://meet.example.com/grid')

    const deadlines = screen.getByRole('region', { name: 'Deadlines' })
    expect(deadlines).toHaveTextContent('Portfolio landing page')
    expect(deadlines).toHaveTextContent('Web Development, due')
    expect(deadlines).toHaveTextContent('5 submissions')
    expect(within(deadlines).queryByText('Needs your action')).not.toBeInTheDocument()
  })

  it('summarises the week chart and the marking progress', async () => {
    get.mockResolvedValue({ data: dashboard() } as never)
    renderPage()

    expect(await screen.findByText('21 so far')).toBeInTheDocument()
    expect(screen.getByRole('img', { name: /Submissions per day/ })).toBeInTheDocument()
    expect(screen.getByRole('img', { name: "75% of this week's submissions marked" })).toBeInTheDocument()
    expect(screen.getByText('Marked (3)')).toBeInTheDocument()
    expect(screen.getByText('Waiting (1)')).toBeInTheDocument()
  })

  it('says when there is nothing to grade or no session', async () => {
    get.mockResolvedValue({
      data: dashboard({ grading_queue: [], stats: { courses: 2, students: 43, waiting_to_grade: 0, submitted_today: 0, due_this_week: 0 }, next_session: null, deadlines: [] }),
    } as never)
    renderPage()

    expect(await screen.findByText('You’re all caught up')).toBeInTheDocument()
    expect(screen.queryByText('Needs your action')).not.toBeInTheDocument()
    expect(screen.getByText('No live sessions scheduled')).toBeInTheDocument()
    expect(screen.getByText('No upcoming deadlines in your courses.')).toBeInTheDocument()
  })

  it('shows a clear empty state, not an error, when the instructor teaches nothing', async () => {
    get.mockResolvedValue({ data: dashboard({ courses: [], grading_queue: [], deadlines: [], next_session: null }) } as never)
    renderPage()

    expect(await screen.findByText('You’re not teaching any courses right now')).toBeInTheDocument()
    expect(screen.queryByRole('alert')).not.toBeInTheDocument()
    expect(screen.queryByText('Waiting to grade')).not.toBeInTheDocument()
  })

  it('says when loading fails and loads again on request', async () => {
    const user = userEvent.setup()
    const failure = new AxiosError('Server error', 'ERR_BAD_RESPONSE', undefined, undefined, { status: 500, data: {} } as AxiosResponse)
    get.mockRejectedValueOnce(failure).mockResolvedValueOnce({ data: dashboard() } as never)
    renderPage()

    expect(await screen.findByRole('alert')).toHaveTextContent('We couldn’t load your dashboard.')
    await user.click(screen.getByRole('button', { name: 'Try again' }))
    expect(await screen.findByText('Waiting to grade')).toBeInTheDocument()
  })
})
