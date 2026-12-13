import { FormEvent, useState } from 'react'
import { AdminDialog } from '@/components/admin/AdminDialog'
import { adminButton } from '@/components/admin/adminButtonStyles'
import { DebouncedSearch } from '@/components/admin/DebouncedSearch'
import { useAdminQuery } from '@/hooks/useAdminQuery'
import { apiErrorMessages } from '@/lib/apiError'
import { applyRestriction, listUsers, releaseRestriction } from '@/services/adminApi'
import type { AdminRestriction } from '@/types/adminApi'

/** What a restriction is aimed at: one enrolment, or every course a student is on. */
export type RestrictionTarget = { kind: 'student'; id: number; name: string } | { kind: 'enrollment'; id: string; label: string }

const inputStyles = 'w-full rounded-2xl border border-slate-300 bg-white px-4 py-3 text-sm text-text focus:outline-none focus:ring-2 focus:ring-primary'

const Errors = ({ errors }: { errors: string[] }) =>
  errors.length === 0 ? null : (
    <div role="alert" className="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
      {errors.map((message) => (
        <p key={message}>{message}</p>
      ))}
    </div>
  )

const ReasonField = ({ id, value, onChange, help }: { id: string; value: string; onChange: (next: string) => void; help: string }) => (
  <div>
    <label htmlFor={id} className="block text-sm font-semibold text-text">
      Reason <span className="font-normal text-text-soft">(required, kept in the audit log)</span>
    </label>
    <textarea id={id} rows={3} maxLength={500} value={value} onChange={(event) => onChange(event.target.value)} className={`mt-1 ${inputStyles}`} />
    <p className="mt-1 text-xs text-text-soft">{help}</p>
  </div>
)

const reasonIsValid = (reason: string) => reason.trim().length >= 3

/**
 * Restrict a student's learning access. The student can still sign in, see their payments, read
 * notices and pay; only the learning functions are paused (docs/RESTRICTION_POLICY.md).
 */
