// Course list for the admin Courses page: GET /api/admin/courses (CourseController@adminIndex).
// Without a page size the endpoint returns every course; a paginated reply is also understood.
import { useCallback, useEffect, useState } from 'react'
import apiClient from '@/services/apiClient'
import { apiErrorMessage } from '@/lib/apiError'

export interface AdminCourse {
  id: string
  title: string
  short_description?: string | null
  price: number | string
  /** Tagged free by an administrator: students enrol without paying. */
  is_free?: boolean | null
  currency: string
  duration_weeks?: number | null
  duration_value?: number | null
  duration_unit?: string | null
  status: 'draft' | 'published' | 'archived'
  instructor?: { id: number; name: string; email: string } | null
  /** Instructors assigned to teach the course today, with their period (#37). */
  current_instructors?: CurrentInstructor[]
}

export interface CurrentInstructor {
  id: number
  name: string
  full_name?: string | null
  email: string
  avatar_url?: string | null
  pivot?: { role: 'lead' | 'assistant'; starts_on: string; ends_on: string | null }
}

export type AdminCoursesState =
  | { status: 'loading' }
  | { status: 'error'; message: string }
  | { status: 'ready'; courses: AdminCourse[] }

const FAILED_MESSAGE = "We couldn't load the courses. Check your connection and try again."

export const useAdminCourses = () => {
  const [state, setState] = useState<AdminCoursesState>({ status: 'loading' })
  const [attempt, setAttempt] = useState(0)

  const retry = useCallback(() => {
    setState({ status: 'loading' })
    setAttempt((current) => current + 1)
  }, [])

  useEffect(() => {
    let cancelled = false

    const load = async () => {
      try {
        const { data } = await apiClient.get('/api/admin/courses')
        if (cancelled) return

        const list = Array.isArray(data) ? data : data?.data
        setState(
          Array.isArray(list)
            ? { status: 'ready', courses: list as AdminCourse[] }
            : { status: 'error', message: 'The server sent an unexpected response.' }
        )
      } catch (error) {
        if (!cancelled) setState({ status: 'error', message: apiErrorMessage(error, FAILED_MESSAGE) })
      }
    }

    load()

    return () => {
      cancelled = true
    }
  }, [attempt])

  /** Reloads the list in the background, keeping the current rows on screen until it arrives. */
  const refresh = useCallback(() => setAttempt((current) => current + 1), [])

  /** Drops a deleted course from the list without another request. */
  const removeCourse = useCallback((id: string) => {
    setState((current) =>
      current.status === 'ready' ? { status: 'ready', courses: current.courses.filter((course) => course.id !== id) } : current
    )
  }, [])

  /** Shows a course's new status without another request, once the server has accepted it. */
  const setCourseStatus = useCallback((id: string, status: AdminCourse['status']) => {
    setState((current) =>
      current.status === 'ready'
        ? { status: 'ready', courses: current.courses.map((course) => (course.id === id ? { ...course, status } : course)) }
        : current
    )
  }, [])

  return { state, retry, refresh, removeCourse, setCourseStatus }
}
