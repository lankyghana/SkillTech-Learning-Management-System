import { useEffect, useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import { AdminErrorNotice } from '@/components/admin/AdminErrorNotice'
import { adminButton } from '@/components/admin/adminButtonStyles'
import { StatCard, type Figure } from '@/components/admin/StatCard'
import { CollectionsPanel } from '@/components/admin/dashboard/CollectionsPanel'
import {
  collectionsSeries,
  confirmedFigure,
  monthPeriod,
  overdueFigure,
  previousMonthToDate,
  weekPeriods,
  ymd,
  type CollectionsSeries,
} from '@/components/admin/dashboard/dashboardFigures'
import { NeedsAttentionPanel } from '@/components/admin/dashboard/NeedsAttentionPanel'
import type { PanelState } from '@/components/admin/dashboard/panelState'
import { RecentActivityPanel } from '@/components/admin/dashboard/RecentActivityPanel'
import { UnavailablePanel } from '@/components/admin/dashboard/UnavailablePanel'
import { useAdminDashboard, type AdminDashboardState } from '@/hooks/useAdminDashboard'
import { toAlerts, type AdminAlertsState } from '@/hooks/useAdminAlerts'
import { useAuth } from '@/hooks/useAuth'
import { useAdminAlertsStore } from '@/store/adminAlertsStore'
import type { AdminDashboardData } from '@/types/adminApi'

const toFigure = (state: AdminDashboardState, build: (data: AdminDashboardData) => Figure): Figure =>
  state.status === 'ready' ? build(state.data) : { status: state.status }

/** A panel is in error when the request failed, or when the server could not read its part. */
const toPanel = <T,>(state: AdminDashboardState, build: (data: AdminDashboardData) => T | null, failed: string): PanelState<T> => {
  if (state.status === 'loading') return state

  const data = state.status === 'ready' ? build(state.data) : null
  return data === null ? { status: 'error', message: failed } : { status: 'ready', data }
}

const count = (value: unknown, hint: string): Figure =>
  typeof value === 'number' && Number.isInteger(value) && value >= 0
    ? { status: 'ready', value, hint }
    : { status: 'unavailable', reason: 'The server did not send this figure' }

// A missing value must not crash the page: `count` then reports the figure as unavailable.
const number = (value: number) => Number(value).toLocaleString('en-GB')
const some = (value: number, one: string) => `${number(value)} ${value === 1 ? one : `${one}s`}`

export const AdminDashboard = () => {
  const { appUser } = useAuth()
  const [now] = useState(() => new Date())
  const { state, retry } = useAdminDashboard(ymd(now))
  const thisMonth = monthPeriod(now)
  const lastMonth = previousMonthToDate(now)

  // One answer feeds both the panel below and the header bell.
  const data = state.status === 'ready' ? state.data : null
  const attention = useMemo<AdminAlertsState>(
    () =>
      state.status === 'loading'
        ? { status: 'loading' }
        : toAlerts(data?.attention.overdue_installments ?? null, data?.attention.reconciliation ?? null),
    [state.status, data]
  )
  useEffect(() => {
    if (attention.status === 'ready') useAdminAlertsStore.setState({ fromDashboard: attention })
  }, [attention])

  const firstName = (appUser?.full_name || appUser?.name || '').trim().split(/\s+/)[0]

  const collections = toPanel<CollectionsSeries>(
    state,
    ({ collections }) => {
      const weeks = weekPeriods(now)
      const totals = weeks.map((week) => collections?.weeks.find((sent) => sent.from === week.from)?.totals)
      // A week the server did not send is not a week with nothing in it.
      return totals.every((week) => week !== undefined) ? collectionsSeries(weeks, totals) : null
    },
    "We couldn't load the weekly figures."
  )
  const activity = toPanel(state, (data) => data.recent_activity, "We couldn't load recent activity.")

  const confirmed = toFigure(state, ({ collections }) =>
    collections
      ? confirmedFigure(collections.this_month.totals, collections.last_month.totals, thisMonth.label, lastMonth.label)
      : { status: 'error' }
  )
  const overdue = toFigure(state, ({ outstanding }) => (outstanding ? overdueFigure(outstanding) : { status: 'error' }))
  const students = toFigure(state, ({ counts }) =>
    count(counts.users.student, counts.users.student === 0 ? 'No student accounts yet' : 'All student accounts')
  )
  const enrolments = toFigure(state, ({ counts }) =>
    count(counts.enrollments, counts.enrollments === 0 ? 'No enrolments yet' : 'All except failed, including part-paid')
  )
  const users = toFigure(state, ({ counts: { users } }) =>
    count(users.total, `${some(users.student, 'student')} · ${some(users.instructor, 'instructor')} · ${some(users.admin, 'administrator')}`)
  )
  const courses = toFigure(state, ({ counts: { courses } }) =>
    count(
      courses.total,
      courses.total === 0
        ? 'No courses yet'
        : `${number(courses.published)} published · ${number(courses.draft)} draft · ${number(courses.archived)} archived`
    )
  )
  const cohorts = toFigure(state, ({ counts: { cohorts } }) =>
    cohorts
      ? count(
          cohorts.total,
          cohorts.total === 0
            ? 'No cohorts yet'
            : `${number(cohorts.active)} active · ${number(cohorts.draft)} draft · ${number(cohorts.archived)} archived`
        )
      : { status: 'error' }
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
        <StatCard title="Confirmed" featured figure={confirmed} link={{ to: '/admin/payments', label: 'View payments' }} />
        <StatCard title="Students" figure={students} link={{ to: '/admin/students', label: 'View students' }} />
        <StatCard title="Enrolments" figure={enrolments} />
        <StatCard
          title="Overdue"
          figure={overdue}
          link={{ to: '/admin/payments?view=outstanding', label: 'View outstanding balances' }}
        />
      </section>

      <section aria-label="Platform totals" className="mt-4 grid gap-4 sm:grid-cols-3">
        <StatCard title="Users" figure={users} link={{ to: '/admin/users', label: 'View users' }} />
        <StatCard title="Courses" figure={courses} link={{ to: '/admin/courses', label: 'View courses' }} />
        <StatCard title="Cohorts" figure={cohorts} />
      </section>

      {/* The design's three-across rows. Below xl the first panel of each row takes the full width. */}
      <div className="mt-4 grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-[minmax(0,1.33fr)_minmax(0,1fr)_minmax(0,1fr)]">
        <div className="min-w-0 md:col-span-2 xl:col-span-1">
          <CollectionsPanel state={collections} onRetry={retry} />
        </div>
        <UnavailablePanel
          title="Waiting for you"
          heading="Nothing to approve here"
          reason="Access is paused automatically when a payment is overdue, so there is no approval step yet."
        />
        <NeedsAttentionPanel state={attention} onRetry={retry} />
      </div>

      <div className="mt-4 grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-[minmax(0,1.33fr)_minmax(0,1fr)_minmax(0,1fr)]">
        <div className="min-w-0 md:col-span-2 xl:col-span-1">
          <RecentActivityPanel state={activity} onRetry={retry} />
        </div>
        <UnavailablePanel
          title="Cohort payments"
          heading="Not available yet"
          reason="Payments are not yet reported by cohort."
        />
        <UnavailablePanel navy title="Next reminder run" heading="Nothing scheduled" reason="Payment reminders are not set up yet." />
      </div>
    </div>
  )
}
