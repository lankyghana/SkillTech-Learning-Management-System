import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { AdminDashboard } from '@/pages/admin/Dashboard'
import apiClient from '@/services/apiClient'
import { useAuthStore } from '@/store/authStore'
import { useAdminAlertsStore } from '@/store/adminAlertsStore'

vi.mock('@/lib/api', () => ({ api: { get: vi.fn(), post: vi.fn() } }))
vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn() } }))

const get = vi.mocked(apiClient.get)

const totals = (currency: string, successful_minor: number) => ({ currency, successful_minor })

interface Replies {
  counts?: Record<string, unknown>
  /** Payment totals by the first day of the period. */
  paymentsByFrom?: Record<string, ReturnType<typeof totals>[]>
  collections?: null
  outstanding?: unknown[] | null
  overdueTotal?: number | null
  reconciliationTotal?: number | null
  audit?: unknown[] | null
  fail?: boolean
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

const WEEKS = ['2026-10-26', '2026-11-02', '2026-11-09', '2026-11-16', '2026-11-23', '2026-11-30', '2026-12-07']

const dashboard = (replies: Replies = {}) => {
  const period = (from: string) => ({ from, to: from, totals: replies.paymentsByFrom?.[from] ?? [] })
  const given = <T,>(value: T | undefined, fallback: T) => (value === undefined ? fallback : value)
  const overdue = given(replies.overdueTotal, 0)
  const reconciliation = given(replies.reconciliationTotal, 0)

  return {
    metrics: { total_revenue: 98765 },
    counts: replies.counts ?? {
      users: { total: 421, student: 412, instructor: 8, admin: 1 },
      courses: { total: 14, published: 9, draft: 4, archived: 1 },
      cohorts: { total: 3, draft: 1, active: 2, archived: 0 },
      enrollments: 1036,
    },
    collections:
      replies.collections === null
        ? null
        : { this_month: period('2026-12-01'), last_month: period('2026-11-01'), weeks: WEEKS.map(period) },
    outstanding: given(replies.outstanding, []),
    attention: {
      overdue_installments: overdue === null ? null : { total: overdue, truncated: false },
      reconciliation: reconciliation === null ? null : { total: reconciliation },
    },
    recent_activity: given(replies.audit, []),
  }
}

/** The dashboard makes one request; anything else is a mistake. */
const serve = (replies: Replies = {}) => {
  get.mockImplementation((async (url: string) => {
    if (url !== '/api/admin/metrics') throw new Error(`unexpected request: ${url}`)
    if (replies.fail) throw new Error('offline')

    return { data: dashboard(replies) }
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
    useAdminAlertsStore.setState({ fromDashboard: null })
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

    for (const name of ['Confirmed', 'Students', 'Enrolments', 'Overdue', 'Users', 'Courses', 'Cohorts']) {
      expect(card(name)).toHaveAttribute('aria-busy', 'true')
      expect(within(card(name)).getByText('Loading')).toBeInTheDocument()
      expect(card(name)).not.toHaveTextContent('0')
    }
  })

  it('loads the whole page from one request, for the viewer\u2019s own date', async () => {
    serve()
    renderDashboard()
    await within(card('Students')).findByText('412')

    expect(get).toHaveBeenCalledTimes(1)
    expect(get).toHaveBeenCalledWith('/api/admin/metrics', expect.objectContaining({ params: { today: '2026-12-07' } }))
  })

  it('counts users, courses and cohorts, each with its breakdown', async () => {
    serve()
    renderDashboard()

    expect(await within(card('Users')).findByText('421')).toBeInTheDocument()
    expect(card('Users')).toHaveTextContent('412 students · 8 instructors · 1 administrator')
    expect(within(card('Courses')).getByText('14')).toBeInTheDocument()
    expect(card('Courses')).toHaveTextContent('9 published · 4 draft · 1 archived')
    expect(within(card('Cohorts')).getByText('3')).toBeInTheDocument()
    expect(card('Cohorts')).toHaveTextContent('2 active · 1 draft · 0 archived')
  })

  it('shows a part the server could not read as an error, never as zero', async () => {
    serve({
      counts: {
        users: { total: 1, student: 0, instructor: 0, admin: 1 },
        courses: { total: 0, published: 0, draft: 0, archived: 0 },
        cohorts: null,
        enrollments: 0,
      },
      collections: null,
      outstanding: null,
      audit: null,
    })
    renderDashboard()

    expect(await within(card('Cohorts')).findByText(/Couldn.t load this figure/)).toBeInTheDocument()
    expect(card('Cohorts')).not.toHaveTextContent('0')
    expect(card('Confirmed')).toHaveTextContent('Couldn')
    expect(card('Overdue')).toHaveTextContent('Couldn')
    expect(within(panel('Collections by week')).getByRole('alert')).toHaveTextContent("couldn't load the weekly figures")
    expect(within(panel('Recent activity')).getByRole('alert')).toHaveTextContent("couldn't load recent activity")
    expect(within(card('Courses')).getByText('No courses yet')).toBeInTheDocument()
  })

  it('shows the totals from the metrics endpoint', async () => {
    serve()
    renderDashboard()

    expect(await within(card('Students')).findByText('412')).toBeInTheDocument()
    expect(within(card('Enrolments')).getByText('1,036')).toBeInTheDocument()
    expect(card('Enrolments')).toHaveTextContent('All except failed, including part-paid')
    expect(card('Enrolments')).not.toHaveTextContent(/active/i)
    expect(screen.getByText(/December figures for money, confirmed records only/)).toBeInTheDocument()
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
    serve({ outstanding: null })
    renderDashboard()

    expect(await within(card('Overdue')).findByText(/Couldn.t load this figure/)).toBeInTheDocument()
    expect(card('Overdue')).not.toHaveTextContent('0')
    expect(within(card('Students')).getByText('412')).toBeInTheDocument()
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
    serve({ overdueTotal: null, reconciliationTotal: null })
    renderDashboard()

    const attention = panel('Needs attention')
    expect(await within(attention).findByRole('alert')).toHaveTextContent("The checks couldn't be loaded.")
    expect(attention).not.toHaveTextContent('Nothing needs attention')
  })

  it('hands the same checks to the header bell', async () => {
    serve({ overdueTotal: 3 })
    renderDashboard()
    await within(panel('Needs attention')).findByRole('link', { name: /3 overdue installments/ })

    expect(useAdminAlertsStore.getState().fromDashboard?.alerts.map((alert) => alert.title)).toEqual(['3 overdue installments'])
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
  })

  it('says when there is no activity, and reports a failure with a way to try again', async () => {
    serve()
    const { unmount } = renderDashboard()
    expect(await within(panel('Recent activity')).findByText('No activity has been recorded yet.')).toBeInTheDocument()
    unmount()

    serve({ audit: null })
    renderDashboard()
    const activity = panel('Recent activity')
    expect(await within(activity).findByRole('alert')).toHaveTextContent("couldn't load recent activity")

    serve({ audit: [entry()] })
    await userEvent.click(within(activity).getByRole('button', { name: 'Try again' }))
    expect(await within(activity).findByText('ama@example.com')).toBeInTheDocument()
  })

  it('marks a missing figure unavailable instead of showing zero', async () => {
    serve({ counts: { users: {}, courses: {}, cohorts: null, enrollments: 3 } })
    renderDashboard()

    expect(await within(card('Enrolments')).findByText('3')).toBeInTheDocument()
    expect(card('Students')).toHaveTextContent('Not available yet')
  })

  it('reports a failed request without zeros, and can try again', async () => {
    serve({ fail: true })
    renderDashboard()

    expect(await screen.findByText(/couldn't load the dashboard figures/)).toBeInTheDocument()
    expect(card('Students')).toHaveTextContent('Couldn')
    expect(card('Students')).not.toHaveTextContent('0')
    expect(panel('Needs attention')).not.toHaveTextContent('Nothing needs attention')

    serve()
    await userEvent.click(screen.getAllByRole('button', { name: 'Try again' })[0])

    expect(await within(card('Students')).findByText('412')).toBeInTheDocument()
  })

  it('treats an unexpected metrics response as an error', async () => {
    get.mockResolvedValue({ data: '<!doctype html>' } as never)
    renderDashboard()

    expect(await screen.findByText('The server sent an unexpected response.')).toBeInTheDocument()
  })

  it('links only to pages that exist, and has no controls for features that do not', () => {
    get.mockReturnValue(new Promise(() => {}) as never)
    renderDashboard()

    expect(screen.getByRole('link', { name: 'Add user' })).toHaveAttribute('href', '/admin/users?add=user')
    expect(screen.getByRole('link', { name: 'View payments' })).toHaveAttribute('href', '/admin/payments')
    expect(screen.getByRole('link', { name: 'View students' })).toHaveAttribute('href', '/admin/students')
    expect(screen.getByRole('link', { name: 'View users' })).toHaveAttribute('href', '/admin/users')
    expect(screen.getByRole('link', { name: 'View courses' })).toHaveAttribute('href', '/admin/courses')
    expect(within(card('Enrolments')).queryByRole('link')).not.toBeInTheDocument()
    expect(within(card('Cohorts')).queryByRole('link')).not.toBeInTheDocument()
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
