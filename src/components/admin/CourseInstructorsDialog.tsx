import { FormEvent, useCallback, useEffect, useState } from 'react'
import { AdminDialog } from '@/components/admin/AdminDialog'
import { adminButton } from '@/components/admin/adminButtonStyles'
import { Avatar } from '@/components/admin/Avatar'
import { REASON_MAX, REASON_MIN } from '@/components/admin/ReasonDialog'
import { StatusChip, type ChipTone } from '@/components/admin/StatusChip'
import { apiErrorMessage, apiErrorMessages } from '@/lib/apiError'
import { formatTeachingPeriod, localToday } from '@/lib/teachingPeriod'
import {
  assignInstructor,
  endAssignment,
  listAssignableInstructors,
  listCourseAssignments,
  updateAssignment,
  type AssignablePerson,
  type AssignmentRole,
  type AssignmentStatus,
  type InstructorAssignment,
} from '@/services/instructorAssignments'

interface CourseInstructorsDialogProps {
  course: { id: string; title: string }
  onClose: () => void
  /** Called after any assignment changes, so the course list can refresh. */
  onChanged: () => void
}

const inputStyles = 'h-11 w-full rounded-full border border-slate-300 bg-white px-4 text-sm text-text focus:outline-none focus:ring-2 focus:ring-primary'
const linkButton = 'rounded text-sm font-semibold hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary disabled:opacity-60'

const STATUS: Record<AssignmentStatus, { label: string; tone: ChipTone }> = {
  current: { label: 'Teaching now', tone: 'green' },
  upcoming: { label: 'Starts later', tone: 'blue' },
  ended: { label: 'Ended', tone: 'grey' },
  cancelled: { label: 'Cancelled', tone: 'grey' },
}

const ROLE_LABEL: Record<AssignmentRole, string> = { lead: 'Lead instructor', assistant: 'Assistant' }

const isOpen = (assignment: InstructorAssignment) => assignment.status === 'current' || assignment.status === 'upcoming'

/** The reason field, optional here: when given it is recorded in the audit log with the change. */
const ReasonField = ({ id, value, onChange }: { id: string; value: string; onChange: (value: string) => void }) => (
  <div>
    <label htmlFor={id} className="block text-sm font-semibold text-text">
      Reason <span className="font-normal text-text-soft">(optional, recorded in the audit log)</span>
    </label>
    <textarea
      id={id}
      rows={2}
      maxLength={REASON_MAX}
      value={value}
      onChange={(event) => onChange(event.target.value)}
      className="mt-1 w-full rounded-2xl border border-slate-300 px-4 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-primary"
    />
  </div>
)

const reasonProblem = (reason: string) =>
  reason.trim() !== '' && reason.trim().length < REASON_MIN ? `A reason needs at least ${REASON_MIN} characters.` : null

type RowMode = 'view' | 'end-date' | 'end-now'

/** One assignment: who, role, period and status, with the changes allowed while it is open. */
const AssignmentRow = ({ assignment, onSaved }: { assignment: InstructorAssignment; onSaved: () => void }) => {
  const [mode, setMode] = useState<RowMode>('view')
  const [endsOn, setEndsOn] = useState(assignment.ends_on ?? '')
  const [reason, setReason] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const name = assignment.instructor?.name ?? 'Former instructor'
  const status = STATUS[assignment.status]

  const reset = () => {
    setMode('view')
    setEndsOn(assignment.ends_on ?? '')
    setReason('')
    setError('')
  }

  const run = async (action: () => Promise<unknown>, fallback: string) => {
    const problem = reasonProblem(reason)
    if (problem) return setError(problem)
    setBusy(true)
    setError('')
    try {
      await action()
      onSaved()
    } catch (failure) {
      setError(apiErrorMessage(failure, fallback))
      setBusy(false)
    }
  }

  const trimmed = reason.trim() || undefined
  const saveEndDate = (event: FormEvent) => {
    event.preventDefault()
    run(() => updateAssignment(assignment.id, { ends_on: endsOn || null, reason: trimmed }), 'The end date was not changed.')
  }
  const endNow = (event: FormEvent) => {
    event.preventDefault()
    run(() => endAssignment(assignment.id, trimmed), 'The assignment was not ended.')
  }

  return (
    <li className="py-4">
      <div className="flex flex-wrap items-center gap-3">
        <Avatar name={name} src={assignment.instructor?.avatar_url} size="sm" />
        <div className="min-w-0 flex-1">
          <p className="truncate text-[15px] font-semibold text-text">{name}</p>
          <p className="text-xs text-text-soft">
            {ROLE_LABEL[assignment.role]} · {formatTeachingPeriod(assignment.starts_on, assignment.ends_on)}
          </p>
        </div>
        <StatusChip tone={status.tone}>{status.label}</StatusChip>
      </div>

      {isOpen(assignment) && mode === 'view' && (
        <div className="mt-2 flex gap-4 pl-10">
          <button type="button" onClick={() => setMode('end-date')} className={`${linkButton} text-primary`} aria-label={`Change the end date for ${name}`}>
            Change end date
          </button>
          <button type="button" onClick={() => setMode('end-now')} className={`${linkButton} text-red-600`} aria-label={`End the assignment for ${name}`}>
            {assignment.status === 'upcoming' ? 'Cancel' : 'End now'}
          </button>
        </div>
      )}

      {mode !== 'view' && (
        <form onSubmit={mode === 'end-date' ? saveEndDate : endNow} noValidate className="mt-3 space-y-3 rounded-2xl bg-slate-50 p-4">
          {mode === 'end-date' ? (
            <div>
              <label htmlFor={`ends-${assignment.id}`} className="block text-sm font-semibold text-text">
                Last teaching day <span className="font-normal text-text-soft">(leave empty for no end)</span>
              </label>
              <input id={`ends-${assignment.id}`} type="date" min={assignment.starts_on} value={endsOn} onChange={(event) => setEndsOn(event.target.value)} className={`mt-1 ${inputStyles}`} />
            </div>
          ) : (
            <p className="text-sm text-text">
              {assignment.status === 'upcoming'
                ? `${name} will not get access to this course.`
                : `${name} loses access to this course straight away. The assignment is kept in the history.`}
            </p>
          )}
          <ReasonField id={`reason-${assignment.id}`} value={reason} onChange={setReason} />
          {error && (
            <p role="alert" className="text-sm text-red-700">
              {error}
            </p>
          )}
          <div className="flex flex-wrap justify-end gap-3">
            <button type="button" onClick={reset} className={adminButton('outline')}>
              Back
            </button>
            <button type="submit" disabled={busy} className={adminButton(mode === 'end-now' ? 'danger' : 'primary')}>
              {busy ? 'Saving…' : mode === 'end-now' ? (assignment.status === 'upcoming' ? 'Cancel assignment' : 'End assignment') : 'Save end date'}
            </button>
          </div>
        </form>
      )}
    </li>
  )
}

