import { beforeEach, describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { PaymentManagement } from '@/pages/admin/PaymentManagement'
import apiClient from '@/services/apiClient'
import * as api from '@/services/adminApi'
import { apiFailure, page, payment } from '../../helpers/adminFixtures'

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn() } }))
vi.mock('@/services/adminApi', () => ({
  listPayments: vi.fn(),
  listStudentPayments: vi.fn(),
  getPaymentOverview: vi.fn(),
  getOutstanding: vi.fn(),
  listOverdueInstallments: vi.fn(),
  getReconciliation: vi.fn(),
}))

const listPayments = vi.mocked(api.listPayments)
const outstanding = vi.mocked(api.getOutstanding)
const overdue = vi.mocked(api.listOverdueInstallments)
const reconciliation = vi.mocked(api.getReconciliation)

const totals = (currency: string, successful: number, pending = 0, failed = 0) => ({
  currency,
  successful_count: 2,
  successful_minor: successful,
  pending_count: pending ? 1 : 0,
  pending_minor: pending,
  failed_count: failed ? 1 : 0,
  failed_minor: failed,
})

const renderAt = (path = '/admin/payments') =>
  render(
    <MemoryRouter initialEntries={[path]} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <PaymentManagement />
    </MemoryRouter>
  )

const emptyReport = {
  stale_hours: 24,
  verified_at_available: true,
  enrolment_amount_mismatches: { total: 0, items: [] },
  successful_without_enrolment: { total: 0, payments: [] },
  stale_pending: { total: 0, payments: [] },
  successful_unverified: { total: 0, payments: [] },
  received_on_withdrawn_enrolment: { total: 0, payments: [] },
}

