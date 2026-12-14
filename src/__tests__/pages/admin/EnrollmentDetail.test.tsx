import { beforeEach, describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { EnrollmentDetail } from '@/pages/admin/EnrollmentDetail'
import * as api from '@/services/adminApi'
import { apiFailure, enrollmentDetail, page, payment, plan } from '../../helpers/adminFixtures'

vi.mock('@/services/adminApi', () => ({ getEnrollment: vi.fn(), changeEnrollmentStatus: vi.fn(), issueInstallments: vi.fn(), listPlans: vi.fn(), deleteEnrollment: vi.fn() }))

const getOne = vi.mocked(api.getEnrollment)
const change = vi.mocked(api.changeEnrollmentStatus)
const issue = vi.mocked(api.issueInstallments)
const plans = vi.mocked(api.listPlans)
const remove = vi.mocked(api.deleteEnrollment)

const renderPage = (id = 'e1') =>
  render(
    <MemoryRouter initialEntries={[`/admin/enrollments/${id}`]} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Routes>
        <Route path="/admin/enrollments/:id" element={<EnrollmentDetail />} />
        <Route path="/admin/enrollments" element={<p>list page</p>} />
      </Routes>
    </MemoryRouter>
  )

const installment = (overrides = {}) => ({
  id: 'i1', sequence: 1, amount_minor: 40000, paid_minor: 40000, outstanding_minor: 0, currency: 'GHS',
  due_on: '2026-12-31', grace_ends_on: '2027-01-05', status: 'paid' as const, ...overrides,
})

const buttonsNamed = (...names: string[]) => names.map((name) => screen.queryByRole('button', { name }))

describe('Enrolment detail', () => {
  beforeEach(() => {
    getOne.mockReset().mockResolvedValue(enrollmentDetail())
    change.mockReset().mockResolvedValue(enrollmentDetail() as never)
    issue.mockReset().mockResolvedValue([] as never)
    remove.mockReset().mockResolvedValue({ message: 'Enrolment deleted.' })
    plans.mockReset().mockResolvedValue(page([plan({ id: 'pl1', status: 'active' })]) as never)
  })

  it('shows the price, what was paid and the balance in the course currency', async () => {
    renderPage()

    expect(await screen.findByRole('heading', { name: 'Ama Mensah' })).toBeInTheDocument()
    const summary = screen.getByRole('region', { name: 'Summary' })
    expect(within(summary).getByText('Course price').nextSibling).toHaveTextContent(/1,000/)
    expect(within(summary).getByText('Paid').nextSibling).toHaveTextContent(/400/)
    expect(within(summary).getByText('Balance').nextSibling).toHaveTextContent(/600/)
    expect(summary).toHaveTextContent('in GHS, the course’s currency')
  })

  it('lists the payments, each linking to the payment', async () => {
    getOne.mockResolvedValue(enrollmentDetail({ payments: [payment({ id: 'p9', reference: 'ref-nine', status: 'failed' })] }))
    renderPage()

    const region = await screen.findByRole('region', { name: 'Payments' })
    expect(within(region).getByRole('link', { name: 'ref-nine' })).toHaveAttribute('href', '/admin/payments/p9')
    expect(region).toHaveTextContent('Failed')
  })

  it('shows the installment schedule, or says none was issued', async () => {
    getOne.mockResolvedValue(enrollmentDetail({ installments: [installment(), installment({ id: 'i2', sequence: 2, paid_minor: 0, outstanding_minor: 30000, amount_minor: 30000, status: 'overdue' })] }))
    renderPage()

    const region = await screen.findByRole('region', { name: 'Installments' })
    expect(within(region).getAllByRole('row')).toHaveLength(3)
    expect(region).toHaveTextContent('Overdue')
    expect(region).toHaveTextContent('never changes the balance')
  })

  it.each([
    ['pending', ['Withdraw'], ['Reinstate', 'Mark completed']],
    ['active', ['Withdraw', 'Mark completed'], ['Reinstate']],
    ['withdrawn', ['Reinstate'], ['Withdraw', 'Mark completed']],
    ['completed', [], ['Withdraw', 'Reinstate', 'Mark completed']],
  ] as const)('offers only the moves the API allows from %s', async (status, offered, hidden) => {
    getOne.mockResolvedValue(enrollmentDetail({ status }))
    renderPage()
    await screen.findByRole('heading', { name: 'Ama Mensah' })

    offered.forEach((name) => expect(screen.getByRole('button', { name })).toBeInTheDocument())
    expect(buttonsNamed(...hidden).every((button) => button === null)).toBe(true)
  })

  it('offers no way to edit amounts or mark paid, and no delete for an enrolment with records', async () => {
    renderPage()
    await screen.findByRole('heading', { name: 'Ama Mensah' })

    expect(screen.queryByRole('button', { name: /delete|remove|mark paid|edit/i })).not.toBeInTheDocument()
  })

  describe('deleting an enrolment made by mistake', () => {
    const unused = () =>
      enrollmentDetail({ status: 'pending', payment_status: 'pending', activated_at: null, withdrawn_at: null, completed_at: null, amount_paid: 0, paid_minor: 0, payments: [], installments: [] })

    it('is offered only while nothing is attached, and asks before deleting', async () => {
      getOne.mockResolvedValue(unused())
      renderPage()

      await userEvent.click(await screen.findByRole('button', { name: 'Delete' }))
      expect(remove).not.toHaveBeenCalled()
      await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Delete enrolment' }))

      expect(remove).toHaveBeenCalledWith('e1')
      expect(await screen.findByText('list page')).toBeInTheDocument()
    })

    it('is not offered once there is a payment, a schedule or any history', async () => {
      for (const changes of [{ payments: [payment()] }, { installments: [installment()] }, { activated_at: '2026-12-01T09:00:00Z' }, { amount_paid: 10 }, { status: 'withdrawn' as const }]) {
        getOne.mockResolvedValue({ ...unused(), ...changes } as never)
        const view = renderPage()
        await screen.findByRole('heading', { name: 'Ama Mensah' })

        expect(screen.queryByRole('button', { name: 'Delete' })).not.toBeInTheDocument()
        view.unmount()
      }
    })

    it('shows the server’s refusal, which says to withdraw instead', async () => {
      getOne.mockResolvedValue(unused())
      remove.mockRejectedValue(apiFailure(409, { message: 'This enrolment has payment, academic or history records and cannot be deleted. Withdraw it instead to keep the history.' }))
      renderPage()

      await userEvent.click(await screen.findByRole('button', { name: 'Delete' }))
      await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Delete enrolment' }))

      expect(await within(screen.getByRole('dialog')).findByRole('alert')).toHaveTextContent('Withdraw it instead to keep the history.')
      expect(screen.queryByText('list page')).not.toBeInTheDocument()
    })
  })

  it('needs a reason of at least 3 characters, then sends the new status and the reason', async () => {
    renderPage()
    await screen.findByRole('heading', { name: 'Ama Mensah' })
    await userEvent.click(screen.getByRole('button', { name: 'Withdraw' }))

    const dialog = screen.getByRole('dialog', { name: /Withdraw/ })
    const confirm = within(dialog).getByRole('button', { name: 'Withdraw' })
    expect(confirm).toBeDisabled()
    await userEvent.type(within(dialog).getByLabelText('Reason'), 'ab')
    expect(confirm).toBeDisabled()
    await userEvent.type(within(dialog).getByLabelText('Reason'), 'c left')
    expect(confirm).toBeEnabled()
    await userEvent.click(confirm)

    await waitFor(() => expect(change).toHaveBeenCalledWith('e1', 'withdrawn', 'abc left'))
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
    expect(screen.getByRole('status')).toHaveTextContent('withdrawn')
    // The enrolment is read again after the change.
    expect(getOne).toHaveBeenCalledTimes(2)
  })

  it('keeps the dialog open and shows the API’s explanation when the change is refused', async () => {
    change.mockRejectedValue(apiFailure(409, { code: 'INVALID_TRANSITION', message: 'An enrolment cannot move from completed to active.' }))
    renderPage()
    await screen.findByRole('heading', { name: 'Ama Mensah' })
    await userEvent.click(screen.getByRole('button', { name: 'Mark completed' }))
    const dialog = screen.getByRole('dialog')
    await userEvent.type(within(dialog).getByLabelText('Reason'), 'Finished all modules')
    await userEvent.click(within(dialog).getByRole('button', { name: 'Mark completed' }))

    expect(await within(dialog).findByRole('alert')).toHaveTextContent('cannot move from completed to active')
    expect(screen.getByRole('dialog')).toBeInTheDocument()
  })

  it('reinstates a withdrawn student', async () => {
    getOne.mockResolvedValue(enrollmentDetail({ status: 'withdrawn' }))
    renderPage()
    await screen.findByRole('heading', { name: 'Ama Mensah' })
    await userEvent.click(screen.getByRole('button', { name: 'Reinstate' }))
    await userEvent.type(screen.getByLabelText('Reason'), 'Paid the balance')
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Reinstate' }))

    await waitFor(() => expect(change).toHaveBeenCalledWith('e1', 'active', 'Paid the balance'))
  })

  describe('issuing an installment plan', () => {
    it('offers only active plans of this course and sends the plan and the reason', async () => {
      renderPage()
      await screen.findByRole('heading', { name: 'Ama Mensah' })
      await userEvent.click(screen.getByRole('button', { name: 'Issue a plan' }))

      const dialog = screen.getByRole('dialog', { name: 'Issue an installment plan' })
      expect(plans).toHaveBeenCalledWith({ course_id: 'c1', status: 'active', per_page: 100 }, expect.anything())
      await waitFor(() => expect(within(dialog).getByRole('option', { name: /Three part plan/ })).toBeInTheDocument())
      await userEvent.selectOptions(within(dialog).getByLabelText('Plan'), 'pl1')
      await userEvent.type(within(dialog).getByLabelText('Reason'), 'Agreed with the student')
      await userEvent.click(within(dialog).getByRole('button', { name: 'Issue schedule' }))

      await waitFor(() => expect(issue).toHaveBeenCalledWith('e1', 'pl1', 'Agreed with the student'))
    })

    it('warns that a new schedule replaces the current one', async () => {
      getOne.mockResolvedValue(enrollmentDetail({ installments: [installment()] }))
      renderPage()
      await screen.findByRole('heading', { name: 'Ama Mensah' })
      await userEvent.click(screen.getByRole('button', { name: 'Replace schedule' }))

      expect(screen.getByRole('dialog')).toHaveTextContent('replaces the current schedule')
    })

    it('shows the API’s refusal, for a plan that no longer adds up', async () => {
      issue.mockRejectedValue(apiFailure(409, { code: 'PLAN_OUT_OF_SYNC', message: 'The plan no longer adds up to the course fee.' }))
      renderPage()
      await screen.findByRole('heading', { name: 'Ama Mensah' })
      await userEvent.click(screen.getByRole('button', { name: 'Issue a plan' }))
      const dialog = screen.getByRole('dialog')
      await waitFor(() => expect(within(dialog).getByRole('option', { name: /Three part plan/ })).toBeInTheDocument())
      await userEvent.selectOptions(within(dialog).getByLabelText('Plan'), 'pl1')
      await userEvent.type(within(dialog).getByLabelText('Reason'), 'Try it')
      await userEvent.click(within(dialog).getByRole('button', { name: 'Issue schedule' }))

      expect(await within(dialog).findByRole('alert')).toHaveTextContent('no longer adds up')
    })

    it('does not offer to issue a plan on a withdrawn or completed enrolment', async () => {
      getOne.mockResolvedValue(enrollmentDetail({ status: 'withdrawn' }))
      renderPage()
      await screen.findByRole('heading', { name: 'Ama Mensah' })

      expect(screen.queryByRole('button', { name: /Issue a plan|Replace schedule/ })).not.toBeInTheDocument()
    })
  })

  it('says when the enrolment does not exist', async () => {
    getOne.mockRejectedValue(apiFailure(404, { message: 'No query results' }))
    renderPage('nope')

    expect(await screen.findByRole('heading', { name: 'Enrolment not found' })).toBeInTheDocument()
  })

  it('shows a failed load with a way to try again', async () => {
    getOne.mockRejectedValueOnce(apiFailure(500, { message: 'Server error' }))
    renderPage()

    expect(await screen.findByRole('alert')).toHaveTextContent('Server error')
    await userEvent.click(screen.getByRole('button', { name: 'Try again' }))
    expect(await screen.findByRole('heading', { name: 'Ama Mensah' })).toBeInTheDocument()
  })
})
