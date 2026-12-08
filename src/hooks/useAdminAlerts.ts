// Things that need an administrator's attention, worked out from reads the admin API already has.
// There is no notification service: nothing is stored, sent or marked as read. Each alert is a live
// count that goes away when the underlying records are put right.
//
// Used by src/components/admin/AdminNotifications.tsx. On the dashboard the answers arrive with the
// dashboard's own request, so the bell takes those instead of asking a second time.
import { useCallback, useEffect, useState } from 'react'
import { useLocation } from 'react-router-dom'
import { getReconciliation, listOverdueInstallments } from '@/services/adminApi'
import { useAdminAlertsStore } from '@/store/adminAlertsStore'

export interface AdminAlert {
  id: 'overdue-installments' | 'reconciliation'
  /** How many records need attention. Always above zero: sources with nothing to report are left out. */
  count: number
  /** True when the server says the list was cut short, so the real number may be higher. */
  atLeast: boolean
  title: string
  detail: string
  to: string
}

export interface ReadyAlerts {
  status: 'ready'
  alerts: AdminAlert[]
  /** How many of the two checks could not be read. */
  failed: number
  loadedAt: Date
}

export type AdminAlertsState = { status: 'loading' } | ReadyAlerts

const STALE_HOURS = 24
const DASHBOARD_PATH = '/admin'

const plural = (count: number, one: string, many: string) => (count === 1 ? one : many)

const toCount = (value: unknown): number => (typeof value === 'number' && Number.isInteger(value) && value > 0 ? value : 0)

/** The alerts for the answers of the two checks. Null means that check could not be read. */
export const toAlerts = (
  overdue: { total: number; truncated: boolean } | null,
  reconciliation: { total: number } | null
): ReadyAlerts => {
  const alerts: AdminAlert[] = []

  const late = toCount(overdue?.total)
  if (late > 0) {
    alerts.push({
      id: 'overdue-installments',
      count: late,
      atLeast: overdue?.truncated === true,
      title: `${late.toLocaleString('en-GB')} overdue ${plural(late, 'installment', 'installments')}`,
      detail: 'Unpaid and past the due date plus grace.',
      to: '/admin/payments?view=overdue',
    })
  }

  const unmatched = toCount(reconciliation?.total)
  if (unmatched > 0) {
    alerts.push({
      id: 'reconciliation',
      count: unmatched,
      atLeast: false,
      title: `${unmatched.toLocaleString('en-GB')} payment ${plural(unmatched, 'record needs', 'records need')} checking`,
      detail: 'Payments and enrolments that disagree, or payments stuck pending.',
      to: '/admin/payments?view=reconciliation',
    })
  }

  const failed = (overdue === null ? 1 : 0) + (reconciliation === null ? 1 : 0)

  return { status: 'ready', alerts, failed, loadedAt: new Date() }
}

export const useAdminAlerts = () => {
  const onDashboard = useLocation().pathname === DASHBOARD_PATH
  const fromDashboard = useAdminAlertsStore((store) => store.fromDashboard)
  const [own, setOwn] = useState<AdminAlertsState>({ status: 'loading' })
  const [attempt, setAttempt] = useState(0)
  /** Reads the sources again, keeping what is shown until the answers arrive. */
  const refresh = useCallback(() => setAttempt((current) => current + 1), [])

  // Away from the dashboard the bell reads for itself.
  useEffect(() => {
    if (!onDashboard) setAttempt((current) => current || 1)
  }, [onDashboard])

  useEffect(() => {
    if (attempt === 0) return
    const controller = new AbortController()

    const load = async () => {
      const [overdue, reconciliation] = await Promise.allSettled([
        listOverdueInstallments({ per_page: 1 }, controller.signal),
        getReconciliation(STALE_HOURS, controller.signal),
      ])
      if (controller.signal.aborted) return

      const report = reconciliation.status === 'fulfilled' ? reconciliation.value : null

      setOwn(
        toAlerts(
          overdue.status === 'fulfilled' ? { total: toCount(overdue.value?.total), truncated: overdue.value?.truncated === true } : null,
          reconciliation.status === 'fulfilled'
            ? {
                total:
                  toCount(report?.enrolment_amount_mismatches?.total) +
                  toCount(report?.successful_without_enrolment?.total) +
                  toCount(report?.stale_pending?.total) +
                  toCount(report?.successful_unverified?.total) +
                  toCount(report?.received_on_withdrawn_enrolment?.total) +
                  toCount(report?.verification_mismatches?.total),
              }
            : null
        )
      )
    }

    load()

    return () => controller.abort()
  }, [attempt])

  // Whichever of the two answers is newer.
  const state: AdminAlertsState =
    fromDashboard && (own.status !== 'ready' || fromDashboard.loadedAt > own.loadedAt) ? fromDashboard : own

  return { state, refresh }
}
