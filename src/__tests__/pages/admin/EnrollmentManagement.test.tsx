import { beforeEach, describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom'
import { EnrollmentManagement } from '@/pages/admin/EnrollmentManagement'
import apiClient from '@/services/apiClient'
import * as api from '@/services/adminApi'
import { apiFailure, enrollment, page } from '../../helpers/adminFixtures'

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn() } }))
vi.mock('@/services/adminApi', () => ({ listEnrollments: vi.fn(), createEnrollment: vi.fn() }))

const list = vi.mocked(api.listEnrollments)
const create = vi.mocked(api.createEnrollment)
const get = vi.mocked(apiClient.get)

const Where = () => <p data-testid="where">{useLocation().pathname + useLocation().search}</p>

const renderAt = (path = '/admin/enrollments') =>
  render(
    <MemoryRouter initialEntries={[path]} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Routes>
        <Route path="/admin/enrollments" element={<><EnrollmentManagement /><Where /></>} />
        <Route path="/admin/enrollments/:id" element={<p>detail page</p>} />
      </Routes>
    </MemoryRouter>
  )

const rows = () => within(screen.getByRole('table')).getAllByRole('row').slice(1)

describe('Enrolments list', () => {
  beforeEach(() => {
    list.mockReset().mockResolvedValue(page([enrollment()]) as never)
    create.mockReset()
    get.mockReset().mockImplementation(async (url: string) => {
      if (url === '/api/admin/courses') return { data: [{ id: 'c1', title: 'Data Analysis', price: 1000, currency: 'GHS', status: 'published' }, { id: 'c2', title: 'Draft Course', price: 5, currency: 'GHS', status: 'draft' }] }
      if (url === '/api/users') return { data: [{ id: 12, name: 'Ama Mensah', email: 'ama@example.com', role: 'student', full_name: null }, { id: 3, name: 'Amos Admin', email: 'amos@example.com', role: 'admin', full_name: null }] }
      return { data: [] }
    })
  })

  it('shows a loading state, not an empty list', () => {
    list.mockReturnValue(new Promise(() => {}) as never)
    renderAt()

    expect(screen.getByText('Loading enrolments')).toBeInTheDocument()
    expect(screen.queryByText('There are no enrolments yet.')).not.toBeInTheDocument()
  })

  it('lists the student, course, status, paid and balance in the course currency, and links to the enrolment', async () => {
    list.mockResolvedValue(page([enrollment({ access: { withdrawn: false, overdue: true, manually_restricted: false } })]) as never)
    renderAt()

    const [row] = await waitFor(() => {
      const found = rows()
      expect(found).toHaveLength(1)
      return found
    })
    expect(row).toHaveTextContent('Ama Mensah')
    expect(row).toHaveTextContent('ama@example.com')
    expect(row).toHaveTextContent('Data Analysis')
    expect(row).toHaveTextContent('Active')
    expect(row).toHaveTextContent('Overdue')
    expect(row).toHaveTextContent(/400/)
    expect(row).toHaveTextContent(/1,000/)
    expect(row).toHaveTextContent(/600/)
    expect(within(row).getByRole('link', { name: 'Ama Mensah' })).toHaveAttribute('href', '/admin/enrollments/e1')
    expect(screen.getByText('1 in total.')).toBeInTheDocument()
  })

  it('asks for the first page, newest first, 25 at a time', async () => {
    renderAt()
    await screen.findByRole('table')

    expect(list).toHaveBeenLastCalledWith({ search: '', status: '', balance: '', access: '', course_id: '', sort: 'enrolled_at', direction: 'desc', page: 1, per_page: 25 }, expect.anything())
  })

  it('starts from the filters in the address, so a link from the payments page lands on the right list', async () => {
    renderAt('/admin/enrollments?balance=outstanding&course_id=c1&status=active')
    await screen.findByRole('table')

    expect(list).toHaveBeenLastCalledWith(expect.objectContaining({ balance: 'outstanding', course_id: 'c1', status: 'active' }), expect.anything())
    expect(screen.getByLabelText('Balance')).toHaveValue('outstanding')
    expect(screen.getByRole('button', { name: 'Active' })).toHaveAttribute('aria-pressed', 'true')
  })

  it('applies a status filter, keeps it in the address and goes back to page 1', async () => {
    renderAt('/admin/enrollments?page=3')
    await screen.findByRole('table')

    await userEvent.click(screen.getByRole('button', { name: 'Withdrawn' }))

    await waitFor(() => expect(list).toHaveBeenLastCalledWith(expect.objectContaining({ status: 'withdrawn', page: 1 }), expect.anything()))
    expect(screen.getByTestId('where')).toHaveTextContent('/admin/enrollments?status=withdrawn')
  })

  it('searches after typing pauses, not on every key', async () => {
    renderAt()
    await screen.findByRole('table')
    list.mockClear()

    await userEvent.type(screen.getByLabelText('Search enrolments'), 'ama')
    expect(list).not.toHaveBeenCalled()

    await waitFor(() => expect(list).toHaveBeenLastCalledWith(expect.objectContaining({ search: 'ama' }), expect.anything()), { timeout: 2000 })
  })

  it('says so when a filter matches nothing, and when there are no enrolments at all', async () => {
    list.mockResolvedValue(page([]) as never)
    renderAt('/admin/enrollments?status=completed')
    expect(await screen.findByText('No enrolments match these filters.')).toBeInTheDocument()

    renderAt()
    expect(await screen.findByText('There are no enrolments yet.')).toBeInTheDocument()
  })

  it('shows the error and tries again', async () => {
    list.mockRejectedValueOnce(apiFailure(500, { message: 'Database is down' }))
    renderAt()

    expect(await screen.findByRole('alert')).toHaveTextContent('Database is down')
    await userEvent.click(screen.getByRole('button', { name: 'Try again' }))

    expect(await screen.findByRole('table')).toBeInTheDocument()
  })

  it('pages through the results', async () => {
    list.mockResolvedValue(page([enrollment()], { total: 60, last_page: 3, current_page: 1 }) as never)
    renderAt()
    await screen.findByRole('table')

    await userEvent.click(screen.getByRole('button', { name: 'Next page' }))

    await waitFor(() => expect(list).toHaveBeenLastCalledWith(expect.objectContaining({ page: 2 }), expect.anything()))
  })

  describe('enrolling a student', () => {
    const open = async () => {
      renderAt()
      await screen.findByRole('table')
      await userEvent.click(screen.getByRole('button', { name: 'Enrol a student' }))
      return screen.getByRole('dialog', { name: 'Enrol a student' })
    }

    it('sends only the student, course, deadline and reason, and opens the new enrolment', async () => {
      create.mockResolvedValue(enrollment({ id: 'new-1' }) as never)
      const dialog = await open()

      await userEvent.type(within(dialog).getByLabelText('Student'), 'am')
      // Only students are offered, not the administrator the search also found.
      const choice = await within(dialog).findByRole('option', { name: /Ama Mensah/ })
      expect(within(dialog).queryByRole('option', { name: /Amos Admin/ })).not.toBeInTheDocument()
      await userEvent.click(choice)

      // Draft courses are not offered.
      await waitFor(() => expect(within(dialog).getByRole('option', { name: /Data Analysis/ })).toBeInTheDocument())
      expect(within(dialog).queryByRole('option', { name: /Draft Course/ })).not.toBeInTheDocument()
      await userEvent.selectOptions(within(dialog).getByLabelText('Course'), 'c1')
      await userEvent.type(within(dialog).getByLabelText(/Pay by/), '2027-03-01')

      const submit = within(dialog).getByRole('button', { name: 'Enrol student' })
      expect(submit).toBeDisabled()
      await userEvent.type(within(dialog).getByLabelText('Reason'), 'Paid cash at the office')
      expect(submit).toBeEnabled()
      await userEvent.click(submit)

      await waitFor(() => expect(create).toHaveBeenCalledWith({ student_id: 12, course_id: 'c1', payment_deadline: '2027-03-01', reason: 'Paid cash at the office' }))
      expect(await screen.findByText('detail page')).toBeInTheDocument()
    })

    it('points to the existing enrolment when the student is already enrolled', async () => {
      create.mockRejectedValue(apiFailure(409, { code: 'ALREADY_ENROLLED', message: 'This student is already enrolled in the course.', enrollment_id: 'old-1' }))
      const dialog = await open()
      await userEvent.type(within(dialog).getByLabelText('Student'), 'am')
      await userEvent.click(await within(dialog).findByRole('option', { name: /Ama Mensah/ }))
      await waitFor(() => expect(within(dialog).getByRole('option', { name: /Data Analysis/ })).toBeInTheDocument())
      await userEvent.selectOptions(within(dialog).getByLabelText('Course'), 'c1')
      await userEvent.type(within(dialog).getByLabelText('Reason'), 'Second try')
      await userEvent.click(within(dialog).getByRole('button', { name: 'Enrol student' }))

      expect(await within(dialog).findByRole('alert')).toHaveTextContent('already enrolled')
      expect(within(dialog).getByRole('link', { name: 'Open that enrolment' })).toHaveAttribute('href', '/admin/enrollments/old-1')
      expect(within(dialog).getByRole('button', { name: 'Enrol student' })).toBeEnabled()
    })

    it('closes on Escape without enrolling anyone', async () => {
      const dialog = await open()
      expect(dialog).toBeInTheDocument()

      await userEvent.keyboard('{Escape}')

      expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
      expect(create).not.toHaveBeenCalled()
    })
  })
})
