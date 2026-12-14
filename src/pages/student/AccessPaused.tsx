import { useEffect } from 'react'
import { Link } from 'react-router-dom'
import { format, parseISO } from 'date-fns'
import { formatCurrency } from '@/utils/format'
import { useRestrictionStore } from '@/store/restrictionStore'
import type { StudentRestriction } from '@/services/studentRestrictions'
import { publicAssetUrl } from '@/utils/assets'

// "Access paused" (#63), after the Figma "Student / Access paused (payment restriction)" screen,
// in the newer portal style. Each paused course is named with its cause. An overdue balance can be
// paid straight away; an administrator's hold cannot be lifted by paying, so it points to the team.
// Nothing else in the portal is locked: only learning in the paused courses.

const button =
  'inline-flex items-center justify-center gap-2 rounded-full px-5 py-3 text-sm font-semibold transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2'

const SAFE = ['Your enrolment and course place', 'Work you have submitted, and your grades', 'Your progress so far', 'Your payment history']

const PAUSED = ['Course content', 'Assignment submission', 'Quizzes', 'Live sessions']

const money = (amount: number, currency: string | null) => formatCurrency(amount, currency ?? undefined)

const day = (iso: string | null) => (iso ? format(parseISO(iso), 'd MMM yyyy') : null)

const plural = (count: number, word: string) => `${count} ${word}${count === 1 ? '' : 's'}`

const rememberReturn = (courseId: string) => sessionStorage.setItem('balance_next', `/dashboard/courses/${courseId}`)

const RestrictionCard = ({ restriction }: { restriction: StudentRestriction }) => {
  const hold = restriction.cause === 'admin_hold'
  const due = day(restriction.payment_deadline)

  return (
    <article aria-label={restriction.course_title} className="flex flex-col gap-4 rounded-3xl bg-white p-[22px]">
      <div className="flex flex-wrap items-start gap-3">
        <div className="min-w-0 flex-1">
          <p className="text-xs font-medium uppercase tracking-[0.08em] text-slate-500">{hold ? 'Held by an administrator' : 'Overdue balance'}</p>
          <h2 className="mt-1 text-xl font-semibold text-slate-900">{restriction.course_title}</h2>
        </div>
        {restriction.overdue && restriction.days_overdue > 0 ? (
          <span className="rounded-full bg-red-50 px-3 py-1 text-xs font-semibold text-red-700">{plural(restriction.days_overdue, 'day')} late</span>
        ) : null}
      </div>

      {hold ? (
        <p className="text-[15px] text-slate-600">
          An administrator has put your access to this course on hold. Paying does not lift a hold, so please contact the SkillTech team and
          they will tell you what is needed.
          {restriction.overdue ? ` You also owe ${money(restriction.balance_due, restriction.currency)} on this course.` : ''}
        </p>
      ) : (
        <>
          <p className="text-[15px] text-slate-600">
            Your balance for this course was due{due ? ` on ${due}` : ''}. Pay it and your access comes back as soon as the payment is
            confirmed.
          </p>
          <dl className="grid grid-cols-3 gap-3 rounded-2xl bg-slate-50 p-4 text-sm">
            <div>
              <dt className="text-slate-500">Balance due</dt>
              <dd className="mt-1 text-lg font-bold text-slate-900">{money(restriction.balance_due, restriction.currency)}</dd>
            </div>
            <div>
              <dt className="text-slate-500">Paid</dt>
              <dd className="mt-1 font-semibold text-slate-900">{money(restriction.amount_paid, restriction.currency)}</dd>
            </div>
            <div>
              <dt className="text-slate-500">Course fee</dt>
              <dd className="mt-1 font-semibold text-slate-900">{money(restriction.total_price, restriction.currency)}</dd>
            </div>
          </dl>
        </>
      )}

      <div className="flex flex-wrap gap-3">
        {restriction.can_pay_to_release ? (
          <Link
            to={`/pay-balance/${restriction.course_id}`}
            onClick={() => rememberReturn(restriction.course_id)}
            className={`${button} bg-blue-950 text-white hover:bg-blue-900`}
          >
            Pay {money(restriction.balance_due, restriction.currency)}
          </Link>
        ) : null}
        <Link to="/dashboard/payments" className={`${button} border border-slate-300 bg-white text-slate-900 hover:bg-slate-50`}>
          See my payments and schedule
        </Link>
        <Link to="/help-center" className={`${button} border border-slate-300 bg-white text-slate-900 hover:bg-slate-50`}>
          {hold ? 'Contact the team' : 'Contact finance'}
        </Link>
      </div>
    </article>
  )
}

