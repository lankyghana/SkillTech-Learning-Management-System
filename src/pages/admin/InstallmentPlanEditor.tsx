import { FormEvent, useMemo, useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { ChevronRight } from 'lucide-react'
import { AdminErrorNotice } from '@/components/admin/AdminErrorNotice'
import { adminButton } from '@/components/admin/adminButtonStyles'
import { StatusChip } from '@/components/admin/StatusChip'
import { planStatus } from '@/components/admin/adminStatus'
import { useAdminCourses } from '@/hooks/useAdminCourses'
import { useAdminQuery } from '@/hooks/useAdminQuery'
import { apiErrorMessages } from '@/lib/apiError'
import { formatMinor, minorToInput, splitMinor } from '@/lib/money'
import { MAX_ITEMS, MIN_ITEMS, checkPlanRows, type PlanRow } from '@/lib/planItems'
import { createPlan, getPlan, setPlanState, updatePlan } from '@/services/adminApi'
import type { InstallmentPlan } from '@/types/adminApi'

const field = 'h-11 w-full rounded-full border border-slate-300 bg-white px-4 text-sm text-text focus:outline-none focus:ring-2 focus:ring-primary'

const Breadcrumb = ({ current }: { current: string }) => (
  <nav aria-label="Breadcrumb" className="mb-4 flex items-center gap-2 font-admin-mono text-sm">
    <Link to="/admin/installment-plans" className="rounded font-semibold text-primary hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
      Installment plans
    </Link>
    <ChevronRight className="h-3.5 w-3.5 text-text-soft" aria-hidden="true" />
    <span className="truncate text-text-soft" aria-current="page">
      {current}
    </span>
  </nav>
)

interface FormProps {
  /** The plan being edited, or null for a new one. */
  plan: InstallmentPlan | null
  onSaved: (plan: InstallmentPlan) => void
}

const Form = ({ plan, onSaved }: FormProps) => {
  const courses = useAdminCourses()
  const [courseId, setCourseId] = useState(plan?.course?.id ?? '')
  const [name, setName] = useState(plan?.name ?? '')
  const [grace, setGrace] = useState(plan ? String(plan.grace_days) : '')
  const [rows, setRows] = useState<PlanRow[]>(
    plan ? plan.items.map((item) => ({ amount: minorToInput(item.amount_minor), due: item.due_on })) : [{ amount: '', due: '' }, { amount: '', due: '' }]
  )
  const [parts, setParts] = useState('3')
  const [busy, setBusy] = useState(false)
  const [errors, setErrors] = useState<string[]>([])
  const [saved, setSaved] = useState(false)

  // Only a course that charges a fee can have a plan. Its fee and currency come from the course, never from this form.
  const candidates = useMemo(() => (courses.state.status === 'ready' ? courses.state.courses.filter((course) => Number(course.price) > 0) : []), [courses.state])
  const chosen = plan ? null : candidates.find((course) => course.id === courseId) ?? null
  const feeMinor = plan ? (plan.course?.fee_minor ?? plan.total_minor) : chosen ? Math.round(Number(chosen.price) * 100) : 0
  const currency = plan ? plan.currency : chosen?.currency ?? ''
  const check = checkPlanRows(rows, feeMinor)
  const trimmedName = name.trim()
  const graceNumber = grace.trim() === '' ? undefined : Number(grace)
  const graceValid = graceNumber === undefined || (Number.isInteger(graceNumber) && graceNumber >= 0 && graceNumber <= 90)
  const nameValid = trimmedName.length >= 2 && trimmedName.length <= 120
  const ready = (plan !== null || chosen !== null) && nameValid && graceValid && check.items !== null

  const change = (index: number, patch: Partial<PlanRow>) => {
    setSaved(false)
    setRows((current) => current.map((row, at) => (at === index ? { ...row, ...patch } : row)))
  }

  const splitEvenly = () => {
    const count = Math.min(MAX_ITEMS, Math.max(MIN_ITEMS, Math.floor(Number(parts)) || MIN_ITEMS))
    const amounts = splitMinor(feeMinor, count)
    setSaved(false)
    setRows((current) => amounts.map((minor, index) => ({ amount: minorToInput(minor), due: current[index]?.due ?? '' })))
  }

  const submit = async (event: FormEvent) => {
    event.preventDefault()
    if (!ready || busy || !check.items) return

    setBusy(true)
    setErrors([])
    try {
      const body = { name: trimmedName, ...(graceNumber !== undefined ? { grace_days: graceNumber } : {}), items: check.items }
      const result = plan ? await updatePlan(plan.id, body) : await createPlan({ ...body, course_id: courseId })
      setSaved(true)
      onSaved(result)
    } catch (error) {
      setErrors(apiErrorMessages(error, 'The plan was not saved.'))
    } finally {
      setBusy(false)
    }
  }

  const termsChange = plan !== null && plan.status !== 'draft'

  return (
    <form onSubmit={submit} noValidate className="space-y-6">
      <section aria-label="Plan details" className="rounded-[28px] bg-white p-6">
        <div className="grid gap-5 sm:grid-cols-2">
          <div>
            <label htmlFor="plan-course" className="block text-sm font-semibold text-text">
              Course
            </label>
            {plan ? (
              <p id="plan-course" className="mt-1 text-[15px] text-text">
                {plan.course?.title ?? 'Unknown course'} <span className="text-text-soft">({formatMinor(feeMinor, currency)})</span>
              </p>
            ) : (
              <select id="plan-course" value={courseId} onChange={(event) => setCourseId(event.target.value)} className={`mt-1 ${field}`}>
                <option value="">{courses.state.status === 'loading' ? 'Loading courses…' : 'Choose a course with a fee'}</option>
                {candidates.map((course) => (
                  <option key={course.id} value={course.id}>
                    {course.title} ({Number(course.price).toLocaleString('en-GB', { minimumFractionDigits: 2 })} {course.currency})
                  </option>
                ))}
              </select>
            )}
            {plan && <p className="mt-1 text-xs text-text-soft">The course and its currency cannot be changed after a plan is created.</p>}
          </div>
          <div>
            <label htmlFor="plan-name" className="block text-sm font-semibold text-text">
              Name
            </label>
            <input id="plan-name" type="text" maxLength={120} value={name} onChange={(event) => { setSaved(false); setName(event.target.value) }} className={`mt-1 ${field}`} />
            <p className="mt-1 text-xs text-text-soft">2 to 120 characters.</p>
          </div>
          <div>
            <label htmlFor="plan-grace" className="block text-sm font-semibold text-text">
              Grace days
            </label>
            <input
              id="plan-grace"
              type="number"
              min={0}
              max={90}
              step={1}
              placeholder={plan ? undefined : 'Platform default'}
              value={grace}
              onChange={(event) => { setSaved(false); setGrace(event.target.value) }}
              className={`mt-1 ${field}`}
            />
            <p className="mt-1 text-xs text-text-soft">Days after a due date before an unpaid installment counts as overdue (0 to 90).</p>
            {!graceValid && <p role="alert" className="mt-1 text-xs text-red-700">Enter a whole number from 0 to 90.</p>}
          </div>
        </div>
      </section>

      <section aria-label="Installments" className="rounded-[28px] bg-white p-6">
        <div className="flex flex-wrap items-end justify-between gap-3">
          <div>
            <h2 className="text-lg font-bold text-text">Installments</h2>
            <p className="text-sm text-text-soft">{currency ? `Amounts are in ${currency}.` : 'Choose a course to see its fee.'}</p>
          </div>
          <div className="flex flex-wrap items-end gap-2">
            <label className="text-sm text-text-soft">
              Split evenly into
              <input type="number" min={MIN_ITEMS} max={MAX_ITEMS} value={parts} onChange={(event) => setParts(event.target.value)} className="ml-2 h-10 w-20 rounded-full border border-slate-300 px-3 text-sm" />
            </label>
            <button type="button" onClick={splitEvenly} disabled={feeMinor <= 0} className={adminButton('outline')}>
              Split
            </button>
          </div>
        </div>

        <ol className="mt-4 space-y-3">
          {rows.map((row, index) => (
            <li key={index} className="flex flex-wrap items-end gap-3">
              <span className="w-6 pb-3 text-sm text-text-soft">{index + 1}</span>
              <label className="text-xs text-text-soft">
                Amount
                <input
                  type="text"
                  inputMode="decimal"
                  aria-label={`Installment ${index + 1} amount`}
                  value={row.amount}
                  onChange={(event) => change(index, { amount: event.target.value })}
                  className="mt-1 block h-11 w-40 rounded-full border border-slate-300 px-4 text-sm font-admin-mono text-text focus:outline-none focus:ring-2 focus:ring-primary"
                />
              </label>
              <label className="text-xs text-text-soft">
                Due date
                <input
                  type="date"
                  aria-label={`Installment ${index + 1} due date`}
                  value={row.due}
                  onChange={(event) => change(index, { due: event.target.value })}
                  className="mt-1 block h-11 rounded-full border border-slate-300 px-4 text-sm text-text focus:outline-none focus:ring-2 focus:ring-primary"
                />
              </label>
              <button
                type="button"
                aria-label={`Remove installment ${index + 1}`}
                disabled={rows.length <= MIN_ITEMS}
                onClick={() => { setSaved(false); setRows((current) => current.filter((_, at) => at !== index)) }}
                className="mb-1 rounded text-sm font-semibold text-red-700 hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary disabled:opacity-40"
              >
                Remove
              </button>
            </li>
          ))}
        </ol>

        <button
          type="button"
          disabled={rows.length >= MAX_ITEMS}
          onClick={() => { setSaved(false); setRows((current) => [...current, { amount: '', due: '' }]) }}
          className={`mt-4 ${adminButton('outline')}`}
        >
          Add an installment
        </button>

        <div aria-live="polite" className="mt-5 rounded-2xl bg-slate-50 px-4 py-3 text-sm">
          <p className="text-text">
            Installments total <strong className="font-admin-mono">{formatMinor(check.totalMinor, currency)}</strong>
            {feeMinor > 0 && (
              <>
                {' '}of the course fee <strong className="font-admin-mono">{formatMinor(feeMinor, currency)}</strong>
              </>
            )}
            .
          </p>
          {feeMinor > 0 && check.differenceMinor !== 0 && (
            <p className="mt-0.5 text-amber-800">
              {check.differenceMinor > 0 ? `${formatMinor(check.differenceMinor, currency)} still to allocate.` : `${formatMinor(-check.differenceMinor, currency)} over the fee.`}
            </p>
          )}
        </div>
        {check.problems.length > 0 && rows.some((row) => row.amount || row.due) && (
          <ul className="mt-3 list-disc space-y-0.5 pl-5 text-sm text-red-700">
            {check.problems.map((problem) => (
              <li key={problem}>{problem}</li>
            ))}
          </ul>
        )}
      </section>

      {termsChange && (
        <p className="rounded-[20px] border border-amber-200 bg-amber-50 px-5 py-3 text-sm text-amber-900">
          Saving changed installments or grace days on a {plan?.status} plan raises its version. Schedules already issued to enrolments are not touched.
        </p>
      )}

      {errors.length > 0 && (
        <div role="alert" className="rounded-[20px] border border-red-200 bg-red-50 px-5 py-3 text-sm text-red-800">
          {errors.map((message) => (
            <p key={message}>{message}</p>
          ))}
        </div>
      )}
      {saved && (
        <p role="status" className="rounded-[20px] border border-green-200 bg-green-50 px-5 py-3 text-sm text-green-800">
          Plan saved.
        </p>
      )}

      <div className="flex flex-wrap gap-3">
        <button type="submit" disabled={!ready || busy} className={adminButton('primary')}>
          {busy ? 'Saving…' : plan ? 'Save changes' : 'Create plan'}
        </button>
        <Link to="/admin/installment-plans" className={adminButton('outline')}>
          Back to plans
        </Link>
      </div>
    </form>
  )
}

const Existing = ({ id }: { id: string }) => {
  const { state, retry, reload } = useAdminQuery((signal) => getPlan(id, signal), id, "We couldn't load this plan. Check your connection and try again.")
  const [stateError, setStateError] = useState<string[]>([])
  const [switching, setSwitching] = useState(false)

  if (state.status === 'loading') {
    return (
      <div aria-busy="true" className="font-admin">
        <span className="sr-only">Loading plan</span>
        <div aria-hidden="true" className="h-10 w-72 animate-pulse rounded bg-white" />
        <div aria-hidden="true" className="mt-6 h-60 animate-pulse rounded-[28px] bg-white" />
      </div>
    )
  }
  if (state.status === 'notFound') {
    return (
      <div className="font-admin">
        <Breadcrumb current="Not found" />
        <h1 className="font-admin text-[32px] font-bold sm:text-[44px]">Plan not found</h1>
      </div>
    )
  }
  if (state.status === 'error') {
    return (
      <div className="font-admin">
        <Breadcrumb current="Plan" />
        <AdminErrorNotice message={state.message} onRetry={retry} />
      </div>
    )
  }

  const plan = state.data
  const chip = planStatus(plan.status)
  const target = plan.status === 'active' ? 'retired' : 'active'

  const toggle = async () => {
    setSwitching(true)
    setStateError([])
    try {
      await setPlanState(plan.id, target)
      reload()
    } catch (error) {
      setStateError(apiErrorMessages(error, 'The plan was not changed.'))
    } finally {
      setSwitching(false)
    }
  }

  return (
    <div className="font-admin">
      <Breadcrumb current={plan.name} />
      <header className="flex flex-wrap items-start justify-between gap-4">
        <div className="min-w-0">
          <h1 className="truncate font-admin text-[32px] font-bold leading-tight sm:text-[44px]">{plan.name}</h1>
          <div className="mt-2 flex flex-wrap items-center gap-2">
            <StatusChip tone={chip.tone}>{chip.label}</StatusChip>
            <span className="text-sm text-text-soft">
              Version {plan.version} · issued to {plan.issued_count.toLocaleString('en-GB')} {plan.issued_count === 1 ? 'enrolment' : 'enrolments'}
            </span>
            {!plan.reconciles && <StatusChip tone="red">Out of sync with the course fee</StatusChip>}
          </div>
        </div>
        <button type="button" onClick={toggle} disabled={switching} className={adminButton(target === 'active' ? 'navy' : 'danger')}>
          {switching ? 'Saving…' : target === 'active' ? 'Activate' : 'Retire'}
        </button>
      </header>

      {!plan.reconciles && (
        <p role="alert" className="mt-4 rounded-[20px] border border-red-200 bg-red-50 px-5 py-3 text-sm text-red-800">
          The course fee or currency changed after this plan was written, so it no longer adds up. Adjust the installments below before activating or issuing it.
        </p>
      )}
      {stateError.length > 0 && (
        <div role="alert" className="mt-4 rounded-[20px] border border-red-200 bg-red-50 px-5 py-3 text-sm text-red-800">
          {stateError.map((message) => (
            <p key={message}>{message}</p>
          ))}
        </div>
      )}
      {plan.status === 'active' && <p className="mt-4 text-xs text-text-soft">Retiring a plan stops it being issued. Schedules already issued stay as they are. Plans are never deleted.</p>}

      <div className="mt-6">
        {/* Keeps what is typed across a save or a state change; only another plan starts a fresh form. */}
        <Form key={plan.id} plan={plan} onSaved={reload} />
      </div>
    </div>
  )
}

export const InstallmentPlanEditor = () => {
  const { id } = useParams()
  const navigate = useNavigate()

  if (id && id !== 'new') return <Existing key={id} id={id} />

  return (
    <div className="font-admin">
      <Breadcrumb current="New plan" />
      <h1 className="mb-6 font-admin text-[32px] font-bold sm:text-[44px]">New installment plan</h1>
      <p className="-mt-3 mb-6 text-[15px] text-text-soft">A new plan starts as a draft. Activate it to make it available to issue.</p>
      <Form plan={null} onSaved={(plan) => navigate(`/admin/installment-plans/${plan.id}`)} />
    </div>
  )
}
