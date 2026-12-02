// One account for the admin user page.
//   GET /api/users/{id}              the account
//   GET /api/users/{id}/enrollments  { id, course_id, payment_status, enrolled_at } for students
//   GET /api/admin/courses           course titles, because enrolments carry only a course id
import { useCallback, useEffect, useState } from 'react'
import apiClient from '@/services/apiClient'
import { apiErrorMessage } from '@/lib/apiError'
import type { ManagedUser } from '@/hooks/useAdminUsers'

export interface UserEnrollment {
  id: string
  course_id: string
  payment_status: string
  enrolled_at: string
}

export type UserEnrollments =
  | { status: 'ready'; items: UserEnrollment[]; courseTitles: Record<string, string> }
  | { status: 'error' }
  | { status: 'notApplicable' }

export type AdminUserDetailState =
  | { status: 'loading' }
  | { status: 'notFound' }
  | { status: 'error'; message: string }
  | { status: 'ready'; user: ManagedUser; enrollments: UserEnrollments }

const FAILED_MESSAGE = "We couldn't load this account. Check your connection and try again."

const statusOf = (error: unknown) => (error as { response?: { status?: number } })?.response?.status

export const useAdminUserDetail = (id: string | undefined) => {
  const [state, setState] = useState<AdminUserDetailState>({ status: 'loading' })
  const [attempt, setAttempt] = useState(0)

  const retry = useCallback(() => {
    setState({ status: 'loading' })
    setAttempt((current) => current + 1)
  }, [])
  const reload = useCallback(() => setAttempt((current) => current + 1), [])

  useEffect(() => {
    let cancelled = false

    const load = async () => {
      try {
        const { data: user } = await apiClient.get(`/api/users/${id}`)
        if (cancelled) return

        if (!user || typeof user !== 'object' || typeof (user as ManagedUser).id !== 'number') {
          setState({ status: 'error', message: 'The server sent an unexpected response.' })
          return
        }

        const account = user as ManagedUser
        if (account.role !== 'student') {
          setState({ status: 'ready', user: account, enrollments: { status: 'notApplicable' } })
          return
        }

        const [enrollments, courses] = await Promise.allSettled([
          apiClient.get(`/api/users/${id}/enrollments`),
          apiClient.get('/api/admin/courses'),
        ])
        if (cancelled) return

        if (enrollments.status === 'rejected' || !Array.isArray(enrollments.value.data)) {
          setState({ status: 'ready', user: account, enrollments: { status: 'error' } })
          return
        }

        // A missing title only affects the label; the enrolment itself is still shown.
        const courseTitles: Record<string, string> = {}
        if (courses.status === 'fulfilled') {
          const raw = courses.value.data
          const list = Array.isArray(raw) ? raw : (raw?.data ?? [])
          for (const course of list as { id: string; title: string }[]) courseTitles[String(course.id)] = course.title
        }

        setState({
          status: 'ready',
          user: account,
          enrollments: { status: 'ready', items: enrollments.value.data as UserEnrollment[], courseTitles },
        })
      } catch (error) {
        if (cancelled) return
        setState(
          statusOf(error) === 404
            ? { status: 'notFound' }
            : { status: 'error', message: apiErrorMessage(error, FAILED_MESSAGE) }
        )
      }
    }

    load()

    return () => {
      cancelled = true
    }
  }, [id, attempt])

  return { state, retry, reload }
}
