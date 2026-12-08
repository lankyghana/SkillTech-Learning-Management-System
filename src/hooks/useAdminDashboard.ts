// The admin dashboard's one request: GET /api/admin/metrics (AdminMetricsController@index).
// Used by src/pages/admin/Dashboard.tsx, which hands each panel its part.
import { useAdminQuery } from '@/hooks/useAdminQuery'
import { getDashboard } from '@/services/adminApi'
import type { AdminDashboardData } from '@/types/adminApi'

export type AdminDashboardState =
  | { status: 'loading' }
  | { status: 'error'; message: string }
  | { status: 'ready'; data: AdminDashboardData }

const FAILED_MESSAGE = "We couldn't load the dashboard figures. Check your connection and try again."

export const useAdminDashboard = (today: string) => {
  const { state, reload } = useAdminQuery(
    async (signal) => {
      const data = await getDashboard(today, signal)
      // A page of HTML or an older server must not be read as a platform with nothing in it.
      return data?.counts?.users && data.attention ? data : null
    },
    today,
    FAILED_MESSAGE
  )

  const dashboard: AdminDashboardState =
    state.status === 'ready'
      ? state.data
        ? { status: 'ready', data: state.data }
        : { status: 'error', message: 'The server sent an unexpected response.' }
      : state.status === 'loading'
        ? { status: 'loading' }
        : { status: 'error', message: state.status === 'error' ? state.message : FAILED_MESSAGE }

  return { state: dashboard, retry: reload }
}
