// Every user account for the admin Users page: GET /api/users (UserController@index).
// The endpoint returns all accounts in one unpaginated array, so counts, filtering and paging
// happen here in the browser.
import { useCallback, useEffect, useState } from 'react'
import apiClient from '@/services/apiClient'
import { apiErrorMessage } from '@/lib/apiError'

export type UserRole = 'admin' | 'instructor' | 'student'

export interface ManagedUser {
  id: number
  name: string
  email: string
  role: UserRole
  full_name?: string | null
  phone?: string | null
  bio?: string | null
  avatar_url?: string | null
  /** `active`, `suspended` (set by deactivation) or `pending` (a student with no active enrolment yet). */
  status?: string
  has_active_enrollment?: boolean
  /** A protected administrator address; sent for a single account only. */
  is_protected?: boolean
  created_at: string
}

export type AdminUsersState =
  | { status: 'loading' }
  | { status: 'error'; message: string }
  | { status: 'ready'; users: ManagedUser[] }

const FAILED_MESSAGE = "We couldn't load the users. Check your connection and try again."

export const useAdminUsers = () => {
  const [state, setState] = useState<AdminUsersState>({ status: 'loading' })
  const [attempt, setAttempt] = useState(0)

  // Shows the loading state again, for "Try again".
  const retry = useCallback(() => {
    setState({ status: 'loading' })
    setAttempt((current) => current + 1)
  }, [])
  // Refreshes quietly, so the table does not flash after a save.
  const reload = useCallback(() => setAttempt((current) => current + 1), [])

  useEffect(() => {
    let cancelled = false

    const load = async () => {
      try {
        const { data } = await apiClient.get('/api/users')
        if (cancelled) return

        setState(
          Array.isArray(data)
            ? { status: 'ready', users: data as ManagedUser[] }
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

  return { state, retry, reload }
}
