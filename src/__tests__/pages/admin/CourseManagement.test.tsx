import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { CourseManagement } from '@/pages/admin/CourseManagement'
import apiClient from '@/services/apiClient'

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn(), delete: vi.fn(), put: vi.fn() } }))

const get = vi.mocked(apiClient.get)
const remove = vi.mocked(apiClient.delete)
const put = vi.mocked(apiClient.put)

const courses = [
  {
    id: 'c1', title: 'Web Development', short_description: 'Build sites', price: '1200.00', currency: 'GHS',
    duration_weeks: 12, status: 'published', instructor: { id: 1, name: 'Admin', email: 'admin@example.com' },
    // Who teaches now comes from the current assignments (#37), not from who created the course.
    current_instructors: [
      { id: 3, name: 'Efua Darko', email: 'e@example.com', pivot: { role: 'assistant', starts_on: '2026-09-14', ends_on: '2026-12-31' } },
      { id: 2, name: 'Kwabena Asare', email: 'k@example.com', pivot: { role: 'lead', starts_on: '2026-09-14', ends_on: '2026-12-18' } },
    ],
  },
  { id: 'c2', title: 'Spreadsheets', short_description: null, price: 300, currency: 'GHS', duration_weeks: null, status: 'draft', instructor: null },
  { id: 'c3', title: 'Old Course', short_description: 'Retired', price: 100, currency: 'GHS', duration_weeks: 4, status: 'archived', instructor: null },
]

const renderPage = () =>
  render(
    <MemoryRouter future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <CourseManagement />
    </MemoryRouter>
  )

const rows = () => within(screen.getByRole('table')).getAllByRole('row').slice(1)

