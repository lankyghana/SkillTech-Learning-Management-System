// Admin dashboard figures from the Laravel API: GET /api/admin/metrics (AdminMetricsController@index).
// Used by src/pages/admin/Dashboard.tsx.
//
// Only the figures the dashboard may show are read. `total_revenue` is deliberately ignored: it
// covers all time and adds different currencies together.
import { useCallback, useEffect, useState } from 'react'
import apiClient from '@/services/apiClient'
import { apiErrorMessage } from '@/lib/apiError'

export interface AdminTotals {
  /** Every student account, whatever its status. Null when the API did not send a usable count. */
  students: number | null
  /** Every enrolment except failed ones, so part-paid enrolments are included. */
  enrollments: number | null
}

export type AdminMetricsState =
  | { status: 'loading' }
  | { status: 'error'; message: string }
  | { status: 'ready'; totals: AdminTotals; loadedAt: Date }

const FAILED_MESSAGE = "We couldn't load the dashboard figures. Check your connection and try again."

const toCount = (value: unknown): number | null =>
  typeof value === 'number' && Number.isInteger(value) && value >= 0 ? value : null

export const useAdminMetrics = () => {
  const [state, setState] = useState<AdminMetricsState>({ status: 'loading' })
  const [attempt, setAttempt] = useState(0)
  const retry = useCallback(() => setAttempt((current) => current + 1), [])

  useEffect(() => {
    let cancelled = false
    setState({ status: 'loading' })

    const load = async () => {
      try {
        const { data } = await apiClient.get('/api/admin/metrics')
        if (cancelled) return

        const metrics = (data as { metrics?: Record<string, unknown> } | null)?.metrics
        if (!metrics || typeof metrics !== 'object') {
          setState({ status: 'error', message: 'The server sent an unexpected response.' })
          return
        }

        setState({
          status: 'ready',
          totals: {
            students: toCount(metrics.total_students),
            enrollments: toCount(metrics.total_enrollments),
          },
          loadedAt: new Date(),
        })
      } catch (error) {
        if (!cancelled) setState({ status: 'error', message: apiErrorMessage(error, FAILED_MESSAGE) })
      }
    }

    load()

    return () => {
      cancelled = true
    }
  }, [attempt])

  return { state, retry }
}
