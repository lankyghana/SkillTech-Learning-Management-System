import { useCallback } from 'react'
import { Link } from 'react-router-dom'
import { AdminErrorNotice } from '@/components/admin/AdminErrorNotice'
import AdminPageHeader from '@/components/admin/AdminPageHeader'
import { adminButton } from '@/components/admin/adminButtonStyles'
import { DebouncedSearch } from '@/components/admin/DebouncedSearch'
import { FilterTabs } from '@/components/admin/FilterTabs'
import { Pagination } from '@/components/admin/Pagination'
import { StatusChip } from '@/components/admin/StatusChip'
import { TableSkeleton } from '@/components/admin/TableSkeleton'
import { planStatus } from '@/components/admin/adminStatus'
import { useAdminCourses } from '@/hooks/useAdminCourses'
import { useAdminQuery } from '@/hooks/useAdminQuery'
import { useListParams } from '@/hooks/useListParams'
import { formatMinor } from '@/lib/money'
import { listPlans } from '@/services/adminApi'

const PER_PAGE = 25

const STATUS_OPTIONS = [
  { value: '', label: 'All' },
  { value: 'active', label: 'Active' },
  { value: 'draft', label: 'Draft' },
  { value: 'retired', label: 'Retired' },
]

export const InstallmentPlans = () => {
  const { get, set, page } = useListParams()
  const search = get('search')
  const status = get('status')
  const courseId = get('course_id')
  const setSearch = useCallback((value: string) => set('search', value), [set])
  const courses = useAdminCourses()

  const { state, retry } = useAdminQuery(
    (signal) => listPlans({ search, status, course_id: courseId, page, per_page: PER_PAGE }, signal),
    JSON.stringify([search, status, courseId, page]),
    "We couldn't load the installment plans. Check your connection and try again."
  )
  const result = state.status === 'ready' ? state.data : null
  const filtered = Boolean(search || status || courseId)

  return (
    <div className="font-admin">
      <AdminPageHeader
        title="Installment plans"
        subtitle="Templates for splitting a course fee into dated installments. Issuing one to an enrolment copies it; later edits never reach schedules already issued."
        actions={
          <Link to="/admin/installment-plans/new" className={adminButton('primary')}>
            New plan
          </Link>
        }
      />

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <DebouncedSearch label="Search plans" placeholder="Plan name" value={search} onChange={setSearch} />
        <FilterTabs label="Plan status" options={STATUS_OPTIONS} value={status} onChange={(value) => set('status', value)} />
        <select
          aria-label="Course"
          value={courseId}
          onChange={(event) => set('course_id', event.target.value)}
          className="h-10 max-w-[280px] rounded-full border border-slate-200 bg-white px-4 text-sm text-text focus:outline-none focus:ring-2 focus:ring-primary"
        >
          <option value="">Course: all</option>
          {courses.state.status === 'ready' &&
            courses.state.courses.map((course) => (
              <option key={course.id} value={course.id}>
                {course.title}
              </option>
            ))}
        </select>
      </div>

      {state.status === 'error' ? (
        <AdminErrorNotice message={state.message} onRetry={retry} />
      ) : (
        <section aria-label="Installment plans" aria-busy={state.status === 'loading' || (state.status === 'ready' && state.refreshing)} className="rounded-[28px] bg-white p-4 sm:p-6">
          {!result ? (
            <TableSkeleton label="Loading installment plans" />
          ) : result.data.length === 0 ? (
            <p className="py-10 text-center text-sm text-text-soft">{filtered ? 'No plan matches these filters.' : 'There are no installment plans yet.'}</p>
          ) : (
            <>
              <div className="overflow-x-auto">
                <table className="w-full min-w-[800px] text-left text-sm">
                  <thead>
                    <tr className="border-b border-slate-100 text-text-soft">
                      <th scope="col" className="py-3 pr-4 font-normal">Plan</th>
                      <th scope="col" className="py-3 pr-4 font-normal">Course</th>
                      <th scope="col" className="py-3 pr-4 font-normal">Total</th>
                      <th scope="col" className="py-3 pr-4 font-normal">Installments</th>
                      <th scope="col" className="py-3 pr-4 font-normal">Issued to</th>
                      <th scope="col" className="py-3 font-normal">Status</th>
                    </tr>
                  </thead>
                  <tbody>
                    {result.data.map((plan) => {
                      const chip = planStatus(plan.status)
                      return (
                        <tr key={plan.id} className="border-b border-slate-100 last:border-0">
                          <td className="max-w-[260px] py-4 pr-4">
                            <Link to={`/admin/installment-plans/${plan.id}`} className="block truncate text-[15px] font-semibold text-text hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
                              {plan.name}
                            </Link>
                            <p className="text-xs text-text-soft">Version {plan.version}</p>
                          </td>
                          <td className="max-w-[240px] truncate py-4 pr-4 text-text">{plan.course?.title ?? 'Unknown course'}</td>
                          <td className="whitespace-nowrap py-4 pr-4 font-admin-mono">{formatMinor(plan.total_minor, plan.currency)}</td>
                          <td className="whitespace-nowrap py-4 pr-4 text-text">{plan.installment_count}</td>
                          <td className="whitespace-nowrap py-4 pr-4 text-text">
                            {plan.issued_count.toLocaleString('en-GB')} {plan.issued_count === 1 ? 'enrolment' : 'enrolments'}
                          </td>
                          <td className="py-4">
                            <div className="flex flex-wrap gap-1">
                              <StatusChip tone={chip.tone}>{chip.label}</StatusChip>
                              {!plan.reconciles && <StatusChip tone="red">Out of sync</StatusChip>}
                            </div>
                          </td>
                        </tr>
                      )
                    })}
                  </tbody>
                </table>
              </div>
              <Pagination page={result.current_page} pageSize={result.per_page} total={result.total} onPageChange={(next) => set('page', next === 1 ? '' : String(next))} />
            </>
          )}
        </section>
      )}
    </div>
  )
}
