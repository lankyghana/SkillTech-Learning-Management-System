import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { AdminDashboard } from '@/pages/admin/Dashboard'
import apiClient from '@/services/apiClient'
import { useAuthStore } from '@/store/authStore'
import { page } from '@/__tests__/helpers/adminFixtures'

vi.mock('@/lib/api', () => ({ api: { get: vi.fn(), post: vi.fn() } }))
vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn() } }))

const get = vi.mocked(apiClient.get)

const totals = (currency: string, successful_minor: number) => ({
  currency,
  successful_count: successful_minor > 0 ? 1 : 0,
  successful_minor,
  pending_count: 0,
  pending_minor: 0,
  failed_count: 0,
  failed_minor: 0,
})

interface Replies {
  metrics?: unknown
  /** Payment totals by the `from` date asked for. */
  paymentsByFrom?: Record<string, ReturnType<typeof totals>[]>
  outstanding?: unknown[]
  overdueTotal?: number
  reconciliationTotal?: number
  audit?: unknown[]
  fail?: string[]
}

const entry = (overrides: Record<string, unknown> = {}) => ({
  id: 1,
  event: 'payment.reviewed',
  category: 'payment',
  actor: { id: 1, email: 'ama@example.com' },
  subject: null,
  target: null,
  reason: null,
  source: 'api',
  created_at: '2026-12-06T10:30:00Z',
  ...overrides,
})

/** Answers each admin endpoint by its path, so the order the dashboard asks in does not matter. */
const serve = (replies: Replies = {}) => {
  get.mockImplementation((async (url: string, config?: { params?: Record<string, string> }) => {
    if (replies.fail?.includes(url)) throw new Error('offline')

    switch (url) {
      case '/api/admin/metrics':
        return { data: { metrics: replies.metrics ?? { total_students: 412, total_enrollments: 1036, total_revenue: 98765 } } }
      case '/api/admin/payments':
        return { data: { ...page([]), totals: replies.paymentsByFrom?.[config?.params?.from ?? ''] ?? [] } }
      case '/api/admin/payments/outstanding':
        return { data: { data: replies.outstanding ?? [] } }
      case '/api/admin/payments/overdue-installments':
        return { data: { ...page([]), total: replies.overdueTotal ?? 0, totals: [], truncated: false } }
      case '/api/admin/payments/reconciliation':
        return {
          data: {
            data: {
              stale_hours: 24,
              verified_at_available: true,
              enrolment_amount_mismatches: { total: replies.reconciliationTotal ?? 0, items: [] },
              successful_without_enrolment: { total: 0, payments: [] },
              stale_pending: { total: 0, payments: [] },
            },
          },
        }
      case '/api/admin/audit-logs':
        return { data: page(replies.audit ?? []) }
      default:
        throw new Error(`unexpected request: ${url}`)
    }
  }) as never)
}

const renderDashboard = () =>
  render(
    <MemoryRouter future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <AdminDashboard />
    </MemoryRouter>
  )

const card = (name: string) => screen.getByRole('article', { name })
const panel = (name: string) => screen.getByRole('region', { name })

