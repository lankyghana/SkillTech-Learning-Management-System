import { lazy, type ComponentType, type LazyExoticComponent } from 'react'

// A page may take any props; the router decides which. `any` is what React's own `lazy` accepts.
// eslint-disable-next-line @typescript-eslint/no-explicit-any
type AnyPage = ComponentType<any>

export type LazyPage<T extends AnyPage> = LazyExoticComponent<T> & { preload: () => Promise<unknown> }

/**
 * `lazy`, plus a way to start the download without drawing the page. The router uses it to fetch a
 * page's code while the app is still working out who is signed in, so the two waits overlap instead of
 * following each other. Asking twice downloads once.
 */
export function lazyPage<T extends AnyPage>(factory: () => Promise<{ default: T }>): LazyPage<T> {
  let started: Promise<{ default: T }> | undefined
  const load = () => (started ??= factory())
  const page = lazy(load) as LazyPage<T>
  // A failed download is retried by the page itself when it is opened.
  page.preload = () => load().catch(() => {
    started = undefined
  })
  return page
}
