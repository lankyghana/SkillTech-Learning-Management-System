import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { prefetchPages } from '@/lib/prefetchPages'

// jsdom has no requestIdleCallback, so the module falls back to a short timer.
describe('prefetchPages', () => {
  const stops: Array<() => void> = []
  const run = (area: Parameters<typeof prefetchPages>[0], loaders: Record<string, () => Promise<unknown>>) => {
    const stop = prefetchPages(area, loaders)
    stops.push(stop)
    return stop
  }

  beforeEach(() => {
    vi.useFakeTimers()
  })
  afterEach(() => {
    stops.splice(0).forEach((stop) => stop())
    vi.useRealTimers()
    Object.defineProperty(navigator, 'connection', { value: undefined, configurable: true })
  })

  it('downloads every page of the area, one after another, when idle', async () => {
    const order: string[] = []
    const loaders = {
      a: vi.fn(async () => order.push('a')),
      b: vi.fn(async () => order.push('b')),
      c: vi.fn(async () => order.push('c')),
    }
    run('admin', loaders)

    expect(loaders.a).not.toHaveBeenCalled() // nothing starts in the same tick as the page opening
    await vi.runAllTimersAsync()

    expect(order).toEqual(['a', 'b', 'c'])
  })

  it('fetches an area once, however often it is asked', async () => {
    const loaders = { a: vi.fn(async () => undefined) }
    run('student', loaders)
    run('student', loaders)
    await vi.runAllTimersAsync()

    expect(loaders.a).toHaveBeenCalledTimes(1)
  })

  it('keeps going when one download fails', async () => {
    const loaders = { a: vi.fn(async () => Promise.reject(new Error('offline'))), b: vi.fn(async () => undefined) }
    run('instructor', loaders)
    await vi.runAllTimersAsync()

    expect(loaders.b).toHaveBeenCalledTimes(1)
  })

  it('stops when told to', async () => {
    const loaders = { a: vi.fn(async () => undefined) }
    const stop = run('admin', loaders)
    stop()
    await vi.runAllTimersAsync()

    expect(loaders.a).not.toHaveBeenCalled()
  })

  it('downloads nothing for a visitor who asked to save data', async () => {
    Object.defineProperty(navigator, 'connection', { value: { saveData: true }, configurable: true })
    const loaders = { a: vi.fn(async () => undefined) }
    run('admin', loaders)
    await vi.runAllTimersAsync()

    expect(loaders.a).not.toHaveBeenCalled()
  })
})
