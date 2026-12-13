import { FormEvent, ReactNode, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { ChevronRight } from 'lucide-react'
import { AdminErrorNotice } from '@/components/admin/AdminErrorNotice'
import { adminButton } from '@/components/admin/adminButtonStyles'
import { ReasonDialog } from '@/components/admin/ReasonDialog'
import { StatusChip } from '@/components/admin/StatusChip'
import { enrollmentStatus, paymentStatus, shortDate } from '@/components/admin/adminStatus'
import { useAdminQuery } from '@/hooks/useAdminQuery'
import { apiErrorMessages } from '@/lib/apiError'
import { formatMinor } from '@/lib/money'
import { getPayment, reverifyPayment, reviewPayment, type ReverifyOutcome } from '@/services/adminApi'
import type { ReviewDecision } from '@/types/adminApi'

const NOTE_MIN = 3
const NOTE_MAX = 1000

const OUTCOMES: Record<ReverifyOutcome, string> = {
  successful: 'The provider confirmed this payment. It has been recorded and the enrolment updated.',
  pending: 'The provider has not completed this payment yet. Nothing was changed.',
  failed: 'The provider reports that this payment failed.',
  amount_mismatch: 'The provider’s amount does not match this payment, so it was not confirmed.',
  currency_mismatch: 'The provider’s currency does not match this payment, so it was not confirmed.',
}

const Fact = ({ label, children }: { label: string; children: ReactNode }) => (
  <div>
    <dt className="text-xs text-text-soft">{label}</dt>
    <dd className="mt-0.5 break-words text-[15px] font-semibold text-text">{children}</dd>
  </div>
)

const Breadcrumb = ({ current }: { current?: string }) => (
  <nav aria-label="Breadcrumb" className="mb-4 flex items-center gap-2 font-admin-mono text-sm">
    <Link to="/admin/payments" className="rounded font-semibold text-primary hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
      Payments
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

/** Adds an append-only note. The payment itself is never changed by a review. */
const ReviewForm = ({ paymentId, onSaved }: { paymentId: string; onSaved: () => void }) => {
  const [decision, setDecision] = useState<ReviewDecision>('reviewed')
  const [note, setNote] = useState('')
  const [busy, setBusy] = useState(false)
  const [errors, setErrors] = useState<string[]>([])
  const trimmed = note.trim()
  // The API needs a note to flag a payment, and allows one on a plain review.
  const valid = decision === 'flagged' ? trimmed.length >= NOTE_MIN && trimmed.length <= NOTE_MAX : trimmed.length === 0 || (trimmed.length >= NOTE_MIN && trimmed.length <= NOTE_MAX)

  const submit = async (event: FormEvent) => {
    event.preventDefault()
    if (!valid || busy) return

    setBusy(true)
    setErrors([])
    try {
      await reviewPayment(paymentId, decision, trimmed)
      setNote('')
      setDecision('reviewed')
      onSaved()
    } catch (error) {
      setErrors(apiErrorMessages(error, 'The note was not saved.'))
    } finally {
      setBusy(false)
    }
  }

  return (
    <form onSubmit={submit} noValidate className="mt-4 space-y-3">
      <fieldset>
        <legend className="text-sm font-semibold text-text">Add a note</legend>
        <div className="mt-2 flex flex-wrap gap-4 text-sm">
          <label className="flex items-center gap-2">
            <input type="radio" name="decision" value="reviewed" checked={decision === 'reviewed'} onChange={() => setDecision('reviewed')} />
            Reviewed, nothing wrong
          </label>
          <label className="flex items-center gap-2">
            <input type="radio" name="decision" value="flagged" checked={decision === 'flagged'} onChange={() => setDecision('flagged')} />
            Flag for follow-up
          </label>
        </div>
      </fieldset>
      <div>
        <label htmlFor="review-note" className="block text-sm text-text-soft">
          Note {decision === 'flagged' ? '(required, 3 to 1000 characters)' : '(optional)'}
        </label>
        <textarea
          id="review-note"
          rows={3}
          maxLength={NOTE_MAX}
          value={note}
          onChange={(event) => setNote(event.target.value)}
          className="mt-1 w-full rounded-2xl border border-slate-300 px-4 py-3 text-sm focus:outline-none focus:ring-2 focus:ring-primary"
        />
        <p className="mt-1 text-xs text-text-soft">Notes cannot be edited or deleted afterwards. Do not write passwords or keys here: the note is stored as typed.</p>
      </div>
      {errors.length > 0 && (
        <div role="alert" className="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
          {errors.map((message) => (
            <p key={message}>{message}</p>
          ))}
        </div>
      )}
      <button type="submit" disabled={!valid || busy} className={adminButton('navy')}>
        {busy ? 'Saving…' : 'Save note'}
      </button>
    </form>
  )
}

const Detail = ({ id }: { id: string }) => {
  const { state, retry, reload } = useAdminQuery((signal) => getPayment(id, signal), id, "We couldn't load this payment. Check your connection and try again.")
  const [asking, setAsking] = useState(false)
  const [result, setResult] = useState<{ outcome: ReverifyOutcome; message: string } | null>(null)

  if (state.status === 'loading') {
    return (
      <div aria-busy="true" className="font-admin">
        <span className="sr-only">Loading payment</span>
        <div aria-hidden="true" className="h-10 w-72 animate-pulse rounded bg-white" />
        <div aria-hidden="true" className="mt-6 h-40 animate-pulse rounded-[28px] bg-white" />
      </div>
    )
  }

  if (state.status === 'notFound') {
    return (
      <div className="font-admin">
        <Breadcrumb />
        <h1 className="mt-4 font-admin text-[32px] font-bold sm:text-[44px]">Payment not found</h1>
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

  const payment = state.data
  const chip = paymentStatus(payment.status)
  const canAsk = payment.status === 'pending' || payment.status === 'failed'
  const enrollment = payment.enrollment

  return (
    <div className="font-admin">
      <Breadcrumb current={payment.reference} />

      <header className="flex flex-wrap items-start justify-between gap-4">
        <div className="min-w-0">
          <h1 className="font-admin text-[32px] font-bold leading-tight sm:text-[44px]">{formatMinor(payment.amount_minor, payment.currency)}</h1>
          <p className="mt-1 break-all font-admin-mono text-sm text-text-soft">{payment.reference}</p>
          <div className="mt-2 flex flex-wrap items-center gap-2">
            <StatusChip tone={chip.tone}>{chip.label}</StatusChip>
            {payment.latest_review?.decision === 'flagged' && <StatusChip tone="red">Flagged</StatusChip>}
          </div>
        </div>
        {canAsk && (
          <button type="button" onClick={() => setAsking(true)} className={adminButton('navy')}>
            Check with provider
          </button>
        )}
      </header>

      {result && (
        <div role="status" className={`mt-4 rounded-[20px] border px-5 py-3 text-sm ${result.outcome === 'successful' ? 'border-green-200 bg-green-50 text-green-800' : 'border-amber-200 bg-amber-50 text-amber-900'}`}>
          <p className="font-semibold">{OUTCOMES[result.outcome] ?? result.message}</p>
          {result.message && OUTCOMES[result.outcome] && result.message !== OUTCOMES[result.outcome] && <p className="mt-0.5">{result.message}</p>}
        </div>
      )}

      <section aria-label="Payment details" className="mt-6 rounded-[28px] bg-white p-6">
        <dl className="grid grid-cols-2 gap-5 sm:grid-cols-4">
          <Fact label="Student">
            {payment.student ? (
              <Link to={`/admin/users/${payment.student.id}`} className="rounded hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
                {payment.student.name}
              </Link>
            ) : (
              `Student ${payment.student_id}`
            )}
          </Fact>
          <Fact label="Course">{payment.course?.title ?? 'Unknown course'}</Fact>
          <Fact label="Type">{payment.payment_type ?? '—'}</Fact>
          <Fact label="Method">{payment.gateway ?? payment.payment_method ?? '—'}</Fact>
          <Fact label="Created">{shortDate(payment.created_at)}</Fact>
          <Fact label="Verified by provider">{payment.verified_at ? shortDate(payment.verified_at) : payment.status === 'successful' ? 'Not recorded' : '—'}</Fact>
          <Fact label="Currency">{payment.currency}</Fact>
        </dl>
        <p className="mt-4 text-xs text-text-soft">A payment’s amount, status and reference cannot be changed here. Only the provider can confirm a payment.</p>
      </section>

      <section aria-label="Installments settled" className="mt-6 rounded-[28px] bg-white p-6">
        <h2 className="text-lg font-bold text-text">Installments settled</h2>
        {payment.status !== 'successful' ? (
          <p className="mt-2 text-sm text-text-soft">This payment is not confirmed, so it has settled nothing.</p>
        ) : !payment.installments || payment.installments.length === 0 ? (
          <p className="mt-2 text-sm text-text-soft">It is not matched to an installment: the enrolment has no installment schedule, or the payment is beyond what the schedule asks for.</p>
        ) : (
          <ul className="mt-2 divide-y divide-slate-100 text-sm">
            {payment.installments.map((part) => (
              <li key={part.installment_id} className="flex flex-wrap items-center justify-between gap-2 py-2">
                <span className="text-text">
                  Installment {part.sequence}, due {shortDate(part.due_on)}
                </span>
                <span className="font-admin-mono text-text">{formatMinor(part.amount_minor, part.currency)}</span>
              </li>
            ))}
          </ul>
        )}
        <p className="mt-3 text-xs text-text-soft">Worked out from the schedule and the student’s confirmed payments, oldest first. Nothing is stored.</p>
      </section>

      {enrollment && (
        <section aria-label="Enrolment" className="mt-6 rounded-[28px] bg-white p-6">
          <div className="flex flex-wrap items-center justify-between gap-3">
            <h2 className="text-lg font-bold text-text">Effect on the enrolment</h2>
            <Link to={`/admin/enrollments/${enrollment.id}`} className={adminButton('outline')}>
              Open enrolment
            </Link>
          </div>
          <dl className="mt-3 grid grid-cols-2 gap-5 sm:grid-cols-4">
            <Fact label="Status">{enrollmentStatus(enrollment.status).label}</Fact>
            <Fact label="Course price">{formatMinor(enrollment.total_minor, enrollment.currency)}</Fact>
            <Fact label="Paid so far">{formatMinor(enrollment.paid_minor, enrollment.currency)}</Fact>
            <Fact label="Balance">{formatMinor(enrollment.balance_minor, enrollment.currency)}</Fact>
          </dl>
        </section>
      )}

      <section aria-label="Notes" className="mt-6 rounded-[28px] bg-white p-6">
        <h2 className="text-lg font-bold text-text">Notes</h2>
        {payment.reviews.length === 0 ? (
          <p className="mt-2 text-sm text-text-soft">Nobody has reviewed this payment.</p>
        ) : (
          <ul className="mt-3 space-y-3">
            {payment.reviews.map((review) => (
              <li key={review.id} className="rounded-2xl bg-slate-50 px-4 py-3 text-sm">
                <p className="flex flex-wrap items-center gap-2">
                  <StatusChip tone={review.decision === 'flagged' ? 'red' : 'green'}>{review.decision === 'flagged' ? 'Flagged' : 'Reviewed'}</StatusChip>
                  <span className="text-text-soft">
                    {review.reviewer?.name ?? 'The system'} on {shortDate(review.created_at)}
                  </span>
                </p>
                {review.note && <p className="mt-1 whitespace-pre-wrap text-text">{review.note}</p>}
              </li>
            ))}
          </ul>
        )}
        <ReviewForm paymentId={payment.id} onSaved={reload} />
      </section>

      {asking && (
        <ReasonDialog
          title="Check with the provider"
          description="Asks the payment provider about this payment again. If it confirms the payment, it is recorded exactly as a confirmation from the provider would be. If not, nothing changes."
          confirmLabel="Check now"
          onClose={() => setAsking(false)}
          onConfirm={async (reason) => {
            const answer = await reverifyPayment(payment.id, reason)
            setAsking(false)
            setResult(answer)
            reload()
          }}
        />
      )}
    </div>
  )
}

export const PaymentDetail = () => {
  const { id } = useParams()
  // A new id starts a fresh page, so the previous payment is never shown under it.
  return id ? <Detail key={id} id={id} /> : null
}
