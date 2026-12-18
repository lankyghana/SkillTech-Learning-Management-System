import { FormEvent, useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { ChevronRight } from 'lucide-react'
import { AdminErrorNotice } from '@/components/admin/AdminErrorNotice'
import { adminButton } from '@/components/admin/adminButtonStyles'
import { useAdminCourses } from '@/hooks/useAdminCourses'
import { useAdminQuery } from '@/hooks/useAdminQuery'
import { apiErrorMessages } from '@/lib/apiError'
import { formatMinor, minorToInput, toMinor } from '@/lib/money'
import {
  createDiscountCode,
  getDiscountCode,
  listDiscountRedemptions,
  suggestDiscountCode,
  updateDiscountCode,
  type DiscountCode,
  type DiscountCodeInput,
  type DiscountType,
} from '@/services/discountCodes'

const field = 'h-11 w-full rounded-full border border-slate-300 bg-white px-4 text-sm text-text focus:outline-none focus:ring-2 focus:ring-primary disabled:bg-slate-50 disabled:text-text-soft'

const Breadcrumb = ({ current }: { current: string }) => (
  <nav aria-label="Breadcrumb" className="mb-4 flex items-center gap-2 font-admin-mono text-sm">
    <Link to="/admin/discount-codes" className="rounded font-semibold text-primary hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
      Discount codes
    </Link>
    <ChevronRight className="h-3.5 w-3.5 text-text-soft" aria-hidden="true" />
    <span className="truncate text-text-soft" aria-current="page">{current}</span>
  </nav>
)

/** An ISO time as the value of a datetime-local input, in the browser's time zone. */
const toLocalInput = (iso: string | null) => {
  if (!iso) return ''
  const date = new Date(iso)
  const pad = (n: number) => String(n).padStart(2, '0')
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`
}

const Form = ({ code, onSaved }: { code: DiscountCode | null; onSaved: (code: DiscountCode) => void }) => {
  const courses = useAdminCourses()
  const used = code !== null && code.redeemed_count + code.reserved_count > 0

  const [text, setText] = useState('')
  const [prefix, setPrefix] = useState('')
  const [description, setDescription] = useState(code?.description ?? '')
  const [type, setType] = useState<DiscountType>(code?.type ?? 'percent')
  const [percent, setPercent] = useState(code?.percent != null ? String(code.percent) : '')
  const [amount, setAmount] = useState(code?.amount_minor != null ? minorToInput(code.amount_minor) : '')
  const [currency, setCurrency] = useState(code?.currency ?? 'GHS')
  const [allCourses, setAllCourses] = useState(code?.all_courses ?? true)
  const [courseIds, setCourseIds] = useState<string[]>(code?.courses.map((course) => course.id) ?? [])
  const [startsAt, setStartsAt] = useState(toLocalInput(code?.starts_at ?? null))
  const [expiresAt, setExpiresAt] = useState(toLocalInput(code?.expires_at ?? null))
  const [maxUses, setMaxUses] = useState(code?.max_uses != null ? String(code.max_uses) : '')
  const [active, setActive] = useState(code?.active ?? true)
  const [busy, setBusy] = useState(false)
  const [errors, setErrors] = useState<string[]>([])
  const [saved, setSaved] = useState(false)

  const touch = <T,>(set: (value: T) => void) => (value: T) => {
    setSaved(false)
    set(value)
  }

  const generate = async () => {
    try {
      touch(setText)(await suggestDiscountCode(prefix.trim() || undefined))
    } catch (error) {
      setErrors(apiErrorMessages(error, 'A code could not be generated.'))
    }
  }

  const submit = async (event: FormEvent) => {
    event.preventDefault()
    if (busy) return

    const problems: string[] = []
    const body: DiscountCodeInput = { type, all_courses: allCourses, active }
    if (type === 'percent') {
      const value = Number(percent)
      if (!percent || !(value > 0 && value <= 100)) problems.push('Enter a percentage above 0 and up to 100.')
      else body.percent = value
    } else {
      const minor = toMinor(amount)
      if (minor === null) problems.push('Enter an amount above 0 with at most two decimals.')
      else body.amount_minor = minor
      if (!/^[A-Za-z]{3}$/.test(currency.trim())) problems.push('Enter a three-letter currency such as GHS.')
      else body.currency = currency.trim().toUpperCase()
    }
    if (!allCourses && courseIds.length === 0) problems.push('Choose at least one course, or allow all courses.')
    if (!allCourses) body.course_ids = courseIds
    if (maxUses.trim() !== '') {
      const limit = Number(maxUses)
      if (!Number.isInteger(limit) || limit < 1) problems.push('The usage limit must be a whole number of at least 1.')
      else body.max_uses = limit
    } else body.max_uses = null
    body.description = description.trim() || null
    body.starts_at = startsAt ? new Date(startsAt).toISOString() : null
    body.expires_at = expiresAt ? new Date(expiresAt).toISOString() : null
    if (!code && text.trim()) body.code = text.trim()
    if (!code && prefix.trim() && !text.trim()) body.prefix = prefix.trim()

    if (problems.length > 0) {
      setErrors(problems)
      return
    }

    setBusy(true)
    setErrors([])
    try {
      if (code) {
        // What a used code takes off is fixed: it is not sent, and the server would refuse a change.
        const { type: _type, percent: _percent, amount_minor: _amount, currency: _currency, ...unchanging } = body
        void [_type, _percent, _amount, _currency]
        const result = await updateDiscountCode(code.id, used ? unchanging : body)
        setSaved(true)
        onSaved(result)
      } else {
        onSaved(await createDiscountCode(body))
      }
    } catch (error) {
      setErrors(apiErrorMessages(error, 'The code was not saved.'))
    } finally {
      setBusy(false)
    }
  }

  const toggleCourse = (id: string) => {
    setSaved(false)
    setCourseIds((current) => (current.includes(id) ? current.filter((value) => value !== id) : [...current, id]))
  }

  return (
    <form onSubmit={submit} noValidate className="space-y-6">
      <section aria-label="Code details" className="rounded-[28px] bg-white p-6">
        <div className="grid gap-5 sm:grid-cols-2">
          <div>
            <label htmlFor="dc-code" className="block text-sm font-semibold text-text">Code</label>
            {code ? (
              <p id="dc-code" className="mt-1 font-admin-mono text-[15px] text-text">{code.code}</p>
            ) : (
              <>
                <div className="mt-1 flex gap-2">
                  <input id="dc-code" type="text" maxLength={40} value={text} onChange={(event) => touch(setText)(event.target.value.toUpperCase())} placeholder="Leave blank to generate" className={`${field} font-admin-mono`} />
                  <button type="button" onClick={generate} className={adminButton('outline')}>Generate</button>
                </div>
                <div className="mt-2 flex items-center gap-2 text-xs text-text-soft">
                  <label htmlFor="dc-prefix">Optional prefix</label>
                  <input id="dc-prefix" type="text" maxLength={12} value={prefix} onChange={(event) => setPrefix(event.target.value.replace(/[^A-Za-z0-9]/g, ''))} className="h-9 w-28 rounded-full border border-slate-300 px-3 text-sm" />
                </div>
                <p className="mt-1 text-xs text-text-soft">Letters, numbers, dashes and underscores. The text cannot be changed later.</p>
              </>
            )}
          </div>
          <div>
            <label htmlFor="dc-description" className="block text-sm font-semibold text-text">Description</label>
            <input id="dc-description" type="text" maxLength={191} value={description} onChange={(event) => touch(setDescription)(event.target.value)} className={`mt-1 ${field}`} />
            <p className="mt-1 text-xs text-text-soft">For your own reference. Students do not see it.</p>
          </div>
        </div>
      </section>

      <section aria-label="What the code takes off" className="rounded-[28px] bg-white p-6">
        <h2 className="text-lg font-bold text-text">Discount</h2>
        {used && <p className="mt-1 text-sm text-amber-800">This code has been used, so what it takes off cannot change. Switch it off and create a new one instead.</p>}
        <fieldset disabled={used} className="mt-3">
          <legend className="sr-only">Type of discount</legend>
          <div className="flex gap-6 text-sm text-text">
            <label className="flex items-center gap-2"><input type="radio" name="dc-type" checked={type === 'percent'} onChange={() => touch(setType)('percent')} /> Percentage</label>
            <label className="flex items-center gap-2"><input type="radio" name="dc-type" checked={type === 'fixed'} onChange={() => touch(setType)('fixed')} /> Fixed amount</label>
          </div>
          {type === 'percent' ? (
            <div className="mt-4 max-w-xs">
              <label htmlFor="dc-percent" className="block text-sm font-semibold text-text">Percentage off</label>
              <input id="dc-percent" type="number" min={0.01} max={100} step="0.01" value={percent} onChange={(event) => touch(setPercent)(event.target.value)} className={`mt-1 ${field}`} />
            </div>
          ) : (
            <div className="mt-4 grid max-w-md gap-4 sm:grid-cols-2">
              <div>
                <label htmlFor="dc-amount" className="block text-sm font-semibold text-text">Amount off</label>
                <input id="dc-amount" type="text" inputMode="decimal" value={amount} onChange={(event) => touch(setAmount)(event.target.value)} className={`mt-1 ${field}`} />
              </div>
              <div>
                <label htmlFor="dc-currency" className="block text-sm font-semibold text-text">Currency</label>
                <input id="dc-currency" type="text" maxLength={3} value={currency} onChange={(event) => touch(setCurrency)(event.target.value.toUpperCase())} className={`mt-1 ${field}`} />
              </div>
            </div>
          )}
        </fieldset>
        <p className="mt-3 text-xs text-text-soft">A discount larger than the course price makes the course free for that student. It works only on a student's first enrolment in a course, and only when paying in full.</p>
      </section>

      <section aria-label="Where and when" className="rounded-[28px] bg-white p-6">
        <h2 className="text-lg font-bold text-text">Limits</h2>
        <div className="mt-3 grid gap-5 sm:grid-cols-2">
          <div>
            <label htmlFor="dc-starts" className="block text-sm font-semibold text-text">Starts</label>
            <input id="dc-starts" type="datetime-local" value={startsAt} onChange={(event) => touch(setStartsAt)(event.target.value)} className={`mt-1 ${field}`} />
          </div>
          <div>
            <label htmlFor="dc-expires" className="block text-sm font-semibold text-text">Expires</label>
            <input id="dc-expires" type="datetime-local" value={expiresAt} onChange={(event) => touch(setExpiresAt)(event.target.value)} className={`mt-1 ${field}`} />
          </div>
          <div>
            <label htmlFor="dc-max" className="block text-sm font-semibold text-text">Total uses</label>
            <input id="dc-max" type="number" min={1} step={1} placeholder="Unlimited" value={maxUses} onChange={(event) => touch(setMaxUses)(event.target.value)} className={`mt-1 ${field}`} />
            <p className="mt-1 text-xs text-text-soft">Each student can use a code once, whatever this says.</p>
          </div>
          <div className="flex items-end">
            <label className="flex items-center gap-2 pb-3 text-sm text-text">
              <input type="checkbox" checked={active} onChange={(event) => touch(setActive)(event.target.checked)} /> Active
            </label>
          </div>
        </div>

        <fieldset className="mt-5">
          <legend className="text-sm font-semibold text-text">Courses</legend>
          <div className="mt-2 flex gap-6 text-sm text-text">
            <label className="flex items-center gap-2"><input type="radio" name="dc-scope" checked={allCourses} onChange={() => touch(setAllCourses)(true)} /> All eligible courses</label>
            <label className="flex items-center gap-2"><input type="radio" name="dc-scope" checked={!allCourses} onChange={() => touch(setAllCourses)(false)} /> Only these courses</label>
          </div>
          {!allCourses && (
            <ul className="mt-3 max-h-60 space-y-1 overflow-y-auto rounded-2xl border border-slate-200 p-3 text-sm">
              {courses.state.status === 'ready' &&
                courses.state.courses
                  .filter((course) => !course.is_free)
                  .map((course) => (
                    <li key={course.id}>
                      <label className="flex items-center gap-2 text-text">
                        <input type="checkbox" checked={courseIds.includes(course.id)} onChange={() => toggleCourse(course.id)} /> {course.title}
                        <span className="text-text-soft">({course.currency})</span>
                      </label>
                    </li>
                  ))}
            </ul>
          )}
        </fieldset>
      </section>

      {errors.length > 0 && (
        <div role="alert" className="rounded-[20px] border border-red-200 bg-red-50 px-5 py-3 text-sm text-red-800">
          {errors.map((message) => <p key={message}>{message}</p>)}
        </div>
      )}
      {saved && <p role="status" className="rounded-[20px] border border-green-200 bg-green-50 px-5 py-3 text-sm text-green-800">Code saved.</p>}

      <div className="flex flex-wrap gap-3">
        <button type="submit" disabled={busy} className={adminButton('primary')}>{busy ? 'Saving…' : code ? 'Save changes' : 'Create code'}</button>
        <Link to="/admin/discount-codes" className={adminButton('outline')}>Back to codes</Link>
      </div>
    </form>
  )
}

const Usage = ({ code }: { code: DiscountCode }) => {
  const { state } = useAdminQuery((signal) => listDiscountRedemptions(code.id, { per_page: 50 }, signal), `${code.id}-${code.redeemed_count}`, "We couldn't load the uses.")

  return (
    <section aria-label="Usage" className="rounded-[28px] bg-white p-6">
      <h2 className="text-lg font-bold text-text">Usage</h2>
      <p className="mt-1 text-sm text-text-soft">
        {code.redeemed_count} redeemed{code.max_uses !== null ? ` of ${code.max_uses}` : ''}
        {code.reserved_count > 0 ? `, ${code.reserved_count} held by a payment in progress` : ''}.
      </p>

      {code.totals && code.totals.length > 0 && (
        <table className="mt-3 w-full text-left text-sm">
          <thead>
            <tr className="border-b border-slate-100 text-text-soft">
              <th scope="col" className="py-2 pr-4 font-normal">Currency</th>
              <th scope="col" className="py-2 pr-4 font-normal">Uses</th>
              <th scope="col" className="py-2 pr-4 font-normal">Original prices</th>
              <th scope="col" className="py-2 pr-4 font-normal">Discount given</th>
              <th scope="col" className="py-2 font-normal">Charged</th>
            </tr>
          </thead>
          <tbody>
            {code.totals.map((row) => (
              <tr key={row.currency} className="border-b border-slate-100 last:border-0">
                <td className="py-2 pr-4">{row.currency}</td>
                <td className="py-2 pr-4">{row.uses}</td>
                <td className="py-2 pr-4 font-admin-mono">{formatMinor(row.original_minor, row.currency)}</td>
                <td className="py-2 pr-4 font-admin-mono">{formatMinor(row.discount_minor, row.currency)}</td>
                <td className="py-2 font-admin-mono">{formatMinor(row.final_minor, row.currency)}</td>
              </tr>
            ))}
          </tbody>
        </table>
      )}

      {state.status === 'ready' && state.data.data.length > 0 && (
        <div className="mt-5 overflow-x-auto">
          <table className="w-full min-w-[640px] text-left text-sm">
            <thead>
              <tr className="border-b border-slate-100 text-text-soft">
                <th scope="col" className="py-2 pr-4 font-normal">Student</th>
                <th scope="col" className="py-2 pr-4 font-normal">Course</th>
                <th scope="col" className="py-2 pr-4 font-normal">Discount</th>
                <th scope="col" className="py-2 pr-4 font-normal">Charged</th>
                <th scope="col" className="py-2 font-normal">Status</th>
              </tr>
            </thead>
            <tbody>
              {state.data.data.map((row) => (
                <tr key={row.id} className="border-b border-slate-100 last:border-0">
                  <td className="py-2 pr-4">{row.student?.name ?? 'Unknown'}</td>
                  <td className="max-w-[220px] truncate py-2 pr-4">{row.course?.title ?? 'Unknown'}</td>
                  <td className="py-2 pr-4 font-admin-mono">{formatMinor(row.discount_minor, row.currency)}</td>
                  <td className="py-2 pr-4 font-admin-mono">{formatMinor(row.final_total_minor, row.currency)}</td>
                  <td className="py-2 capitalize">{row.status}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </section>
  )
}

const Existing = ({ id }: { id: string }) => {
  const { state, retry } = useAdminQuery((signal) => getDiscountCode(id, signal), id, "We couldn't load this code. Check your connection and try again.")
  const [override, setOverride] = useState<DiscountCode | null>(null)

  if (state.status === 'loading') return <div aria-busy="true" className="font-admin"><span className="sr-only">Loading code</span><div aria-hidden="true" className="h-60 animate-pulse rounded-[28px] bg-white" /></div>
  if (state.status === 'notFound') return <div className="font-admin"><Breadcrumb current="Not found" /><h1 className="text-[32px] font-bold">Code not found</h1></div>
  if (state.status === 'error') return <div className="font-admin"><Breadcrumb current="Code" /><AdminErrorNotice message={state.message} onRetry={retry} /></div>

  const code = override ?? state.data
  return (
    <div className="font-admin">
      <Breadcrumb current={code.code} />
      <h1 className="mb-6 font-admin-mono text-[32px] font-bold text-text">{code.code}</h1>
      <div className="space-y-6">
        <Usage code={code} />
        <Form key={code.id + code.redeemed_count} code={code} onSaved={setOverride} />
      </div>
    </div>
  )
}

export const DiscountCodeEditor = () => {
  const { id } = useParams()
  const navigate = useNavigate()

  if (id && id !== 'new') return <Existing id={id} />

  return (
    <div className="font-admin">
      <Breadcrumb current="New code" />
      <h1 className="mb-6 text-[32px] font-bold text-text">New discount code</h1>
      <Form code={null} onSaved={(created) => navigate(`/admin/discount-codes/${created.id}`)} />
    </div>
  )
}
