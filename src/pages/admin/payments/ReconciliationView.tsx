import { ReactNode } from 'react'
import { Link } from 'react-router-dom'
import { AdminErrorNotice } from '@/components/admin/AdminErrorNotice'
import { StatusChip } from '@/components/admin/StatusChip'
import { TableSkeleton } from '@/components/admin/TableSkeleton'
import { shortDate } from '@/components/admin/adminStatus'
import { useAdminQuery } from '@/hooks/useAdminQuery'
import { useListParams } from '@/hooks/useListParams'
import { formatMinor } from '@/lib/money'
import { getReconciliation } from '@/services/adminApi'
import type { MismatchedPayment, Payment, VerificationMismatch } from '@/types/adminApi'

const STALE_OPTIONS = [
  { value: '6', label: '6 hours' },
  { value: '24', label: '24 hours' },
  { value: '72', label: '3 days' },
  { value: '168', label: '7 days' },
]

const Section = ({ title, explanation, total, shown, children }: { title: string; explanation: string; total: number; shown: number; children: ReactNode }) => (
  <section aria-label={title} className="rounded-[28px] bg-white p-4 sm:p-6">
    <div className="flex flex-wrap items-baseline justify-between gap-2">
      <h2 className="text-lg font-bold text-text">{title}</h2>
      <p className="font-admin-mono text-xs text-text-soft">
        {total === 0 ? 'None' : total > shown ? `${total.toLocaleString('en-GB')} found, first ${shown.toLocaleString('en-GB')} shown` : `${total.toLocaleString('en-GB')} found`}
      </p>
    </div>
    <p className="mt-1 text-sm text-text-soft">{explanation}</p>
    {total > 0 && children}
  </section>
)

const Unavailable = ({ title, why }: { title: string; why: string }) => (
  <section aria-label={title} className="rounded-[28px] bg-white p-4 sm:p-6">
    <h2 className="text-lg font-bold text-text">{title}</h2>
    <p className="mt-1 text-sm text-text-soft">{why}</p>
  </section>
)

const PaymentRows = ({ payments }: { payments: Payment[] }) => (
  <div className="mt-3 overflow-x-auto">
    <table className="w-full min-w-[640px] text-left text-sm">
      <thead>
        <tr className="border-b border-slate-100 text-text-soft">
          <th scope="col" className="py-3 pr-4 font-normal">Reference</th>
          <th scope="col" className="py-3 pr-4 font-normal">Student</th>
          <th scope="col" className="py-3 pr-4 font-normal">Course</th>
          <th scope="col" className="py-3 pr-4 font-normal">Amount</th>
          <th scope="col" className="py-3 font-normal">Created</th>
        </tr>
      </thead>
      <tbody>
        {payments.map((payment) => (
          <tr key={payment.id} className="border-b border-slate-100 last:border-0">
            <td className="max-w-[200px] truncate py-3 pr-4 font-admin-mono">
              <Link to={`/admin/payments/${payment.id}`} className="rounded text-text hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
                {payment.reference}
              </Link>
            </td>
            <td className="max-w-[200px] truncate py-3 pr-4">{payment.student?.name ?? `Student ${payment.student_id}`}</td>
            <td className="max-w-[200px] truncate py-3 pr-4">{payment.course?.title ?? 'Unknown course'}</td>
            <td className="whitespace-nowrap py-3 pr-4 font-admin-mono">{formatMinor(payment.amount_minor, payment.currency)}</td>
            <td className="whitespace-nowrap py-3 text-text-soft">{shortDate(payment.created_at)}</td>
          </tr>
        ))}
      </tbody>
    </table>
  </div>
)

const MISMATCH_LABELS: Record<VerificationMismatch['kind'], string> = {
  amount_below_expected: 'Paid less than expected, not confirmed',
  amount_above_expected: 'Paid more than expected, confirmed',
  currency_differs: 'Wrong currency, not confirmed',
}

/** Never borrows the platform currency: a missing or unreadable code is said to be missing. */
const reported = (minor: number, currency: string | null) =>
  currency && /^[A-Z]{3}$/.test(currency) ? formatMinor(minor, currency) : `${(minor / 100).toFixed(2)} (${currency || 'no currency'})`

/** One line per thing the provider reported. Each figure keeps its own currency; none are added up. */
const MismatchRows = ({ payments }: { payments: MismatchedPayment[] }) => (
  <div className="mt-3 overflow-x-auto">
    <table className="w-full min-w-[640px] text-left text-sm">
      <thead>
        <tr className="border-b border-slate-100 text-text-soft">
          <th scope="col" className="py-3 pr-4 font-normal">Reference</th>
          <th scope="col" className="py-3 pr-4 font-normal">Student</th>
          <th scope="col" className="py-3 pr-4 font-normal">Expected</th>
          <th scope="col" className="py-3 pr-4 font-normal">Provider reported</th>
          <th scope="col" className="py-3 font-normal">What happened</th>
        </tr>
      </thead>
      <tbody>
        {payments.flatMap((payment) =>
          payment.mismatches.map((mismatch, index) => (
            <tr key={`${payment.id}-${index}`} className="border-b border-slate-100 last:border-0">
              <td className="max-w-[200px] truncate py-3 pr-4 font-admin-mono">
                <Link to={`/admin/payments/${payment.id}`} className="rounded text-text hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
                  {payment.reference}
                </Link>
              </td>
              <td className="max-w-[200px] truncate py-3 pr-4">{payment.student?.name ?? `Student ${payment.student_id}`}</td>
              <td className="whitespace-nowrap py-3 pr-4 font-admin-mono">{reported(mismatch.expected_amount_minor, mismatch.expected_currency)}</td>
              <td className="whitespace-nowrap py-3 pr-4 font-admin-mono">{reported(mismatch.provider_amount_minor, mismatch.provider_currency)}</td>
              <td className="py-3">{MISMATCH_LABELS[mismatch.kind] ?? mismatch.kind}</td>
            </tr>
          ))
        )}
      </tbody>
    </table>
  </div>
)

