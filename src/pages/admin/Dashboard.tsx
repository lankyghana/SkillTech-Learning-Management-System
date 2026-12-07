import { useState } from 'react'
import { Link } from 'react-router-dom'
import { AdminErrorNotice } from '@/components/admin/AdminErrorNotice'
import { adminButton } from '@/components/admin/adminButtonStyles'
import { StatCard, type Figure } from '@/components/admin/StatCard'
import { CollectionsPanel } from '@/components/admin/dashboard/CollectionsPanel'
import { confirmedFigure, monthPeriod, overdueFigure, previousMonthToDate } from '@/components/admin/dashboard/dashboardFigures'
import { NeedsAttentionPanel } from '@/components/admin/dashboard/NeedsAttentionPanel'
import { RecentActivityPanel } from '@/components/admin/dashboard/RecentActivityPanel'
import { UnavailablePanel } from '@/components/admin/dashboard/UnavailablePanel'
import { useAdminQuery } from '@/hooks/useAdminQuery'
import { useAdminMetrics, type AdminMetricsState } from '@/hooks/useAdminMetrics'
import { useAuth } from '@/hooks/useAuth'
import { getOutstanding, getPaymentTotals } from '@/services/adminApi'

const toQueryFigure = <T,>(state: ReturnType<typeof useAdminQuery<T>>['state'], build: (data: T) => Figure): Figure =>
  state.status === 'ready' ? build(state.data) : state.status === 'error' ? { status: 'error' } : { status: 'loading' }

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
  const [now] = useState(() => new Date())
  const thisMonth = monthPeriod(now)
  const lastMonth = previousMonthToDate(now)

  const confirmed = useAdminQuery(
    async (signal) => {
      const [current, previous] = await Promise.all([getPaymentTotals(thisMonth, signal), getPaymentTotals(lastMonth, signal)])
      return { current, previous }
    },
    thisMonth.from,
    "We couldn't load the confirmed payments."
  )
  const overdue = useAdminQuery((signal) => getOutstanding({}, signal), 'overdue', "We couldn't load the overdue amounts.")

  const firstName = (appUser?.full_name || appUser?.name || '').trim().split(/\s+/)[0]

  const students = toFigure(state, 'students', (value) =>
    value === 0 ? 'No student accounts yet' : 'All student accounts'
  )
  const enrolments = toFigure(state, 'enrollments', (value) =>
    value === 0 ? 'No enrolments yet' : 'All except failed, including part-paid'
  )

  // Left out until they have a data source: approvals ("Waiting for you"), cohort payments, the
  // reminder run, and "Export report". See the implementation report, section 5.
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
            {' '}
            {thisMonth.label} figures for money, confirmed records only.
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
          figure={toQueryFigure(confirmed.state, ({ current, previous }) =>
            confirmedFigure(current, previous, thisMonth.label, lastMonth.label)
          )}
          link={{ to: '/admin/payments', label: 'View payments' }}
        />
        <StatCard title="Students" figure={students} link={{ to: '/admin/students', label: 'View students' }} />
        <StatCard title="Enrolments" figure={enrolments} />
        <StatCard
          title="Overdue"
          figure={toQueryFigure(overdue.state, overdueFigure)}
          link={{ to: '/admin/payments?view=outstanding', label: 'View outstanding balances' }}
        />
      </section>

      {/* The design's three-across rows. Below xl the first panel of each row takes the full width. */}
      <div className="mt-4 grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-[minmax(0,1.33fr)_minmax(0,1fr)_minmax(0,1fr)]">
        <div className="min-w-0 md:col-span-2 xl:col-span-1">
          <CollectionsPanel />
        </div>
        <UnavailablePanel
          title="Waiting for you"
          heading="Nothing to approve here"
          reason="Access is paused automatically when a payment is overdue, so there is no approval step yet."
        />
        <NeedsAttentionPanel />
      </div>

      <div className="mt-4 grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-[minmax(0,1.33fr)_minmax(0,1fr)_minmax(0,1fr)]">
        <div className="min-w-0 md:col-span-2 xl:col-span-1">
          <RecentActivityPanel />
        </div>
        <UnavailablePanel
          title="Cohort payments"
          heading="Not available yet"
          reason="Cohorts are not set up, so payments cannot be shown by cohort."
        />
        <UnavailablePanel navy title="Next reminder run" heading="Nothing scheduled" reason="Payment reminders are not set up yet." />
      </div>
    </div>
  )
}
