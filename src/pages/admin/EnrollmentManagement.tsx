import { useCallback, useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { AdminErrorNotice } from '@/components/admin/AdminErrorNotice'
import AdminPageHeader from '@/components/admin/AdminPageHeader'
import { adminButton } from '@/components/admin/adminButtonStyles'
import { DebouncedSearch } from '@/components/admin/DebouncedSearch'
import { EnrolStudentDialog } from '@/components/admin/EnrolStudentDialog'
import { FilterTabs } from '@/components/admin/FilterTabs'
import { Pagination } from '@/components/admin/Pagination'
import { StatusChip } from '@/components/admin/StatusChip'
import { TableSkeleton } from '@/components/admin/TableSkeleton'
import { enrollmentStatus, shortDate } from '@/components/admin/adminStatus'
import { useAdminQuery } from '@/hooks/useAdminQuery'
import { useListParams } from '@/hooks/useListParams'
import { formatMinor } from '@/lib/money'
import { listEnrollments } from '@/services/adminApi'

const PER_PAGE = 25

const STATUS_OPTIONS = [
  { value: '', label: 'All' },
  { value: 'active', label: 'Active' },
  { value: 'pending', label: 'Pending' },
  { value: 'withdrawn', label: 'Withdrawn' },
  { value: 'completed', label: 'Completed' },
]

const SORTS: Record<string, { label: string; sort: string; direction: 'asc' | 'desc' }> = {
  newest: { label: 'Newest first', sort: 'enrolled_at', direction: 'desc' },
  oldest: { label: 'Oldest first', sort: 'enrolled_at', direction: 'asc' },
  student: { label: 'Student A to Z', sort: 'student', direction: 'asc' },
  balance: { label: 'Largest balance first', sort: 'balance_due', direction: 'desc' },
}

export const EnrollmentManagement = () => {
  const navigate = useNavigate()
  const { get, set: setFilter, page } = useListParams()
  const [enrolling, setEnrolling] = useState(false)

  const search = get('search')
  const status = get('status')
  const balance = get('balance')
  const access = get('access')
  const courseId = get('course_id')
  const order = SORTS[get('order')] ? get('order') : 'newest'

  const setSearch = useCallback((value: string) => setFilter('search', value), [setFilter])

  const sort = SORTS[order]
  const key = JSON.stringify([search, status, balance, access, courseId, order, page])
  const { state, retry, reload } = useAdminQuery(
    (signal) => listEnrollments({ search, status, balance, access, course_id: courseId, sort: sort.sort, direction: sort.direction, page, per_page: PER_PAGE }, signal),
    key,
    "We couldn't load the enrolments. Check your connection and try again."
  )

  const result = state.status === 'ready' ? state.data : null
  const filtered = Boolean(search || status || balance || access || courseId)

  return (
    <div className="font-admin">
      <AdminPageHeader
        title="Enrolments"
        subtitle={result ? `${result.total.toLocaleString('en-GB')} ${filtered ? 'matching' : 'in total'}.` : 'Who is enrolled in which course, and what they still owe.'}
        actions={
          <button type="button" onClick={() => setEnrolling(true)} className={adminButton('primary')}>
            Enrol a student
          </button>
        }
      />

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <DebouncedSearch label="Search enrolments" placeholder="Student name, email or course" value={search} onChange={setSearch} />
        <FilterTabs label="Enrolment status" options={STATUS_OPTIONS} value={status} onChange={(value) => setFilter('status', value)} />
      </div>
      <div className="mb-4 flex flex-wrap items-center gap-3">
        <select
          aria-label="Balance"
          value={balance}
          onChange={(event) => setFilter('balance', event.target.value)}
          className="h-10 rounded-full border border-slate-200 bg-white px-4 text-sm text-text focus:outline-none focus:ring-2 focus:ring-primary"
        >
          <option value="">Balance: any</option>
          <option value="outstanding">Balance: outstanding</option>
          <option value="settled">Balance: settled</option>
        </select>
        <select
          aria-label="Access"
          value={access}
          onChange={(event) => setFilter('access', event.target.value)}
          className="h-10 rounded-full border border-slate-200 bg-white px-4 text-sm text-text focus:outline-none focus:ring-2 focus:ring-primary"
        >
          <option value="">Access: any</option>
          <option value="overdue">Access: overdue</option>
          <option value="restricted">Access: restricted</option>
        </select>
        {courseId && (
          <button
            type="button"
            onClick={() => setFilter('course_id', '')}
            className="h-10 rounded-full border border-slate-200 bg-white px-4 text-sm font-semibold text-text hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
          >
            One course only: show all courses
          </button>
        )}
        <select
          aria-label="Sort by"
          value={order}
          onChange={(event) => setFilter('order', event.target.value === 'newest' ? '' : event.target.value)}
          className="h-10 rounded-full border border-slate-200 bg-white px-4 text-sm text-text focus:outline-none focus:ring-2 focus:ring-primary"
        >
          {Object.entries(SORTS).map(([value, option]) => (
            <option key={value} value={value}>
              {option.label}
            </option>
          ))}
        </select>
      </div>

      {state.status === 'error' ? (
        <AdminErrorNotice message={state.message} onRetry={retry} />
      ) : (
        <section aria-label="Enrolments" aria-busy={state.status === 'loading' || (result !== null && state.status === 'ready' && state.refreshing)} className="rounded-[28px] bg-white p-4 sm:p-6">
          {!result ? (
            <TableSkeleton label="Loading enrolments" />
          ) : result.data.length === 0 ? (
            <p className="py-10 text-center text-sm text-text-soft">{filtered ? 'No enrolments match these filters.' : 'There are no enrolments yet.'}</p>
          ) : (
            <>
              <div className="overflow-x-auto">
                <table className="w-full min-w-[860px] text-left text-sm">
                  <thead>
                    <tr className="border-b border-slate-100 text-text-soft">
                      <th scope="col" className="py-3 pr-4 font-normal">Student</th>
                      <th scope="col" className="py-3 pr-4 font-normal">Course</th>
                      <th scope="col" className="py-3 pr-4 font-normal">Status</th>
                      <th scope="col" className="py-3 pr-4 font-normal">Paid</th>
                      <th scope="col" className="py-3 pr-4 font-normal">Balance</th>
                      <th scope="col" className="py-3 pr-4 font-normal">Pay by</th>
                      <th scope="col" className="py-3 font-normal">Enrolled</th>
                    </tr>
                  </thead>
                  <tbody>
                    {result.data.map((enrollment) => {
                      const chip = enrollmentStatus(enrollment.status)
                      return (
                        <tr key={enrollment.id} className="border-b border-slate-100 last:border-0">
                          <td className="max-w-[240px] py-4 pr-4">
                            <Link
                              to={`/admin/enrollments/${enrollment.id}`}
                              className="block truncate rounded text-[15px] font-semibold text-text hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                            >
                              {enrollment.student?.name ?? 'Unknown student'}
                            </Link>
                            <p className="truncate text-xs text-text-soft">{enrollment.student?.email}</p>
                          </td>
                          <td className="max-w-[240px] truncate py-4 pr-4 text-text">{enrollment.course?.title ?? 'Unknown course'}</td>
                          <td className="py-4 pr-4">
                            <div className="flex flex-wrap gap-1">
                              <StatusChip tone={chip.tone}>{chip.label}</StatusChip>
                              {enrollment.access.overdue && <StatusChip tone="red">Overdue</StatusChip>}
                              {enrollment.access.manually_restricted && <StatusChip tone="amber">Restricted</StatusChip>}
                            </div>
                          </td>
                          <td className="whitespace-nowrap py-4 pr-4 font-admin-mono text-text">
                            {formatMinor(enrollment.paid_minor, enrollment.currency)}
                            <span className="text-text-soft"> of {formatMinor(enrollment.total_minor, enrollment.currency)}</span>
                          </td>
                          <td className="whitespace-nowrap py-4 pr-4 font-admin-mono text-text">{formatMinor(enrollment.balance_minor, enrollment.currency)}</td>
                          <td className="whitespace-nowrap py-4 pr-4 text-text-soft">{shortDate(enrollment.payment_deadline)}</td>
                          <td className="whitespace-nowrap py-4 text-text-soft">{shortDate(enrollment.enrolled_at)}</td>
                        </tr>
                      )
                    })}
                  </tbody>
                </table>
              </div>
              <Pagination page={result.current_page} pageSize={result.per_page} total={result.total} onPageChange={(next) => setFilter('page', next === 1 ? '' : String(next))} />
            </>
          )}
        </section>
      )}

      {enrolling && (
        <EnrolStudentDialog
          onClose={() => setEnrolling(false)}
          onEnrolled={(id) => {
            setEnrolling(false)
            reload()
            navigate(`/admin/enrollments/${id}`)
          }}
        />
      )}
    </div>
  )
}
