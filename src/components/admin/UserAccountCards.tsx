// What an administrator reads about one account before acting (#29): enrolments, restrictions
// and the notices placed on it.
import { Link } from 'react-router-dom'
import { enrollmentStatus } from '@/components/admin/adminStatus'
import { StatusChip } from '@/components/admin/StatusChip'
import { enrollmentPayment, formatDate } from '@/components/admin/userDisplay'
import { formatMinor } from '@/lib/money'
import type { AdminUserDetail } from '@/types/adminApi'

export const cardStyles = 'rounded-[28px] bg-white p-5 sm:p-6'

const headingStyles = 'font-admin text-2xl font-bold text-text'
const listStyles = 'mt-4 divide-y divide-slate-100 border-t border-slate-100'

const RESTRICTION_REASONS: Record<string, string> = {
  overdue_installment: 'Overdue instalment',
  manual: 'Placed by an administrator',
  policy: 'Conduct or policy',
  legacy_flag: 'Carried over from earlier records',
}

export const EnrollmentsCard = ({ user }: { user: AdminUserDetail }) => (
  <section aria-labelledby="user-enrolments" className={cardStyles}>
    <h2 id="user-enrolments" className={headingStyles}>
      Enrolments
    </h2>

    {user.enrollments.length === 0 ? (
      <p className="mt-4 text-sm text-text-soft">{user.role === 'student' ? 'No enrolments yet.' : 'Enrolments apply to students only.'}</p>
    ) : (
      <ul className={listStyles}>
        {user.enrollments.map((enrollment) => {
          const state = enrollmentStatus(enrollment.status)
          const payment = enrollmentPayment(enrollment.payment_status)
          return (
            <li key={enrollment.id} className="flex flex-wrap items-center justify-between gap-3 py-4">
              <div className="min-w-0">
                <Link
                  to={`/admin/enrollments/${enrollment.id}`}
                  className="block truncate rounded font-semibold text-text hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                >
                  {enrollment.course?.title ?? 'Course unavailable'}
                </Link>
                <p className="text-sm text-text-soft">{enrollment.cohort ? `${enrollment.cohort.name} (${enrollment.cohort.code})` : 'No cohort'}</p>
                <p className="font-admin-mono text-xs text-text-soft">
                  Enrolled {formatDate(enrollment.enrolled_at ?? '')}
                  {enrollment.balance_minor > 0 && ` · ${formatMinor(enrollment.balance_minor, enrollment.currency)} outstanding`}
                </p>
              </div>
              <div className="flex flex-wrap items-center gap-2">
                <StatusChip tone={state.tone}>{state.label}</StatusChip>
                <StatusChip tone={payment.tone}>{payment.label}</StatusChip>
                {!enrollment.access.withdrawn && !enrollment.access.manually_restricted && (
                  <Link
                    to={`/admin/restrictions?enrollment_id=${enrollment.id}&course_title=${encodeURIComponent(enrollment.course?.title ?? '')}&new=1`}
                    aria-label={`Restrict access to ${enrollment.course?.title ?? 'this course'}`}
                    className="text-sm font-semibold text-primary hover:underline"
                  >
                    Restrict
                  </Link>
                )}
              </div>
            </li>
          )
        })}
      </ul>
    )}
  </section>
)

export const RestrictionsCard = ({ user }: { user: AdminUserDetail }) => {
  const deactivated = user.status === 'suspended'
  // Worked out by the server from the same rules that block course content.
  const paused = user.enrollments.filter((enrollment) => !enrollment.access.withdrawn && (enrollment.access.overdue || enrollment.access.manually_restricted))
  const clear = !deactivated && paused.length === 0 && user.restrictions.length === 0

  return (
    <section aria-labelledby="user-restrictions" className={cardStyles}>
      <h2 id="user-restrictions" className={headingStyles}>
        Restrictions
      </h2>

      {clear && <p className="mt-4 text-sm text-text-soft">No restrictions on this account.</p>}

      {deactivated && <p className="mt-4 rounded-2xl bg-red-50 px-4 py-3 text-sm text-red-800">Deactivated: this account cannot sign in.</p>}

      {paused.length > 0 && (
        <>
          <h3 className="mt-4 text-sm font-semibold text-text">Courses paused now</h3>
          <ul className="mt-2 space-y-2 text-sm">
            {paused.map((enrollment) => (
              <li key={enrollment.id} className="flex flex-wrap items-center justify-between gap-2">
                <span className="text-text">{enrollment.course?.title ?? 'Course unavailable'}</span>
                <span className="flex flex-wrap gap-1">
                  {enrollment.access.manually_restricted && <StatusChip tone="red">Administrator hold</StatusChip>}
                  {enrollment.access.overdue && <StatusChip tone="amber">Overdue balance</StatusChip>}
                </span>
              </li>
            ))}
          </ul>
        </>
      )}

      {user.restrictions.length > 0 && (
        <>
          <h3 className="mt-4 text-sm font-semibold text-text">Open restriction records</h3>
          <ul className="mt-2 space-y-3 text-sm">
            {user.restrictions.map((restriction) => (
              <li key={restriction.id}>
                <p className="text-text">
                  {restriction.scope === 'account' ? 'Whole account' : (restriction.course?.title ?? 'One enrolment')}
                  {' · '}
                  {RESTRICTION_REASONS[restriction.reason] ?? restriction.reason}
                </p>
                {restriction.note && <p className="whitespace-pre-line text-text-soft">{restriction.note}</p>}
                <p className="font-admin-mono text-xs text-text-soft">
                  Since {formatDate(restriction.restricted_at ?? '')} by {restriction.restricted_by?.name ?? 'the system'}
                </p>
              </li>
            ))}
          </ul>
        </>
      )}
    </section>
  )
}

export const NoticesCard = ({ user }: { user: AdminUserDetail }) => (
  <section aria-labelledby="user-notices" className={cardStyles}>
    <h2 id="user-notices" className={headingStyles}>
      Active notices
    </h2>

    {user.notices.length === 0 ? (
      <p className="mt-4 text-sm text-text-soft">No active notices on this account.</p>
    ) : (
      <ul className={listStyles}>
        {user.notices.map((notice) => (
          <li key={notice.id} className="py-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <p className="font-semibold text-text">{notice.title}</p>
              <StatusChip tone="grey">{notice.category.charAt(0).toUpperCase() + notice.category.slice(1)}</StatusChip>
            </div>
            <p className="mt-1 whitespace-pre-line text-sm text-text">{notice.body}</p>
            <p className="mt-1 font-admin-mono text-xs text-text-soft">
              Published {formatDate(notice.published_at ?? '')}
              {notice.created_by && ` by ${notice.created_by.name}`}
              {notice.expires_at && ` · expires ${formatDate(notice.expires_at)}`}
            </p>
          </li>
        ))}
      </ul>
    )}
  </section>
)
