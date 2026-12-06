import { useCallback, useEffect, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { apiErrorMessage } from '@/lib/apiError'
import { getMyCourse, type InstructorCourseDetail } from '@/services/instructorCourses'
import { AdminFieldsCard, CourseDetailsCard } from '@/pages/instructor/course/CourseDetailsCard'
import { MaterialsCard } from '@/pages/instructor/course/MaterialsCard'
import { secondaryButton } from '@/pages/instructor/course/styles'

// The instructor's course page (#67): the course information they may change, the fields that
// stay with administrators, and the learning materials. Loaded through the instructor scope
// (#66), so a course the instructor does not teach is refused by the server.

type State = { status: 'loading' } | { status: 'error'; message: string } | { status: 'ready'; course: InstructorCourseDetail }

const plural = (count: number, word: string) => `${count} ${word}${count === 1 ? '' : 's'}`

export const CourseEdit = () => {
  const { id = '' } = useParams()
  const [state, setState] = useState<State>({ status: 'loading' })

  const load = useCallback(
    (signal?: AbortSignal) => {
      setState({ status: 'loading' })
      getMyCourse(id, signal)
        .then((course) => setState({ status: 'ready', course }))
        .catch((failure) => {
          if (!signal?.aborted) setState({ status: 'error', message: apiErrorMessage(failure, 'We couldn’t load this course.') })
        })
    },
    [id]
  )

  useEffect(() => {
    const controller = new AbortController()
    load(controller.signal)
    return () => controller.abort()
  }, [load])

  if (state.status === 'error') {
    return (
      <div role="alert" className="rounded-3xl border border-red-200 bg-red-50 p-8 text-center text-sm text-red-800">
        <p>{state.message}</p>
        <Link to="/instructor/courses" className="mt-3 inline-block font-semibold underline">
          Back to my courses
        </Link>
      </div>
    )
  }

  if (state.status === 'loading') {
    return (
      <div aria-busy="true" className="rounded-3xl bg-white p-8 text-center text-sm text-slate-500">
        Loading course details…
      </div>
    )
  }

  const { course } = state

  return (
    <div className="flex flex-col gap-5">
      <div className="flex flex-col gap-4 lg:flex-row lg:items-center">
        <div className="min-w-0 flex-1">
          <h1 className="text-4xl font-bold tracking-tight text-slate-900 sm:text-[44px] sm:leading-none">{course.title}</h1>
          <p className="mt-1.5 text-[15px] text-slate-600">
            {plural(course.modules_count, 'module')}, {plural(course.students_count, 'student')}.
          </p>
        </div>
        <div className="flex flex-wrap gap-3">
          <Link to={`/instructor/courses/${course.id}/curriculum`} className={secondaryButton}>
            Edit modules and lessons
          </Link>
          <Link to="/instructor/courses" className={secondaryButton}>
            My courses
          </Link>
        </div>
      </div>

      <div className="grid gap-4 xl:grid-cols-[minmax(0,1fr)_320px]">
        <div className="flex min-w-0 flex-col gap-4">
          <CourseDetailsCard
            course={course}
            onSaved={(values) => setState({ status: 'ready', course: { ...course, ...values } })}
          />
          <MaterialsCard courseId={course.id} />
        </div>
        <div className="flex flex-col gap-4">
          <AdminFieldsCard course={course} />
        </div>
      </div>
    </div>
  )
}

export default CourseEdit
