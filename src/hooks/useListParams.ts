import { useCallback } from 'react'
import { useSearchParams } from 'react-router-dom'

/**
 * List filters kept in the address (?status=active&page=2), so a filtered list can be bookmarked,
 * shared and reached from a link on another page. Changing any filter goes back to the first page.
 */
export const useListParams = () => {
  const [params, setParams] = useSearchParams()

  /** Sets one value, or removes it when empty. Replaces the history entry so Back leaves the list. */
  const set = useCallback(
    (name: string, value: string) =>
      setParams(
        (current) => {
          const next = new URLSearchParams(current)
          if (value) next.set(name, value)
          else next.delete(name)
          if (name !== 'page') next.delete('page')
          return next
        },
        { replace: true }
      ),
    [setParams]
  )

  /** Replaces every value at once, for switching to another view of the same page. */
  const reset = useCallback((values: Record<string, string>) => setParams(new URLSearchParams(values), { replace: true }), [setParams])

  const get = (name: string) => params.get(name) ?? ''
  const page = Math.max(1, Math.floor(Number(params.get('page'))) || 1)

  return { get, set, reset, page }
}
