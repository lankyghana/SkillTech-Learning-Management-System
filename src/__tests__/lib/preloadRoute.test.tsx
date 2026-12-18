import { describe, expect, it, vi } from 'vitest'

// Replace the page list with three routes whose pages count how often they are asked for.
const preloads = vi.hoisted(() => ({ dashboard: vi.fn(), course: vi.fn(), catalogue: vi.fn() }))

vi.mock('@/routes', async () => {
  const { Route } = await import('react-router-dom')
  const page = (name: keyof typeof preloads) => Object.assign(() => null, { preload: preloads[name] })
  const Dashboard = page('dashboard')
  const Course = page('course')
  const Catalogue = page('catalogue')
  return {
    appRoutes: (
      <>
        <Route path="/dashboard" element={<Dashboard />} />
        <Route path="/dashboard/courses/:id" element={<Course />} />
        <Route path="/courses" element={<Catalogue />} />
      </>
    ),
  }
})

import { preloadOnIntent, preloadRoute } from '@/lib/preloadRoute'

describe('preloadRoute', () => {
  it('starts only the page the address leads to', () => {
    preloadRoute('/dashboard/courses/abc')

    expect(preloads.course).toHaveBeenCalledTimes(1)
    expect(preloads.dashboard).not.toHaveBeenCalled()
  })

  it('ignores the query string and the fragment', () => {
    preloadRoute('/courses?page=2#top')

    expect(preloads.catalogue).toHaveBeenCalledTimes(1)
  })

  it('does nothing for an address no page matches', () => {
    expect(() => preloadRoute('/nowhere/at/all')).not.toThrow()
  })

  it('downloads a page when the pointer reaches a link to it, and not for another site', () => {
    preloads.dashboard.mockClear()
    const stop = preloadOnIntent()
    document.body.innerHTML = '<a id="own" href="/dashboard">mine</a><a id="other" href="https://example.org/dashboard">theirs</a>'

    document.getElementById('other')!.dispatchEvent(new Event('pointerover', { bubbles: true }))
    expect(preloads.dashboard).not.toHaveBeenCalled()

    document.getElementById('own')!.dispatchEvent(new Event('pointerover', { bubbles: true }))
    expect(preloads.dashboard).toHaveBeenCalledTimes(1)
    stop()
  })
})
