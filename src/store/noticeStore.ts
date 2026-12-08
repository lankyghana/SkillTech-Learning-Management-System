import { create } from 'zustand'
import { useLayoutEffect } from 'react'
import { useKeptCurrent } from '@/hooks/useKeptCurrent'
import { apiErrorMessage } from '@/lib/apiError'
import { getStudentNotices, type StudentNotice } from '@/services/studentNotices'

// The student's active notices (#62), shared by the portal banner, the sidebar count and the
// Notices page. Notices are private, so they are held for one account at a time: a different
// account starts empty, and a reply still on its way for the previous one is dropped.

type NoticeState = {
  owner: string | null
  status: 'idle' | 'loading' | 'ready' | 'error'
  notices: StudentNotice[]
  error: string | null
  setOwner: (owner: string | null) => void
  refresh: () => Promise<void>
}

let inFlight: Promise<void> | null = null

export const useNoticeStore = create<NoticeState>((set, get) => ({
  owner: null,
  status: 'idle',
  notices: [],
  error: null,
  setOwner: (owner) => {
    if (get().owner === owner) return
    inFlight = null
    set({ owner, status: 'idle', notices: [], error: null })
  },
  refresh: () => {
    if (inFlight) return inFlight
    const { owner, status } = get()
    if (owner === null) return Promise.resolve()
    // Keep what is on screen while checking again; only the first load shows a loading state.
    if (status !== 'ready') set({ status: 'loading' })
    const request: Promise<void> = getStudentNotices()
      .then((notices) => {
        if (get().owner === owner) set({ status: 'ready', notices, error: null })
      })
      .catch((failure) => {
        if (get().owner !== owner) return
        // A failed re-check keeps the last known notices rather than hiding them.
        set((state) => ({
          status: state.notices.length > 0 || status === 'ready' ? 'ready' : 'error',
          error: apiErrorMessage(failure, 'We couldn’t load your notices.'),
        }))
      })
      .finally(() => {
        if (inFlight === request) inFlight = null
      })
    inFlight = request
    return request
  },
}))

/** Keeps the notices current while the portal is open. `studentId` is null when no student is signed in. */
export const useNoticeWatcher = (studentId: string | null) => {
  const setOwner = useNoticeStore((state) => state.setOwner)
  const refresh = useNoticeStore((state) => state.refresh)

  // Before anything is painted or fetched, so one account's notices never show under another.
  useLayoutEffect(() => setOwner(studentId), [studentId, setOwner])
  useKeptCurrent(studentId, refresh)
}