/** Assign an instructor for a period: who, their role, first day and optional last day. */
const AssignForm = ({ courseId, onSaved }: { courseId: string; onSaved: () => void }) => {
  const [people, setPeople] = useState<AssignablePerson[] | null>(null)
  const [loadError, setLoadError] = useState('')
  const [instructorId, setInstructorId] = useState('')
  const [role, setRole] = useState<AssignmentRole>('lead')
  const [startsOn, setStartsOn] = useState(localToday())
  const [endsOn, setEndsOn] = useState('')
  const [reason, setReason] = useState('')
  const [busy, setBusy] = useState(false)
  const [errors, setErrors] = useState<string[]>([])

  useEffect(() => {
    const controller = new AbortController()
    listAssignableInstructors(controller.signal)
      .then(setPeople)
      .catch((failure) => {
        if (!controller.signal.aborted) setLoadError(apiErrorMessage(failure, "We couldn't load the instructors."))
      })
    return () => controller.abort()
  }, [])

  const periodProblem = endsOn && startsOn && endsOn < startsOn ? 'The last day must be on or after the first day.' : null
  const valid = instructorId !== '' && startsOn !== '' && !periodProblem

  const submit = async (event: FormEvent) => {
    event.preventDefault()
    const problem = periodProblem ?? reasonProblem(reason)
    if (!valid || busy || problem) {
      if (problem) setErrors([problem])
      return
    }
    setBusy(true)
    setErrors([])
    try {
      await assignInstructor(courseId, {
        instructor_id: Number(instructorId),
        role,
        starts_on: startsOn,
        ...(endsOn ? { ends_on: endsOn } : {}),
        ...(reason.trim() ? { reason: reason.trim() } : {}),
      })
      setInstructorId('')
      setEndsOn('')
      setReason('')
      setBusy(false)
      onSaved()
    } catch (failure) {
      setErrors(apiErrorMessages(failure, 'The instructor was not assigned.'))
      setBusy(false)
    }
  }

  return (
    <form onSubmit={submit} noValidate aria-labelledby="assign-heading" className="space-y-4 border-t border-slate-100 pt-5">
      <h3 id="assign-heading" className="text-lg font-bold text-text">
        Assign an instructor
      </h3>
      <div className="grid gap-4 sm:grid-cols-2">
        <div className="sm:col-span-2">
          <label htmlFor="assign-instructor" className="block text-sm font-semibold text-text">
            Instructor
          </label>
          <select id="assign-instructor" value={instructorId} onChange={(event) => setInstructorId(event.target.value)} className={`mt-1 ${inputStyles}`}>
            <option value="">{people === null && !loadError ? 'Loading instructors…' : 'Choose an instructor'}</option>
            {(people ?? []).map((person) => (
              <option key={person.id} value={person.id}>
                {person.name} ({person.email})
              </option>
            ))}
          </select>
          {loadError && <p className="mt-1 text-xs text-red-700">{loadError}</p>}
          {people?.length === 0 && <p className="mt-1 text-xs text-text-soft">There are no instructor accounts to assign yet.</p>}
        </div>
        <div>
          <label htmlFor="assign-role" className="block text-sm font-semibold text-text">
            Role
          </label>
          <select id="assign-role" value={role} onChange={(event) => setRole(event.target.value as AssignmentRole)} className={`mt-1 ${inputStyles}`}>
            <option value="lead">{ROLE_LABEL.lead}</option>
            <option value="assistant">{ROLE_LABEL.assistant}</option>
          </select>
        </div>
        <div>
          <label htmlFor="assign-start" className="block text-sm font-semibold text-text">
            First teaching day
          </label>
          <input id="assign-start" type="date" value={startsOn} onChange={(event) => setStartsOn(event.target.value)} className={`mt-1 ${inputStyles}`} />
        </div>
        <div className="sm:col-start-2">
          <label htmlFor="assign-end" className="block text-sm font-semibold text-text">
            Last teaching day <span className="font-normal text-text-soft">(optional)</span>
          </label>
          <input id="assign-end" type="date" min={startsOn || undefined} value={endsOn} onChange={(event) => setEndsOn(event.target.value)} className={`mt-1 ${inputStyles}`} />
        </div>
      </div>
      <ReasonField id="assign-reason" value={reason} onChange={setReason} />
      {errors.length > 0 && (
        <div role="alert" className="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
          {errors.map((message) => (
            <p key={message}>{message}</p>
          ))}
        </div>
      )}
      <div className="flex justify-end">
        <button type="submit" disabled={!valid || busy} className={adminButton('primary')}>
          {busy ? 'Assigning…' : 'Assign instructor'}
        </button>
      </div>
    </form>
  )
}

