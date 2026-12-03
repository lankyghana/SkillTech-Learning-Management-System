import { Link } from 'react-router-dom'
import { AdminErrorNotice } from '@/components/admin/AdminErrorNotice'
import { adminButton } from '@/components/admin/adminButtonStyles'
import { StatCard, type Figure } from '@/components/admin/StatCard'
import { useAdminMetrics, type AdminMetricsState } from '@/hooks/useAdminMetrics'
import { useAuth } from '@/hooks/useAuth'

const formatAsOf = (date: Date) =>
  new Intl.DateTimeFormat('en-GB', { dateStyle: 'long', timeStyle: 'short' }).format(date)

const toFigure = (state: AdminMetricsState, key: 'students' | 'enrollments', hint: (value: number) => string): Figure => {
  if (state.status !== 'ready') return { status: state.status }

  const value = state.totals[key]
  return value === null
    ? { status: 'unavailable', reason: 'The server did not send this figure' }
    : { status: 'ready', value, hint: hint(value) }
}

export const AdminDashboard = () => {
  const { appUser } = useAuth()
  const { state, retry } = useAdminMetrics()
  const firstName = (appUser?.full_name || appUser?.name || '').trim().split(/\s+/)[0]

  const students = toFigure(state, 'students', (value) =>
    value === 0 ? 'No student accounts yet' : 'All student accounts'
  )
  const enrolments = toFigure(state, 'enrollments', (value) =>
    value === 0 ? 'No enrolments yet' : 'All except failed, including part-paid'
  )

  // The design's lower panels (collections, approvals, attention, activity, cohort payments and
  // reminders) are added here as their data sources become available.
  return (
    <div className="p-2 font-admin sm:p-3 lg:p-0">
      <div className="flex flex-wrap items-center justify-between gap-4">
        <div>
          <h1 className="font-admin text-[32px] font-bold leading-tight sm:text-[44px]">Dashboard</h1>
          <p className="mt-1 text-[15px] text-text-soft">
            {firstName ? (
              <>
                Welcome back, {firstName} <span aria-hidden="true">👋</span>
              </>
            ) : (
              'Welcome back.'
            )}
            {state.status === 'ready' && <> Current totals as of {formatAsOf(state.loadedAt)}.</>}
          </p>
        </div>

        {/* Opens the create-user form on the Users page, which handles administrator invitations. */}
        <Link to="/admin/users?add=user" className={adminButton('navy')}>
          Add user
        </Link>
      </div>

      {state.status === 'error' && (
        <div className="mt-4">
          <AdminErrorNotice message={state.message} onRetry={retry} />
        </div>
      )}

      <section aria-label="Key figures" className="mt-4 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <StatCard
          title="Confirmed"
          featured
          figure={{ status: 'unavailable', reason: 'Needs monthly totals for each currency' }}
          link={{ to: '/admin/payments', label: 'View payments' }}
        />
        <StatCard title="Students" figure={students} link={{ to: '/admin/students', label: 'View students' }} />
        <StatCard title="Enrolments" figure={enrolments} />
        <StatCard title="Overdue" figure={{ status: 'unavailable', reason: 'Needs overdue totals from the server' }} />
      </section>
    </div>
  )
}
