import { useCallback } from 'react'
import { Link } from 'react-router-dom'
import { AdminErrorNotice } from '@/components/admin/AdminErrorNotice'
import { CurrencyTotals } from '@/components/admin/CurrencyTotals'
import { DebouncedSearch } from '@/components/admin/DebouncedSearch'
import { Pagination } from '@/components/admin/Pagination'
import { TableSkeleton } from '@/components/admin/TableSkeleton'
import { shortDate } from '@/components/admin/adminStatus'
import { useAdminQuery } from '@/hooks/useAdminQuery'
import { useListParams } from '@/hooks/useListParams'
import { formatMinor } from '@/lib/money'
import { listOverdueInstallments } from '@/services/adminApi'

const PER_PAGE = 25

/** Installments that are unpaid and past their due date plus grace, oldest first. */
export const OverdueInstallmentsView = () => {
  const { get, set, page } = useListParams()
  const search = get('search')
  const setSearch = useCallback((value: string) => set('search', value), [set])
  const { state, retry } = useAdminQuery(
    (signal) => listOverdueInstallments({ search, page, per_page: PER_PAGE }, signal),
    JSON.stringify([search, page]),
    "We couldn't load the overdue installments. Check your connection and try again."
  )
  const result = state.status === 'ready' ? state.data : null

  return (
    <>
      <div className="mb-4 flex flex-wrap items-center gap-3">
        <DebouncedSearch label="Search overdue installments" placeholder="Student or course" value={search} onChange={setSearch} />
      </div>

      {state.status === 'error' ? (
        <AdminErrorNotice message={state.message} onRetry={retry} />
      ) : (
        <>
          {result && (
            <CurrencyTotals
              label="Overdue by currency"
              title="Overdue"
              empty="No installment is overdue."
              cards={result.totals.map((total) => ({
                currency: total.currency,
                headline: formatMinor(total.overdue_minor, total.currency),
                details: [`${total.installments.toLocaleString('en-GB')} ${total.installments === 1 ? 'installment' : 'installments'}`],
              }))}
            />
          )}
          {result?.truncated && (
            <div role="status" className="mb-4 rounded-[20px] border border-amber-200 bg-amber-50 px-5 py-3 text-sm text-amber-900">
              Only the first 2,000 enrolments were examined, so this list may be incomplete. Search for a student or course to narrow it.
            </div>
          )}

          <section aria-label="Overdue installments" aria-busy={state.status === 'loading' || (state.status === 'ready' && state.refreshing)} className="rounded-[28px] bg-white p-4 sm:p-6">
            {!result ? (
              <TableSkeleton label="Loading overdue installments" />
            ) : result.data.length === 0 ? (
              <p className="py-10 text-center text-sm text-text-soft">{search ? 'No overdue installment matches this search.' : 'No installment is overdue.'}</p>
            ) : (
              <>
                <div className="overflow-x-auto">
                  <table className="w-full min-w-[820px] text-left text-sm">
                    <thead>
                      <tr className="border-b border-slate-100 text-text-soft">
                        <th scope="col" className="py-3 pr-4 font-normal">Student</th>
                        <th scope="col" className="py-3 pr-4 font-normal">Course</th>
                        <th scope="col" className="py-3 pr-4 font-normal">Installment</th>
                        <th scope="col" className="py-3 pr-4 font-normal">Outstanding</th>
                        <th scope="col" className="py-3 pr-4 font-normal">Due</th>
                        <th scope="col" className="py-3 font-normal">Days overdue</th>
                      </tr>
                    </thead>
                    <tbody>
                      {result.data.map((row) => (
                        <tr key={row.id} className="border-b border-slate-100 last:border-0">
                          <td className="max-w-[220px] py-4 pr-4">
                            <Link to={`/admin/enrollments/${row.enrollment_id}`} className="block truncate font-semibold text-text hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
                              {row.student?.name ?? 'Unknown student'}
                            </Link>
                            <p className="truncate text-xs text-text-soft">{row.student?.email}</p>
                            {row.student && (
                              <Link
                                to={`/admin/payments?student_id=${row.student.id}&student_name=${encodeURIComponent(row.student.name)}`}
                                aria-label={`Payment history for ${row.student.name}`}
                                className="text-xs font-semibold text-primary hover:underline"
                              >
                                Payment history
                              </Link>
                            )}
                          </td>
                          <td className="max-w-[220px] truncate py-4 pr-4 text-text">{row.course?.title ?? 'Unknown course'}</td>
                          <td className="whitespace-nowrap py-4 pr-4 font-admin-mono">
                            #{row.sequence} · {formatMinor(row.amount_minor, row.currency)}
                          </td>
                          <td className="whitespace-nowrap py-4 pr-4 font-admin-mono text-text">{formatMinor(row.outstanding_minor, row.currency)}</td>
                          <td className="whitespace-nowrap py-4 pr-4 text-text-soft">{shortDate(row.due_on)}</td>
                          <td className="whitespace-nowrap py-4 font-semibold text-red-700">{row.days_overdue}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
                <Pagination page={result.current_page} pageSize={result.per_page} total={result.total} onPageChange={(next) => set('page', next === 1 ? '' : String(next))} />
              </>
            )}
          </section>
        </>
      )}
    </>
  )
}
