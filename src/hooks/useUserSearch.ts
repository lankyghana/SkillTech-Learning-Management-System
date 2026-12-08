// Type-ahead search for accounts: GET /api/admin/users?search=. Only the first few matches are
// fetched, with the total, so a short term does not download every account.
import { useEffect, useState } from 'react'
import { apiErrorMessage } from '@/lib/apiError'
import { listUsers } from '@/services/adminApi'
import type { AdminUser, UserRole } from '@/types/adminApi'

export type UserSearchResult = Pick<AdminUser, 'id' | 'name' | 'email' | 'role' | 'full_name'>

export type UserSearchState =
  | { status: 'idle' }
  | { status: 'loading' }
  | { status: 'ready'; users: UserSearchResult[]; total: number }
  | { status: 'error'; message: string }

export const MIN_SEARCH_LENGTH = 2
const DEBOUNCE_MS = 300

export const useUserSearch = (term: string, { limit, role }: { limit: number; role?: UserRole }): UserSearchState => {
  const query = term.trim()
  const [result, setResult] = useState<{ query: string; state: UserSearchState } | null>(null)

  useEffect(() => {
    if (query.length < MIN_SEARCH_LENGTH) return

    const controller = new AbortController()
    const timer = window.setTimeout(async () => {
      try {
        const { data, total } = await listUsers({ search: query, role, per_page: limit }, controller.signal)
        if (!controller.signal.aborted) setResult({ query, state: { status: 'ready', users: data, total } })
      } catch (error) {
        if (controller.signal.aborted) return
        setResult({ query, state: { status: 'error', message: apiErrorMessage(error, 'Search failed. Try again.') } })
      }
    }, DEBOUNCE_MS)

    return () => {
      window.clearTimeout(timer)
      controller.abort()
    }
  }, [query, limit, role])

  if (query.length < MIN_SEARCH_LENGTH) return { status: 'idle' }

  // A result for an earlier term is never shown against the current one.
  return result?.query === query ? result.state : { status: 'loading' }
}
