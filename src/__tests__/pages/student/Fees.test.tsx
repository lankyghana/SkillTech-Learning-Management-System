import { describe, it, expect, vi, beforeEach } from 'vitest'
import { act, fireEvent, render, screen, within } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import apiClient from '@/services/apiClient'
import type { FeeInstallment, FeePayment, FeeSchedule } from '@/services/studentFees'
import { StudentFees } from '@/pages/student/Fees'

// The student's fees screen (#61): the server's schedule and balance, overdue marked after the
// grace period, and reachable and able to pay while the account is restricted.

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn() } }))

const get = vi.mocked(apiClient.get)

const installment = (sequence: number, changes: Partial<FeeInstallment> = {}): FeeInstallment => ({
  id: `i${sequence}`, sequence, amount_minor: 30000, paid_minor: 0, outstanding_minor: 30000, currency: 'GHS',
  due_on: '2027-03-08', grace_ends_on: '2027-03-13', status: 'upcoming', ...changes,
})

const schedule = (changes: Partial<FeeSchedule> = {}): FeeSchedule => ({
  enrollment_id: 'e1', course: { id: 'c1', title: 'Data Analysis' }, currency: 'GHS', total_minor: 100000, paid_minor: 10000, balance_minor: 90000,
  installments: [
    installment(1, { amount_minor: 40000, paid_minor: 10000, outstanding_minor: 30000, due_on: '2027-01-05', grace_ends_on: '2027-01-10', status: 'overdue' }),
    installment(2, { due_on: '2027-02-08', grace_ends_on: '2027-02-13', status: 'due' }),
    installment(3),
  ],
  ...changes,
})

const payment = (id: string, changes: Partial<FeePayment> = {}): FeePayment => ({
  id, course_id: 'c1', amount: 100, currency: 'GHS', status: 'successful', payment_type: 'enrollment_fee', created_at: '2027-02-01T12:00:00Z', ...changes,
})

type Setup = {
  enrollments?: unknown[]
  schedules?: Record<string, FeeSchedule | Error>
  summaries?: Record<string, unknown | Error>
  payments?: FeePayment[] | Error
}

const serve = ({ enrollments, schedules, summaries, payments }: Setup = {}) => {
  const rows = enrollments ?? [{ id: 'e1', course_id: 'c1', course_title: 'Data Analysis' }]
  get.mockImplementation(async (url: string) => {
    if (url === '/api/student/enrollments') return { data: rows }
    if (url === '/api/student/payments') {
      if (payments instanceof Error) throw payments
      return { data: payments ?? [payment('p1')] }
    }
    let match = url.match(/^\/api\/student\/enrollments\/(.+)\/installments$/)
    if (match) {
      const value = (schedules ?? { e1: schedule() })[match[1]]
      if (value instanceof Error) throw value
      return { data: { data: value } }
    }
    match = url.match(/^\/api\/courses\/(.+)\/balance-summary$/)
    if (match) {
      const value = (summaries ?? {})[match[1]] ?? { payment_deadline: null, access_locked: false, manually_restricted: false }
      if (value instanceof Error) throw value
      return { data: value }
    }
    throw new Error(`Unexpected ${url}`)
  })
}

const renderPage = () =>
  render(
    <MemoryRouter initialEntries={['/dashboard/payments']} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Routes>
        <Route path="/dashboard/payments" element={<StudentFees />} />
        <Route path="/pay-balance/:courseId" element={<p>Pay balance screen</p>} />
      </Routes>
    </MemoryRouter>
  )

