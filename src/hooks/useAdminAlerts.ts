// Things that need an administrator's attention, worked out from reads the admin API already has.
// There is no notification service: nothing is stored, sent or marked as read. Each alert is a live
// count that goes away when the underlying records are put right.
//
// Used by src/components/admin/AdminNotifications.tsx.
import { useCallback, useEffect, useState } from 'react'
import { getReconciliation, listOverdueInstallments } from '@/services/adminApi'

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

export type AdminAlertsState =
  | { status: 'loading' }
  | { status: 'ready'; alerts: AdminAlert[]; failed: number; loadedAt: Date }

const STALE_HOURS = 24

const plural = (count: number, one: string, many: string) => (count === 1 ? one : many)

const toCount = (value: unknown): number => (typeof value === 'number' && Number.isInteger(value) && value > 0 ? value : 0)

export const useAdminAlerts = () => {
  const [state, setState] = useState<AdminAlertsState>({ status: 'loading' })
  const [attempt, setAttempt] = useState(0)
  /** Reads the sources again, keeping what is shown until the answers arrive. */
  const refresh = useCallback(() => setAttempt((current) => current + 1), [])

  useEffect(() => {
    const controller = new AbortController()

    const load = async () => {
      const [overdue, reconciliation] = await Promise.allSettled([
        listOverdueInstallments({ per_page: 1 }, controller.signal),
        getReconciliation(STALE_HOURS, controller.signal),
      ])
      if (controller.signal.aborted) return

      const alerts: AdminAlert[] = []
      let failed = 0

      if (overdue.status === 'fulfilled') {
        const count = toCount(overdue.value?.total)
        if (count > 0) {
          alerts.push({
            id: 'overdue-installments',
            count,
            atLeast: overdue.value.truncated === true,
            title: `${count.toLocaleString('en-GB')} overdue ${plural(count, 'installment', 'installments')}`,
            detail: 'Unpaid and past the due date plus grace.',
            to: '/admin/payments?view=overdue',
          })
        }
      } else {
        failed += 1
      }

      if (reconciliation.status === 'fulfilled') {
        const report = reconciliation.value
        const count =
          toCount(report?.enrolment_amount_mismatches?.total) +
          toCount(report?.successful_without_enrolment?.total) +
          toCount(report?.stale_pending?.total) +
          toCount(report?.successful_unverified?.total) +
          toCount(report?.received_on_withdrawn_enrolment?.total) +
          toCount(report?.verification_mismatches?.total)
        if (count > 0) {
          alerts.push({
            id: 'reconciliation',
            count,
            atLeast: false,
            title: `${count.toLocaleString('en-GB')} payment ${plural(count, 'record needs', 'records need')} checking`,
            detail: 'Payments and enrolments that disagree, or payments stuck pending.',
            to: '/admin/payments?view=reconciliation',
          })
        }
      } else {
        failed += 1
      }

      setState({ status: 'ready', alerts, failed, loadedAt: new Date() })
    }

    load()

    return () => controller.abort()
  }, [attempt])

  return { state, refresh }
}
