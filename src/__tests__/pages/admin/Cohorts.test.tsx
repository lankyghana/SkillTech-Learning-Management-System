import { beforeEach, describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { Cohorts } from '@/pages/admin/Cohorts'
import * as api from '@/services/adminApi'
import type { Cohort } from '@/types/adminApi'
import { apiFailure, page } from '../../helpers/adminFixtures'

vi.mock('@/services/adminApi', () => ({ listCohorts: vi.fn(), createCohort: vi.fn(), updateCohort: vi.fn() }))

const list = vi.mocked(api.listCohorts)
const create = vi.mocked(api.createCohort)

const cohort = (overrides: Partial<Cohort> = {}): Cohort => ({
  id: 'co1',
  code: '2027-JAN-WEB',
  name: 'January web',
  description: null,
  starts_on: '2027-01-11',
  ends_on: '2027-04-30',
  status: 'active',
  archived_at: null,
  courses_count: 2,
  enrollments_count: 14,
  ...overrides,
})

const renderAt = (path = '/admin/cohorts') =>
  render(
    <MemoryRouter initialEntries={[path]} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Routes>
        <Route path="/admin/cohorts" element={<Cohorts />} />
        <Route path="/admin/cohorts/:id" element={<p>cohort page</p>} />
      </Routes>
    </MemoryRouter>
  )

describe('Cohort list', () => {
  beforeEach(() => {
    list.mockReset().mockResolvedValue(page([cohort()]))
    create.mockReset()
  })

  it('shows a loading state, then name, code, period, counts and state', async () => {
    renderAt()
    expect(screen.getByText('Loading cohorts')).toBeInTheDocument()

    const row = within(await screen.findByRole('table')).getAllByRole('row')[1]
    expect(row).toHaveTextContent('January web')
    expect(row).toHaveTextContent('2027-JAN-WEB')
    expect(row).toHaveTextContent('11 Jan 2027 – 30 Apr 2027')
    expect(row).toHaveTextContent('14')
    expect(row).toHaveTextContent('Active')
    expect(within(row).getByRole('link', { name: 'January web' })).toHaveAttribute('href', '/admin/cohorts/co1')
  })

  it('asks for current cohorts first, and for archived ones only when chosen', async () => {
    renderAt()
    await screen.findByRole('table')
    // No status sent: the server leaves archived cohorts out.
    expect(list).toHaveBeenLastCalledWith({ search: '', status: '', page: 1, per_page: 25 }, expect.anything())

    await userEvent.click(screen.getByRole('button', { name: 'Archived' }))

    await waitFor(() => expect(list).toHaveBeenLastCalledWith({ search: '', status: 'archived', page: 1, per_page: 25 }, expect.anything()))
  })

  it('tells an empty platform from a filter that matches nothing', async () => {
    list.mockResolvedValue(page([]))
    renderAt()
    expect(await screen.findByText('There are no draft or active cohorts yet.')).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: 'Draft' }))

    expect(await screen.findByText('No cohort matches these filters.')).toBeInTheDocument()
  })

  it('shows a failure with a way to try again', async () => {
    list.mockRejectedValueOnce(apiFailure(500, { message: 'Server error' }))
    renderAt()

    await userEvent.click(await screen.findByRole('button', { name: 'Try again' }))

    expect(await screen.findByRole('table')).toBeInTheDocument()
  })

  it('offers no way to delete a cohort', async () => {
    renderAt()
    await screen.findByRole('table')

    expect(screen.queryByRole('button', { name: /delete/i })).not.toBeInTheDocument()
  })

  it('creates a cohort and opens it', async () => {
    create.mockResolvedValue({ ...cohort({ id: 'new', status: 'draft' }), courses: [] })
    renderAt()
    await userEvent.click(screen.getByRole('button', { name: 'New cohort' }))
    const dialog = screen.getByRole('dialog')
    const save = within(dialog).getByRole('button', { name: 'Create cohort' })
    expect(save).toBeDisabled()

    await userEvent.type(within(dialog).getByLabelText('Code'), '2027-may-web')
    await userEvent.type(within(dialog).getByLabelText('Name'), 'May web')
    await userEvent.type(within(dialog).getByLabelText('Starts on'), '2027-05-03')
    await userEvent.click(save)

    expect(create).toHaveBeenCalledWith({ code: '2027-MAY-WEB', name: 'May web', starts_on: '2027-05-03', ends_on: null, description: null })
    expect(await screen.findByText('cohort page')).toBeInTheDocument()
  })

  it('will not send an end date before the start', async () => {
    renderAt()
    await userEvent.click(screen.getByRole('button', { name: 'New cohort' }))
    const dialog = screen.getByRole('dialog')

    await userEvent.type(within(dialog).getByLabelText('Code'), 'A1')
    await userEvent.type(within(dialog).getByLabelText('Name'), 'A')
    await userEvent.type(within(dialog).getByLabelText('Starts on'), '2027-05-03')
    await userEvent.type(within(dialog).getByLabelText(/Ends on/), '2027-05-01')

    expect(dialog).toHaveTextContent('The end date must be on or after the start date.')
    expect(within(dialog).getByRole('button', { name: 'Create cohort' })).toBeDisabled()
  })

  it('keeps the form open and shows why the server refused it', async () => {
    create.mockRejectedValue(apiFailure(422, { message: 'Invalid', errors: { code: ['Another cohort already uses this code.'] } }))
    renderAt()
    await userEvent.click(screen.getByRole('button', { name: 'New cohort' }))
    const dialog = screen.getByRole('dialog')

    await userEvent.type(within(dialog).getByLabelText('Code'), 'A1')
    await userEvent.type(within(dialog).getByLabelText('Name'), 'A')
    await userEvent.type(within(dialog).getByLabelText('Starts on'), '2027-05-03')
    await userEvent.click(within(dialog).getByRole('button', { name: 'Create cohort' }))

    expect(await within(dialog).findByRole('alert')).toHaveTextContent('Another cohort already uses this code.')
    expect(within(dialog).getByLabelText('Name')).toHaveValue('A')
  })
})