/**
 * Where records disagree. Read only: nothing here is corrected, and the page offers no way to
 * correct it. Each section shows its full count and at most 100 rows.
 */
export const ReconciliationView = () => {
  const { get, set } = useListParams()
  const hours = STALE_OPTIONS.some((option) => option.value === get('stale_hours')) ? get('stale_hours') : '24'
  const { state, retry } = useAdminQuery((signal) => getReconciliation(Number(hours), signal), hours, "We couldn't load the reconciliation report. Check your connection and try again.")

  if (state.status === 'error') return <AdminErrorNotice message={state.message} onRetry={retry} />
  if (state.status !== 'ready') {
    return (
      <div className="rounded-[28px] bg-white p-4 sm:p-6">
        <TableSkeleton label="Loading the reconciliation report" />
      </div>
    )
  }

  const report = state.data
  const mismatches = report.enrolment_amount_mismatches

  return (
    <div className="space-y-4" aria-busy={state.refreshing}>
      <div className="flex flex-wrap items-center gap-3">
        <label className="flex items-center gap-2 text-sm text-text-soft">
          Treat a pending payment as stale after
          <select
            value={hours}
            onChange={(event) => set('stale_hours', event.target.value === '24' ? '' : event.target.value)}
            className="h-10 rounded-full border border-slate-200 bg-white px-4 text-sm text-text focus:outline-none focus:ring-2 focus:ring-primary"
          >
            {STALE_OPTIONS.map((option) => (
              <option key={option.value} value={option.value}>
                {option.label}
              </option>
            ))}
          </select>
        </label>
      </div>

      <Section
        title="Enrolment amounts that disagree with payments"
        explanation="The paid amount recorded on an enrolment differs from its confirmed payments. An enrolment counts only payments in the course’s currency, so a payment in another currency shows up here."
        total={mismatches.total}
        shown={mismatches.items.length}
      >
        <div className="mt-3 overflow-x-auto">
          <table className="w-full min-w-[560px] text-left text-sm">
            <thead>
              <tr className="border-b border-slate-100 text-text-soft">
                <th scope="col" className="py-3 pr-4 font-normal">Enrolment</th>
                <th scope="col" className="py-3 pr-4 font-normal">Recorded as paid</th>
                <th scope="col" className="py-3 pr-4 font-normal">Confirmed payments</th>
                <th scope="col" className="py-3 font-normal">Note</th>
              </tr>
            </thead>
            <tbody>
              {mismatches.items.map((item) => (
                <tr key={item.enrollment_id} className="border-b border-slate-100 last:border-0">
                  <td className="py-3 pr-4">
                    <Link to={`/admin/enrollments/${item.enrollment_id}`} className="rounded font-semibold text-primary hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
                      Open enrolment
                    </Link>
                  </td>
                  {/* The report does not name a currency, so these are plain figures, never formatted as money. */}
                  <td className="whitespace-nowrap py-3 pr-4 font-admin-mono">{(item.recorded_paid_minor / 100).toFixed(2)}</td>
                  <td className="whitespace-nowrap py-3 pr-4 font-admin-mono">{(item.payments_total_minor / 100).toFixed(2)}</td>
                  <td className="py-3">{item.mixed_currencies ? <StatusChip tone="amber">Payments in more than one currency</StatusChip> : <span className="text-text-soft">—</span>}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </Section>

      {report.verification_mismatches && (
        <Section
          title="Provider amount or currency did not match"
          explanation="The provider reported a different amount or currency from the one the payment was started for. Open the payment to add a note once it has been dealt with; it stays listed."
          total={report.verification_mismatches.total}
          shown={report.verification_mismatches.payments.length}
        >
          <MismatchRows payments={report.verification_mismatches.payments} />
        </Section>
      )}

      <Section
        title="Confirmed payments with no enrolment"
        explanation="Money was received but the student has no enrolment in that course."
        total={report.successful_without_enrolment.total}
        shown={report.successful_without_enrolment.payments.length}
      >
        <PaymentRows payments={report.successful_without_enrolment.payments} />
      </Section>

      <Section
        title="Payments pending for too long"
        explanation={`Still pending after ${report.stale_hours} hours. Open one to ask the provider again.`}
        total={report.stale_pending.total}
        shown={report.stale_pending.payments.length}
      >
        <PaymentRows payments={report.stale_pending.payments} />
      </Section>

      {report.received_on_withdrawn_enrolment ? (
        <Section
          title="Received after the enrolment was withdrawn"
          explanation="The payment settled after the student was withdrawn. It was recorded and flagged; the enrolment stayed withdrawn."
          total={report.received_on_withdrawn_enrolment.total}
          shown={report.received_on_withdrawn_enrolment.payments.length}
        >
          <PaymentRows payments={report.received_on_withdrawn_enrolment.payments} />
        </Section>
      ) : (
        <Unavailable title="Received after the enrolment was withdrawn" why="Not available yet: the server has not been updated to record payment reviews." />
      )}

      {report.successful_unverified ? (
        <Section
          title="Confirmed without a provider check on record"
          explanation="Marked successful, but no time of verification is stored."
          total={report.successful_unverified.total}
          shown={report.successful_unverified.payments.length}
        >
          <PaymentRows payments={report.successful_unverified.payments} />
        </Section>
      ) : (
        <Unavailable title="Confirmed without a provider check on record" why="Not available yet: the server does not record when a payment was verified." />
      )}
    </div>
  )
}
