import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { AdminNotifications } from '@/components/admin/AdminNotifications'
import { toAlerts } from '@/hooks/useAdminAlerts'
import { getReconciliation, listOverdueInstallments } from '@/services/adminApi'
import { useAdminAlertsStore } from '@/store/adminAlertsStore'

vi.mock('@/services/adminApi', () => ({
  listOverdueInstallments: vi.fn(),
  getReconciliation: vi.fn(),
}))

// The stored notifications under the alerts have their own tests (NotificationBell.test.tsx).
vi.mock('@/services/notifications', () => ({
  getUnreadCount: vi.fn().mockResolvedValue(0),
  listNotifications: vi.fn().mockResolvedValue({ items: [], nextCursor: null }),
}))

const overdue = vi.mocked(listOverdueInstallments)
const reconciliation = vi.mocked(getReconciliation)

const emptySection = { total: 0, payments: [] }
const report = (over: Record<string, unknown> = {}) =>
  ({
    stale_hours: 24,
    verified_at_available: true,
    enrolment_amount_mismatches: { total: 0, items: [] },
    successful_without_enrolment: emptySection,
    stale_pending: emptySection,
    ...over,
  }) as never

const overduePage = (total: number, truncated = false) => ({ data: [], total, truncated, totals: [] }) as never

const renderBell = () =>
  render(
    <MemoryRouter future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Routes>
        <Route path="/" element={<AdminNotifications />} />
        <Route path="/admin/payments" element={<p>payments page</p>} />
      </Routes>
    </MemoryRouter>
  )

describe('Admin notifications', () => {
  beforeEach(() => {
    overdue.mockReset()
    reconciliation.mockReset()
    useAdminAlertsStore.setState({ fromDashboard: null })
  })

  it('asks for nothing on the dashboard, and shows what the dashboard loaded', async () => {
    useAdminAlertsStore.setState({ fromDashboard: toAlerts({ total: 3, truncated: false }, { total: 0 }) })
    render(
      <MemoryRouter initialEntries={['/admin']} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
        <AdminNotifications />
      </MemoryRouter>
    )

    expect(await screen.findByRole('button', { name: 'Notifications, 1 item needs attention' })).toBeInTheDocument()
    expect(overdue).not.toHaveBeenCalled()
    expect(reconciliation).not.toHaveBeenCalled()
  })

  it('shows a count on the bell and lists each alert with a link', async () => {
    overdue.mockResolvedValue(overduePage(3))
    reconciliation.mockResolvedValue(report({ stale_pending: { total: 2, payments: [] } }))
    renderBell()

    const bell = await screen.findByRole('button', { name: 'Notifications, 2 items need attention' })
    await userEvent.click(bell)

    expect(screen.getByRole('link', { name: /3 overdue installments/ })).toHaveAttribute('href', '/admin/payments?view=overdue')
    expect(screen.getByRole('link', { name: /2 payment records need checking/ })).toHaveAttribute('href', '/admin/payments?view=reconciliation')
  })

  it('adds up every reconciliation section', async () => {
    overdue.mockResolvedValue(overduePage(0))
    reconciliation.mockResolvedValue(
      report({
        enrolment_amount_mismatches: { total: 1, items: [] },
        successful_without_enrolment: { total: 1, payments: [] },
        stale_pending: { total: 1, payments: [] },
        successful_unverified: { total: 1, payments: [] },
        received_on_withdrawn_enrolment: { total: 1, payments: [] },
        verification_mismatches: { total: 1, payments: [] },
      })
    )
    renderBell()

    await userEvent.click(await screen.findByRole('button', { name: 'Notifications, 1 item needs attention' }))

    expect(screen.getByRole('link', { name: /6 payment records need checking/ })).toBeInTheDocument()
  })

  it('says so when the overdue list was cut short', async () => {
    overdue.mockResolvedValue(overduePage(500, true))
    reconciliation.mockResolvedValue(report())
    renderBell()

    await userEvent.click(await screen.findByRole('button', { name: /needs attention/ }))

    expect(screen.getByRole('link', { name: /At least 500 overdue installments/ })).toBeInTheDocument()
  })

  it('says nothing needs attention when both checks are clear', async () => {
    overdue.mockResolvedValue(overduePage(0))
    reconciliation.mockResolvedValue(report())
    renderBell()

    const bell = screen.getByRole('button', { name: 'Notifications' })
    await userEvent.click(bell)

    expect(await screen.findByText('Nothing needs attention')).toBeInTheDocument()
    expect(bell).toHaveAccessibleName('Notifications')
  })

  it('keeps the alerts that loaded when one check fails, and retries', async () => {
    overdue.mockRejectedValue(new Error('network'))
    reconciliation.mockResolvedValue(report({ stale_pending: { total: 1, payments: [] } }))
    renderBell()

    await userEvent.click(await screen.findByRole('button', { name: /needs attention/ }))

    expect(screen.getByRole('link', { name: /1 payment record needs checking/ })).toBeInTheDocument()
    expect(screen.getByRole('alert')).toHaveTextContent("One check couldn't be loaded.")

    overdue.mockResolvedValue(overduePage(4))
    await userEvent.click(screen.getByRole('button', { name: 'Try again' }))

    expect(await screen.findByRole('link', { name: /4 overdue installments/ })).toBeInTheDocument()
    expect(screen.queryByRole('alert')).not.toBeInTheDocument()
  })

  it('never reports "nothing needs attention" when both checks fail', async () => {
    overdue.mockRejectedValue(new Error('network'))
    reconciliation.mockRejectedValue(new Error('network'))
    renderBell()

    await userEvent.click(screen.getByRole('button', { name: 'Notifications' }))

    expect(await screen.findByRole('alert')).toHaveTextContent("The checks couldn't be loaded.")
    expect(screen.queryByText('Nothing needs attention')).not.toBeInTheDocument()
  })

  it('reads the checks again each time it is opened', async () => {
    overdue.mockResolvedValue(overduePage(0))
    reconciliation.mockResolvedValue(report())
    renderBell()
    await waitFor(() => expect(overdue).toHaveBeenCalledTimes(1))

    await userEvent.click(screen.getByRole('button', { name: 'Notifications' }))

    await waitFor(() => expect(overdue).toHaveBeenCalledTimes(2))
  })

  it('closes with Escape and returns focus, and closes after following a link', async () => {
    overdue.mockResolvedValue(overduePage(1))
    reconciliation.mockResolvedValue(report())
    renderBell()

    const bell = await screen.findByRole('button', { name: /needs attention/ })
    await userEvent.click(bell)
    await userEvent.keyboard('{Escape}')
    expect(bell).toHaveAttribute('aria-expanded', 'false')
    expect(bell).toHaveFocus()

    await userEvent.click(bell)
    await userEvent.click(screen.getByRole('link', { name: /1 overdue installment/ }))
    expect(await screen.findByText('payments page')).toBeInTheDocument()
  })
})
