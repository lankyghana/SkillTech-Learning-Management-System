import { useCallback, useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { AdminErrorNotice } from '@/components/admin/AdminErrorNotice'
import AdminPageHeader from '@/components/admin/AdminPageHeader'
import { adminButton } from '@/components/admin/adminButtonStyles'
import { CohortFormDialog } from '@/components/admin/CohortFormDialog'
import { DebouncedSearch } from '@/components/admin/DebouncedSearch'
import { FilterTabs } from '@/components/admin/FilterTabs'
import { Pagination } from '@/components/admin/Pagination'
import { StatusChip } from '@/components/admin/StatusChip'
import { TableSkeleton } from '@/components/admin/TableSkeleton'
import { cohortPeriod, cohortStatus } from '@/components/admin/adminStatus'
import { useAdminQuery } from '@/hooks/useAdminQuery'
import { useListParams } from '@/hooks/useListParams'
import { listCohorts } from '@/services/adminApi'

const PER_PAGE = 25

/** The empty value is the API's default: draft and active, without the archived ones. */
const STATUS_OPTIONS = [
  { value: '', label: 'Current' },
  { value: 'active', label: 'Active' },
  { value: 'draft', label: 'Draft' },
  { value: 'archived', label: 'Archived' },
  { value: 'all', label: 'All' },
]

export const Cohorts = () => {
  const { get, set, page } = useListParams()
  const search = get('search')
  const status = get('status')
  const setSearch = useCallback((value: string) => set('search', value), [set])
  const [creating, setCreating] = useState(false)
  const navigate = useNavigate()

  const { state, retry } = useAdminQuery(
    (signal) => listCohorts({ search, status, page, per_page: PER_PAGE }, signal),
    JSON.stringify([search, status, page]),
    "We couldn't load the cohorts. Check your connection and try again."
  )
  const result = state.status === 'ready' ? state.data : null

  return (
    <div className="font-admin">
      <AdminPageHeader
        title="Cohorts"
        subtitle="Intakes of learners for a period. Archived cohorts are kept and can still be opened."
        actions={
          <>
            <Link to="/admin/courses" className={adminButton('outline')}>
              Courses
            </Link>
            <button type="button" onClick={() => setCreating(true)} className={adminButton('primary')}>
              New cohort
            </button>
          </>
        }
      />

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <DebouncedSearch label="Search cohorts" placeholder="Name or code" value={search} onChange={setSearch} />
        <FilterTabs label="Cohort status" options={STATUS_OPTIONS} value={status} onChange={(value) => set('status', value)} />
      </div>

      {state.status === 'error' ? (
        <AdminErrorNotice message={state.message} onRetry={retry} />
      ) : (
        <section aria-label="Cohorts" aria-busy={state.status === 'loading' || (state.status === 'ready' && state.refreshing)} className="rounded-[28px] bg-white p-4 sm:p-6">
          {!result ? (
            <TableSkeleton label="Loading cohorts" />
          ) : result.data.length === 0 ? (
            <p className="py-10 text-center text-sm text-text-soft">
              {search || status ? 'No cohort matches these filters.' : 'There are no draft or active cohorts yet.'}
            </p>
          ) : (
            <>
              <div className="overflow-x-auto">
                <table className="w-full min-w-[720px] text-left text-sm">
                  <thead>
                    <tr className="border-b border-slate-100 text-text-soft">
                      <th scope="col" className="py-3 pr-4 font-normal">Cohort</th>
                      <th scope="col" className="py-3 pr-4 font-normal">Period</th>
                      <th scope="col" className="py-3 pr-4 font-normal">Courses</th>
                      <th scope="col" className="py-3 pr-4 font-normal">Enrolments</th>
                      <th scope="col" className="py-3 font-normal">Status</th>
                    </tr>
                  </thead>
                  <tbody>
                    {result.data.map((cohort) => {
                      const chip = cohortStatus(cohort.status)
                      return (
                        <tr key={cohort.id} className="border-b border-slate-100 last:border-0">
                          <td className="max-w-[280px] py-4 pr-4">
                            <Link to={`/admin/cohorts/${cohort.id}`} className="block truncate text-[15px] font-semibold text-text hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
                              {cohort.name}
                            </Link>
                            <p className="font-admin-mono text-xs text-text-soft">{cohort.code}</p>
                          </td>
                          <td className="whitespace-nowrap py-4 pr-4 text-text">{cohortPeriod(cohort)}</td>
                          <td className="py-4 pr-4 text-text">{cohort.courses_count.toLocaleString('en-GB')}</td>
                          <td className="py-4 pr-4 text-text">{cohort.enrollments_count.toLocaleString('en-GB')}</td>
                          <td className="py-4">
                            <StatusChip tone={chip.tone}>{chip.label}</StatusChip>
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

      {creating && <CohortFormDialog onClose={() => setCreating(false)} onSaved={(id) => navigate(`/admin/cohorts/${id}`)} />}
    </div>
  )
}
