import { useEffect } from 'react'
import { prefetchPages, type PageArea } from '@/lib/prefetchPages'

/** Warms the code of every page in a portal once it has opened. Does nothing under test. */
export function usePrefetchPages(area: PageArea) {
  useEffect(() => {
    if (import.meta.env.MODE === 'test') return undefined
    return prefetchPages(area)
  }, [area])
}
