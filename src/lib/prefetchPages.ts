// Page code is split per route, so the first visit to each page costs a download after the click. A
// signed-in portal already knows which pages it holds, so it fetches them while the browser is idle
// and the click finds the code in cache. Nothing here runs a page: it only downloads its module.
const AREAS = {
  admin: import.meta.glob('/src/pages/admin/**/*.tsx'),
  instructor: import.meta.glob('/src/pages/instructor/**/*.tsx'),
  student: import.meta.glob('/src/pages/student/**/*.tsx'),
} as const

export type PageArea = keyof typeof AREAS

type Loader = () => Promise<unknown>
// Older browsers (and jsdom) lack the idle-callback pair, so both are optional here.
type IdleWindow = { requestIdleCallback?: (callback: () => void, options?: { timeout: number }) => number; cancelIdleCallback?: (handle: number) => void }

const START_DELAY_MS = 2000
const started = new Set<PageArea>()

/** A visitor who asked to save data, or is on a slow connection, only downloads what they open. */
function shouldHold(): boolean {
  const connection = (navigator as Navigator & { connection?: { saveData?: boolean; effectiveType?: string } }).connection
  return Boolean(connection?.saveData) || connection?.effectiveType === 'slow-2g' || connection?.effectiveType === '2g'
}

/**
 * Downloads every page of an area, one at a time, when the browser is idle. Safe to call again: an
 * area is fetched once. Returns a function that stops it (for when the portal closes).
 */
export function prefetchPages(area: PageArea, loaders: Record<string, Loader> = AREAS[area]): () => void {
  if (started.has(area) || shouldHold()) return () => {}
  started.add(area)

  const queue = Object.values(loaders)
  const idle = window as unknown as IdleWindow
  let handle = 0
  let startTimer = 0
  let stopped = false

  const next = () => {
    if (stopped) return
    const load = queue.shift()
    if (!load) return
    // A failed download is not a problem here: the page asks for the module again when it is opened.
    load().catch(() => undefined).finally(schedule)
  }
  const schedule = () => {
    if (stopped || queue.length === 0) return
    handle = idle.requestIdleCallback ? idle.requestIdleCallback(next, { timeout: 4000 }) : window.setTimeout(next, 300)
  }

  // Not at once: the page that was just opened is still asking for its own data, and the browser only
  // has a few connections to go round.
  startTimer = window.setTimeout(schedule, START_DELAY_MS)

  return () => {
    stopped = true
    window.clearTimeout(startTimer)
    if (idle.requestIdleCallback && idle.cancelIdleCallback) idle.cancelIdleCallback(handle)
    else window.clearTimeout(handle)
    started.delete(area)
  }
}
