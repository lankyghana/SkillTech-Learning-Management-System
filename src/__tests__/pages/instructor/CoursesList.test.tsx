import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { CoursesList } from '@/pages/instructor/CoursesList'
import apiClient from '@/services/apiClient'

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn() } }))

const get = vi.mocked(apiClient.get)

const course = (overrides: Record<string, unknown>) => ({
  id: 'c1', title: 'Web Development Foundations', slug: 'web', short_description: 'Build sites', thumbnail_url: null,
  status: 'published', start_date: null, end_date: null, modules_count: 4, students_count: 42,
  assignment: { role: 'lead', starts_on: '2026-09-14', ends_on: '2026-12-18' },
  ...overrides,
})

const renderPage = () =>
  render(
    <MemoryRouter future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <CoursesList />
    </MemoryRouter>
  )

describe('Instructor courses page', () => {
  beforeEach(() => {
    get.mockReset()
  })

  it('asks only for the instructor’s own courses, never the public catalogue', async () => {
    get.mockResolvedValue({ data: { data: [] } } as never)
    renderPage()

    await screen.findByText('No courses assigned')
    expect(get).toHaveBeenCalledTimes(1)
    expect(get.mock.calls[0][0]).toBe('/api/instructor/courses')
  })

  it('shows a loading state, not an empty list', () => {
    get.mockReturnValue(new Promise(() => {}) as never)
    renderPage()

    expect(screen.getByLabelText('Loading your courses')).toBeInTheDocument()
    expect(screen.queryByText('No courses assigned')).not.toBeInTheDocument()
  })

  it('lists each assigned course with status, role, period and counts', async () => {
    get.mockResolvedValue({
      data: { data: [course({}), course({ id: 'c2', title: 'UX Basics', status: 'draft', modules_count: 1, students_count: 0, assignment: { role: 'assistant', starts_on: '2026-11-01', ends_on: null } })] },
    } as never)
    renderPage()

    expect(await screen.findByText('You are teaching 2 courses right now.')).toBeInTheDocument()
    const [web, ux] = within(screen.getByRole('list', { name: 'Your courses' })).getAllByRole('listitem')

    expect(web).toHaveTextContent('Web Development Foundations')
    expect(within(web).getByText('Published')).toBeInTheDocument()
    expect(within(web).getByText('Lead instructor')).toBeInTheDocument()
    expect(web).toHaveTextContent('14 Sep to 18 Dec')
    expect(web).toHaveTextContent('Modules4')
    expect(web).toHaveTextContent('Students42')
    expect(within(web).getByRole('link', { name: 'Edit content for Web Development Foundations' })).toHaveAttribute('href', '/instructor/courses/c1/curriculum')
    expect(within(web).getByRole('link', { name: 'Edit details for Web Development Foundations' })).toHaveAttribute('href', '/instructor/courses/c1/edit')

    expect(within(ux).getByText('Draft')).toBeInTheDocument()
    expect(within(ux).getByText('Assistant')).toBeInTheDocument()
    expect(ux).toHaveTextContent('From 1 Nov')
  })

  it('explains an empty list', async () => {
    get.mockResolvedValue({ data: { data: [] } } as never)
    renderPage()

    expect(await screen.findByText('You are not teaching any courses right now.')).toBeInTheDocument()
    expect(screen.getByText(/An administrator assigns instructors to courses/)).toBeInTheDocument()
  })

  it('says when loading fails and loads again on request', async () => {
    const user = userEvent.setup()
    get.mockRejectedValueOnce(new Error('offline')).mockResolvedValueOnce({ data: { data: [course({})] } } as never)
    renderPage()

    expect(await screen.findByRole('alert')).toHaveTextContent('We couldn’t load your courses.')
    expect(screen.queryByText('No courses assigned')).not.toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Try again' }))
    expect(await screen.findByText('Web Development Foundations')).toBeInTheDocument()
  })
})
