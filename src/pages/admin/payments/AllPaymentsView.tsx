import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { AdminErrorNotice } from '@/components/admin/AdminErrorNotice'
import { CurrencyTotals } from '@/components/admin/CurrencyTotals'
import { DebouncedSearch } from '@/components/admin/DebouncedSearch'
import { FilterTabs } from '@/components/admin/FilterTabs'
import { Pagination } from '@/components/admin/Pagination'
import { StatusChip } from '@/components/admin/StatusChip'
import { TableSkeleton } from '@/components/admin/TableSkeleton'
import { paymentStatus, shortDate } from '@/components/admin/adminStatus'
import { useAdminQuery } from '@/hooks/useAdminQuery'
import { useListParams } from '@/hooks/useListParams'
import { formatMinor } from '@/lib/money'
import { listPayments, listStudentPayments } from '@/services/adminApi'
import type { Payment } from '@/types/adminApi'

const PER_PAGE = 25

const STATUS_OPTIONS = [
  { value: '', label: 'All' },
  { value: 'successful', label: 'Successful' },
  { value: 'pending', label: 'Pending' },
  { value: 'failed', label: 'Failed' },
]

const SORTS: Record<string, { label: string; sort: string; direction: 'asc' | 'desc' }> = {
  newest: { label: 'Newest first', sort: 'created_at', direction: 'desc' },
  oldest: { label: 'Oldest first', sort: 'created_at', direction: 'asc' },
  largest: { label: 'Largest amount first', sort: 'amount', direction: 'desc' },
  smallest: { label: 'Smallest amount first', sort: 'amount', direction: 'asc' },
}

/**
 * A currency code box with its own text. It tells the page only when the code is complete (three
 * letters) or cleared, because the API rejects anything else, and because a box bound straight to
 * the address can drop letters when the router applies the change a moment late.
 */
const CurrencyCodeInput = ({ value, onCommit, className }: { value: string; onCommit: (code: string) => void; className: string }) => {
  const [text, setText] = useState(value)

  // A change from outside (a reset, the Back button) replaces what is typed.
  useEffect(() => setText(value), [value])

  return (
    <input
      type="text"
      aria-label="Currency code"
      placeholder="Currency, e.g. GHS"
      maxLength={3}
      value={text}
      onChange={(event) => {
        const next = event.target.value.replace(/[^A-Za-z]/g, '')
        setText(next)
        if (next.length === 3 || next.length === 0) onCommit(next.toUpperCase())
      }}
      className={className}
    />
  )
}

/** The installment(s) a confirmed payment settled, in words; a payment that is not confirmed settles none. */
const settles = (payment: Payment) => {
  if (payment.status !== 'successful') return '—'
  const parts = payment.installments ?? []
  if (parts.length === 0) return 'No installment'
  return parts.map((part) => `Installment ${part.sequence} (${formatMinor(part.amount_minor, part.currency)})`).join(', ')
}

const dateInput =
  'h-10 rounded-full border border-slate-200 bg-white px-4 text-sm text-text focus:outline-none focus:ring-2 focus:ring-primary'

