import { describe, expect, it } from 'vitest'
import { DURATION_UNITS, durationText, isDurationUnit } from '@/lib/courseDuration'

describe('course duration', () => {
  it('offers minutes, hours, weeks and months', () => {
    expect([...DURATION_UNITS]).toEqual(['minutes', 'hours', 'weeks', 'months'])
    expect(['minutes', 'hours', 'weeks', 'months'].every(isDurationUnit)).toBe(true)
    expect(isDurationUnit('days')).toBe(false)
    expect(isDurationUnit('')).toBe(false)
  })

  it('writes the number and unit, singular for one', () => {
    expect(durationText(40, 'hours')).toBe('40 hours')
    expect(durationText(1, 'hours')).toBe('1 hour')
    expect(durationText(90, 'minutes')).toBe('90 minutes')
    expect(durationText(3, 'months')).toBe('3 months')
    expect(durationText(1, 'weeks')).toBe('1 week')
  })

  it('falls back to the older weeks count only when there is no unit, and ignores zero', () => {
    expect(durationText(null, null, 12)).toBe('12 weeks')
    expect(durationText(40, 'hours', 12)).toBe('40 hours')
    expect(durationText(null, null, 0)).toBeNull()
    expect(durationText(null, null, null)).toBeNull()
    expect(durationText(undefined, undefined)).toBeNull()
  })
})
