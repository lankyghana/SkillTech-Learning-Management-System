import { useEffect, useMemo, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { format, parseISO } from 'date-fns'
import { apiErrorMessage } from '@/lib/apiError'
import { formatCurrency } from '@/utils/format'
import { loadFees, type CourseFees, type Fees, type FeeInstallment, type FeePayment, type InstallmentStatus } from '@/services/studentFees'
import { Card } from '@/components/ui/Card'
import { Button } from '@/components/ui/Button'

// "Fees and payments" (#61): what the student owes, when, and what they have paid. It never
// depends on course access: the endpoints it reads stay open while an account is restricted, and
// the pay button goes to the existing pay-balance screen. All figures are the server's.

type State = { status: 'loading' } | { status: 'error'; message: string } | { status: 'ready'; fees: Fees }

/** The pay-balance page sends the student back here once they have paid. */
export const RETURN_TO = '/dashboard/payments'

const money = (minor: number, currency: string) => formatCurrency(minor / 100, currency)

const day = (value: string) => format(parseISO(value), 'd MMM yyyy')

const STATUS_STYLE: Record<InstallmentStatus, { label: string; className: string }> = {
  paid: { label: 'Paid', className: 'bg-green-100 text-green-900' },
  upcoming: { label: 'Upcoming', className: 'bg-slate-100 text-slate-800' },
  due: { label: 'Due', className: 'bg-amber-100 text-amber-900' },
  overdue: { label: 'Overdue', className: 'bg-red-100 text-red-900 font-bold' },
}

const PAYMENT_STATUS: Record<string, string> = { successful: 'Paid', pending: 'Not completed', failed: 'Failed' }

const InstallmentRow = ({ installment }: { installment: FeeInstallment }) => {
  const style = STATUS_STYLE[installment.status] ?? STATUS_STYLE.upcoming
  const inGrace = installment.status === 'due' && installment.grace_ends_on > installment.due_on

  return (
    <tr className={installment.status === 'overdue' ? 'bg-red-50' : undefined} data-status={installment.status}>
      <td className="py-2 pr-3">{installment.sequence}</td>
      <td className="py-2 pr-3">
        {day(installment.due_on)}
        {inGrace && <span className="block text-xs text-amber-800">Grace period until {day(installment.grace_ends_on)}</span>}
        {installment.status === 'overdue' && <span className="block text-xs text-red-800">Grace period ended {day(installment.grace_ends_on)}</span>}
      </td>
      <td className="py-2 pr-3 text-right">{money(installment.amount_minor, installment.currency)}</td>
      <td className="py-2 pr-3 text-right">{money(installment.paid_minor, installment.currency)}</td>
      <td className="py-2 text-right"><span className={`rounded-full px-2 py-0.5 text-xs ${style.className}`}>{style.label}</span></td>
    </tr>
  )
}

const CourseFeesCard = ({ course, payments, onPay }: { course: CourseFees; payments: FeePayment[]; onPay: (courseId: string) => void }) => {
  const { schedule, summary } = course

  if (course.failed || !schedule) {
    return (
      <Card className="space-y-2 p-5">
        <h3 className="text-lg font-semibold">{course.courseTitle}</h3>
        <p role="alert" className="text-sm text-red-700">We couldn’t load the fees for this course. Reload the page to try again.</p>
      </Card>
    )
  }

  const owes = schedule.balance_minor > 0
  const overdueCount = schedule.installments.filter((installment) => installment.status === 'overdue').length

  return (
    <Card className="space-y-4 p-5" aria-label={course.courseTitle} role="region">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h3 className="text-lg font-semibold">{course.courseTitle}</h3>
          {summary?.access_locked && <p className="mt-1 text-sm text-amber-900">Learning access to this course is paused. You can still pay from here.</p>}
        </div>
        {owes ? <Button onClick={() => onPay(course.courseId)}>Pay remaining balance</Button> : <span className="rounded-full bg-green-100 px-3 py-1 text-sm font-semibold text-green-900">Fully paid</span>}
      </div>

      <dl className="grid gap-3 sm:grid-cols-3">
        <div><dt className="text-xs uppercase text-text-light">Course fee</dt><dd className="text-lg font-semibold" data-testid="fee-total">{money(schedule.total_minor, schedule.currency)}</dd></div>
        <div><dt className="text-xs uppercase text-text-light">Paid so far</dt><dd className="text-lg font-semibold" data-testid="fee-paid">{money(schedule.paid_minor, schedule.currency)}</dd></div>
        <div>
          <dt className="text-xs uppercase text-text-light">Outstanding balance</dt>
          <dd className={`text-lg font-bold ${owes ? 'text-red-800' : ''}`} data-testid="fee-balance">{money(schedule.balance_minor, schedule.currency)}</dd>
        </div>
      </dl>

      {owes && summary?.payment_deadline && schedule.installments.length === 0 && (
        <p className="text-sm">Pay the balance by <strong>{format(parseISO(summary.payment_deadline), 'd MMM yyyy')}</strong>.</p>
      )}
      {overdueCount > 0 && <p role="alert" className="rounded-xl bg-red-50 p-3 text-sm text-red-900">{overdueCount} installment{overdueCount === 1 ? ' is' : 's are'} overdue. Please pay the outstanding balance.</p>}

      {schedule.installments.length > 0 ? (
        <table className="w-full text-sm">
          <caption className="mb-1 text-left font-semibold">Installment schedule</caption>
          <thead>
            <tr className="text-left text-xs uppercase text-text-light">
              <th className="pb-1 pr-3 font-medium">No.</th><th className="pb-1 pr-3 font-medium">Due date</th>
              <th className="pb-1 pr-3 text-right font-medium">Amount due</th><th className="pb-1 pr-3 text-right font-medium">Paid</th><th className="pb-1 text-right font-medium">Status</th>
            </tr>
          </thead>
          <tbody>{schedule.installments.map((installment) => <InstallmentRow key={installment.id} installment={installment} />)}</tbody>
        </table>
      ) : (
        <p className="text-sm text-text-light">There is no installment schedule for this course: the balance is paid in one go.</p>
      )}

      <div>
        <h4 className="mb-1 font-semibold">Payments</h4>
        {payments.length === 0 ? (
          <p className="text-sm text-text-light">No payments yet.</p>
        ) : (
          <ul className="divide-y divide-slate-100 text-sm">
            {payments.map((payment) => (
              <li key={payment.id} className="flex flex-wrap justify-between gap-2 py-1.5">
                <span>{format(parseISO(payment.created_at), 'd MMM yyyy')}</span>
                <span>{formatCurrency(Number(payment.amount), payment.currency)}</span>
                <span className={payment.status === 'successful' ? 'text-green-800' : payment.status === 'failed' ? 'text-red-800' : 'text-amber-800'}>{PAYMENT_STATUS[payment.status] ?? payment.status}</span>
              </li>
            ))}
          </ul>
        )}
      </div>
    </Card>
  )
}

export const StudentFees = () => {
  const navigate = useNavigate()
  const [state, setState] = useState<State>({ status: 'loading' })
  const [reload, setReload] = useState(0)

  useEffect(() => {
    const controller = new AbortController()
    setState({ status: 'loading' })
    loadFees(controller.signal)
      .then((fees) => setState({ status: 'ready', fees }))
      .catch((failure) => {
        if (!controller.signal.aborted) setState({ status: 'error', message: apiErrorMessage(failure, 'We couldn’t load your fees.') })
      })
    return () => controller.abort()
  }, [reload])

  // What is owed across courses, per currency: amounts in different currencies are never added.
  const owed = useMemo(() => {
    if (state.status !== 'ready') return []
    const totals = new Map<string, number>()
    for (const course of state.fees.courses) {
      if (course.schedule && course.schedule.balance_minor > 0) totals.set(course.schedule.currency, (totals.get(course.schedule.currency) ?? 0) + course.schedule.balance_minor)
    }
    return [...totals.entries()]
  }, [state])

  const pay = (courseId: string) => {
    sessionStorage.setItem('balance_next', RETURN_TO)
    navigate(`/pay-balance/${courseId}`)
  }

  return (
    <div className="space-y-6 p-6">
      <h2 className="text-2xl font-bold">Fees and payments</h2>

      {state.status === 'loading' && <p role="status">Loading your fees…</p>}
      {state.status === 'error' && (
        <div role="alert">
          <p className="mb-3 text-red-700">{state.message}</p>
          <button type="button" className="font-semibold text-primary" onClick={() => setReload((count) => count + 1)}>Try again</button>
        </div>
      )}

      {state.status === 'ready' && (
        <>
          {state.fees.courses.length === 0 ? (
            <p className="text-text-light">You have no fees yet. They appear here once you enrol in a course.</p>
          ) : (
            <p className="text-lg" data-testid="total-owed">
              {owed.length === 0 ? 'You owe nothing.' : <>You owe <strong>{owed.map(([currency, minor]) => money(minor, currency)).join(' and ')}</strong>.</>}
            </p>
          )}
          {state.fees.paymentsFailed && <p role="alert" className="text-sm text-amber-900">We couldn’t load your payment history. Your balance above is unaffected.</p>}

          {state.fees.courses.map((course) => (
            <CourseFeesCard key={course.enrollmentId} course={course} payments={state.fees.payments.filter((payment) => payment.course_id === course.courseId)} onPay={pay} />
          ))}
        </>
      )}
    </div>
  )
}

export default StudentFees
