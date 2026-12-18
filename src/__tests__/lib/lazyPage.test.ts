import { describe, expect, it, vi } from 'vitest'
import { lazyPage } from '@/lib/lazyPage'

describe('lazyPage', () => {
  it('downloads once however many times it is asked to preload', async () => {
    const factory = vi.fn(async () => ({ default: () => null }))
    const page = lazyPage(factory)

    await Promise.all([page.preload(), page.preload()])
    await page.preload()

    expect(factory).toHaveBeenCalledTimes(1)
  })

  it('does not download until asked', () => {
    const factory = vi.fn(async () => ({ default: () => null }))
    lazyPage(factory)

    expect(factory).not.toHaveBeenCalled()
  })

  it('lets a failed download be tried again', async () => {
    const factory = vi.fn().mockRejectedValueOnce(new Error('offline')).mockResolvedValue({ default: () => null })
    const page = lazyPage(factory)

    await page.preload()
    await page.preload()

    expect(factory).toHaveBeenCalledTimes(2)
  })
})
