import { FormEvent, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { ChevronRight } from 'lucide-react'
import { AddCohortEnrollmentsDialog } from '@/components/admin/AddCohortEnrollmentsDialog'
import { AdminErrorNotice } from '@/components/admin/AdminErrorNotice'
import { adminButton } from '@/components/admin/adminButtonStyles'
import { CohortFormDialog } from '@/components/admin/CohortFormDialog'
import { Pagination } from '@/components/admin/Pagination'
import { ReasonDialog } from '@/components/admin/ReasonDialog'
import { StatusChip } from '@/components/admin/StatusChip'
import { cohortPeriod, cohortStatus, enrollmentStatus, shortDate } from '@/components/admin/adminStatus'
import { useAdminCourses } from '@/hooks/useAdminCourses'
import { useAdminQuery } from '@/hooks/useAdminQuery'
import { useListParams } from '@/hooks/useListParams'
import { apiErrorMessage } from '@/lib/apiError'
import { activateCohort, addCohortCourse, archiveCohort, getCohort, listEnrollments, removeCohortCourse, removeCohortEnrollment } from '@/services/adminApi'
import type { CohortDetail as CohortData, Enrollment } from '@/types/adminApi'

const PER_PAGE = 25

const linkStyles = 'rounded hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary'
const smallButton = 'h-9 rounded-full border border-red-300 bg-white px-4 text-xs font-semibold text-red-700 hover:bg-red-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary disabled:cursor-not-allowed disabled:opacity-50'

const Breadcrumb = ({ current }: { current?: string }) => (
  <nav aria-label="Breadcrumb" className="mb-4 flex items-center gap-2 font-admin-mono text-sm">
    <Link to="/admin/cohorts" className={`font-semibold text-primary ${linkStyles}`}>
      Cohorts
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

/** Offers the courses that are not part of the cohort yet. */
const AddCourse = ({ cohort, busy, onAdd }: { cohort: CohortData; busy: boolean; onAdd: (courseId: string) => void }) => {
  const { state } = useAdminCourses()
  const [courseId, setCourseId] = useState('')
  const offered = new Set(cohort.courses.map((course) => course.id))
  const available = state.status === 'ready' ? state.courses.filter((course) => !offered.has(course.id)) : []

  const submit = (event: FormEvent) => {
    event.preventDefault()
    if (!courseId || busy) return
    onAdd(courseId)
    setCourseId('')
  }

  return (
    <form onSubmit={submit} className="flex flex-wrap items-center gap-3">
      <select
        aria-label="Course to add"
        value={courseId}
        onChange={(event) => setCourseId(event.target.value)}
        className="h-11 max-w-[320px] rounded-full border border-slate-200 bg-white px-4 text-sm text-text focus:outline-none focus:ring-2 focus:ring-primary"
      >
        <option value="">{state.status === 'loading' ? 'Loading courses…' : 'Choose a course'}</option>
        {available.map((course) => (
          <option key={course.id} value={course.id}>
            {course.title}
          </option>
        ))}
      </select>
      <button type="submit" disabled={!courseId || busy} className={adminButton('outline')}>
        Add course
      </button>
      {state.status === 'error' && <p className="text-xs text-red-700">{state.message}</p>}
    </form>
  )
}

const Detail = ({ id }: { id: string }) => {
  const { set, page } = useListParams()
  const cohortQuery = useAdminQuery((signal) => getCohort(id, signal), id, "We couldn't load this cohort. Check your connection and try again.")
  const members = useAdminQuery(
    (signal) => listEnrollments({ cohort_id: id, sort: 'student', direction: 'asc', page, per_page: PER_PAGE }, signal),
    JSON.stringify([id, page]),
    "We couldn't load the enrolments of this cohort."
  )
  const [editing, setEditing] = useState(false)
  const [archiving, setArchiving] = useState(false)
  const [adding, setAdding] = useState(false)
  const [removing, setRemoving] = useState<Enrollment | null>(null)
  const [busy, setBusy] = useState(false)
  const [notice, setNotice] = useState('')
  const [problem, setProblem] = useState('')

  const { state } = cohortQuery

  if (state.status === 'loading') {
    return (
      <div aria-busy="true" className="font-admin">
        <span className="sr-only">Loading cohort</span>
        <div aria-hidden="true" className="h-10 w-72 animate-pulse rounded bg-white" />
        <div aria-hidden="true" className="mt-6 h-40 animate-pulse rounded-[28px] bg-white" />
      </div>
    )
  }

  if (state.status === 'notFound') {
    return (
      <div className="font-admin">
        <Breadcrumb />
        <h1 className="mt-4 font-admin text-[32px] font-bold sm:text-[44px]">Cohort not found</h1>
      </div>
    )
  }

  if (state.status === 'error') {
    return (
      <div className="font-admin">
        <Breadcrumb />
        <AdminErrorNotice message={state.message} onRetry={cohortQuery.retry} />
      </div>
    )
  }

  const cohort = state.data
  const chip = cohortStatus(cohort.status)
  const archived = cohort.status === 'archived'
  const list = members.state.status === 'ready' ? members.state.data : null

  const changed = (message: string) => {
    setNotice(message)
    setProblem('')
    cohortQuery.reload()
    members.reload()
  }

  /** A change that needs no dialog. Its refusal is shown on the page. */
  const run = async (change: () => Promise<unknown>, message: string) => {
    setBusy(true)
    setNotice('')
    setProblem('')
    try {
      await change()
      changed(message)
    } catch (error) {
      setProblem(apiErrorMessage(error, 'The change was not saved.'))
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="font-admin">
      <Breadcrumb current={cohort.name} />

      <header className="flex flex-wrap items-start justify-between gap-4">
        <div className="min-w-0">
          <h1 className="truncate font-admin text-[32px] font-bold leading-tight sm:text-[44px]">{cohort.name}</h1>
          <p className="mt-1 text-[15px] text-text-soft">
            <span className="font-admin-mono">{cohort.code}</span> · {cohortPeriod(cohort)}
          </p>
          <div className="mt-2">
            <StatusChip tone={chip.tone}>{chip.label}</StatusChip>
          </div>
        </div>
        {!archived && (
          <div className="flex flex-wrap items-center gap-3">
            <button type="button" onClick={() => setEditing(true)} className={adminButton('outline')}>
              Edit
            </button>
            {cohort.status === 'draft' && (
              <button type="button" disabled={busy} onClick={() => run(() => activateCohort(cohort.id), 'The cohort is active.')} className={adminButton('navy')}>
                Activate
              </button>
            )}
            <button type="button" onClick={() => setArchiving(true)} className={adminButton('danger')}>
              Archive
            </button>
          </div>
        )}
      </header>

      {archived && (
        <p className="mt-4 rounded-[20px] border border-slate-200 bg-slate-50 px-5 py-3 text-sm text-text-soft">
          Archived {shortDate(cohort.archived_at)}. It is kept as it was and cannot be changed.
        </p>
      )}
      {notice && (
        <div role="status" className="mt-4 rounded-[20px] border border-green-200 bg-green-50 px-5 py-3 text-sm text-green-800">
          {notice}
        </div>
      )}
      {problem && (
        <div role="alert" className="mt-4 rounded-[20px] border border-red-200 bg-red-50 px-5 py-3 text-sm text-red-800">
          {problem}
        </div>
      )}
      {cohort.description && <p className="mt-4 max-w-3xl whitespace-pre-line text-[15px] text-text">{cohort.description}</p>}

      <section aria-label="Courses" className="mt-6 rounded-[28px] bg-white p-4 sm:p-6">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <h2 className="text-lg font-bold text-text">Courses</h2>
          {!archived && <AddCourse cohort={cohort} busy={busy} onAdd={(courseId) => run(() => addCohortCourse(cohort.id, courseId), 'The course was added.')} />}
        </div>
        {cohort.courses.length === 0 ? (
          <p className="py-6 text-sm text-text-soft">This cohort offers no course yet.</p>
        ) : (
          <ul className="mt-2">
            {cohort.courses.map((course) => (
              <li key={course.id} className="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 py-3 last:border-0">
                <div className="min-w-0">
                  <p className="truncate text-[15px] font-semibold text-text">{course.title}</p>
                  <p className="text-xs text-text-soft">
                    {course.enrollments_count.toLocaleString('en-GB')} {course.enrollments_count === 1 ? 'enrolment' : 'enrolments'} in this cohort
                    {!archived && course.enrollments_count > 0 && '. Remove them before removing the course.'}
                  </p>
                </div>
                {!archived && (
                  <button
                    type="button"
                    disabled={busy || course.enrollments_count > 0}
                    aria-label={`Remove course ${course.title}`}
                    onClick={() => run(() => removeCohortCourse(cohort.id, course.id), 'The course was removed from the cohort.')}
                    className={smallButton}
                  >
                    Remove
                  </button>
                )}
              </li>
            ))}
          </ul>
        )}
      </section>

      <section aria-label="Enrolments" className="mt-6 rounded-[28px] bg-white p-4 sm:p-6">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <h2 className="text-lg font-bold text-text">Enrolments</h2>
          {!archived && (
            <button type="button" disabled={cohort.courses.length === 0} onClick={() => setAdding(true)} className={adminButton('outline')}>
              Add enrolments
            </button>
          )}
        </div>
        {!archived && cohort.courses.length === 0 && <p className="mt-2 text-xs text-text-soft">Add a course first: an enrolment can only join a cohort that offers its course.</p>}
        {members.state.status === 'error' ? (
          <div className="mt-3">
            <AdminErrorNotice message={members.state.message} onRetry={members.retry} />
          </div>
        ) : !list ? (
          <p className="py-6 text-sm text-text-soft">Loading enrolments…</p>
        ) : list.data.length === 0 ? (
          <p className="py-6 text-sm text-text-soft">No enrolment belongs to this cohort.</p>
        ) : (
          <>
            {/* relative keeps the hidden "Actions" heading inside the scrolling area. */}
            <div className="relative mt-2 overflow-x-auto">
              <table className="w-full min-w-[620px] text-left text-sm">
                <thead>
                  <tr className="border-b border-slate-100 text-text-soft">
                    <th scope="col" className="py-3 pr-4 font-normal">Student</th>
                    <th scope="col" className="py-3 pr-4 font-normal">Course</th>
                    <th scope="col" className="py-3 pr-4 font-normal">Status</th>
                    {!archived && <th scope="col" className="py-3 text-right font-normal"><span className="sr-only">Actions</span></th>}
                  </tr>
                </thead>
                <tbody>
                  {list.data.map((enrollment) => {
                    const status = enrollmentStatus(enrollment.status)
                    const name = enrollment.student?.name ?? 'Unknown student'
                    return (
                      <tr key={enrollment.id} className="border-b border-slate-100 last:border-0">
                        <td className="max-w-[240px] truncate py-3 pr-4">
                          <Link to={`/admin/enrollments/${enrollment.id}`} className={`font-semibold text-text ${linkStyles}`}>
                            {name}
                          </Link>
                        </td>
                        <td className="max-w-[260px] truncate py-3 pr-4 text-text">{enrollment.course?.title ?? 'Unknown course'}</td>
                        <td className="py-3 pr-4">
                          <StatusChip tone={status.tone}>{status.label}</StatusChip>
                        </td>
                        {!archived && (
                          <td className="py-3 text-right">
                            <button type="button" aria-label={`Remove ${name} from the cohort`} onClick={() => setRemoving(enrollment)} className={smallButton}>
                              Remove
                            </button>
                          </td>
                        )}
                      </tr>
                    )
                  })}
                </tbody>
              </table>
            </div>
            <Pagination page={list.current_page} pageSize={list.per_page} total={list.total} onPageChange={(next) => set('page', next === 1 ? '' : String(next))} />
          </>
        )}
      </section>

      {editing && (
        <CohortFormDialog
          cohort={cohort}
          onClose={() => setEditing(false)}
          onSaved={() => {
            setEditing(false)
            changed('The cohort was saved.')
          }}
        />
      )}
      {archiving && (
        <ReasonDialog
          title={`Archive ${cohort.name}`}
          description="Its courses, enrolments and records are kept. An archived cohort cannot be changed or brought back."
          confirmLabel="Archive cohort"
          tone="danger"
          onClose={() => setArchiving(false)}
          onConfirm={async (reason) => {
            await archiveCohort(cohort.id, reason)
            setArchiving(false)
            changed('The cohort was archived.')
          }}
        />
      )}
      {adding && (
        <AddCohortEnrollmentsDialog
          cohort={cohort}
          onClose={() => setAdding(false)}
          onAdded={(count) => {
            setAdding(false)
            changed(`${count} ${count === 1 ? 'enrolment was' : 'enrolments were'} added to the cohort.`)
          }}
        />
      )}
      {removing && (
        <ReasonDialog
          title={`Remove from cohort: ${removing.student?.name ?? 'Unknown student'}`}
          description="The enrolment itself, its payments and its status stay as they are."
          confirmLabel="Remove from cohort"
          tone="danger"
          onClose={() => setRemoving(null)}
          onConfirm={async (reason) => {
            await removeCohortEnrollment(cohort.id, removing.id, reason)
            setRemoving(null)
            changed('The enrolment was removed from the cohort.')
          }}
        />
      )}
    </div>
  )
}

export const CohortDetail = () => {
  const { id } = useParams()
  // A new id starts a fresh page, so the previous cohort is never shown under it.
  return id ? <Detail key={id} id={id} /> : null
}
