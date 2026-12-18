import { useEffect } from 'react'

import { refreshWhileVisible } from '@/lib/refreshWhileVisible'

const PORTAL_REFRESH_MS = 60_000

/**
 * Runs `refresh` now, whenever the window is looked at again and once a minute while the page is
 * visible (see refreshWhileVisible), so what an administrator or a payment changes shows without
 * signing out and back in. `watching` says for whom: nothing runs while it is false or null, and a change checks again at once.
 */
export const useKeptCurrent = (watching: string | boolean | null, refresh: () => unknown) => {
  useEffect(() => {
    if (!watching) return

    return refreshWhileVisible(refresh, PORTAL_REFRESH_MS)
  }, [watching, refresh])
}
