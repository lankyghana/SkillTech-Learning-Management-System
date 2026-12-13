import { beforeEach, describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { PaymentOverviewPanel } from '@/components/admin/PaymentOverviewPanel'
import { PaymentManagement } from '@/pages/admin/PaymentManagement'
import { PaymentDetail } from '@/pages/admin/PaymentDetail'
import * as api from '@/services/adminApi'
import type { PaymentOverview } from '@/types/adminApi'
import { apiFailure, page, payment, paymentDetail } from '../../helpers/adminFixtures'

// Issue #38: the payment overview, the per-student history and the installment each transaction settles.

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn() } }))
vi.mock('@/services/adminApi', () => ({
  getPaymentOverview: vi.fn(),
  listPayments: vi.fn(),
  listStudentPayments: vi.fn(),
  getOutstanding: vi.fn(),
  listOverdueInstallments: vi.fn(),
  getReconciliation: vi.fn(),
  getPayment: vi.fn(),
  reviewPayment: vi.fn(),
  reverifyPayment: vi.fn(),
}))

const overview = vi.mocked(api.getPaymentOverview)
const list = vi.mocked(api.listPayments)
const forStudent = vi.mocked(api.listStudentPayments)

const position = (overrides: Partial<PaymentOverview> = {}): PaymentOverview => ({
  as_of: '2026-12-13',
  overdue_truncated: false,
  currencies: [
    { currency: 'GHS', collected_minor: 50075, collected_count: 2, outstanding_minor: 125000, outstanding_enrolments: 2, overdue_installments: 3, overdue_minor: 90000 },
    { currency: 'USD', collected_minor: 7500, collected_count: 1, outstanding_minor: 20000, outstanding_enrolments: 1, overdue_installments: 0, overdue_minor: 0 },
  ],
  ...overrides,
})

const renderPanel = () =>
  render(
    <MemoryRouter future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <PaymentOverviewPanel />
    </MemoryRouter>
  )

const renderPage = (path = '/admin/payments') =>
  render(
    <MemoryRouter initialEntries={[path]} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <PaymentManagement />
    </MemoryRouter>
  )

describe('Payment overview', () => {
  beforeEach(() => {
    overview.mockReset().mockResolvedValue(position())
    list.mockReset().mockResolvedValue({ ...page([payment()]), totals: [] } as never)
    forStudent.mockReset().mockResolvedValue({ ...page([payment()]), totals: [] } as never)
    vi.mocked(api.getOutstanding).mockReset().mockResolvedValue([])
    vi.mocked(api.listOverdueInstallments).mockReset().mockResolvedValue({ ...page([]), totals: [], truncated: false } as never)
  })

  it('shows what was collected, what is owed and how many installments are overdue, one card per currency', async () => {
    renderPanel()

    const ghs = await screen.findByRole('group', { name: 'Position in GHS' })
    expect(ghs).toHaveTextContent(/500\.75/)
    expect(ghs).toHaveTextContent('2 successful payments')
    expect(ghs).toHaveTextContent(/1,250/)
    expect(ghs).toHaveTextContent('2 enrolments owe this')
    expect(within(ghs).getByText('3')).toBeInTheDocument()
    expect(ghs).toHaveTextContent(/900/)

    const usd = screen.getByRole('group', { name: 'Position in USD' })
    expect(usd).toHaveTextContent('1 successful payment')
    expect(usd).toHaveTextContent('1 enrolment owes this')
    // Never added across currencies.
    expect(screen.queryByText(/1,750|577\.75/)).not.toBeInTheDocument()
  })

  it('links every figure to the records behind it', async () => {
    renderPanel()
    const ghs = await screen.findByRole('group', { name: 'Position in GHS' })

    expect(within(ghs).getByRole('link', { name: 'See the transactions' })).toHaveAttribute('href', '/admin/payments?status=successful&currency=GHS')
    expect(within(ghs).getByRole('link', { name: 'See the balances' })).toHaveAttribute('href', '/admin/payments?view=outstanding')
    expect(within(ghs).getByRole('link', { name: 'See the installments' })).toHaveAttribute('href', '/admin/payments?view=overdue')
  })

  it('says so when there is nothing yet', async () => {
    overview.mockResolvedValue(position({ currencies: [] }))
    renderPanel()

    expect(await screen.findByText('No payments, balances or installments yet.')).toBeInTheDocument()
  })

  it('warns when the overdue figure may be low', async () => {
    overview.mockResolvedValue(position({ overdue_truncated: true }))
    renderPanel()

    expect(await screen.findByText(/may be low/)).toBeInTheDocument()
  })

  it('shows an error with a retry rather than zeros when it cannot load', async () => {
    overview.mockRejectedValueOnce(apiFailure(500, {}))
    renderPanel()

    expect(await screen.findByText(/couldn't load the payment overview/)).toBeInTheDocument()
    expect(screen.queryByRole('group', { name: /Position in/ })).not.toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: /try again|retry/i }))
    expect(await screen.findByRole('group', { name: 'Position in GHS' })).toBeInTheDocument()
  })

  it('sits above the payment views', async () => {
    renderPage()

    expect(await screen.findByRole('region', { name: 'Payment overview' })).toBeInTheDocument()
    expect(screen.getByRole('group', { name: 'Payment views' })).toBeInTheDocument()
  })
})

