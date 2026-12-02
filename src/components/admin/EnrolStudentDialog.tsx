import { FormEvent, useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import { AdminDialog } from '@/components/admin/AdminDialog'
import { adminButton } from '@/components/admin/adminButtonStyles'
import { REASON_MAX, REASON_MIN } from '@/components/admin/ReasonDialog'
import { useAdminCourses } from '@/hooks/useAdminCourses'
import { MIN_SEARCH_LENGTH, useUserSearch, type UserSearchResult } from '@/hooks/useUserSearch'
import { apiErrorDetails, apiErrorMessages } from '@/lib/apiError'
import { formatCurrency } from '@/utils/format'
import { createEnrollment } from '@/services/adminApi'

interface EnrolStudentDialogProps {
  onClose: () => void
  /** Receives the new enrolment's id. */
  onEnrolled: (id: string) => void
  /** When the student is already known (from their account page). */
  student?: { id: number; name: string; email: string }
}

const inputStyles = 'h-11 w-full rounded-full border border-slate-300 bg-white px-4 text-sm text-text focus:outline-none focus:ring-2 focus:ring-primary'

const today = () => {
  const now = new Date()
  return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`
}

/**
 * Enrol a student by hand. Only the student, the course, an optional pay-by date and the reason are
 * sent: the price, what was paid and the balance are worked out by the server from the course and
 * the student's confirmed payments.
 */
export const EnrolStudentDialog = ({ onClose, onEnrolled, student: given }: EnrolStudentDialogProps) => {
  const [term, setTerm] = useState('')
  const [chosen, setChosen] = useState<UserSearchResult | { id: number; name: string; email: string } | null>(given ?? null)
  const [courseId, setCourseId] = useState('')
  const [deadline, setDeadline] = useState('')
  const [reason, setReason] = useState('')
  const [busy, setBusy] = useState(false)
  const [errors, setErrors] = useState<string[]>([])
  const [existing, setExisting] = useState<string | null>(null)

  const search = useUserSearch(chosen ? '' : term)
  const { state: courses } = useAdminCourses()

  const students = useMemo(() => (search.status === 'ready' ? search.users.filter((user) => user.role === 'student') : []), [search])
  const published = useMemo(() => (courses.status === 'ready' ? courses.courses.filter((course) => course.status === 'published') : []), [courses])
  const trimmed = reason.trim()
  const valid = chosen !== null && courseId !== '' && trimmed.length >= REASON_MIN && trimmed.length <= REASON_MAX

  const submit = async (event: FormEvent) => {
    event.preventDefault()
    if (!valid || busy || !chosen) return

    setBusy(true)
    setErrors([])
    setExisting(null)
    try {
      const enrollment = await createEnrollment({
        student_id: chosen.id,
        course_id: courseId,
        ...(deadline ? { payment_deadline: deadline } : {}),
        reason: trimmed,
      })
      onEnrolled(enrollment.id)
    } catch (error) {
      const { code, body } = apiErrorDetails(error)
      setErrors(apiErrorMessages(error, 'The student was not enrolled.'))
      if ((code === 'ALREADY_ENROLLED' || code === 'ENROLLMENT_WITHDRAWN') && typeof body.enrollment_id === 'string') setExisting(body.enrollment_id)
      setBusy(false)
    }
  }

  return (
    <AdminDialog title="Enrol a student" description="The price comes from the course. Anything the student has already paid for it is counted." onClose={onClose} wide>
      <form onSubmit={submit} noValidate className="space-y-4">
        <div>
          <label htmlFor="enrol-student" className="block text-sm font-semibold text-text">
            Student
          </label>
          {chosen ? (
            <div className="mt-1 flex items-center justify-between gap-3 rounded-2xl bg-slate-50 px-4 py-2.5">
              <p className="min-w-0 truncate text-sm">
                <span className="font-semibold text-text">{chosen.name}</span> <span className="text-text-soft">{chosen.email}</span>
              </p>
              {!given && (
                <button type="button" onClick={() => setChosen(null)} className="shrink-0 rounded text-sm font-semibold text-primary hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
                  Change
                </button>
              )}
            </div>
          ) : (
            <>
              <input
                id="enrol-student"
                type="text"
                role="combobox"
                aria-expanded={students.length > 0}
                aria-controls="enrol-student-results"
                autoComplete="off"
                placeholder="Search by name or email"
                value={term}
                onChange={(event) => setTerm(event.target.value)}
                className={`mt-1 ${inputStyles}`}
              />
              <div id="enrol-student-results" role="listbox" aria-label="Matching students" className="mt-1">
                {term.trim().length >= MIN_SEARCH_LENGTH && search.status === 'loading' && <p className="px-2 py-1 text-xs text-text-soft">Searching…</p>}
                {search.status === 'error' && <p className="px-2 py-1 text-xs text-red-700">{search.message}</p>}
                {search.status === 'ready' && students.length === 0 && <p className="px-2 py-1 text-xs text-text-soft">No student matches.</p>}
                {students.slice(0, 8).map((user) => (
                  <button
                    key={user.id}
                    type="button"
                    role="option"
                    aria-selected={false}
                    onClick={() => setChosen(user)}
                    className="block w-full rounded-xl px-3 py-2 text-left text-sm hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                  >
                    <span className="font-semibold text-text">{user.name}</span> <span className="text-text-soft">{user.email}</span>
                  </button>
                ))}
              </div>
            </>
          )}
        </div>

        <div>
          <label htmlFor="enrol-course" className="block text-sm font-semibold text-text">
            Course
          </label>
          <select id="enrol-course" value={courseId} onChange={(event) => setCourseId(event.target.value)} className={`mt-1 ${inputStyles}`}>
            <option value="">{courses.status === 'loading' ? 'Loading courses…' : 'Choose a published course'}</option>
            {published.map((course) => (
              <option key={course.id} value={course.id}>
                {course.title} ({formatCurrency(Number(course.price), course.currency)})
              </option>
            ))}
          </select>
          {courses.status === 'error' && <p className="mt-1 text-xs text-red-700">{courses.message}</p>}
        </div>

        <div>
          <label htmlFor="enrol-deadline" className="block text-sm font-semibold text-text">
            Pay by <span className="font-normal text-text-soft">(optional)</span>
          </label>
          <p className="text-xs text-text-soft">Left empty, the course start date is used if it is still ahead.</p>
          <input id="enrol-deadline" type="date" min={today()} value={deadline} onChange={(event) => setDeadline(event.target.value)} className={`mt-1 ${inputStyles}`} />
        </div>

        <div>
          <label htmlFor="enrol-reason" className="block text-sm font-semibold text-text">
            Reason
          </label>
          <p className="text-xs text-text-soft">
            Recorded in the audit log with your name. {REASON_MIN} to {REASON_MAX} characters.
          </p>
          <textarea
            id="enrol-reason"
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
            {existing && (
              <p className="mt-1">
                <Link to={`/admin/enrollments/${existing}`} onClick={onClose} className="font-semibold underline">
                  Open that enrolment
                </Link>
              </p>
            )}
          </div>
        )}

        <div className="flex flex-wrap justify-end gap-3 pt-2">
          <button type="button" data-dismiss onClick={onClose} className={adminButton('outline')}>
            Cancel
          </button>
          <button type="submit" disabled={!valid || busy} className={adminButton('primary')}>
            {busy ? 'Enrolling…' : 'Enrol student'}
          </button>
        </div>
      </form>
    </AdminDialog>
  )
}
