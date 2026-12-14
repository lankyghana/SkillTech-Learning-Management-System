import { FormEvent, useState } from 'react'
import { AdminDialog } from '@/components/admin/AdminDialog'
import { adminButton } from '@/components/admin/adminButtonStyles'
import { useAdminCourses } from '@/hooks/useAdminCourses'
import { MIN_SEARCH_LENGTH, useUserSearch, type UserSearchResult } from '@/hooks/useUserSearch'
import { apiErrorMessages } from '@/lib/apiError'
import { issueCertificate, type IssuedCertificate } from '@/services/certificates'

interface IssueCertificateDialogProps {
  onClose: () => void
  onIssued: (certificate: IssuedCertificate) => void
}

const inputStyles = 'h-11 w-full rounded-full border border-slate-300 bg-white px-4 text-sm text-text focus:outline-none focus:ring-2 focus:ring-primary'

/**
 * Issue a certificate to a student for a course. The server only issues one to a student with a paid
 * enrolment, and says so when they have none; asking again for one already issued changes nothing.
 */
export const IssueCertificateDialog = ({ onClose, onIssued }: IssueCertificateDialogProps) => {
  const [term, setTerm] = useState('')
  const [chosen, setChosen] = useState<UserSearchResult | null>(null)
  const [courseId, setCourseId] = useState('')
  const [busy, setBusy] = useState(false)
  const [errors, setErrors] = useState<string[]>([])

  const search = useUserSearch(chosen ? '' : term, { limit: 8, role: 'student' })
  const { state: courses } = useAdminCourses()
  const students = search.status === 'ready' ? search.users : []
  const valid = chosen !== null && courseId !== ''

  const submit = async (event: FormEvent) => {
    event.preventDefault()
    if (!valid || busy || !chosen) return

    setBusy(true)
    setErrors([])
    try {
      onIssued(await issueCertificate(chosen.id, courseId))
    } catch (error) {
      setErrors(apiErrorMessages(error, 'The certificate was not issued.'))
      setBusy(false)
    }
  }

  return (
    <AdminDialog title="Issue a certificate" description="Only a student with a paid enrolment in the course can be given one. It is recorded in the audit log." onClose={onClose} wide>
      <form onSubmit={submit} noValidate className="space-y-4">
        <div>
          <label htmlFor="certificate-student" className="block text-sm font-semibold text-text">
            Student
          </label>
          {chosen ? (
            <div className="mt-1 flex items-center justify-between gap-3 rounded-2xl bg-slate-50 px-4 py-2.5">
              <p className="min-w-0 truncate text-sm">
                <span className="font-semibold text-text">{chosen.name}</span> <span className="text-text-soft">{chosen.email}</span>
              </p>
              <button type="button" onClick={() => setChosen(null)} className="shrink-0 rounded text-sm font-semibold text-primary hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
                Change
              </button>
            </div>
          ) : (
            <>
              <input
                id="certificate-student"
                type="text"
                role="combobox"
                aria-expanded={students.length > 0}
                aria-controls="certificate-student-results"
                autoComplete="off"
                placeholder="Search by name or email"
                value={term}
                onChange={(event) => setTerm(event.target.value)}
                className={`mt-1 ${inputStyles}`}
              />
              <div id="certificate-student-results" role="listbox" aria-label="Matching students" className="mt-1">
                {term.trim().length >= MIN_SEARCH_LENGTH && search.status === 'loading' && <p className="px-2 py-1 text-xs text-text-soft">Searching…</p>}
                {search.status === 'error' && <p className="px-2 py-1 text-xs text-red-700">{search.message}</p>}
                {search.status === 'ready' && students.length === 0 && <p className="px-2 py-1 text-xs text-text-soft">No student matches.</p>}
                {students.map((user) => (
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
          <label htmlFor="certificate-course" className="block text-sm font-semibold text-text">
            Course
          </label>
          <select id="certificate-course" value={courseId} onChange={(event) => setCourseId(event.target.value)} className={`mt-1 ${inputStyles}`}>
            <option value="">{courses.status === 'loading' ? 'Loading courses…' : 'Choose a course'}</option>
            {courses.status === 'ready' &&
              courses.courses.map((course) => (
                <option key={course.id} value={course.id}>
                  {course.title}
                </option>
              ))}
          </select>
          {courses.status === 'error' && <p className="mt-1 text-xs text-red-700">{courses.message}</p>}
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
            {busy ? 'Issuing…' : 'Issue certificate'}
          </button>
        </div>
      </form>
    </AdminDialog>
  )
}