export const AllPaymentsView = () => {
  const { get, set, reset, page } = useListParams()
  const search = get('search')
  const status = get('status')
  const verified = get('verified')
  const from = get('from')
  const to = get('to')
  // The address holds only a complete code, as the API rejects anything but three letters.
  const currency = /^[A-Za-z]{3}$/.test(get('currency')) ? get('currency').toUpperCase() : ''
  const order = SORTS[get('order')] ? get('order') : 'newest'
  // One student's history, reached from their account page: `?student_id=7&student_name=Ama`.
  const studentId = /^\d+$/.test(get('student_id')) ? Number(get('student_id')) : 0
  const studentName = get('student_name')
  const setSearch = useCallback((value: string) => set('search', value), [set])

  const sort = SORTS[order]
  const key = JSON.stringify([search, status, verified, from, to, currency, order, page, studentId])
  const { state, retry } = useAdminQuery(
    (signal) => {
      const params = { search, status, verified, from, to, currency, sort: sort.sort, direction: sort.direction, page, per_page: PER_PAGE }
      return studentId ? listStudentPayments(studentId, params, signal) : listPayments(params, signal)
    },
    key,
    "We couldn't load the payments. Check your connection and try again."
  )

  const result = state.status === 'ready' ? state.data : null
  const filtered = Boolean(search || status || verified || from || to || currency || studentId)

  return (
    <>
      {studentId > 0 && (
        <p className="mb-3 flex flex-wrap items-center gap-3 text-sm text-text">
          Payment history for{' '}
          <Link to={`/admin/users/${studentId}`} className="font-semibold text-primary hover:underline">
            {studentName || 'this student'}
          </Link>
          <button
            type="button"
            onClick={() =>
              // One update: two separate ones would each start from the same address and the second would undo the first.
              reset(Object.fromEntries(['search', 'status', 'verified', 'from', 'to', 'currency', 'order'].map((name) => [name, get(name)]).filter(([, value]) => value)))
            }
            className="font-semibold text-primary underline"
          >
            Show everyone
          </button>
        </p>
      )}
      <div className="mb-4 flex flex-wrap items-center gap-3">
        <DebouncedSearch label="Search payments" placeholder="Reference, student or course" value={search} onChange={setSearch} />
        <FilterTabs label="Payment status" options={STATUS_OPTIONS} value={status} onChange={(value) => set('status', value)} />
      </div>
      <div className="mb-4 flex flex-wrap items-center gap-3">
        <label className="flex items-center gap-2 text-sm text-text-soft">
          From
          <input type="date" value={from} max={to || undefined} onChange={(event) => set('from', event.target.value)} className={dateInput} />
        </label>
        <label className="flex items-center gap-2 text-sm text-text-soft">
          To
          <input type="date" value={to} min={from || undefined} onChange={(event) => set('to', event.target.value)} className={dateInput} />
        </label>
        <CurrencyCodeInput value={currency} onCommit={(code) => set('currency', code)} className={`${dateInput} w-40`} />
        <select aria-label="Verified" value={verified} onChange={(event) => set('verified', event.target.value)} className={dateInput}>
          <option value="">Verified: any</option>
          <option value="yes">Verified by provider</option>
          <option value="no">Not verified</option>
        </select>
        <select aria-label="Sort by" value={order} onChange={(event) => set('order', event.target.value === 'newest' ? '' : event.target.value)} className={dateInput}>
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
        <>
          {result && (
            <CurrencyTotals
              label="Totals by currency"
              title="Confirmed"
              empty="No payments match, so there is nothing to total."
              cards={result.totals.map((total) => ({
                currency: total.currency,
                headline: formatMinor(total.successful_minor, total.currency),
                details: [
                  `${total.successful_count.toLocaleString('en-GB')} successful`,
                  `Pending ${formatMinor(total.pending_minor, total.currency)} (${total.pending_count.toLocaleString('en-GB')}), not counted above`,
                  `Failed ${formatMinor(total.failed_minor, total.currency)} (${total.failed_count.toLocaleString('en-GB')}), not counted above`,
                ],
              }))}
            />
          )}
          {result && result.totals.length > 0 && (
            <p className="mb-4 text-xs text-text-soft">Totals cover every payment that matches the filters, not only this page. Currencies are never added together.</p>
          )}

          <section aria-label="Payments" aria-busy={state.status === 'loading' || (state.status === 'ready' && state.refreshing)} className="rounded-[28px] bg-white p-4 sm:p-6">
            {!result ? (
              <TableSkeleton label="Loading payments" />
            ) : result.data.length === 0 ? (
              <p className="py-10 text-center text-sm text-text-soft">{filtered ? 'No payments match these filters.' : 'There are no payments yet.'}</p>
            ) : (
              <>
                <div className="overflow-x-auto">
                  <table className="w-full min-w-[1000px] text-left text-sm">
                    <thead>
                      <tr className="border-b border-slate-100 text-text-soft">
                        <th scope="col" className="py-3 pr-4 font-normal">Reference</th>
                        <th scope="col" className="py-3 pr-4 font-normal">Student</th>
                        <th scope="col" className="py-3 pr-4 font-normal">Course</th>
                        <th scope="col" className="py-3 pr-4 font-normal">Amount</th>
                        <th scope="col" className="py-3 pr-4 font-normal">Status</th>
                        <th scope="col" className="py-3 pr-4 font-normal">Settles</th>
                        <th scope="col" className="py-3 pr-4 font-normal">Created</th>
                        <th scope="col" className="py-3 font-normal">Provider check</th>
                      </tr>
                    </thead>
                    <tbody>
                      {result.data.map((payment) => {
                        const chip = paymentStatus(payment.status)
                        return (
                          <tr key={payment.id} className="border-b border-slate-100 last:border-0">
                            <td className="max-w-[200px] truncate py-4 pr-4 font-admin-mono">
                              <Link to={`/admin/payments/${payment.id}`} className="rounded text-text hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
                                {payment.reference}
                              </Link>
                            </td>
                            <td className="max-w-[200px] py-4 pr-4">
                              <p className="truncate font-semibold text-text">{payment.student?.name ?? `Student ${payment.student_id}`}</p>
                              <p className="truncate text-xs text-text-soft">{payment.student?.email}</p>
                            </td>
                            <td className="max-w-[200px] truncate py-4 pr-4 text-text">{payment.course?.title ?? 'Unknown course'}</td>
                            <td className="whitespace-nowrap py-4 pr-4 font-admin-mono">{formatMinor(payment.amount_minor, payment.currency)}</td>
                            <td className="py-4 pr-4">
                              <div className="flex flex-wrap gap-1">
                                <StatusChip tone={chip.tone}>{chip.label}</StatusChip>
                                {payment.latest_review?.decision === 'flagged' && <StatusChip tone="red">Flagged</StatusChip>}
                              </div>
                            </td>
                            <td className="max-w-[220px] py-4 pr-4 text-text-soft">{settles(payment)}</td>
                            <td className="whitespace-nowrap py-4 pr-4 text-text-soft">{shortDate(payment.created_at)}</td>
                            <td className="whitespace-nowrap py-4 text-text-soft">
                              {payment.verified_at ? shortDate(payment.verified_at) : payment.status === 'successful' ? 'Not recorded' : '—'}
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
        </>
      )}
    </>
  )
}
