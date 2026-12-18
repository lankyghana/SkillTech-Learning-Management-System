import { useCallback, useState } from 'react'
import { Link } from 'react-router-dom'
import { AdminErrorNotice } from '@/components/admin/AdminErrorNotice'
import AdminPageHeader from '@/components/admin/AdminPageHeader'
import { adminButton } from '@/components/admin/adminButtonStyles'
import { DebouncedSearch } from '@/components/admin/DebouncedSearch'
import { FilterTabs } from '@/components/admin/FilterTabs'
import { Pagination } from '@/components/admin/Pagination'
import { StatusChip } from '@/components/admin/StatusChip'
import { TableSkeleton } from '@/components/admin/TableSkeleton'
import { useAdminQuery } from '@/hooks/useAdminQuery'
import { useListParams } from '@/hooks/useListParams'
import { apiErrorMessage } from '@/lib/apiError'
import { formatMinor } from '@/lib/money'
import { listDiscountCodes, setDiscountCodeActive, type DiscountCode } from '@/services/discountCodes'

const PER_PAGE = 25

const STATUS_OPTIONS = [
  { value: '', label: 'All' },
  { value: 'active', label: 'Active' },
  { value: 'inactive', label: 'Inactive' },
  { value: 'expired', label: 'Expired' },
]

const discountValue = (code: DiscountCode) =>
  code.type === 'percent' ? `${code.percent}% off` : `${formatMinor(code.amount_minor ?? 0, code.currency ?? '')} off`

const formatDate = (iso: string | null) => (iso ? new Date(iso).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : 'No expiry')

export const DiscountCodes = () => {
  const { get, set, page } = useListParams()
  const search = get('search')
  const status = get('status')
  const setSearch = useCallback((value: string) => set('search', value), [set])
  const [busyId, setBusyId] = useState<string | null>(null)
  const [actionError, setActionError] = useState<string | null>(null)

  const { state, retry, reload } = useAdminQuery(
    (signal) => listDiscountCodes({ search, status, page, per_page: PER_PAGE }, signal),
    JSON.stringify([search, status, page]),
    "We couldn't load the discount codes. Check your connection and try again."
  )
  const result = state.status === 'ready' ? state.data : null

  const toggle = async (code: DiscountCode) => {
    setBusyId(code.id)
    setActionError(null)
    try {
      await setDiscountCodeActive(code.id, !code.active)
      reload()
    } catch (error) {
      setActionError(apiErrorMessage(error, 'The code was not changed.'))
    } finally {
      setBusyId(null)
    }
  }

  return (
    <div className="font-admin">
      <AdminPageHeader
        title="Discount codes"
        subtitle="Codes take a percentage or an amount off a course when a student first enrols and pays in full. A code that covers the whole price enrols the student without a payment. Codes are switched off, never deleted."
        actions={
          <Link to="/admin/discount-codes/new" className={adminButton('primary')}>
            New code
          </Link>
        }
      />

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <DebouncedSearch label="Search codes" placeholder="Code or description" value={search} onChange={setSearch} />
        <FilterTabs label="Code status" options={STATUS_OPTIONS} value={status} onChange={(value) => set('status', value)} />
      </div>

      {actionError && (
        <p role="alert" className="mb-4 rounded-[20px] border border-red-200 bg-red-50 px-5 py-3 text-sm text-red-800">
          {actionError}
        </p>
      )}

      {state.status === 'error' ? (
        <AdminErrorNotice message={state.message} onRetry={retry} />
      ) : (
        <section aria-label="Discount codes" aria-busy={state.status === 'loading'} className="rounded-[28px] bg-white p-4 sm:p-6">
          {!result ? (
            <TableSkeleton label="Loading discount codes" />
          ) : result.data.length === 0 ? (
            <p className="py-10 text-center text-sm text-text-soft">{search || status ? 'No code matches these filters.' : 'There are no discount codes yet.'}</p>
          ) : (
            <>
              <div className="overflow-x-auto">
                <table className="w-full min-w-[860px] text-left text-sm">
                  <thead>
                    <tr className="border-b border-slate-100 text-text-soft">
                      <th scope="col" className="py-3 pr-4 font-normal">Code</th>
                      <th scope="col" className="py-3 pr-4 font-normal">Discount</th>
                      <th scope="col" className="py-3 pr-4 font-normal">Courses</th>
                      <th scope="col" className="py-3 pr-4 font-normal">Used</th>
                      <th scope="col" className="py-3 pr-4 font-normal">Expires</th>
                      <th scope="col" className="py-3 pr-4 font-normal">Status</th>
                      <th scope="col" className="py-3 font-normal"><span className="sr-only">Actions</span></th>
                    </tr>
                  </thead>
                  <tbody>
                    {result.data.map((code) => (
                      <tr key={code.id} className="border-b border-slate-100 last:border-0">
                        <td className="py-4 pr-4">
                          <Link to={`/admin/discount-codes/${code.id}`} className="font-admin-mono text-[15px] font-semibold text-text hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
                            {code.code}
                          </Link>
                          {code.description && <p className="max-w-[240px] truncate text-xs text-text-soft">{code.description}</p>}
                        </td>
                        <td className="whitespace-nowrap py-4 pr-4 text-text">{discountValue(code)}</td>
                        <td className="max-w-[220px] truncate py-4 pr-4 text-text">{code.all_courses ? 'All courses' : `${code.courses.length} ${code.courses.length === 1 ? 'course' : 'courses'}`}</td>
                        <td className="whitespace-nowrap py-4 pr-4 text-text">
                          {code.redeemed_count}
                          {code.max_uses !== null ? ` of ${code.max_uses}` : ''}
                          {code.reserved_count > 0 && <span className="text-text-soft"> (+{code.reserved_count} in progress)</span>}
                        </td>
                        <td className="whitespace-nowrap py-4 pr-4 text-text">{formatDate(code.expires_at)}</td>
                        <td className="py-4 pr-4">
                          {code.expired ? <StatusChip tone="grey">Expired</StatusChip> : code.active ? <StatusChip tone="green">Active</StatusChip> : <StatusChip tone="amber">Inactive</StatusChip>}
                        </td>
                        <td className="py-4 text-right">
                          <button
                            type="button"
                            disabled={busyId === code.id}
                            onClick={() => toggle(code)}
                            aria-label={`${code.active ? 'Deactivate' : 'Activate'} ${code.code}`}
                            className="rounded text-sm font-semibold text-primary hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary disabled:opacity-50"
                          >
                            {code.active ? 'Deactivate' : 'Activate'}
                          </button>
                        </td>
                      </tr>
                    ))}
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