describe('Student fees screen', () => {
  beforeEach(() => {
    get.mockReset()
    sessionStorage.clear()
    serve()
  })

  it('shows the fee, what was paid and the server’s outstanding balance', async () => {
    renderPage()

    const course = await screen.findByRole('region', { name: 'Data Analysis' })
    expect(within(course).getByTestId('fee-total')).toHaveTextContent('GHS 1,000')
    expect(within(course).getByTestId('fee-paid')).toHaveTextContent('GHS 100')
    expect(within(course).getByTestId('fee-balance')).toHaveTextContent('GHS 900')
    expect(screen.getByTestId('total-owed')).toHaveTextContent('You owe GHS 900.')
  })

  it('lists every installment exactly as stored: due date, amount, paid and status', async () => {
    renderPage()

    const table = await screen.findByRole('table', { name: 'Installment schedule' })
    const rows = within(table).getAllByRole('row').slice(1)

    expect(rows).toHaveLength(3)
    expect(rows[0]).toHaveTextContent('1')
    expect(rows[0]).toHaveTextContent('5 Jan 2027')
    expect(rows[0]).toHaveTextContent('GHS 400')
    expect(rows[0]).toHaveTextContent('GHS 100')
    expect(rows[0]).toHaveTextContent('Overdue')
    expect(rows[1]).toHaveTextContent('8 Feb 2027')
    expect(rows[1]).toHaveTextContent('GHS 300')
    expect(rows[1]).toHaveTextContent('GHS 0')
    expect(rows[1]).toHaveTextContent('Due')
    expect(rows[2]).toHaveTextContent('8 Mar 2027')
    expect(rows[2]).toHaveTextContent('Upcoming')
  })

  it('marks overdue installments and explains the grace period', async () => {
    renderPage()

    const table = await screen.findByRole('table', { name: 'Installment schedule' })
    const rows = within(table).getAllByRole('row').slice(1)

    expect(rows[0]).toHaveAttribute('data-status', 'overdue')
    expect(rows[0]).toHaveClass('bg-red-50')
    expect(rows[0]).toHaveTextContent('Grace period ended 10 Jan 2027')
    // Past its due date but still inside its grace: due, not overdue.
    expect(rows[1]).toHaveAttribute('data-status', 'due')
    expect(rows[1]).not.toHaveClass('bg-red-50')
    expect(rows[1]).toHaveTextContent('Grace period until 13 Feb 2027')
    expect(rows[2]).not.toHaveTextContent('Grace period')
    expect(screen.getByRole('alert')).toHaveTextContent('1 installment is overdue.')
  })

  it('shows a paid installment as paid', async () => {
    serve({ schedules: { e1: schedule({ installments: [installment(1, { paid_minor: 30000, outstanding_minor: 0, status: 'paid' })] }) } })
    renderPage()

    const row = (await screen.findAllByRole('row'))[1]
    expect(row).toHaveTextContent('Paid')
    expect(row).toHaveAttribute('data-status', 'paid')
    expect(screen.queryByRole('alert')).not.toBeInTheDocument()
  })

  it('takes the student to pay from the screen, and back here afterwards', async () => {
    renderPage()

    fireEvent.click(await screen.findByRole('button', { name: 'Pay remaining balance' }))

    expect(await screen.findByText('Pay balance screen')).toBeInTheDocument()
    expect(sessionStorage.getItem('balance_next')).toBe('/dashboard/payments')
  })

  it('still loads and offers payment when the course is paused, saying so', async () => {
    serve({ summaries: { c1: { payment_deadline: '2027-02-09T00:00:00Z', access_locked: true, manually_restricted: false } } })
    renderPage()

    const course = await screen.findByRole('region', { name: 'Data Analysis' })
    expect(within(course).getByText('Learning access to this course is paused. You can still pay from here.')).toBeInTheDocument()
    expect(within(course).getByTestId('fee-balance')).toHaveTextContent('GHS 900')
    expect(within(course).getByRole('button', { name: 'Pay remaining balance' })).toBeEnabled()
  })

  it('reads only the fee endpoints, never course content, so a pause cannot block it', async () => {
    renderPage()
    await screen.findByRole('region', { name: 'Data Analysis' })

    const urls = get.mock.calls.map((call) => call[0])
    expect(urls.sort()).toEqual([
      '/api/courses/c1/balance-summary',
      '/api/student/enrollments',
      '/api/student/enrollments/e1/installments',
      '/api/student/payments',
    ])
  })

  it('says a fully paid course is paid, with no pay button and nothing owed', async () => {
    serve({ schedules: { e1: schedule({ paid_minor: 100000, balance_minor: 0, installments: [installment(1, { amount_minor: 100000, paid_minor: 100000, outstanding_minor: 0, status: 'paid' })] }) } })
    renderPage()

    expect(await screen.findByText('Fully paid')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Pay remaining balance' })).not.toBeInTheDocument()
    expect(screen.getByTestId('total-owed')).toHaveTextContent('You owe nothing.')
  })

  it('shows the payment deadline when there is no installment schedule', async () => {
    serve({ schedules: { e1: schedule({ installments: [] }) }, summaries: { c1: { payment_deadline: '2027-03-31T00:00:00Z', access_locked: false, manually_restricted: false } } })
    renderPage()

    expect(await screen.findByText(/the balance is paid in one go/)).toBeInTheDocument()
    expect(screen.getByText(/Pay the balance by/)).toHaveTextContent('31 Mar 2027')
    expect(screen.queryByRole('table', { name: 'Installment schedule' })).not.toBeInTheDocument()
  })

  it('lists the course’s payments with their status', async () => {
    serve({ payments: [payment('p1'), payment('p2', { status: 'pending', amount: 500, created_at: '2027-02-03T12:00:00Z' }), payment('p3', { status: 'failed', amount: 300, course_id: 'c1', created_at: '2027-02-04T12:00:00Z' }), payment('p4', { course_id: 'other', amount: 777 })] })
    renderPage()

    const course = await screen.findByRole('region', { name: 'Data Analysis' })
    const items = within(within(course).getByRole('table', { name: 'Transactions for Data Analysis' })).getAllByRole('row').slice(1)

    expect(items).toHaveLength(3)
    expect(items[0]).toHaveTextContent('Successful')
    expect(items[1]).toHaveTextContent('Not completed')
    expect(items[2]).toHaveTextContent('Failed')
    expect(course).not.toHaveTextContent('777')
  })

  it('shows each payment’s reference, the installment it settled and any refund (#50)', async () => {
    serve({
      payments: [
        payment('p1', {
          reference: 'REF-SPLIT', amount: 500, verified_at: '2027-02-02T09:00:00Z',
          installments: [
            { sequence: 1, due_on: '2027-01-05', amount_minor: 10000, currency: 'GHS' },
            { sequence: 2, due_on: '2027-02-08', amount_minor: 40000, currency: 'GHS' },
          ],
        }),
        payment('p2', { reference: 'REF-REFUND', refunded_minor: 5000, installments: [{ sequence: 1, due_on: '2027-01-05', amount_minor: 5000, currency: 'GHS' }] }),
        payment('p3', { reference: 'REF-FAILED', status: 'failed', installments: [] }),
      ],
    })
    renderPage()

    const course = await screen.findByRole('region', { name: 'Data Analysis' })
    const items = within(within(course).getByRole('table', { name: 'Transactions for Data Analysis' })).getAllByRole('row').slice(1)

    expect(items[0]).toHaveTextContent('2 Feb 2027')
    expect(items[0]).toHaveTextContent('REF-SPLIT')
    expect(items[0]).toHaveTextContent('Installments 1 and 2')
    expect(items[1]).toHaveTextContent('Installment 1')
    expect(items[1]).toHaveTextContent(/refunded/)
    expect(items[2]).toHaveTextContent('REF-FAILED')
    expect(items[2]).not.toHaveTextContent('Installment')
  })

  it('keeps the balance and says so when the payment history cannot be loaded', async () => {
    serve({ payments: new Error('offline') })
    renderPage()

    expect(await screen.findByText(/We couldn’t load your payment history/)).toBeInTheDocument()
    expect(screen.getByTestId('fee-balance')).toHaveTextContent('GHS 900')
  })

  it('shows what loaded when one course fails, and adds up each currency separately', async () => {
    serve({
      enrollments: [{ id: 'e1', course_id: 'c1', course_title: 'Data Analysis' }, { id: 'e2', course_id: 'c2', course_title: 'Design' }, { id: 'e3', course_id: 'c3', course_title: 'Writing' }, { id: 'e4', course_id: 'c4', course_title: 'Photography' }],
      schedules: {
        e1: schedule(),
        e2: schedule({ enrollment_id: 'e2', course: { id: 'c2', title: 'Design' }, currency: 'USD', balance_minor: 5000, installments: [] }),
        e3: new Error('offline'),
        e4: schedule({ enrollment_id: 'e4', course: { id: 'c4', title: 'Photography' }, balance_minor: 10000, installments: [] }),
      },
    })
    renderPage()

    expect(await screen.findByRole('region', { name: 'Data Analysis' })).toBeInTheDocument()
    expect(screen.getByTestId('total-owed')).toHaveTextContent('You owe GHS 1,000 and USD 50.')
    expect(screen.getByText('Writing').closest('div')).toHaveTextContent('We couldn’t load the fees for this course.')
  })

  it('says so when there are no enrolments, and offers a retry when loading fails', async () => {
    serve({ enrollments: [] })
    const { unmount } = renderPage()
    expect(await screen.findByText(/You have no fees yet/)).toBeInTheDocument()
    unmount()

    get.mockReset()
    get.mockRejectedValueOnce(new Error('offline'))
    serve()
    get.mockRejectedValueOnce(new Error('offline'))
    renderPage()

    expect(await screen.findByRole('alert')).toHaveTextContent('We couldn’t load your fees.')
    await act(async () => {
      fireEvent.click(screen.getByRole('button', { name: 'Try again' }))
    })
    expect(await screen.findByRole('region', { name: 'Data Analysis' })).toBeInTheDocument()
  })
})