type ListState = { status: 'loading' } | { status: 'error'; message: string } | { status: 'ready'; assignments: InstructorAssignment[] }

/**
 * Who teaches a course and when (#37). Instructors get access only during their assignment
 * period; ending an assignment removes access at once and keeps it in the history.
 */
export const CourseInstructorsDialog = ({ course, onClose, onChanged }: CourseInstructorsDialogProps) => {
  const [state, setState] = useState<ListState>({ status: 'loading' })
  const [version, setVersion] = useState(0)

  useEffect(() => {
    const controller = new AbortController()
    listCourseAssignments(course.id, controller.signal)
      .then((assignments) => setState({ status: 'ready', assignments }))
      .catch((failure) => {
        if (!controller.signal.aborted) setState({ status: 'error', message: apiErrorMessage(failure, "We couldn't load this course's instructors.") })
      })
    return () => controller.abort()
  }, [course.id, version])

  const saved = useCallback(() => {
    setVersion((current) => current + 1)
    onChanged()
  }, [onChanged])

  const open = state.status === 'ready' ? state.assignments.filter(isOpen) : []
  const history = state.status === 'ready' ? state.assignments.filter((assignment) => !isOpen(assignment)) : []

  return (
    <AdminDialog title="Instructors" description={`Who teaches ${course.title}, and when. Instructors can only open the course during their teaching period.`} onClose={onClose} wide>
      <div className="space-y-5">
        {state.status === 'loading' && (
          <div aria-busy="true" className="space-y-3">
            <span className="sr-only">Loading instructors</span>
            {[0, 1].map((row) => (
              <div key={row} aria-hidden="true" className="h-12 animate-pulse rounded-2xl bg-slate-100" />
            ))}
          </div>
        )}
        {state.status === 'error' && (
          <div role="alert" className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
            <span>{state.message}</span>
            <button type="button" onClick={() => setVersion((current) => current + 1)} className={`${linkButton} text-red-800`}>
              Try again
            </button>
          </div>
        )}
        {state.status === 'ready' && (
          <section aria-label="Current and upcoming">
            {open.length === 0 ? (
              <p className="rounded-2xl bg-slate-50 px-4 py-3 text-sm text-text-soft">No instructor is assigned to this course right now.</p>
            ) : (
              <ul className="divide-y divide-slate-100">
                {open.map((assignment) => (
                  <AssignmentRow key={`${assignment.id}-${assignment.ends_on}-${assignment.status}`} assignment={assignment} onSaved={saved} />
                ))}
              </ul>
            )}
          </section>
        )}

        <AssignForm courseId={course.id} onSaved={saved} />

        {history.length > 0 && (
          <details className="border-t border-slate-100 pt-4">
            <summary className="cursor-pointer text-sm font-semibold text-text">Past assignments ({history.length})</summary>
            <ul className="divide-y divide-slate-100">
              {history.map((assignment) => (
                <AssignmentRow key={assignment.id} assignment={assignment} onSaved={saved} />
              ))}
            </ul>
          </details>
        )}

        <div className="flex justify-end border-t border-slate-100 pt-4">
          <button type="button" data-dismiss onClick={onClose} className={adminButton('outline')}>
            Done
          </button>
        </div>
      </div>
    </AdminDialog>
  )
}
