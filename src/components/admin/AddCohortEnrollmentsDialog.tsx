import { FormEvent, useCallback, useState } from 'react'
import { AdminDialog } from '@/components/admin/AdminDialog'
import { adminButton } from '@/components/admin/adminButtonStyles'
import { DebouncedSearch } from '@/components/admin/DebouncedSearch'
import { REASON_MAX, REASON_MIN } from '@/components/admin/ReasonDialog'
import { enrollmentStatus } from '@/components/admin/adminStatus'
import { useAdminQuery } from '@/hooks/useAdminQuery'
import { apiErrorMessages } from '@/lib/apiError'
import { addCohortEnrollments, listEnrollments } from '@/services/adminApi'
import type { CohortDetail } from '@/types/adminApi'

/** The most the API accepts in one request, and the most one search page returns. */
const LIMIT = 100

interface AddCohortEnrollmentsDialogProps {
  cohort: CohortDetail
  onClose: () => void
  onAdded: (count: number) => void
}

/** Chooses enrolments of one of the cohort's courses that are not in any cohort yet. */
export const AddCohortEnrollmentsDialog = ({ cohort, onClose, onAdded }: AddCohortEnrollmentsDialogProps) => {
  const [courseId, setCourseId] = useState(cohort.courses.length === 1 ? cohort.courses[0].id : '')
  const [search, setSearch] = useState('')
  const [chosen, setChosen] = useState<string[]>([])
  const [reason, setReason] = useState('')
  const [busy, setBusy] = useState(false)
  const [errors, setErrors] = useState<string[]>([])

  const found = useAdminQuery(
    (signal) => (courseId ? listEnrollments({ course_id: courseId, cohort_id: 'none', search, per_page: LIMIT }, signal) : Promise.resolve(null)),
    JSON.stringify([courseId, search]),
    "We couldn't load the enrolments."
  )
  const page = found.state.status === 'ready' ? found.state.data : null
  const rows = page?.data ?? []

  const trimmed = reason.trim()
  const valid = chosen.length > 0 && chosen.length <= LIMIT && trimmed.length >= REASON_MIN && trimmed.length <= REASON_MAX
  const onSearch = useCallback((value: string) => setSearch(value), [])

  const toggle = (id: string) => setChosen((current) => (current.includes(id) ? current.filter((value) => value !== id) : [...current, id]))
  const selectShown = () => setChosen((current) => [...new Set([...current, ...rows.map((row) => row.id)])].slice(0, LIMIT))

  const submit = async (event: FormEvent) => {
    event.preventDefault()
    if (!valid || busy) return

    setBusy(true)
    setErrors([])
    try {
      const { added } = await addCohortEnrollments(cohort.id, chosen, trimmed)
      onAdded(added)
    } catch (error) {
      setErrors(apiErrorMessages(error, 'Nothing was added.'))
      setBusy(false)
    }
  }

  return (
    <AdminDialog title="Add enrolments" description="Only the cohort changes. Amounts, payments and status stay as they are." onClose={onClose} wide>
      <form onSubmit={submit} noValidate className="space-y-4">
        <div>
          <label htmlFor="member-course" className="block text-sm font-semibold text-text">
            Course
          </label>
          <select
            id="member-course"
            value={courseId}
            onChange={(event) => {
              setCourseId(event.target.value)
              setChosen([])
            }}
            className="mt-1 h-11 w-full rounded-full border border-slate-300 bg-white px-4 text-sm focus:outline-none focus:ring-2 focus:ring-primary"
          >
            <option value="">Choose one of this cohort’s courses</option>
            {cohort.courses.map((course) => (
              <option key={course.id} value={course.id}>
                {course.title}
              </option>
            ))}
          </select>
        </div>

        {courseId && (
          <fieldset>
            <legend className="text-sm font-semibold text-text">Enrolments without a cohort</legend>
            <div className="mt-2">
              <DebouncedSearch label="Search students" placeholder="Name or email" value={search} onChange={onSearch} />
            </div>
            {found.state.status === 'error' ? (
              <p role="alert" className="mt-2 text-sm text-red-700">{found.state.message}</p>
            ) : !page ? (
              <p className="mt-2 text-sm text-text-soft">Loading enrolments…</p>
            ) : rows.length === 0 ? (
              <p className="mt-2 text-sm text-text-soft">{search ? 'No enrolment matches.' : 'No enrolment for this course is waiting for a cohort.'}</p>
            ) : (
              <>
                <div className="mt-2 flex flex-wrap items-center justify-between gap-2 text-xs text-text-soft">
                  <span>{page.total > rows.length ? `Showing ${rows.length} of ${page.total}. Search to find others.` : `${page.total} found`}</span>
                  <button type="button" onClick={selectShown} className="rounded font-semibold text-primary hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
                    Select all shown
                  </button>
                </div>
                <ul className="mt-1 max-h-56 overflow-y-auto rounded-2xl border border-slate-200">
                  {rows.map((row) => (
                    <li key={row.id} className="border-b border-slate-100 last:border-0">
                      <label className="flex cursor-pointer items-center gap-3 px-4 py-2.5 text-sm hover:bg-slate-50">
                        <input type="checkbox" checked={chosen.includes(row.id)} onChange={() => toggle(row.id)} className="h-4 w-4" />
                        <span className="min-w-0 flex-1 truncate">
                          <span className="font-semibold text-text">{row.student?.name ?? 'Unknown student'}</span> <span className="text-text-soft">{row.student?.email}</span>
                        </span>
                        <span className="text-xs text-text-soft">{enrollmentStatus(row.status).label}</span>
                      </label>
                    </li>
                  ))}
                </ul>
              </>
            )}
          </fieldset>
        )}

        <div>
          <label htmlFor="member-reason" className="block text-sm font-semibold text-text">
            Reason
          </label>
          <p className="text-xs text-text-soft">
            Recorded in the audit log with your name. {REASON_MIN} to {REASON_MAX} characters.
          </p>
          <textarea id="member-reason" rows={2} maxLength={REASON_MAX} value={reason} onChange={(event) => setReason(event.target.value)} className="mt-1 w-full rounded-2xl border border-slate-300 px-4 py-3 text-sm focus:outline-none focus:ring-2 focus:ring-primary" />
        </div>

        {errors.length > 0 && (
          <div role="alert" className="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
            {errors.map((message) => (
              <p key={message}>{message}</p>
            ))}
          </div>
        )}

        <div className="flex flex-wrap items-center justify-end gap-3 pt-2">
          <p className="mr-auto text-sm text-text-soft" aria-live="polite">{chosen.length} selected</p>
          <button type="button" data-dismiss onClick={onClose} className={adminButton('outline')}>
            Cancel
          </button>
          <button type="submit" disabled={!valid || busy} className={adminButton('primary')}>
            {busy ? 'Adding…' : 'Add to cohort'}
          </button>
        </div>
      </form>
    </AdminDialog>
  )
}
