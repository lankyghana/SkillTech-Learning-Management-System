import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { InstallmentPlanEditor } from '@/pages/admin/InstallmentPlanEditor'
import apiClient from '@/services/apiClient'
import * as api from '@/services/adminApi'
import { apiFailure, plan } from '../../helpers/adminFixtures'

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn() } }))
vi.mock('@/services/adminApi', () => ({ getPlan: vi.fn(), createPlan: vi.fn(), updatePlan: vi.fn(), setPlanState: vi.fn() }))

const getOne = vi.mocked(api.getPlan)
const create = vi.mocked(api.createPlan)
const update = vi.mocked(api.updatePlan)
const setState = vi.mocked(api.setPlanState)
const get = vi.mocked(apiClient.get)

const renderAt = (path: string) =>
  render(
    <MemoryRouter initialEntries={[path]} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Routes>
        <Route path="/admin/installment-plans/:id" element={<InstallmentPlanEditor />} />
        <Route path="/admin/installment-plans" element={<p>list page</p>} />
      </Routes>
    </MemoryRouter>
  )

const fill = async (index: number, amount: string, due: string) => {
  const amountBox = screen.getByLabelText(`Installment ${index} amount`)
  await userEvent.clear(amountBox)
  await userEvent.type(amountBox, amount)
  fireEvent.change(screen.getByLabelText(`Installment ${index} due date`), { target: { value: due } })
}