describe('Courses page', () => {
  beforeEach(() => {
    get.mockReset()
    remove.mockReset()
    put.mockReset()
  })

  afterEach(() => {
    vi.restoreAllMocks()
  })

  it('shows a loading state, not an empty list', () => {
    get.mockReturnValue(new Promise(() => {}) as never)
    renderPage()

    expect(screen.getByText('Loading courses')).toBeInTheDocument()
    expect(screen.queryByText('There are no courses yet.')).not.toBeInTheDocument()
  })

  it('lists each course with its instructor, teaching period, duration, price and status', async () => {
    get.mockResolvedValue({ data: courses } as never)
    renderPage()

    expect(await screen.findByText('3 courses, 1 published.')).toBeInTheDocument()
    const [web, sheets] = rows()
    expect(web).toHaveTextContent('Web Development')
    // The lead instructor is shown first, with the others counted.
    expect(within(web).getByRole('button', { name: 'Instructors for Web Development: Kwabena Asare, Efua Darko' })).toHaveTextContent('Kwabena Asare+1 more')
    expect(web).not.toHaveTextContent('Admin')
    expect(web).toHaveTextContent('14 Sep 2026 to 18 Dec 2026'.replace(/ 2026/g, new Date().getFullYear() === 2026 ? '' : ' 2026'))
    expect(web).toHaveTextContent('12 weeks')
    expect(web).toHaveTextContent('Published')
    expect(within(sheets).getByRole('button', { name: 'Assign an instructor to Spreadsheets' })).toHaveTextContent('Assign instructor')
    expect(sheets).toHaveTextContent('—')
    expect(sheets).toHaveTextContent('No summary yet')
    expect(sheets).toHaveTextContent('Draft')
    expect(within(web).getByRole('link', { name: 'Edit Web Development' })).toHaveAttribute('href', '/admin/courses/c1/edit')
    expect(within(web).getByRole('link', { name: 'Curriculum for Web Development' })).toHaveAttribute('href', '/admin/courses/c1/curriculum')
    expect(screen.getByRole('link', { name: 'New course' })).toHaveAttribute('href', '/admin/courses/new')
    expect(get).toHaveBeenCalledWith('/api/admin/courses')
  })

  it('shows Free instead of a price for a course tagged free', async () => {
    get.mockResolvedValue({ data: [{ ...courses[1], price: 0, is_free: true }, { ...courses[2], price: 0 }] } as never)
    renderPage()
    await screen.findByRole('table')

    const [tagged, untagged] = rows()
    expect(tagged).toHaveTextContent('Free')
    // A price of 0 on its own is not free: it is shown as the amount, which is how an admin sees the gap.
    expect(untagged).not.toHaveTextContent('Free')
  })

  it('understands a paginated reply', async () => {
    get.mockResolvedValue({ data: { data: courses, current_page: 1 } } as never)
    renderPage()

    expect(await screen.findByText('3 courses, 1 published.')).toBeInTheDocument()
  })

  it('filters by status and by text', async () => {
    get.mockResolvedValue({ data: courses } as never)
    renderPage()
    await screen.findByRole('table')

    await userEvent.selectOptions(screen.getByLabelText('Course status'), 'draft')
    expect(rows()).toHaveLength(1)
    expect(rows()[0]).toHaveTextContent('Spreadsheets')

    await userEvent.selectOptions(screen.getByLabelText('Course status'), 'all')
    await userEvent.type(screen.getByLabelText('Search courses'), 'retired')
    expect(rows()).toHaveLength(1)
    expect(rows()[0]).toHaveTextContent('Old Course')

    await userEvent.type(screen.getByLabelText('Search courses'), 'zzz')
    expect(screen.getByText('No courses match this filter.')).toBeInTheDocument()
  })

  it('says so when there are no courses', async () => {
    get.mockResolvedValue({ data: [] } as never)
    renderPage()

    expect(await screen.findByText('There are no courses yet.')).toBeInTheDocument()
  })

  it('reports a failed request, and can try again', async () => {
    get.mockRejectedValueOnce(new Error('offline'))
    renderPage()

    expect(await screen.findByRole('alert')).toHaveTextContent("couldn't load the courses")
    expect(screen.queryByText('There are no courses yet.')).not.toBeInTheDocument()

    get.mockResolvedValue({ data: courses } as never)
    await userEvent.click(screen.getByRole('button', { name: 'Try again' }))

    expect(await screen.findByRole('table')).toBeInTheDocument()
  })

  it('deletes a course after confirmation and removes its row', async () => {
    get.mockResolvedValue({ data: courses } as never)
    remove.mockResolvedValue({ data: {} } as never)
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    renderPage()
    await screen.findByRole('table')

    await userEvent.click(screen.getByRole('button', { name: 'Delete Old Course' }))

    expect(remove).toHaveBeenCalledWith('/api/courses/c3')
    expect(await screen.findByText('2 courses, 1 published.')).toBeInTheDocument()
    expect(screen.queryByText('Old Course')).not.toBeInTheDocument()
  })

  it('keeps the course and shows the reason when a delete fails', async () => {
    get.mockResolvedValue({ data: courses } as never)
    remove.mockRejectedValue({ isAxiosError: true, response: { status: 409, data: { message: 'Course has enrolments' } } })
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    renderPage()
    await screen.findByRole('table')

    await userEvent.click(screen.getByRole('button', { name: 'Delete Old Course' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('Course has enrolments')
    expect(screen.getByText('Old Course')).toBeInTheDocument()
  })

  it('does not delete when the confirmation is declined', async () => {
    get.mockResolvedValue({ data: courses } as never)
    vi.spyOn(window, 'confirm').mockReturnValue(false)
    renderPage()
    await screen.findByRole('table')

    await userEvent.click(screen.getByRole('button', { name: 'Delete Old Course' }))

    expect(remove).not.toHaveBeenCalled()
  })

  it('offers Publish on a draft and an archived course and Unpublish on a published one', async () => {
    get.mockResolvedValue({ data: courses } as never)
    renderPage()
    await screen.findByRole('table')

    expect(screen.getByRole('button', { name: 'Unpublish Web Development' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Publish Spreadsheets' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Publish Old Course' })).toBeInTheDocument()
  })

  it('publishes a draft at once and updates its status and the published count', async () => {
    get.mockResolvedValue({ data: courses } as never)
    put.mockResolvedValue({ data: {} } as never)
    renderPage()
    await screen.findByRole('table')

    await userEvent.click(screen.getByRole('button', { name: 'Publish Spreadsheets' }))

    expect(put).toHaveBeenCalledWith('/api/courses/c2', { status: 'published' })
    expect(await screen.findByText('3 courses, 2 published.')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Unpublish Spreadsheets' })).toBeInTheDocument()
  })

  it('unpublishes only after confirmation, which says enrolments are kept', async () => {
    get.mockResolvedValue({ data: courses } as never)
    put.mockResolvedValue({ data: {} } as never)
    const confirmed = vi.spyOn(window, 'confirm').mockReturnValue(true)
    renderPage()
    await screen.findByRole('table')

    await userEvent.click(screen.getByRole('button', { name: 'Unpublish Web Development' }))

    expect(confirmed).toHaveBeenCalledWith(expect.stringContaining('already enrolled keep their enrolment'))
    expect(put).toHaveBeenCalledWith('/api/courses/c1', { status: 'draft' })
    expect(await screen.findByText('3 courses, 0 published.')).toBeInTheDocument()
  })

  it('does not unpublish when the confirmation is declined', async () => {
    get.mockResolvedValue({ data: courses } as never)
    vi.spyOn(window, 'confirm').mockReturnValue(false)
    renderPage()
    await screen.findByRole('table')

    await userEvent.click(screen.getByRole('button', { name: 'Unpublish Web Development' }))

    expect(put).not.toHaveBeenCalled()
  })

  it('keeps the status and shows the reason when a change is refused', async () => {
    get.mockResolvedValue({ data: courses } as never)
    put.mockRejectedValue({ isAxiosError: true, response: { status: 422, data: { message: 'Not allowed right now.' } } })
    renderPage()
    await screen.findByRole('table')

    await userEvent.click(screen.getByRole('button', { name: 'Publish Spreadsheets' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('Not allowed right now.')
    expect(screen.getByText('3 courses, 1 published.')).toBeInTheDocument()
  })
})