const StaysSafe = () => (
  <section aria-labelledby="stays-safe" className="relative overflow-hidden rounded-3xl bg-blue-950 p-[22px] text-white">
    <img src={publicAssetUrl('/portal/texture-contour.svg')} alt="" aria-hidden="true" className="pointer-events-none absolute -right-10 -top-10 h-[220px] w-[240px] max-w-none opacity-60" />
    <h2 id="stays-safe" className="relative text-[17px] font-semibold text-white">
      What stays safe
    </h2>
    <ul className="relative mt-3 flex flex-col gap-2.5 text-sm text-white/85">
      {SAFE.map((item) => (
        <li key={item} className="flex items-start gap-2.5">
          <span aria-hidden="true" className="mt-0.5 flex h-4 w-4 shrink-0 items-center justify-center rounded-full bg-white/15 text-[10px]">
            ✓
          </span>
          {item}
        </li>
      ))}
    </ul>
  </section>
)

const WhatIsPaused = ({ payable }: { payable: boolean }) => (
  <section aria-labelledby="what-is-paused" className="rounded-3xl bg-white p-[22px]">
    <h2 id="what-is-paused" className="text-[17px] font-semibold text-slate-900">
      {payable ? 'Paused until payment is confirmed' : 'Paused in these courses'}
    </h2>
    <ul className="mt-3 flex flex-wrap gap-2">
      {PAUSED.map((item) => (
        <li key={item} className="rounded-full bg-slate-100 px-3 py-1.5 text-xs font-medium text-slate-700">
          {item}
        </li>
      ))}
    </ul>
    <p className="mt-3 text-sm text-slate-600">Your other courses, payments, profile and help pages keep working as usual.</p>
  </section>
)

export const AccessPaused = () => {
  const { status, restrictions, error, refresh } = useRestrictionStore()

  // Check again on arrival, so a payment made elsewhere shows here at once.
  useEffect(() => {
    void refresh()
  }, [refresh])

  const causes = new Set(restrictions.map((r) => r.cause))
  const explanation =
    causes.size === 0
      ? ''
      : causes.has('admin_hold') && causes.has('overdue_balance')
        ? 'Some courses have an overdue balance and some are on hold by an administrator.'
        : causes.has('admin_hold')
          ? 'An administrator has put a hold on your access.'
          : 'A course balance is overdue.'

  return (
    <div className="flex flex-col gap-5">
      <div>
        <h1 className="text-4xl font-bold tracking-tight text-slate-900 sm:text-[44px] sm:leading-none">
          {status === 'ready' && restrictions.length === 0 ? 'Your course access is open' : 'Your course access is paused, not gone.'}
        </h1>
        {restrictions.length > 0 ? (
          <p className="mt-2 max-w-2xl text-[15px] text-slate-600">
            {explanation} While it is paused you can’t open lessons or take part in the course, but nothing you have done is lost.
          </p>
        ) : null}
      </div>

      {status === 'loading' || status === 'idle' ? (
        <div aria-busy="true" aria-label="Checking your course access" className="h-[220px] animate-pulse rounded-3xl bg-white" />
      ) : null}

      {status === 'error' ? (
        <div role="alert" className="rounded-3xl border border-red-200 bg-red-50 p-5 text-sm text-red-800">
          <p className="font-semibold">We couldn’t check your course access.</p>
          <p className="mt-1">{error}</p>
          <button type="button" onClick={() => void refresh()} className="mt-3 rounded-full border border-red-300 bg-white px-4 py-2 font-semibold text-red-800 hover:bg-red-100">
            Try again
          </button>
        </div>
      ) : null}

      {status === 'ready' && restrictions.length === 0 ? (
        <section className="flex flex-col items-start gap-3 rounded-3xl bg-white p-7">
          <p className="text-[15px] text-slate-600">None of your courses are paused. You can carry on learning.</p>
          <Link to="/dashboard/courses" className={`${button} bg-blue-950 text-white hover:bg-blue-900`}>
            Go to my courses
          </Link>
        </section>
      ) : null}

      {restrictions.length > 0 ? (
        <div className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_320px]">
          <div className="flex flex-col gap-4">
            {restrictions.map((restriction) => (
              <RestrictionCard key={restriction.course_id} restriction={restriction} />
            ))}
          </div>
          <div className="flex flex-col gap-4">
            <StaysSafe />
            <WhatIsPaused payable={restrictions.every((r) => r.can_pay_to_release)} />
          </div>
        </div>
      ) : null}
    </div>
  )
}

export default AccessPaused