export const RestrictDialog = ({ target: initial, onClose, onDone }: { target?: RestrictionTarget; onClose: () => void; onDone: (count: number) => void }) => {
  const [target, setTarget] = useState<RestrictionTarget | null>(initial ?? null)
  const [search, setSearch] = useState('')
  const [category, setCategory] = useState<'manual' | 'policy'>('manual')
  const [reason, setReason] = useState('')
  const [busy, setBusy] = useState(false)
  const [errors, setErrors] = useState<string[]>([])

  const lookingUp = target === null && search.trim().length >= 2
  const { state: found } = useAdminQuery(
    (signal) => (lookingUp ? listUsers({ role: 'student', search: search.trim(), per_page: 8 }, signal) : Promise.resolve(null)),
    `restriction-student:${lookingUp ? search.trim() : ''}`,
    "We couldn't search the students."
  )
  const matches = found.status === 'ready' && found.data ? found.data.data : []
  const valid = target !== null && reasonIsValid(reason)

  const submit = async (event: FormEvent) => {
    event.preventDefault()
    if (!valid || busy || !target) return

    setBusy(true)
    setErrors([])
    try {
      const body = { reason: reason.trim(), category }
      const created = await applyRestriction(target.kind === 'enrollment' ? { ...body, enrollment_id: target.id } : { ...body, student_id: target.id })
      onDone(created.length)
    } catch (error) {
      setErrors(apiErrorMessages(error, 'The restriction was not applied.'))
      setBusy(false)
    }
  }

  return (
    <AdminDialog
      title="Restrict access"
      description="Pauses the learning functions only: course content, sessions, resources, submissions and quiz attempts. The student can still sign in, see their payments, read notices and pay. Nothing is deleted."
      onClose={onClose}
      wide
    >
      <form onSubmit={submit} noValidate className="space-y-4">
        <div>
          <p className="text-sm font-semibold text-text">Applies to</p>
          {target ? (
            <p className="mt-1 flex flex-wrap items-center gap-3 text-sm text-text">
              <span>{target.kind === 'student' ? `${target.name}: every course they are on` : target.label}</span>
              {!initial && (
                <button type="button" onClick={() => setTarget(null)} className="font-semibold text-primary underline">
                  Change
                </button>
              )}
            </p>
          ) : (
            <div className="mt-1 space-y-2">
              <DebouncedSearch label="Find a student" placeholder="Name or email" value={search} onChange={setSearch} />
              {lookingUp && found.status === 'ready' && matches.length === 0 && <p className="text-sm text-text-soft">No student matches that search.</p>}
              {matches.length > 0 && (
                <ul aria-label="Matching students" className="divide-y divide-slate-100 rounded-2xl border border-slate-200">
                  {matches.map((candidate) => (
                    <li key={candidate.id}>
                      <button type="button" onClick={() => setTarget({ kind: 'student', id: candidate.id, name: candidate.full_name || candidate.name })} className="flex w-full flex-col px-4 py-2 text-left hover:bg-slate-50">
                        <span className="text-sm font-semibold text-text">{candidate.full_name || candidate.name}</span>
                        <span className="text-xs text-text-soft">{candidate.email}</span>
                      </button>
                    </li>
                  ))}
                </ul>
              )}
            </div>
          )}
        </div>

        <div>
          <label htmlFor="restriction-category" className="block text-sm font-semibold text-text">
            Kind
          </label>
          <select id="restriction-category" value={category} onChange={(event) => setCategory(event.target.value as 'manual' | 'policy')} className={`mt-1 h-11 rounded-full border border-slate-300 bg-white px-4 text-sm text-text focus:outline-none focus:ring-2 focus:ring-primary`}>
            <option value="manual">Placed by an administrator</option>
            <option value="policy">Conduct or policy</option>
          </select>
        </div>

        <ReasonField id="restriction-reason" value={reason} onChange={setReason} help="The student is not shown this text. It is kept on the record and in the audit log." />
        <Errors errors={errors} />

        <div className="flex flex-wrap justify-end gap-3">
          <button type="button" data-dismiss onClick={onClose} className={adminButton('outline')}>
            Cancel
          </button>
          <button type="submit" disabled={!valid || busy} className={adminButton('primary')}>
            {busy ? 'Restricting…' : 'Restrict access'}
          </button>
        </div>
      </form>
    </AdminDialog>
  )
}

/** Lift a restriction. The record is kept as history; the reason is required. */
export const LiftDialog = ({ restriction, onClose, onDone }: { restriction: AdminRestriction; onClose: () => void; onDone: () => void }) => {
  const [reason, setReason] = useState('')
  const [busy, setBusy] = useState(false)
  const [errors, setErrors] = useState<string[]>([])
  const valid = reasonIsValid(reason)
  const who = restriction.student?.name ?? 'this student'
  const where = restriction.course?.title ? ` on ${restriction.course.title}` : ''

  const submit = async (event: FormEvent) => {
    event.preventDefault()
    if (!valid || busy) return

    setBusy(true)
    setErrors([])
    try {
      await releaseRestriction(restriction.id, reason.trim())
      onDone()
    } catch (error) {
      setErrors(apiErrorMessages(error, 'The restriction was not lifted.'))
      setBusy(false)
    }
  }

  return (
    <AdminDialog title={`Lift the restriction for ${who}?`} description={`Learning access${where} comes back at once. The record stays in the list as history, with who lifted it and why.`} onClose={onClose}>
      <form onSubmit={submit} noValidate className="space-y-4">
        <ReasonField id="lift-reason" value={reason} onChange={setReason} help="For example: payment plan agreed, or placed in error." />
        <Errors errors={errors} />
        <div className="flex flex-wrap justify-end gap-3">
          <button type="button" data-dismiss onClick={onClose} className={adminButton('outline')}>
            Cancel
          </button>
          <button type="submit" disabled={!valid || busy} className={adminButton('primary')}>
            {busy ? 'Lifting…' : 'Lift restriction'}
          </button>
        </div>
      </form>
    </AdminDialog>
  )
}