describe('Payments page', () => {
  beforeEach(() => {
    listPayments.mockReset().mockResolvedValue({ ...page([payment()]), totals: [totals('GHS', 35000, 7000, 3000)] } as never)
    vi.mocked(api.getPaymentOverview).mockReset().mockResolvedValue({ as_of: '2026-12-13', currencies: [], overdue_truncated: false })
    vi.mocked(api.listStudentPayments).mockReset()
    outstanding.mockReset().mockResolvedValue([])
    overdue.mockReset().mockResolvedValue({ ...page([]), totals: [], truncated: false } as never)
    reconciliation.mockReset().mockResolvedValue(emptyReport as never)
    vi.mocked(apiClient.get).mockReset().mockResolvedValue({ data: [] } as never)
  })

  describe('all payments', () => {
    it('lists each payment with its own currency and links to it', async () => {
      listPayments.mockResolvedValue({ ...page([payment({ currency: 'USD', amount_minor: 12500 }), payment({ id: 'p2', reference: 'ref-0002', status: 'failed' })]), totals: [] } as never)
      renderAt()

      const table = await screen.findByRole('table')
      const [first, second] = within(table).getAllByRole('row').slice(1)
      expect(first).toHaveTextContent(/125/)
      expect(first).toHaveTextContent(/US\$|USD/)
      expect(within(first).getByRole('link', { name: 'ref-0001' })).toHaveAttribute('href', '/admin/payments/p1')
      expect(second).toHaveTextContent('Failed')
    })

    it('shows confirmed totals one currency at a time and never adds them together', async () => {
      listPayments.mockResolvedValue({ ...page([payment()]), totals: [totals('GHS', 35000, 7000, 3000), totals('USD', 90000)] } as never)
      renderAt()

      const region = await screen.findByRole('region', { name: 'Totals by currency' })
      const cards = within(region).getAllByText(/Confirmed ·/)
      expect(cards.map((card) => card.textContent)).toEqual(['Confirmed · GHS', 'Confirmed · USD'])
      expect(region).toHaveTextContent(/350/)
      expect(region).toHaveTextContent(/900/)
      expect(region).not.toHaveTextContent(/1,250/) // 350 + 900 would be 1,250
      expect(region).toHaveTextContent('not counted above')
    })

    it('says the totals cover everything that matches, not just the page', async () => {
      renderAt()

      expect(await screen.findByText(/cover every payment that matches the filters/)).toBeInTheDocument()
    })

    it('passes filters to the API and keeps the default order newest first', async () => {
      renderAt()
      await screen.findByRole('table')
      expect(listPayments).toHaveBeenLastCalledWith(
        expect.objectContaining({ sort: 'created_at', direction: 'desc', page: 1, per_page: 25, status: '', currency: '' }),
        expect.anything()
      )

      await userEvent.click(screen.getByRole('button', { name: 'Pending' }))
      await waitFor(() => expect(listPayments).toHaveBeenLastCalledWith(expect.objectContaining({ status: 'pending' }), expect.anything()))

      await userEvent.selectOptions(screen.getByLabelText('Sort by'), 'largest')
      await waitFor(() => expect(listPayments).toHaveBeenLastCalledWith(expect.objectContaining({ sort: 'amount', direction: 'desc' }), expect.anything()))
    })

    it('sends a currency only when it is three letters, in capitals', async () => {
      renderAt()
      await screen.findByRole('table')
      listPayments.mockClear()

      await userEvent.type(screen.getByLabelText('Currency code'), 'us')
      expect(listPayments).not.toHaveBeenCalled()

      await userEvent.keyboard('d')
      await waitFor(() => expect(listPayments).toHaveBeenLastCalledWith(expect.objectContaining({ currency: 'USD' }), expect.anything()))
    })

    it('marks a flagged payment and says when a confirmed one has no provider check on record', async () => {
      listPayments.mockResolvedValue({
        ...page([payment({ latest_review: { decision: 'flagged', note: 'x', created_at: '2026-11-03T00:00:00Z' }, verified_at: null })]),
        totals: [],
      } as never)
      renderAt()

      const [row] = within(await screen.findByRole('table')).getAllByRole('row').slice(1)
      expect(row).toHaveTextContent('Flagged')
      expect(row).toHaveTextContent('Not recorded')
    })

    it('offers nothing that edits money: no export of unverified data, no mark paid, no refund', async () => {
      renderAt()
      await screen.findByRole('table')

      expect(screen.queryByRole('button', { name: /export|mark paid|refund|delete|edit/i })).not.toBeInTheDocument()
    })

    it('shows an error with a retry, and an honest empty state', async () => {
      listPayments.mockRejectedValueOnce(apiFailure(500, { message: 'Gateway timeout' }))
      renderAt()
      expect(await screen.findByRole('alert')).toHaveTextContent('Gateway timeout')

      listPayments.mockResolvedValue({ ...page([]), totals: [] } as never)
      await userEvent.click(screen.getByRole('button', { name: 'Try again' }))
      expect(await screen.findByText('There are no payments yet.')).toBeInTheDocument()
    })
  })

  describe('outstanding balances', () => {
    it('shows what is owed in each currency, with the overdue part, and links to the enrolments', async () => {
      outstanding.mockResolvedValue([
        { currency: 'GHS', enrolments: 3, outstanding_minor: 125000, overdue_enrolments: 1, overdue_minor: 25000 },
        { currency: 'USD', enrolments: 1, outstanding_minor: 5000, overdue_enrolments: 0, overdue_minor: 0 },
      ])
      renderAt('/admin/payments?view=outstanding')

      const region = await screen.findByRole('region', { name: 'Outstanding by currency' })
      expect(region).toHaveTextContent('Outstanding · GHS')
      expect(region).toHaveTextContent('Outstanding · USD')
      expect(region).toHaveTextContent('3 enrolments owe this')
      expect(region).toHaveTextContent('1 enrolment owes this')
      expect(screen.getByRole('link', { name: 'See the enrolments with a balance' })).toHaveAttribute('href', '/admin/enrollments?balance=outstanding')
      expect(screen.getByRole('link', { name: 'See the overdue ones' })).toHaveAttribute('href', '/admin/enrollments?access=overdue')
    })

    it('narrows to one course and carries that to the enrolments link', async () => {
      vi.mocked(apiClient.get).mockResolvedValue({ data: [{ id: 'c1', title: 'Data Analysis', price: 100, currency: 'GHS', status: 'published' }] } as never)
      renderAt('/admin/payments?view=outstanding')
      await screen.findByRole('region', { name: 'Outstanding by currency' })
      await waitFor(() => expect(screen.getByRole('option', { name: 'Data Analysis' })).toBeInTheDocument())

      await userEvent.selectOptions(screen.getByLabelText('Course'), 'c1')

      await waitFor(() => expect(outstanding).toHaveBeenLastCalledWith({ course_id: 'c1' }, expect.anything()))
      expect(screen.getByRole('link', { name: 'See the enrolments with a balance' })).toHaveAttribute('href', '/admin/enrollments?balance=outstanding&course_id=c1')
    })

    it('says when nobody owes anything', async () => {
      renderAt('/admin/payments?view=outstanding')

      expect(await screen.findByText('Nobody owes anything on an open enrolment.')).toBeInTheDocument()
    })
  })

  describe('overdue installments', () => {
    const row = {
      id: 'i1', enrollment_id: 'e1', sequence: 2, amount_minor: 30000, paid_minor: 5000, outstanding_minor: 25000, currency: 'GHS',
      due_on: '2026-11-11', grace_ends_on: '2026-11-16', status: 'overdue' as const, days_overdue: 15,
      student: { id: 12, name: 'Ama Mensah', email: 'ama@example.com' }, course: { id: 'c1', title: 'Data Analysis' },
    }

    it('lists the late installments with days overdue and links to the enrolment', async () => {
      overdue.mockResolvedValue({ ...page([row]), totals: [{ currency: 'GHS', installments: 1, overdue_minor: 25000 }], truncated: false } as never)
      renderAt('/admin/payments?view=overdue')

      const table = await screen.findByRole('table')
      const [line] = within(table).getAllByRole('row').slice(1)
      expect(line).toHaveTextContent('#2')
      expect(line).toHaveTextContent('15')
      expect(within(line).getByRole('link', { name: 'Ama Mensah' })).toHaveAttribute('href', '/admin/enrollments/e1')
      expect(screen.getByRole('region', { name: 'Overdue by currency' })).toHaveTextContent('Overdue · GHS')
    })

    it('warns when the report was cut short', async () => {
      overdue.mockResolvedValue({ ...page([row]), totals: [], truncated: true } as never)
      renderAt('/admin/payments?view=overdue')

      expect(await screen.findByRole('status')).toHaveTextContent('may be incomplete')
    })

    it('says when nothing is overdue', async () => {
      renderAt('/admin/payments?view=overdue')

      expect(await screen.findByText('No installment is overdue.', { selector: 'p.py-10' })).toBeInTheDocument()
    })
  })

  describe('reconciliation', () => {
    it('lists what the provider reported, each figure in its own currency and never added up', async () => {
      const mismatch = (kind: string, minor: number, currency: string | null) => ({
        kind,
        expected_amount_minor: 50000,
        expected_currency: 'GHS',
        provider_amount_minor: minor,
        provider_currency: currency,
        recorded_at: '2026-11-03T00:00:00Z',
      })
      reconciliation.mockResolvedValue({
        ...emptyReport,
        verification_mismatches: {
          total: 2,
          payments: [
            { ...payment({ id: 'p8', reference: 'ref-wrong-currency', status: 'pending' }), mismatches: [mismatch('currency_differs', 50000, 'USD')] },
            { ...payment({ id: 'p9', reference: 'ref-short' }), mismatches: [mismatch('amount_below_expected', 49900, null)] },
          ],
        },
      } as never)
      renderAt('/admin/payments?view=reconciliation')

      const section = await screen.findByRole('region', { name: 'Provider amount or currency did not match' })
      expect(section).toHaveTextContent('2 found')
      expect(within(section).getByRole('link', { name: 'ref-wrong-currency' })).toHaveAttribute('href', '/admin/payments/p8')

      const [, wrongCurrency, short] = within(section).getAllByRole('row')
      expect(wrongCurrency).toHaveTextContent('GHS 500')
      expect(wrongCurrency).toHaveTextContent('USD 500')
      expect(wrongCurrency).toHaveTextContent('Wrong currency, not confirmed')
      expect(short).toHaveTextContent('499.00 (no currency)')
      expect(short).toHaveTextContent('Paid less than expected, not confirmed')
      expect(section).not.toHaveTextContent(/1,000|999/)
    })

    it('shows each section with its full count and says when only some rows are shown', async () => {
      reconciliation.mockResolvedValue({
        ...emptyReport,
        enrolment_amount_mismatches: {
          total: 250,
          items: [{ enrollment_id: 'e1', student_id: 12, course_id: 'c1', recorded_paid_minor: 40000, payments_total_minor: 65000, mixed_currencies: true }],
        },
        stale_pending: { total: 1, payments: [payment({ id: 'p7', reference: 'ref-stale', status: 'pending' })] },
      } as never)
      renderAt('/admin/payments?view=reconciliation')

      const mismatches = await screen.findByRole('region', { name: 'Enrolment amounts that disagree with payments' })
      expect(mismatches).toHaveTextContent('250 found, first 1 shown')
      expect(mismatches).toHaveTextContent('400.00')
      expect(mismatches).toHaveTextContent('650.00')
      expect(mismatches).toHaveTextContent('Payments in more than one currency')
      expect(within(mismatches).getByRole('link', { name: 'Open enrolment' })).toHaveAttribute('href', '/admin/enrollments/e1')
      expect(within(screen.getByRole('region', { name: 'Payments pending for too long' })).getByRole('link', { name: 'ref-stale' })).toHaveAttribute('href', '/admin/payments/p7')
      expect(screen.getByRole('region', { name: 'Confirmed payments with no enrolment' })).toHaveTextContent('None')
    })

    it('says which sections the server cannot provide yet instead of showing them as clean', async () => {
      // An older server leaves these two sections out entirely.
      const older: Record<string, unknown> = { ...emptyReport }
      delete older.successful_unverified
      delete older.received_on_withdrawn_enrolment
      reconciliation.mockResolvedValue({ ...older, verified_at_available: false } as never)
      renderAt('/admin/payments?view=reconciliation')

      expect(await screen.findByRole('region', { name: 'Confirmed without a provider check on record' })).toHaveTextContent('Not available yet')
      expect(screen.getByRole('region', { name: 'Received after the enrolment was withdrawn' })).toHaveTextContent('Not available yet')
    })

    it('reads again with the stale-after choice', async () => {
      renderAt('/admin/payments?view=reconciliation')
      await screen.findByRole('region', { name: 'Payments pending for too long' })

      await userEvent.selectOptions(screen.getByLabelText(/Treat a pending payment as stale after/), '72')

      await waitFor(() => expect(reconciliation).toHaveBeenLastCalledWith(72, expect.anything()))
    })

    it('offers no control that corrects anything', async () => {
      reconciliation.mockResolvedValue({ ...emptyReport, stale_pending: { total: 1, payments: [payment({ status: 'pending' })] } } as never)
      renderAt('/admin/payments?view=reconciliation')
      await screen.findByRole('region', { name: 'Payments pending for too long' })

      expect(screen.queryByRole('button', { name: /fix|correct|mark|resolve|sync/i })).not.toBeInTheDocument()
    })
  })

  it('moves between the four views, each starting without the previous view’s filters', async () => {
    renderAt('/admin/payments?status=failed')
    await screen.findByRole('table')

    await userEvent.click(screen.getByRole('button', { name: 'Overdue installments' }))
    await waitFor(() => expect(overdue).toHaveBeenCalled())
    await userEvent.click(screen.getByRole('button', { name: 'All payments' }))

    await waitFor(() => expect(listPayments).toHaveBeenLastCalledWith(expect.objectContaining({ status: '' }), expect.anything()))
  })
})
