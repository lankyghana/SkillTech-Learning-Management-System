import { isValidElement, type ComponentType } from 'react'
import { createRoutesFromChildren, matchRoutes } from 'react-router-dom'
import { appRoutes } from '@/routes'
import type { LazyPage } from '@/lib/lazyPage'

const routes = createRoutesFromChildren(appRoutes)

/** Starts downloading the code of the page(s) an address leads to. Nothing is drawn and nothing is awaited. */
export function preloadRoute(address: string): void {
  const path = address.split(/[?#]/)[0]
  for (const match of matchRoutes(routes, path) ?? []) {
    const element = match.route.element
    const type = isValidElement(element) ? (element.type as Partial<LazyPage<ComponentType>>) : undefined
    type?.preload?.()
  }
}

/**
 * Also downloads a page when the pointer reaches a link to it, or the keyboard lands on one: by the
 * time the click arrives the code is usually here. Returns a function that removes the listeners.
 */
export function preloadOnIntent(target: Document = document): () => void {
  const onIntent = (event: Event) => {
    const link = (event.target as Element | null)?.closest?.('a[href]') as HTMLAnchorElement | null
    if (!link || link.origin !== window.location.origin || link.target === '_blank') return
    preloadRoute(link.pathname)
  }
  target.addEventListener('pointerover', onIntent, { passive: true })
  target.addEventListener('focusin', onIntent)
  return () => {
    target.removeEventListener('pointerover', onIntent)
    target.removeEventListener('focusin', onIntent)
  }
}
