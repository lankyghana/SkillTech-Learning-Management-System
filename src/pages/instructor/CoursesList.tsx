import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { StatusChip, type ChipTone } from '@/components/admin/StatusChip'
import { apiErrorMessage } from '@/lib/apiError'
import { formatTeachingPeriod } from '@/lib/teachingPeriod'
import { listMyCourses, type InstructorCourse } from '@/services/instructorCourses'

// Styled after the Figma instructor screens (Dashboard, Course content editor): large title with a
// one-line summary, white rounded cards, Published / Draft chips and pill buttons.
const pill = 'inline-flex h-11 items-center justify-center rounded-full px-5 text-[15px] font-semibold transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-600 focus-visible:ring-offset-2'
const smallPill = 'inline-flex h-9 items-center justify-center rounded-full px-4 text-sm font-semibold transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-600'

const STATUS: Record<string, { label: string; tone: ChipTone }> = {
  published: { label: 'Published', tone: 'green' },
  draft: { label: 'Draft', tone: 'amber' },
  archived: { label: 'Archived', tone: 'grey' },
}

const plural = (count: number, word: string) => `${count} ${word}${count === 1 ? '' : 's'}`

type State = { status: 'loading' } | { status: 'error'; message: string } | { status: 'ready'; courses: InstructorCourse[] }

const CourseTile = ({ course }: { course: InstructorCourse }) => {
  const status = STATUS[course.status] ?? { label: course.status, tone: 'grey' as ChipTone }
  const { assignment } = course

  return (
    <li className="flex flex-col rounded-3xl bg-white p-6">
      <div className="flex flex-wrap items-center gap-2">
        <StatusChip tone={status.tone}>{status.label}</StatusChip>
        {assignment && <StatusChip tone="blue">{assignment.role === 'lead' ? 'Lead instructor' : 'Assistant'}</StatusChip>}
      </div>
      <h2 className="mt-4 text-xl font-bold leading-snug text-slate-900">{course.title}</h2>
      {course.short_description && <p className="mt-1 line-clamp-2 text-sm text-slate-600">{course.short_description}</p>}

      <dl className="mt-5 grid grid-cols-2 gap-3 text-sm">
        <div className="col-span-2">
          <dt className="text-xs font-semibold uppercase tracking-wide text-slate-500">You teach</dt>
          <dd className="mt-0.5 font-portal-mono text-[13px] text-slate-900">
            {assignment ? formatTeachingPeriod(assignment.starts_on, assignment.ends_on) : '—'}
          </dd>
        </div>
        <div>
          <dt className="text-xs font-semibold uppercase tracking-wide text-slate-500">Modules</dt>
          <dd className="mt-0.5 text-slate-900">{course.modules_count}</dd>
        </div>
        <div>
          <dt className="text-xs font-semibold uppercase tracking-wide text-slate-500">Students</dt>
          <dd className="mt-0.5 text-slate-900">{course.students_count}</dd>
        </div>
      </dl>

      <div className="mt-auto flex flex-wrap gap-2 pt-6">
        <Link
          to={`/instructor/courses/${course.id}/curriculum`}
          aria-label={`Edit content for ${course.title}`}
          className={`${smallPill} bg-blue-600 text-white hover:bg-blue-700`}
        >
          Edit content
        </Link>
        <Link
          to={`/instructor/courses/${course.id}/edit`}
          aria-label={`Edit details for ${course.title}`}
          className={`${smallPill} border border-slate-300 bg-white text-slate-900 hover:bg-slate-50`}
        >
          Details
        </Link>
      </div>
    </li>
  )
}

/**
 * The instructor's courses (#66): only those they hold a current assignment for. The server
 * decides the list, so ending an assignment removes the course here on the next load.
 */
export const CoursesList = () => {
  const [state, setState] = useState<State>({ status: 'loading' })

  const load = useCallback((signal?: AbortSignal) => {
    setState({ status: 'loading' })
    listMyCourses(signal)
      .then((courses) => setState({ status: 'ready', courses }))
      .catch((failure) => {
        if (!signal?.aborted) setState({ status: 'error', message: apiErrorMessage(failure, 'Please try again.') })
      })
  }, [])

  useEffect(() => {
    const controller = new AbortController()
    load(controller.signal)
    return () => controller.abort()
  }, [load])

  const summary =
    state.status === 'ready'
      ? state.courses.length === 0
        ? 'You are not teaching any courses right now.'
        : `You are teaching ${plural(state.courses.length, 'course')} right now.`
      : 'The courses you are assigned to teach.'

  return (
    <div className="flex flex-col gap-6">
      <div className="flex flex-col gap-4 lg:flex-row lg:items-center">
        <div className="min-w-0 flex-1">
          <h1 className="text-4xl font-bold tracking-tight text-slate-900 sm:text-[44px] sm:leading-none">My courses</h1>
          <p className="mt-1.5 text-[15px] text-slate-600">{summary}</p>
        </div>
        <Link to="/instructor/courses/create" className={`${pill} bg-blue-950 text-white hover:bg-blue-900`}>
          Create course
        </Link>
      </div>

      {state.status === 'loading' && (
        <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3" aria-busy="true" aria-label="Loading your courses">
          {[0, 1, 2].map((i) => (
            <div key={i} className="h-[260px] animate-pulse rounded-3xl bg-white" />
          ))}
        </div>
      )}

      {state.status === 'error' && (
        <div role="alert" className="rounded-3xl border border-red-200 bg-red-50 p-5 text-sm text-red-800">
          <p className="font-semibold">We couldn’t load your courses.</p>
          <p className="mt-1">{state.message}</p>
          <button type="button" onClick={() => load()} className="mt-3 rounded-full border border-red-300 bg-white px-4 py-2 font-semibold text-red-800 hover:bg-red-100">
            Try again
          </button>
        </div>
      )}

      {state.status === 'ready' && state.courses.length === 0 && (
        <section className="flex flex-col items-start gap-2 rounded-3xl bg-white p-7">
          <h2 className="text-2xl font-bold text-slate-900">No courses assigned</h2>
          <p className="max-w-xl text-[15px] text-slate-600">
            An administrator assigns instructors to courses for a teaching period. Your courses appear here once your period starts.
          </p>
        </section>
      )}

      {state.status === 'ready' && state.courses.length > 0 && (
        <ul className="grid gap-4 md:grid-cols-2 xl:grid-cols-3" aria-label="Your courses">
          {state.courses.map((course) => (
            <CourseTile key={course.id} course={course} />
          ))}
        </ul>
      )}
    </div>
  )
}

export default CoursesList
