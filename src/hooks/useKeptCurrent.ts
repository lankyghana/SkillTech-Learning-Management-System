import { useEffect } from 'react'

const PORTAL_REFRESH_MS = 60_000

/**
 * Runs `refresh` now, whenever the window is looked at again and once a minute, so what an
 * administrator or a payment changes shows without signing out and back in. `watching` says for
 * whom: nothing runs while it is false or null, and a change checks again at once.
 */
export const useKeptCurrent = (watching: string | boolean | null, refresh: () => unknown) => {
  useEffect(() => {
    if (!watching) return

    void refresh()
    const onFocus = () => void refresh()
    const onVisible = () => {
      if (document.visibilityState === 'visible') void refresh()
    }
    window.addEventListener('focus', onFocus)
    document.addEventListener('visibilitychange', onVisible)
    const timer = window.setInterval(() => void refresh(), PORTAL_REFRESH_MS)
    return () => {
      window.removeEventListener('focus', onFocus)
      document.removeEventListener('visibilitychange', onVisible)
      window.clearInterval(timer)
    }
  }, [watching, refresh])
}
