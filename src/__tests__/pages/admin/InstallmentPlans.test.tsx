import { beforeEach, describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom'
import { InstallmentPlans } from '@/pages/admin/InstallmentPlans'
import apiClient from '@/services/apiClient'
import * as api from '@/services/adminApi'
import { apiFailure, page, plan } from '../../helpers/adminFixtures'

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn() } }))
vi.mock('@/services/adminApi', () => ({ listPlans: vi.fn() }))

const list = vi.mocked(api.listPlans)
const get = vi.mocked(apiClient.get)

const Where = () => <p data-testid="where">{useLocation().pathname + useLocation().search}</p>

const renderAt = (path = '/admin/installment-plans') =>
  render(
    <MemoryRouter initialEntries={[path]} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Routes>
        <Route path="/admin/installment-plans" element={<><InstallmentPlans /><Where /></>} />
        <Route path="/admin/installment-plans/:id" element={<p>editor page</p>} />
      </Routes>
    </MemoryRouter>
  )

const rows = () => within(screen.getByRole('table')).getAllByRole('row').slice(1)

describe('Installment plans list', () => {
  beforeEach(() => {
    list.mockReset().mockResolvedValue(page([plan()]) as never)
    get.mockReset().mockResolvedValue({ data: [{ id: 'c1', title: 'Data Analysis', price: 1000, currency: 'GHS', status: 'published' }] })
  })

  it('shows a loading state, not an empty list', () => {
    list.mockReturnValue(new Promise(() => {}) as never)
    renderAt()

    expect(screen.getByText('Loading installment plans')).toBeInTheDocument()
    expect(screen.queryByText('There are no installment plans yet.')).not.toBeInTheDocument()
  })

  it('lists name, course, total in its currency, installments, how many enrolments hold it, and status', async () => {
    list.mockResolvedValue(page([plan({ status: 'active', issued_count: 4, version: 2 })]) as never)
    renderAt()

    const [row] = await waitFor(() => {
      const found = rows()
      expect(found).toHaveLength(1)
      return found
    })
    expect(row).toHaveTextContent('Three part plan')
    expect(row).toHaveTextContent('Version 2')
    expect(row).toHaveTextContent('Data Analysis')
    expect(row).toHaveTextContent(/1,000/)
    expect(row).toHaveTextContent('3')
    expect(row).toHaveTextContent('4 enrolments')
    expect(row).toHaveTextContent('Active')
    expect(within(row).getByRole('link', { name: 'Three part plan' })).toHaveAttribute('href', '/admin/installment-plans/pl1')
  })

  it('says “1 enrolment” in the singular', async () => {
    list.mockResolvedValue(page([plan({ issued_count: 1 })]) as never)
    renderAt()

    expect((await screen.findByRole('table'))).toHaveTextContent('1 enrolment')
    expect(screen.getByRole('table')).not.toHaveTextContent('1 enrolments')
  })

  it('flags a plan that no longer adds up to its course fee', async () => {
    list.mockResolvedValue(page([plan({ reconciles: false })]) as never)
    renderAt()

    expect(await screen.findByText('Out of sync')).toBeInTheDocument()
  })

  it('links to a new plan, and offers no delete', async () => {
    renderAt()
    await screen.findByRole('table')

    expect(screen.getByRole('link', { name: 'New plan' })).toHaveAttribute('href', '/admin/installment-plans/new')
    expect(screen.queryByRole('button', { name: /delete|remove/i })).not.toBeInTheDocument()
  })

  it('asks for the first page, 25 at a time', async () => {
    renderAt()
    await screen.findByRole('table')

    expect(list).toHaveBeenLastCalledWith({ search: '', status: '', course_id: '', page: 1, per_page: 25 }, expect.anything())
  })

  it('applies a status filter, keeps it in the address and goes back to page 1', async () => {
    renderAt('/admin/installment-plans?page=2')
    await screen.findByRole('table')

    await userEvent.click(screen.getByRole('button', { name: 'Retired' }))

    await waitFor(() => expect(list).toHaveBeenLastCalledWith(expect.objectContaining({ status: 'retired', page: 1 }), expect.anything()))
    expect(screen.getByTestId('where')).toHaveTextContent('/admin/installment-plans?status=retired')
  })

  it('filters by course', async () => {
    renderAt()
    await screen.findByRole('table')
    await waitFor(() => expect(within(screen.getByLabelText('Course')).getByRole('option', { name: 'Data Analysis' })).toBeInTheDocument())

    await userEvent.selectOptions(screen.getByLabelText('Course'), 'c1')

    await waitFor(() => expect(list).toHaveBeenLastCalledWith(expect.objectContaining({ course_id: 'c1' }), expect.anything()))
  })

  it('searches after typing pauses, not on every key', async () => {
    renderAt()
    await screen.findByRole('table')
    list.mockClear()

    await userEvent.type(screen.getByLabelText('Search plans'), 'three')
    expect(list).not.toHaveBeenCalled()

    await waitFor(() => expect(list).toHaveBeenLastCalledWith(expect.objectContaining({ search: 'three' }), expect.anything()), { timeout: 2000 })
  })

  it('says so when a filter matches nothing, and when there are no plans at all', async () => {
    list.mockResolvedValue(page([]) as never)
    renderAt('/admin/installment-plans?status=draft')
    expect(await screen.findByText('No plan matches these filters.')).toBeInTheDocument()

    renderAt()
    expect(await screen.findByText('There are no installment plans yet.')).toBeInTheDocument()
  })

  it('shows the error and tries again', async () => {
    list.mockRejectedValueOnce(apiFailure(500, { message: 'Database is down' }))
    renderAt()

    expect(await screen.findByRole('alert')).toHaveTextContent('Database is down')
    await userEvent.click(screen.getByRole('button', { name: 'Try again' }))

    expect(await screen.findByRole('table')).toBeInTheDocument()
  })
})
