import { Link } from 'react-router-dom'
import { AdminErrorNotice } from '@/components/admin/AdminErrorNotice'
import { CurrencyTotals } from '@/components/admin/CurrencyTotals'
import { TableSkeleton } from '@/components/admin/TableSkeleton'
import { useAdminCourses } from '@/hooks/useAdminCourses'
import { useAdminQuery } from '@/hooks/useAdminQuery'
import { useListParams } from '@/hooks/useListParams'
import { formatMinor } from '@/lib/money'
import { getOutstanding } from '@/services/adminApi'

/** What is still owed on enrolments that are not withdrawn, one card per currency. */
export const OutstandingView = () => {
  const { get, set } = useListParams()
  const courseId = get('course_id')
  const courses = useAdminCourses()
  const courseQuery = courseId ? `&course_id=${encodeURIComponent(courseId)}` : ''
  const { state, retry } = useAdminQuery((signal) => getOutstanding({ course_id: courseId }, signal), courseId, "We couldn't load the outstanding balances. Check your connection and try again.")

  return (
    <>
      <div className="mb-4 flex flex-wrap items-center gap-3">
        <select
          aria-label="Course"
          value={courseId}
          onChange={(event) => set('course_id', event.target.value)}
          className="h-10 max-w-[320px] rounded-full border border-slate-200 bg-white px-4 text-sm text-text focus:outline-none focus:ring-2 focus:ring-primary"
        >
          <option value="">Course: all</option>
          {courses.state.status === 'ready' &&
            courses.state.courses.map((course) => (
              <option key={course.id} value={course.id}>
                {course.title}
              </option>
            ))}
        </select>
        <Link to={`/admin/enrollments?balance=outstanding${courseQuery}`} className="rounded text-sm font-semibold text-primary hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
          See the enrolments with a balance
        </Link>
        <Link to={`/admin/enrollments?access=overdue${courseQuery}`} className="rounded text-sm font-semibold text-primary hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
          See the overdue ones
        </Link>
      </div>

      {state.status === 'error' ? (
        <AdminErrorNotice message={state.message} onRetry={retry} />
      ) : state.status !== 'ready' ? (
        <div className="rounded-[28px] bg-white p-4 sm:p-6">
          <TableSkeleton label="Loading outstanding balances" />
        </div>
      ) : (
        <>
          <CurrencyTotals
            label="Outstanding by currency"
            title="Outstanding"
            empty="Nobody owes anything on an open enrolment."
            cards={state.data.map((row) => ({
              currency: row.currency,
              headline: formatMinor(row.outstanding_minor, row.currency),
              details: [
                `${row.enrolments.toLocaleString('en-GB')} ${row.enrolments === 1 ? 'enrolment owes' : 'enrolments owe'} this`,
                `Past their pay-by date: ${formatMinor(row.overdue_minor, row.currency)} (${row.overdue_enrolments.toLocaleString('en-GB')})`,
              ],
            }))}
          />
          <p className="text-xs text-text-soft">
            Withdrawn enrolments are left out. “Past their pay-by date” uses each enrolment’s own deadline; installment lateness is on the Overdue installments tab.
          </p>
        </>
      )}
    </>
  )
}