describe('One student’s payment history', () => {
  beforeEach(() => {
    overview.mockReset().mockResolvedValue(position({ currencies: [] }))
    list.mockReset().mockResolvedValue({ ...page([]), totals: [] } as never)
    vi.mocked(api.getOutstanding).mockReset().mockResolvedValue([])
    forStudent.mockReset().mockResolvedValue({
      ...page([
        payment({ id: 'p1', reference: 'REF-FIRST', installments: [{ installment_id: 'i1', sequence: 1, due_on: '2026-12-01', amount_minor: 25000, currency: 'GHS' }] }),
        payment({
          id: 'p2',
          reference: 'REF-SECOND',
          installments: [
            { installment_id: 'i1', sequence: 1, due_on: '2026-12-01', amount_minor: 15000, currency: 'GHS' },
            { installment_id: 'i2', sequence: 2, due_on: '2027-01-01', amount_minor: 15000, currency: 'GHS' },
          ],
        }),
        payment({ id: 'p3', reference: 'REF-PENDING', status: 'pending', installments: [] }),
        payment({ id: 'p4', reference: 'REF-NONE', installments: [] }),
      ]),
      totals: [],
    } as never)
  })

  it('reads that student’s payments from the student endpoint, not the platform list', async () => {
    renderPage('/admin/payments?student_id=12&student_name=Ama%20Mensah')

    expect(await screen.findByText('REF-FIRST')).toBeInTheDocument()
    expect(forStudent).toHaveBeenCalledWith(12, expect.objectContaining({ page: 1 }), expect.anything())
    expect(list).not.toHaveBeenCalled()
    expect(screen.getByRole('link', { name: 'Ama Mensah' })).toHaveAttribute('href', '/admin/users/12')
  })

  it('shows every transaction with its reference, status and the installment it settled', async () => {
    renderPage('/admin/payments?student_id=12&student_name=Ama%20Mensah')

    const first = (await screen.findByText('REF-FIRST')).closest('tr') as HTMLElement
    expect(within(first).getByText('Installment 1 (GHS 250)')).toBeInTheDocument()
    expect(within(first).getByText('Successful')).toBeInTheDocument()

    const second = screen.getByText('REF-SECOND').closest('tr') as HTMLElement
    expect(second).toHaveTextContent('Installment 1 (GHS 150), Installment 2 (GHS 150)')

    // A payment that is not confirmed settles nothing; a confirmed one with no schedule says so.
    expect(within(screen.getByText('REF-PENDING').closest('tr') as HTMLElement).getByText('Pending')).toBeInTheDocument()
    expect(screen.getByText('REF-PENDING').closest('tr')).toHaveTextContent('—')
    expect(screen.getByText('REF-NONE').closest('tr')).toHaveTextContent('No installment')
  })

  it('goes back to every student’s payments from “Show everyone”', async () => {
    renderPage('/admin/payments?student_id=12&student_name=Ama%20Mensah')
    await screen.findByText('REF-FIRST')

    await userEvent.click(screen.getByRole('button', { name: 'Show everyone' }))

    await waitFor(() => expect(list).toHaveBeenCalled())
    expect(screen.queryByText(/Payment history for/)).not.toBeInTheDocument()
  })

  it('ignores a student id that is not a number', async () => {
    renderPage('/admin/payments?student_id=abc')
    await waitFor(() => expect(list).toHaveBeenCalled())

    expect(forStudent).not.toHaveBeenCalled()
  })
})

describe('The installment a payment settled, on its page', () => {
  const renderDetail = () =>
    render(
      <MemoryRouter initialEntries={['/admin/payments/p1']} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
        <Routes>
          <Route path="/admin/payments/:id" element={<PaymentDetail />} />
        </Routes>
      </MemoryRouter>
    )

  it('lists each installment the payment covered', async () => {
    vi.mocked(api.getPayment).mockReset().mockResolvedValue(
      paymentDetail({ installments: [{ installment_id: 'i1', sequence: 1, due_on: '2026-12-01', amount_minor: 15000, currency: 'GHS' }, { installment_id: 'i2', sequence: 2, due_on: '2027-01-01', amount_minor: 25000, currency: 'GHS' }] })
    )
    renderDetail()

    const section = await screen.findByRole('region', { name: 'Installments settled' })
    expect(section).toHaveTextContent('Installment 1')
    expect(section).toHaveTextContent('Installment 2')
    expect(section).toHaveTextContent(/150/)
    expect(section).toHaveTextContent(/250/)
  })

  it('says why when there is none', async () => {
    vi.mocked(api.getPayment).mockReset().mockResolvedValue(paymentDetail({ installments: [] }))
    renderDetail()
    expect(await screen.findByText(/not matched to an installment/)).toBeInTheDocument()
  })

  it('says an unconfirmed payment settled nothing', async () => {
    vi.mocked(api.getPayment).mockReset().mockResolvedValue(paymentDetail({ status: 'pending', enrollment: null, installments: [] }))
    renderDetail()
    expect(await screen.findByText(/not confirmed, so it has settled nothing/)).toBeInTheDocument()
  })
})