describe('Installment plan editor: new plan', () => {
  beforeEach(() => {
    create.mockReset().mockResolvedValue(plan({ id: 'new-1' }) as never)
    // After saving, the page opens the new plan, which is then read.
    getOne.mockReset().mockResolvedValue(plan({ id: 'new-1' }))
    get.mockReset().mockResolvedValue({
      data: [
        { id: 'c1', title: 'Data Analysis', price: 1000, currency: 'GHS', status: 'published' },
        { id: 'c2', title: 'Free Workshop', price: 0, currency: 'GHS', status: 'published' },
      ],
    })
  })

  const choose = async () => {
    renderAt('/admin/installment-plans/new')
    await waitFor(() => expect(screen.getByRole('option', { name: /Data Analysis/ })).toBeInTheDocument())
    await userEvent.selectOptions(screen.getByLabelText('Course'), 'c1')
  }

  it('offers only courses that charge a fee', async () => {
    renderAt('/admin/installment-plans/new')

    await waitFor(() => expect(screen.getByRole('option', { name: /Data Analysis/ })).toBeInTheDocument())
    expect(screen.queryByRole('option', { name: /Free Workshop/ })).not.toBeInTheDocument()
  })

  it('cannot be created until it is complete, and says what is missing', async () => {
    await choose()
    const submit = screen.getByRole('button', { name: 'Create plan' })
    expect(submit).toBeDisabled()

    await userEvent.type(screen.getByLabelText('Name'), 'Two part plan')
    await fill(1, '600', '2027-01-01')
    expect(submit).toBeDisabled()
    expect(screen.getByText('Every installment needs a due date.')).toBeInTheDocument()
    expect(screen.getByText('Every installment needs an amount above zero, with at most two decimals.')).toBeInTheDocument()
  })

  it('shows how much of the fee is still to allocate, then enables saving when it adds up exactly', async () => {
    await choose()
    await userEvent.type(screen.getByLabelText('Name'), 'Two part plan')
    await fill(1, '600', '2027-01-01')
    await fill(2, '300', '2027-02-01')

    expect(screen.getByText(/100.*still to allocate/)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Create plan' })).toBeDisabled()

    await fill(2, '400', '2027-02-01')

    expect(screen.queryByText(/still to allocate|over the fee/)).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Create plan' })).toBeEnabled()
  })

  it('says when the installments are over the fee', async () => {
    await choose()
    await fill(1, '700', '2027-01-01')
    await fill(2, '400', '2027-02-01')

    expect(screen.getByText(/100.*over the fee/)).toBeInTheDocument()
  })

  it('refuses due dates that are not in order', async () => {
    await choose()
    await userEvent.type(screen.getByLabelText('Name'), 'Backwards')
    await fill(1, '600', '2027-02-01')
    await fill(2, '400', '2027-01-01')

    expect(screen.getByText('Due dates must be in order, each later than the one before.')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Create plan' })).toBeDisabled()
  })

  it('splits the fee evenly, with the odd cent on the first installment, and leaves dates to be filled in', async () => {
    await choose()
    await userEvent.clear(screen.getByLabelText('Split evenly into'))
    await userEvent.type(screen.getByLabelText('Split evenly into'), '3')
    await userEvent.click(screen.getByRole('button', { name: 'Split' }))

    expect(screen.getByLabelText('Installment 1 amount')).toHaveValue('333.34')
    expect(screen.getByLabelText('Installment 2 amount')).toHaveValue('333.33')
    expect(screen.getByLabelText('Installment 3 amount')).toHaveValue('333.33')
    expect(screen.getByLabelText('Installment 3 due date')).toHaveValue('')
  })

  it('adds and removes installments, but never goes below two', async () => {
    await choose()
    await userEvent.click(screen.getByRole('button', { name: 'Add an installment' }))
    expect(screen.getByLabelText('Installment 3 amount')).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: 'Remove installment 3' }))
    expect(screen.queryByLabelText('Installment 3 amount')).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Remove installment 1' })).toBeDisabled()
    expect(screen.getByRole('button', { name: 'Remove installment 2' })).toBeDisabled()
  })

  it('sends the course, name, grace days and items in minor units, and opens the new plan', async () => {
    await choose()
    await userEvent.type(screen.getByLabelText('Name'), '  Two part plan ')
    await userEvent.type(screen.getByLabelText('Grace days'), '7')
    await fill(1, '600', '2027-01-01')
    await fill(2, '400', '2027-02-01')
    await userEvent.click(screen.getByRole('button', { name: 'Create plan' }))

    await waitFor(() =>
      expect(create).toHaveBeenCalledWith({
        course_id: 'c1',
        name: 'Two part plan',
        grace_days: 7,
        items: [
          { amount_minor: 60000, due_on: '2027-01-01' },
          { amount_minor: 40000, due_on: '2027-02-01' },
        ],
      })
    )
  })

  it('leaves grace days out when blank, so the platform default applies, and sends no currency or total', async () => {
    await choose()
    await userEvent.type(screen.getByLabelText('Name'), 'Defaults')
    await fill(1, '600', '2027-01-01')
    await fill(2, '400', '2027-02-01')
    await userEvent.click(screen.getByRole('button', { name: 'Create plan' }))

    await waitFor(() => expect(create).toHaveBeenCalled())
    const body = create.mock.calls[0][0] as unknown as Record<string, unknown>
    expect(Object.keys(body).sort()).toEqual(['course_id', 'items', 'name'])
  })

  it('shows every message the API gives when it refuses the plan', async () => {
    create.mockRejectedValue(apiFailure(422, { message: 'The plan is invalid.', errors: { items: ['The installments must add up to the course fee.'] } }))
    await choose()
    await userEvent.type(screen.getByLabelText('Name'), 'Refused')
    await fill(1, '600', '2027-01-01')
    await fill(2, '400', '2027-02-01')
    await userEvent.click(screen.getByRole('button', { name: 'Create plan' }))

    const alert = await screen.findByRole('alert')
    expect(alert).toHaveTextContent('add up to the course fee')
    expect(screen.getByRole('button', { name: 'Create plan' })).toBeEnabled()
  })

  it('rejects grace days outside 0 to 90', async () => {
    await choose()
    await userEvent.type(screen.getByLabelText('Grace days'), '120')

    expect(screen.getByText('Enter a whole number from 0 to 90.')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Create plan' })).toBeDisabled()
  })
})

