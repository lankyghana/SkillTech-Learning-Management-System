import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { refreshWhileVisible } from '@/lib/refreshWhileVisible'

const setVisibility = (state: 'visible' | 'hidden') => {
  Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => state })
}

describe('refreshWhileVisible', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    setVisibility('visible')
  })

  afterEach(() => {
    vi.useRealTimers()
    setVisibility('visible')
  })

  it('refreshes at once and then every interval while the page is visible', () => {
    const refresh = vi.fn()
    const stop = refreshWhileVisible(refresh, 60_000)
    expect(refresh).toHaveBeenCalledTimes(1)

    vi.advanceTimersByTime(60_000)
    expect(refresh).toHaveBeenCalledTimes(2)
    vi.advanceTimersByTime(120_000)
    expect(refresh).toHaveBeenCalledTimes(4)
    stop()
  })

  it('does not ask on the timer while the page is hidden', () => {
    const refresh = vi.fn()
    const stop = refreshWhileVisible(refresh, 60_000)
    refresh.mockClear()

    setVisibility('hidden')
    vi.advanceTimersByTime(10 * 60_000)
    expect(refresh).not.toHaveBeenCalled()
    stop()
  })

  it('refreshes at once when the page becomes visible again, then carries on every interval', () => {
    const refresh = vi.fn()
    const stop = refreshWhileVisible(refresh, 60_000)
    setVisibility('hidden')
    vi.advanceTimersByTime(5 * 60_000)
    refresh.mockClear()

    setVisibility('visible')
    document.dispatchEvent(new Event('visibilitychange'))
    expect(refresh).toHaveBeenCalledTimes(1)

    vi.advanceTimersByTime(60_000)
    expect(refresh).toHaveBeenCalledTimes(2)
    stop()
  })

  it('does not refresh when the page is hidden by a visibility change', () => {
    const refresh = vi.fn()
    const stop = refreshWhileVisible(refresh, 60_000)
    refresh.mockClear()

    setVisibility('hidden')
    document.dispatchEvent(new Event('visibilitychange'))
    expect(refresh).not.toHaveBeenCalled()
    stop()
  })

  it('refreshes when the window regains focus', () => {
    const refresh = vi.fn()
    const stop = refreshWhileVisible(refresh, 60_000)
    refresh.mockClear()

    window.dispatchEvent(new Event('focus'))
    expect(refresh).toHaveBeenCalledTimes(1)
    stop()
  })

  it('stops completely when cleaned up', () => {
    const refresh = vi.fn()
    const stop = refreshWhileVisible(refresh, 60_000)
    stop()
    refresh.mockClear()

    vi.advanceTimersByTime(5 * 60_000)
    window.dispatchEvent(new Event('focus'))
    document.dispatchEvent(new Event('visibilitychange'))
    expect(refresh).not.toHaveBeenCalled()
  })
})
