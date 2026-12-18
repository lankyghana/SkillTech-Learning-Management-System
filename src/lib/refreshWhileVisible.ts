/**
 * Runs `refresh` now, whenever the window is looked at again, and every `intervalMs` while the
 * page is visible. A tab that is hidden (another tab in front, a minimised window, a locked
 * screen) does not ask the server on the timer: nobody is looking at the answer, and every
 * signed-in tab asking once a minute was the main load on the database. Coming back to the tab
 * refreshes at once, so what it shows is current by the time it is seen.
 *
 * Returns the function that stops it.
 */
export const refreshWhileVisible = (refresh: () => unknown, intervalMs: number): (() => void) => {
  void refresh()

  const onFocus = () => void refresh()
  const onVisible = () => {
    if (document.visibilityState === 'visible') void refresh()
  }
  window.addEventListener('focus', onFocus)
  document.addEventListener('visibilitychange', onVisible)

  const timer = window.setInterval(() => {
    if (document.visibilityState === 'hidden') return
    void refresh()
  }, intervalMs)

  return () => {
    window.removeEventListener('focus', onFocus)
    document.removeEventListener('visibilitychange', onVisible)
    window.clearInterval(timer)
  }
}
