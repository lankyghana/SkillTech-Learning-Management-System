import { useEffect, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { apiErrorMessages } from '@/lib/apiError'
import { listMyCourses, type InstructorCourse } from '@/services/instructorCourses'

export type Load<T> = { status: 'loading' } | { status: 'error'; message: string } | { status: 'ready'; data: T }

/**
 * The courses the instructor teaches, and which one a page is showing (kept in `?course=` so a
 * page can be linked to and reloaded). Only assigned courses are ever offered.
 */
export const useMyCourses = () => {
  const [params, setParams] = useSearchParams()
  const [courses, setCourses] = useState<Load<InstructorCourse[]>>({ status: 'loading' })
  const [reload, setReload] = useState(0)

  useEffect(() => {
    const controller = new AbortController()
    setCourses({ status: 'loading' })
    listMyCourses(controller.signal)
      .then((data) => setCourses({ status: 'ready', data }))
      .catch((failure) => {
        if (!controller.signal.aborted) setCourses({ status: 'error', message: apiErrorMessages(failure, 'We couldn’t load your courses.')[0] })
      })
    return () => controller.abort()
  }, [reload])

  const available = courses.status === 'ready' ? courses.data : []
  const courseId = available.find((course) => course.id === params.get('course'))?.id ?? available[0]?.id ?? null

  return { courses, available, courseId, chooseCourse: (id: string) => setParams({ course: id }), retry: () => setReload((n) => n + 1) }
}
