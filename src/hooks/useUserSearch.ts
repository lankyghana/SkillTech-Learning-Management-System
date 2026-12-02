// Global admin search: GET /api/users?search= (UserController@index) matches name and email.
// The endpoint is not paginated, so the request is delayed until typing pauses.
import { useEffect, useState } from 'react'
import apiClient from '@/services/apiClient'
import { apiErrorMessage } from '@/lib/apiError'

export interface UserSearchResult {
  id: number
  name: string
  email: string
  role: 'admin' | 'instructor' | 'student'
  full_name: string | null
}

export type UserSearchState =
  | { status: 'idle' }
  | { status: 'loading' }
  | { status: 'ready'; users: UserSearchResult[] }
  | { status: 'error'; message: string }

export const MIN_SEARCH_LENGTH = 2
const DEBOUNCE_MS = 300

export const useUserSearch = (term: string): UserSearchState => {
  const query = term.trim()
  const [result, setResult] = useState<{ query: string; state: UserSearchState } | null>(null)

  useEffect(() => {
    if (query.length < MIN_SEARCH_LENGTH) return

    const controller = new AbortController()
    const timer = window.setTimeout(async () => {
      try {
        const { data } = await apiClient.get('/api/users', { params: { search: query }, signal: controller.signal })
        if (controller.signal.aborted) return

        if (!Array.isArray(data)) {
          setResult({ query, state: { status: 'error', message: 'The server sent an unexpected response.' } })
          return
        }

        setResult({ query, state: { status: 'ready', users: data as UserSearchResult[] } })
      } catch (error) {
        if (controller.signal.aborted) return
        setResult({ query, state: { status: 'error', message: apiErrorMessage(error, 'Search failed. Try again.') } })
      }
    }, DEBOUNCE_MS)

    return () => {
      window.clearTimeout(timer)
      controller.abort()
    }
  }, [query])

  if (query.length < MIN_SEARCH_LENGTH) return { status: 'idle' }

  // A result for an earlier term is never shown against the current one.
  return result?.query === query ? result.state : { status: 'loading' }
}
