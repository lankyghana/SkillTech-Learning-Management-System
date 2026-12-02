// One read from the admin API with loading, error and ready states, for lists and detail pages.
// `key` says what is being asked for: when it changes the request is made again, and the answer to
// an earlier key is never shown. Data already on screen stays visible (`refreshing`) while the next
// answer loads, so typing in a filter does not blank the table.
import { useCallback, useEffect, useRef, useState } from 'react'
import axios from 'axios'
import { apiErrorMessage } from '@/lib/apiError'

export type AdminQueryState<T> =
  | { status: 'loading' }
  | { status: 'error'; message: string }
  | { status: 'notFound' }
  | { status: 'ready'; data: T; refreshing: boolean }

export const useAdminQuery = <T,>(load: (signal: AbortSignal) => Promise<T>, key: string, failed: string) => {
  const [state, setState] = useState<AdminQueryState<T>>({ status: 'loading' })
  const [attempt, setAttempt] = useState(0)
  // Only `key` and `attempt` start a request; the latest `load` is the one that runs.
  const loadRef = useRef(load)
  loadRef.current = load

  /** Shows the loading state again, for "Try again". */
  const retry = useCallback(() => {
    setState({ status: 'loading' })
    setAttempt((current) => current + 1)
  }, [])
  /** Fetches again and keeps what is shown until the answer arrives, for after a change. */
  const reload = useCallback(() => setAttempt((current) => current + 1), [])

  useEffect(() => {
    const controller = new AbortController()
    setState((current) => (current.status === 'ready' ? { ...current, refreshing: true } : { status: 'loading' }))

    loadRef
      .current(controller.signal)
      .then((data) => {
        if (!controller.signal.aborted) setState({ status: 'ready', data, refreshing: false })
      })
      .catch((error) => {
        if (controller.signal.aborted || axios.isCancel(error)) return
        setState(axios.isAxiosError(error) && error.response?.status === 404 ? { status: 'notFound' } : { status: 'error', message: apiErrorMessage(error, failed) })
      })

    return () => controller.abort()
    // `failed` is a constant message and `load` is read through the ref.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [key, attempt])

  return { state, retry, reload }
}
