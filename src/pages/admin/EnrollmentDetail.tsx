import { FormEvent, ReactNode, useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { ChevronRight } from 'lucide-react'
import { AdminDialog } from '@/components/admin/AdminDialog'
import { AdminErrorNotice } from '@/components/admin/AdminErrorNotice'
import { adminButton } from '@/components/admin/adminButtonStyles'
import { REASON_MAX, REASON_MIN, ReasonDialog } from '@/components/admin/ReasonDialog'
import { StatusChip } from '@/components/admin/StatusChip'
import { enrollmentPaymentStatus, enrollmentStatus, installmentStatus, paymentStatus, shortDate } from '@/components/admin/adminStatus'
import { useAdminQuery } from '@/hooks/useAdminQuery'
import { apiErrorMessages } from '@/lib/apiError'
import { formatMinor } from '@/lib/money'
import { changeEnrollmentStatus, deleteEnrollment, getEnrollment, issueInstallments, listPlans } from '@/services/adminApi'
import type { EnrollmentDetail as EnrollmentDetailData, EnrollmentStatus } from '@/types/adminApi'

/** The moves the API allows (contracts section 1); anything else would be refused with 409. */
const MOVES: Record<EnrollmentStatus, { to: 'active' | 'withdrawn' | 'completed'; label: string; hint: string; tone: 'primary' | 'danger' }[]> = {
  pending: [{ to: 'withdrawn', label: 'Withdraw', hint: 'Removes the student’s access to this course. Every amount and payment stays as it is.', tone: 'danger' }],
  active: [
    { to: 'completed', label: 'Mark completed', hint: 'The student has finished the course. This cannot be undone.', tone: 'primary' },
    { to: 'withdrawn', label: 'Withdraw', hint: 'Removes the student’s access to this course. Every amount and payment stays as it is.', tone: 'danger' },
  ],
  withdrawn: [{ to: 'active', label: 'Reinstate', hint: 'Gives the student their access back. Amounts and payments are not changed.', tone: 'primary' }],
  completed: [],
}

const Fact = ({ label, children }: { label: string; children: ReactNode }) => (
  <div>
    <dt className="text-xs text-text-soft">{label}</dt>
    <dd className="mt-0.5 text-[15px] font-semibold text-text">{children}</dd>
  </div>
)

const Breadcrumb = ({ current }: { current?: string }) => (
  <nav aria-label="Breadcrumb" className="mb-4 flex items-center gap-2 font-admin-mono text-sm">
    <Link to="/admin/enrollments" className="rounded font-semibold text-primary hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
      Enrolments
    </Link>
    {current && (
      <>
        <ChevronRight className="h-3.5 w-3.5 text-text-soft" aria-hidden="true" />
        <span className="truncate text-text-soft" aria-current="page">
          {current}
        </span>
      </>
    )}
  </nav>
)

/** Chooses one active plan of the enrolment's course and issues it, with the reason the API requires. */
const IssuePlanDialog = ({ enrollment, onClose, onIssued }: { enrollment: EnrollmentDetailData; onClose: () => void; onIssued: () => void }) => {
  const courseId = enrollment.course?.id ?? ''
  const plans = useAdminQuery((signal) => listPlans({ course_id: courseId, status: 'active', per_page: 100 }, signal), courseId, "We couldn't load the plans.")
  const [planId, setPlanId] = useState('')
  const [reason, setReason] = useState('')
  const [busy, setBusy] = useState(false)
  const [errors, setErrors] = useState<string[]>([])
  const trimmed = reason.trim()
  const valid = planId !== '' && trimmed.length >= REASON_MIN && trimmed.length <= REASON_MAX
  const available = plans.state.status === 'ready' ? plans.state.data.data : []
  const replacing = enrollment.installments.length > 0

  const submit = async (event: FormEvent) => {
    event.preventDefault()
    if (!valid || busy) return

    setBusy(true)
    setErrors([])
    try {
      await issueInstallments(enrollment.id, planId, trimmed)
      onIssued()
    } catch (error) {
      setErrors(apiErrorMessages(error, 'The schedule was not issued.'))
      setBusy(false)
    }
  }

  return (
    <AdminDialog
      title="Issue an installment plan"
      description={replacing ? 'This replaces the current schedule. The old rows are kept as history. No payment is made or changed.' : 'Copies the plan into this enrolment’s own schedule. No payment is made or changed.'}
      onClose={onClose}
    >
      <form onSubmit={submit} noValidate className="space-y-4">
        <div>
          <label htmlFor="issue-plan" className="block text-sm font-semibold text-text">
            Plan
          </label>
          <select
            id="issue-plan"
            value={planId}
            onChange={(event) => setPlanId(event.target.value)}
            className="mt-1 h-11 w-full rounded-full border border-slate-300 bg-white px-4 text-sm focus:outline-none focus:ring-2 focus:ring-primary"
          >
            <option value="">{plans.state.status === 'loading' ? 'Loading plans…' : 'Choose an active plan'}</option>
            {available.map((plan) => (
              <option key={plan.id} value={plan.id}>
                {plan.name} ({plan.installment_count} installments, {formatMinor(plan.total_minor, plan.currency)})
              </option>
            ))}
          </select>
          {plans.state.status === 'error' && <p className="mt-1 text-xs text-red-700">{plans.state.message}</p>}
          {plans.state.status === 'ready' && available.length === 0 && (
            <p className="mt-1 text-xs text-text-soft">
              This course has no active plan. <Link to="/admin/installment-plans" className="font-semibold text-primary underline">Create or activate one</Link>.
            </p>
          )}
        </div>
        <div>
          <label htmlFor="issue-reason" className="block text-sm font-semibold text-text">
            Reason
          </label>
          <p className="text-xs text-text-soft">
            Recorded in the audit log with your name. {REASON_MIN} to {REASON_MAX} characters.
          </p>
          <textarea
            id="issue-reason"
            rows={3}
            maxLength={REASON_MAX}
            value={reason}
            onChange={(event) => setReason(event.target.value)}
            className="mt-1 w-full rounded-2xl border border-slate-300 px-4 py-3 text-sm focus:outline-none focus:ring-2 focus:ring-primary"
          />
        </div>
        {errors.length > 0 && (
          <div role="alert" className="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
            {errors.map((message) => (
              <p key={message}>{message}</p>
            ))}
          </div>
        )}
        <div className="flex flex-wrap justify-end gap-3 pt-2">
          <button type="button" data-dismiss onClick={onClose} className={adminButton('outline')}>
            Cancel
          </button>
          <button type="submit" disabled={!valid || busy} className={adminButton('primary')}>
            {busy ? 'Issuing…' : 'Issue schedule'}
          </button>
        </div>
      </form>
    </AdminDialog>
  )
}

/**
 * Delete is for an enrolment made by mistake: it never took effect and nothing is attached to it. The
 * server checks every record again and refuses otherwise, telling the administrator to withdraw instead.
 */
const DeleteDialog = ({ enrollment, studentName, onClose, onDeleted }: { enrollment: EnrollmentDetailData; studentName: string; onClose: () => void; onDeleted: () => void }) => {
  const [busy, setBusy] = useState(false)
  const [errors, setErrors] = useState<string[]>([])

  const confirm = async () => {
    setBusy(true)
    setErrors([])
    try {
      await deleteEnrollment(enrollment.id)
      onDeleted()
    } catch (error) {
      setErrors(apiErrorMessages(error, 'The enrolment was not deleted.'))
      setBusy(false)
    }
  }

  return (
    <AdminDialog title={`Delete this enrolment: ${studentName}?`} description={`${enrollment.course?.title ?? 'The course'}. This removes the record for good and is kept in the audit log. It is only possible while nothing is attached to it; otherwise withdraw it.`} onClose={onClose}>
      {errors.length > 0 && (
        <div role="alert" className="mb-3 rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
          {errors.map((message) => (
            <p key={message}>{message}</p>
          ))}
        </div>
      )}
      <div className="flex flex-wrap justify-end gap-3">
        <button type="button" data-dismiss onClick={onClose} className={adminButton('outline')}>
          Cancel
        </button>
        <button type="button" disabled={busy} onClick={confirm} className={adminButton('danger')}>
          {busy ? 'Deleting…' : 'Delete enrolment'}
        </button>
      </div>
    </AdminDialog>
  )
}

const Detail = ({ id }: { id: string }) => {
  const navigate = useNavigate()
  const { state, retry, reload } = useAdminQuery((signal) => getEnrollment(id, signal), id, "We couldn't load this enrolment. Check your connection and try again.")
  const [move, setMove] = useState<(typeof MOVES)[EnrollmentStatus][number] | null>(null)
  const [issuing, setIssuing] = useState(false)
  const [deleting, setDeleting] = useState(false)
  const [notice, setNotice] = useState('')

  if (state.status === 'loading') {
    return (
      <div aria-busy="true" className="font-admin">
        <span className="sr-only">Loading enrolment</span>
        <div aria-hidden="true" className="h-10 w-72 animate-pulse rounded bg-white" />
        <div aria-hidden="true" className="mt-6 h-40 animate-pulse rounded-[28px] bg-white" />
      </div>
    )
  }

  if (state.status === 'notFound') {
    return (
      <div className="font-admin">
        <Breadcrumb />
        <h1 className="mt-4 font-admin text-[32px] font-bold sm:text-[44px]">Enrolment not found</h1>
        <p className="mt-1 text-[15px] text-text-soft">It may have been deleted.</p>
      </div>
    )
  }

  if (state.status === 'error') {
    return (
      <div className="font-admin">
        <Breadcrumb />
        <AdminErrorNotice message={state.message} onRetry={retry} />
      </div>
    )
  }

  const enrollment = state.data
  const chip = enrollmentStatus(enrollment.status)
  const paid = enrollmentPaymentStatus(enrollment.payment_status)
  const studentName = enrollment.student?.name ?? 'Unknown student'
  const moves = MOVES[enrollment.status] ?? []
  const canIssue = enrollment.status === 'pending' || enrollment.status === 'active'
  // Offered only for one that looks like a mistake; the server decides, and says why when it refuses.
  const looksUnused =
    enrollment.status === 'pending' && !enrollment.activated_at && !enrollment.completed_at && !enrollment.withdrawn_at && enrollment.amount_paid === 0 && enrollment.payments.length === 0 && enrollment.installments.length === 0
  const money = (minor: number) => formatMinor(minor, enrollment.currency)

  return (
    <div className="font-admin">
      <Breadcrumb current={studentName} />

      <header className="flex flex-wrap items-start justify-between gap-4">
        <div className="min-w-0">
          <h1 className="truncate font-admin text-[32px] font-bold leading-tight sm:text-[44px]">{studentName}</h1>
          <p className="mt-1 text-[15px] text-text-soft">{enrollment.course?.title ?? 'Unknown course'}</p>
          <div className="mt-2 flex flex-wrap items-center gap-2">
            <StatusChip tone={chip.tone}>{chip.label}</StatusChip>
            <StatusChip tone={paid.tone}>{paid.label}</StatusChip>
            {enrollment.access.overdue && <StatusChip tone="red">Access overdue</StatusChip>}
            {enrollment.access.manually_restricted && <StatusChip tone="amber">Restricted by an administrator</StatusChip>}
          </div>
        </div>
        <div className="flex flex-wrap items-center gap-3">
          {enrollment.student && (
            <Link to={`/admin/users/${enrollment.student.id}`} className={adminButton('outline')}>
              Student account
            </Link>
          )}
          {moves.map((option) => (
            <button key={option.to} type="button" onClick={() => setMove(option)} className={adminButton(option.tone === 'danger' ? 'danger' : 'navy')}>
              {option.label}
            </button>
          ))}
          {looksUnused && (
            <button type="button" onClick={() => setDeleting(true)} className={adminButton('danger')}>
              Delete
            </button>
          )}
        </div>
      </header>

      {notice && (
        <div role="status" className="mt-4 rounded-[20px] border border-green-200 bg-green-50 px-5 py-3 text-sm text-green-800">
          {notice}
        </div>
      )}

      <section aria-label="Summary" className="mt-6 rounded-[28px] bg-white p-6">
        <dl className="grid grid-cols-2 gap-5 sm:grid-cols-4">
          <Fact label="Course price">{money(enrollment.total_minor)}</Fact>
          <Fact label="Paid">{money(enrollment.paid_minor)}</Fact>
          <Fact label="Balance">{money(enrollment.balance_minor)}</Fact>
          <Fact label="Pay by">{shortDate(enrollment.payment_deadline)}</Fact>
          <Fact label="Enrolled">{shortDate(enrollment.enrolled_at)}</Fact>
          <Fact label="Activated">{shortDate(enrollment.activated_at)}</Fact>
          <Fact label="Withdrawn">{shortDate(enrollment.withdrawn_at)}</Fact>
          <Fact label="Completed">{shortDate(enrollment.completed_at)}</Fact>
          <Fact label="Cohort">
            {enrollment.cohort ? (
              <Link to={`/admin/cohorts/${enrollment.cohort.id}`} className="rounded text-primary hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
                {enrollment.cohort.name}
              </Link>
            ) : (
              'None'
            )}
          </Fact>
        </dl>
        <p className="mt-4 text-xs text-text-soft">
          Amounts are in {enrollment.currency}, the course’s currency. Only confirmed payments in that currency count towards the balance.
        </p>
      </section>

      <section aria-label="Payments" className="mt-6 rounded-[28px] bg-white p-4 sm:p-6">
        <h2 className="text-lg font-bold text-text">Payments</h2>
        {enrollment.payments.length === 0 ? (
          <p className="py-6 text-sm text-text-soft">This student has not made a payment for this course.</p>
        ) : (
          <div className="mt-2 overflow-x-auto">
            <table className="w-full min-w-[620px] text-left text-sm">
              <thead>
                <tr className="border-b border-slate-100 text-text-soft">
                  <th scope="col" className="py-3 pr-4 font-normal">Reference</th>
                  <th scope="col" className="py-3 pr-4 font-normal">Amount</th>
                  <th scope="col" className="py-3 pr-4 font-normal">Status</th>
                  <th scope="col" className="py-3 font-normal">Date</th>
                </tr>
              </thead>
              <tbody>
                {enrollment.payments.map((payment) => {
                  const status = paymentStatus(payment.status)
                  return (
                    <tr key={payment.id} className="border-b border-slate-100 last:border-0">
                      <td className="py-3 pr-4 font-admin-mono">
                        <Link to={`/admin/payments/${payment.id}`} className="rounded text-text hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
                          {payment.reference}
                        </Link>
                      </td>
                      <td className="whitespace-nowrap py-3 pr-4 font-admin-mono">{formatMinor(payment.amount_minor, payment.currency)}</td>
                      <td className="py-3 pr-4">
                        <StatusChip tone={status.tone}>{status.label}</StatusChip>
                      </td>
                      <td className="whitespace-nowrap py-3 text-text-soft">{shortDate(payment.created_at)}</td>
                    </tr>
                  )
                })}
              </tbody>
            </table>
          </div>
        )}
      </section>

      <section aria-label="Installments" className="mt-6 rounded-[28px] bg-white p-4 sm:p-6">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <h2 className="text-lg font-bold text-text">Installments</h2>
          {canIssue && (
            <button type="button" onClick={() => setIssuing(true)} className={adminButton('outline')}>
              {enrollment.installments.length > 0 ? 'Replace schedule' : 'Issue a plan'}
            </button>
          )}
        </div>
        {enrollment.installments.length === 0 ? (
          <p className="py-6 text-sm text-text-soft">No schedule has been issued. The student owes the balance above, with no installment dates.</p>
        ) : (
          <div className="mt-2 overflow-x-auto">
            <table className="w-full min-w-[620px] text-left text-sm">
              <thead>
                <tr className="border-b border-slate-100 text-text-soft">
                  <th scope="col" className="py-3 pr-4 font-normal">#</th>
                  <th scope="col" className="py-3 pr-4 font-normal">Amount</th>
                  <th scope="col" className="py-3 pr-4 font-normal">Paid</th>
                  <th scope="col" className="py-3 pr-4 font-normal">Due</th>
                  <th scope="col" className="py-3 pr-4 font-normal">Grace ends</th>
                  <th scope="col" className="py-3 font-normal">Status</th>
                </tr>
              </thead>
              <tbody>
                {enrollment.installments.map((installment) => {
                  const status = installmentStatus(installment.status)
                  return (
                    <tr key={installment.id} className="border-b border-slate-100 last:border-0">
                      <td className="py-3 pr-4">{installment.sequence}</td>
                      <td className="whitespace-nowrap py-3 pr-4 font-admin-mono">{formatMinor(installment.amount_minor, installment.currency)}</td>
                      <td className="whitespace-nowrap py-3 pr-4 font-admin-mono">{formatMinor(installment.paid_minor, installment.currency)}</td>
                      <td className="whitespace-nowrap py-3 pr-4 text-text-soft">{shortDate(installment.due_on)}</td>
                      <td className="whitespace-nowrap py-3 pr-4 text-text-soft">{shortDate(installment.grace_ends_on)}</td>
                      <td className="py-3">
                        <StatusChip tone={status.tone}>{status.label}</StatusChip>
                      </td>
                    </tr>
                  )
                })}
              </tbody>
            </table>
          </div>
        )}
        <p className="mt-3 text-xs text-text-soft">A schedule is a reminder. It never changes the balance and never records a payment.</p>
      </section>

      {move && (
        <ReasonDialog
          title={`${move.label}: ${studentName}`}
          description={move.hint}
          confirmLabel={move.label}
          tone={move.tone}
          onClose={() => setMove(null)}
          onConfirm={async (reason) => {
            await changeEnrollmentStatus(enrollment.id, move.to, reason)
            setMove(null)
            setNotice(`Enrolment updated: ${enrollmentStatus(move.to).label.toLowerCase()}.`)
            reload()
          }}
        />
      )}

      {deleting && <DeleteDialog enrollment={enrollment} studentName={studentName} onClose={() => setDeleting(false)} onDeleted={() => navigate('/admin/enrollments')} />}

      {issuing && (
        <IssuePlanDialog
          enrollment={enrollment}
          onClose={() => setIssuing(false)}
          onIssued={() => {
            setIssuing(false)
            setNotice('The installment schedule was issued.')
            reload()
          }}
        />
      )}
    </div>
  )
}

export const EnrollmentDetail = () => {
  const { id } = useParams()
  // A new id starts a fresh page, so the previous enrolment is never shown under it.
  return id ? <Detail key={id} id={id} /> : null
}