describe('Installment plan editor: existing plan', () => {
  beforeEach(() => {
    getOne.mockReset().mockResolvedValue(plan({ status: 'draft' }))
    update.mockReset().mockResolvedValue(plan({ status: 'draft', version: 2 }))
    setState.mockReset().mockResolvedValue(plan({ status: 'active' }))
    get.mockReset().mockResolvedValue({ data: [] })
  })

  it('shows the plan with its status, version and how many enrolments it was issued to', async () => {
    getOne.mockResolvedValue(plan({ status: 'active', version: 3, issued_count: 2 }))
    renderAt('/admin/installment-plans/pl1')

    expect(await screen.findByRole('heading', { name: 'Three part plan' })).toBeInTheDocument()
    expect(screen.getByText(/Version 3 · issued to 2 enrolments/)).toBeInTheDocument()
    expect(screen.getByLabelText('Installment 1 amount')).toHaveValue('400.00')
    expect(screen.getByLabelText('Installment 3 due date')).toHaveValue('2027-02-28')
  })

  it('shows the course and currency as fixed, with no way to change them', async () => {
    renderAt('/admin/installment-plans/pl1')
    await screen.findByRole('heading', { name: 'Three part plan' })

    expect(screen.getByText(/cannot be changed after a plan is created/)).toBeInTheDocument()
    expect(screen.queryByRole('combobox', { name: 'Course' })).not.toBeInTheDocument()
  })

  it('saves changes without the course or currency', async () => {
    renderAt('/admin/installment-plans/pl1')
    await screen.findByRole('heading', { name: 'Three part plan' })
    await userEvent.clear(screen.getByLabelText('Name'))
    await userEvent.type(screen.getByLabelText('Name'), 'Renamed')
    await userEvent.click(screen.getByRole('button', { name: 'Save changes' }))

    await waitFor(() => expect(update).toHaveBeenCalled())
    const [id, body] = update.mock.calls[0] as unknown as [string, Record<string, unknown>]
    expect(id).toBe('pl1')
    expect(body).toMatchObject({ name: 'Renamed', grace_days: 5 })
    expect(Object.keys(body)).not.toContain('course_id')
    expect(Object.keys(body)).not.toContain('currency')
    expect(await screen.findByText('Plan saved.')).toBeInTheDocument()
    await waitFor(() => expect(getOne).toHaveBeenCalledTimes(2))
  })

  it('warns that changing an active plan raises its version and leaves issued schedules alone', async () => {
    getOne.mockResolvedValue(plan({ status: 'active' }))
    renderAt('/admin/installment-plans/pl1')

    expect(await screen.findByText(/raises its version. Schedules already issued to enrolments are not touched/)).toBeInTheDocument()
  })

  it('does not show that warning for a draft', async () => {
    renderAt('/admin/installment-plans/pl1')
    await screen.findByRole('heading', { name: 'Three part plan' })

    expect(screen.queryByText(/raises its version/)).not.toBeInTheDocument()
  })

  it('activates a draft, then reads the plan again', async () => {
    renderAt('/admin/installment-plans/pl1')
    await screen.findByRole('heading', { name: 'Three part plan' })
    await userEvent.click(screen.getByRole('button', { name: 'Activate' }))

    await waitFor(() => expect(setState).toHaveBeenCalledWith('pl1', 'active'))
    await waitFor(() => expect(getOne).toHaveBeenCalledTimes(2))
  })

  it('retires an active plan, and says plans are never deleted', async () => {
    getOne.mockResolvedValue(plan({ status: 'active' }))
    renderAt('/admin/installment-plans/pl1')
    await userEvent.click(await screen.findByRole('button', { name: 'Retire' }))

    await waitFor(() => expect(setState).toHaveBeenCalledWith('pl1', 'retired'))
    // Let the page read the plan again before the test ends.
    await waitFor(() => expect(getOne).toHaveBeenCalledTimes(2))
    expect(screen.getByText(/Plans are never deleted/)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /delete/i })).not.toBeInTheDocument()
  })

  it('offers to activate a retired plan', async () => {
    getOne.mockResolvedValue(plan({ status: 'retired' }))
    renderAt('/admin/installment-plans/pl1')

    expect(await screen.findByRole('button', { name: 'Activate' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Retire' })).not.toBeInTheDocument()
  })

  it('shows the API’s refusal to activate a plan that does not add up', async () => {
    setState.mockRejectedValue(apiFailure(409, { code: 'PLAN_OUT_OF_SYNC', message: 'The plan no longer adds up to the course fee.' }))
    renderAt('/admin/installment-plans/pl1')
    await userEvent.click(await screen.findByRole('button', { name: 'Activate' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('no longer adds up')
  })

  it('warns when the plan is out of sync with the course fee, and keeps what is typed', async () => {
    getOne.mockResolvedValue(plan({ reconciles: false, course: { id: 'c1', title: 'Data Analysis', fee_minor: 120000 } }))
    renderAt('/admin/installment-plans/pl1')

    expect(await screen.findByText(/no longer adds up\. Adjust the installments/)).toBeInTheDocument()
    expect(screen.getByText(/200.*still to allocate/)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Save changes' })).toBeDisabled()
  })

  it('says when the plan does not exist', async () => {
    getOne.mockRejectedValue(apiFailure(404, { message: 'No query results' }))
    renderAt('/admin/installment-plans/nope')

    expect(await screen.findByRole('heading', { name: 'Plan not found' })).toBeInTheDocument()
  })

  it('shows a failed load with a way to try again', async () => {
    getOne.mockRejectedValueOnce(apiFailure(500, { message: 'Server error' }))
    renderAt('/admin/installment-plans/pl1')

    expect(await screen.findByRole('alert')).toHaveTextContent('Server error')
    await userEvent.click(screen.getByRole('button', { name: 'Try again' }))
    expect(await screen.findByRole('heading', { name: 'Three part plan' })).toBeInTheDocument()
  })
})
