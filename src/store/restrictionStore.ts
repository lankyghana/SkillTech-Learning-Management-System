import { create } from 'zustand'
import { useEffect } from 'react'
import { apiErrorMessage } from '@/lib/apiError'
import { getStudentRestrictions, type StudentRestriction } from '@/services/studentRestrictions'

// The student's paused courses (#63), shared by the portal banner, the sidebar and the
// "Access paused" page. It is checked again whenever the window regains focus and every minute,
// so a paid balance or a lifted hold disappears without signing out and back in.

export const RESTRICTION_REFRESH_MS = 60_000

type RestrictionState = {
  status: 'idle' | 'loading' | 'ready' | 'error'
  restrictions: StudentRestriction[]
  error: string | null
  refresh: () => Promise<void>
  reset: () => void
}

let inFlight: Promise<void> | null = null

export const useRestrictionStore = create<RestrictionState>((set, get) => ({
  status: 'idle',
  restrictions: [],
  error: null,
  refresh: () => {
    if (inFlight) return inFlight
    // Keep what is on screen while checking again; only the first load shows a loading state.
    if (get().status === 'idle') set({ status: 'loading' })
    inFlight = getStudentRestrictions()
      .then(({ restrictions }) => set({ status: 'ready', restrictions, error: null }))
      .catch((failure) => {
        // A failed re-check keeps the last known state rather than hiding a real restriction.
        set((state) => ({
          status: state.status === 'ready' ? 'ready' : 'error',
          error: apiErrorMessage(failure, 'We couldn’t check your course access.'),
        }))
      })
      .finally(() => {
        inFlight = null
      })
    return inFlight
  },
  reset: () => set({ status: 'idle', restrictions: [], error: null }),
}))

/** Keeps the restriction state current while the student portal is open. */
export const useRestrictionWatcher = (enabled: boolean) => {
  const refresh = useRestrictionStore((state) => state.refresh)
  const reset = useRestrictionStore((state) => state.reset)

  useEffect(() => {
    if (!enabled) {
      reset()
      return
    }
    void refresh()
    const onFocus = () => void refresh()
    const onVisible = () => {
      if (document.visibilityState === 'visible') void refresh()
    }
    window.addEventListener('focus', onFocus)
    document.addEventListener('visibilitychange', onVisible)
    const timer = window.setInterval(() => void refresh(), RESTRICTION_REFRESH_MS)
    return () => {
      window.removeEventListener('focus', onFocus)
      document.removeEventListener('visibilitychange', onVisible)
      window.clearInterval(timer)
    }
  }, [enabled, refresh, reset])
}

/** The amount and course to pay when paying would release access, otherwise null. */
export const payableRestriction = (restrictions: StudentRestriction[]) =>
  restrictions.find((restriction) => restriction.can_pay_to_release && restriction.balance_due > 0) ?? null