describe('AdminDashboard', () => {
  beforeEach(() => {
    get.mockReset()
    // Monday 7 December 2026: this month is December, last month November, this week is W50.
    vi.useFakeTimers({ toFake: ['Date'], now: new Date(2026, 11, 7, 9, 0, 0) })
    const admin = { id: 1, role: 'admin', name: 'Efua', full_name: 'Efua Test Admin', email: 'efua@example.com' }
    useAuthStore.setState({ user: admin as never, appUser: admin as never, loading: false, initialized: true })
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('shows a loading state, not zeros, until the figures arrive', () => {
    get.mockReturnValue(new Promise(() => {}) as never)
    renderDashboard()

    for (const name of ['Confirmed', 'Students', 'Enrolments', 'Overdue']) {
      expect(card(name)).toHaveAttribute('aria-busy', 'true')
      expect(within(card(name)).getByText('Loading')).toBeInTheDocument()
      expect(card(name)).not.toHaveTextContent('0')
    }
  })

  it('shows the totals from the metrics endpoint', async () => {
    serve()
    renderDashboard()

    expect(await within(card('Students')).findByText('412')).toBeInTheDocument()
    expect(within(card('Enrolments')).getByText('1,036')).toBeInTheDocument()
    expect(card('Enrolments')).toHaveTextContent('All except failed, including part-paid')
    expect(card('Enrolments')).not.toHaveTextContent(/active/i)
    expect(screen.getByText(/December figures for money, confirmed records only/)).toBeInTheDocument()
    expect(get).toHaveBeenCalledWith('/api/admin/metrics')
  })

  it('greets the signed-in administrator by their own name', () => {
    get.mockReturnValue(new Promise(() => {}) as never)
    renderDashboard()

    expect(screen.getByText(/Welcome back, Efua/)).toBeInTheDocument()
  })

  it('never shows the mixed-currency revenue from the metrics endpoint', async () => {
    serve()
    renderDashboard()
    await within(card('Students')).findByText('412')

    expect(document.body).not.toHaveTextContent(/98,?765/)
  })

  it('shows what was confirmed this month, with the change on last month', async () => {
    serve({
      paymentsByFrom: {
        '2026-12-01': [totals('GHS', 18_600_000)],
        '2026-11-01': [totals('GHS', 16_600_000)],
      },
    })
    renderDashboard()

    const confirmed = card('Confirmed')
    expect(await within(confirmed).findByText('GHS 186k')).toBeInTheDocument()
    expect(confirmed).toHaveTextContent('Up 12% on 1–7 November')
    expect(within(confirmed).getByText(/GHS 186,000/)).toBeInTheDocument()
  })

  it('keeps each currency on its own line and never adds them', async () => {
    serve({
      paymentsByFrom: {
        '2026-12-01': [totals('USD', 1_240_000), totals('GHS', 18_600_000)],
        '2026-11-01': [totals('GHS', 9_300_000)],
      },
    })
    renderDashboard()

    const confirmed = card('Confirmed')
    expect(await within(confirmed).findByText('GHS 186k')).toBeInTheDocument()
    expect(within(confirmed).getByText('USD 12.4k')).toBeInTheDocument()
    expect(confirmed).toHaveTextContent('GHS: up 100% on 1–7 November')
    expect(confirmed).not.toHaveTextContent(/198|198\.6/)
  })

  it('says so when nothing was confirmed, instead of showing a made-up currency', async () => {
    serve()
    renderDashboard()

    const confirmed = card('Confirmed')
    expect(await within(confirmed).findByText('Nothing confirmed in December yet')).toBeInTheDocument()
    expect(within(confirmed).getByText('0')).toBeInTheDocument()
  })

  it('shows the overdue amount and how many enrolments it covers', async () => {
    serve({ outstanding: [{ currency: 'GHS', enrolments: 40, outstanding_minor: 9_000_000, overdue_enrolments: 28, overdue_minor: 2_380_000 }] })
    renderDashboard()

    const overdue = card('Overdue')
    expect(await within(overdue).findByText('GHS 23.8k')).toBeInTheDocument()
    expect(overdue).toHaveTextContent('28 enrolments past their deadline')
    expect(within(overdue).getByRole('link', { name: 'View outstanding balances' })).toHaveAttribute('href', '/admin/payments?view=outstanding')
  })

  it('shows a real zero for overdue when nothing is late', async () => {
    serve({ outstanding: [{ currency: 'GHS', enrolments: 3, outstanding_minor: 500_000, overdue_enrolments: 0, overdue_minor: 0 }] })
    renderDashboard()

    expect(await within(card('Overdue')).findByText('No enrolments past their payment deadline')).toBeInTheDocument()
    expect(within(card('Overdue')).getByText('0')).toBeInTheDocument()
  })

  it('shows a failed money figure as a dash, not zero, while the other cards still load', async () => {
    serve({ fail: ['/api/admin/payments/outstanding'] })
    renderDashboard()

    expect(await within(card('Overdue')).findByText(/Couldn.t load this figure/)).toBeInTheDocument()
    expect(card('Overdue')).not.toHaveTextContent('0')
    expect(await within(card('Students')).findByText('412')).toBeInTheDocument()
  })

  it('draws a bar for each of the last seven weeks, in the currency with the most money', async () => {
    serve({
      paymentsByFrom: {
        '2026-11-02': [totals('GHS', 100_000)],
        '2026-11-23': [totals('GHS', 314_000), totals('USD', 5_000)],
        '2026-12-07': [totals('GHS', 50_000)],
      },
    })
    renderDashboard()

    const chart = panel('Collections by week')
    const list = await within(chart).findByRole('list', { name: 'Confirmed payments in GHS, by week' })
    const bars = within(list).getAllByRole('button')

    expect(bars).toHaveLength(7)
    // The currency formatter puts a non-breaking space after the code.
    const names = bars.map((bar) => (bar.getAttribute('aria-label') ?? '').replace(/\s/g, ' '))
    expect(names[0]).toBe('W44: GHS 0')
    expect(names[1]).toBe('W45: GHS 1,000')
    expect(names[4]).toBe('W48: GHS 3,140')
    expect(names[6]).toBe('W50 (so far): GHS 500')
    expect(chart).toHaveTextContent('Other currencies are not shown here.')
  })

  it('says there were no confirmed payments rather than drawing an empty chart', async () => {
    serve()
    renderDashboard()

    expect(await within(panel('Collections by week')).findByText(/No confirmed payments in the last 7 weeks/)).toBeInTheDocument()
  })

  it('lists what needs attention, each linking to the page that deals with it', async () => {
    serve({ overdueTotal: 3, reconciliationTotal: 2 })
    renderDashboard()

    const attention = panel('Needs attention')
    expect(await within(attention).findByRole('link', { name: /3 overdue installments/ })).toHaveAttribute('href', '/admin/payments?view=overdue')
    expect(within(attention).getByRole('link', { name: /2 payment records need checking/ })).toHaveAttribute('href', '/admin/payments?view=reconciliation')
  })

  it('says nothing needs attention only when both checks succeeded and are clear', async () => {
    serve()
    renderDashboard()

    expect(await within(panel('Needs attention')).findByText(/Nothing needs attention/)).toBeInTheDocument()
  })

  it('does not say nothing needs attention when the checks failed', async () => {
    serve({ fail: ['/api/admin/payments/overdue-installments', '/api/admin/payments/reconciliation'] })
    renderDashboard()

    const attention = panel('Needs attention')
    expect(await within(attention).findByRole('alert')).toHaveTextContent("The checks couldn't be loaded.")
    expect(attention).not.toHaveTextContent('Nothing needs attention')
  })

  it('shows the newest audit entries with who did what', async () => {
    serve({
      audit: [
        entry(),
        entry({ id: 2, event: 'notice.published', category: 'notice', actor: null, reason: 'Term start' }),
      ],
    })
    renderDashboard()

    const activity = panel('Recent activity')
    expect(await within(activity).findByText('ama@example.com')).toBeInTheDocument()
    expect(within(activity).getByText('Payment reviewed')).toBeInTheDocument()
    expect(within(activity).getByText('System')).toBeInTheDocument()
    expect(within(activity).getByText('Notice published: Term start')).toBeInTheDocument()
    expect(get).toHaveBeenCalledWith('/api/admin/audit-logs', expect.objectContaining({ params: { per_page: 4 } }))
  })

  it('says when there is no activity, and reports a failure with a way to try again', async () => {
    serve()
    const { unmount } = renderDashboard()
    expect(await within(panel('Recent activity')).findByText('No activity has been recorded yet.')).toBeInTheDocument()
    unmount()

    serve({ fail: ['/api/admin/audit-logs'] })
    renderDashboard()
    const activity = panel('Recent activity')
    expect(await within(activity).findByRole('alert')).toHaveTextContent("couldn't load recent activity")

    serve({ audit: [entry()] })
    await userEvent.click(within(activity).getByRole('button', { name: 'Try again' }))
    expect(await within(activity).findByText('ama@example.com')).toBeInTheDocument()
  })

  it('marks a missing figure unavailable instead of showing zero', async () => {
    serve({ metrics: { total_enrollments: 3 } })
    renderDashboard()

    expect(await within(card('Enrolments')).findByText('3')).toBeInTheDocument()
    expect(card('Students')).toHaveTextContent('Not available yet')
  })

  it('reports a failed metrics request without zeros, and can try again', async () => {
    serve({ fail: ['/api/admin/metrics'] })
    renderDashboard()

    expect(await screen.findByText(/couldn't load the dashboard figures/)).toBeInTheDocument()
    expect(card('Students')).toHaveTextContent('Couldn')
    expect(card('Students')).not.toHaveTextContent('0')

    serve({ metrics: { total_students: 7, total_enrollments: 3 } })
    await userEvent.click(screen.getAllByRole('button', { name: 'Try again' })[0])

    expect(await within(card('Students')).findByText('7')).toBeInTheDocument()
  })

  it('treats an unexpected metrics response as an error', async () => {
    serve()
    get.mockImplementation(async (url: string) => {
      if (url === '/api/admin/metrics') return { data: '<!doctype html>' } as never
      throw new Error('offline')
    })
    renderDashboard()

    expect(await screen.findByText('The server sent an unexpected response.')).toBeInTheDocument()
  })

  it('links only to pages that exist, and has no controls for features that do not', () => {
    get.mockReturnValue(new Promise(() => {}) as never)
    renderDashboard()

    expect(screen.getByRole('link', { name: 'Add user' })).toHaveAttribute('href', '/admin/users?add=user')
    expect(screen.getByRole('link', { name: 'View payments' })).toHaveAttribute('href', '/admin/payments')
    expect(screen.getByRole('link', { name: 'View students' })).toHaveAttribute('href', '/admin/students')
    expect(within(card('Enrolments')).queryByRole('link')).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /export/i })).not.toBeInTheDocument()
  })

  it('shows the three panels with no data behind them as unavailable, with no figures or buttons', () => {
    get.mockReturnValue(new Promise(() => {}) as never)
    renderDashboard()

    for (const name of ['Waiting for you', 'Cohort payments', 'Next reminder run']) {
      const unavailable = panel(name)
      expect(within(unavailable).queryByRole('button')).not.toBeInTheDocument()
      expect(within(unavailable).queryByRole('link')).not.toBeInTheDocument()
      expect(unavailable).not.toHaveTextContent(/\d/)
    }
    expect(panel('Waiting for you')).toHaveTextContent('no approval step yet')
    expect(panel('Cohort payments')).toHaveTextContent('Payments are not yet reported by cohort')
    expect(panel('Next reminder run')).toHaveTextContent('not set up yet')
  })
})
