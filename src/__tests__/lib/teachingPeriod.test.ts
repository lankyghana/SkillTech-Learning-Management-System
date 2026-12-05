import { describe, it, expect } from 'vitest'
import { formatDay, formatTeachingPeriod } from '@/lib/teachingPeriod'

const today = new Date(2026, 11, 5)

describe('teaching period wording', () => {
  it('uses short month names and leaves out the current year', () => {
    expect(formatDay('2026-09-14', today)).toBe('14 Sep')
    expect(formatDay('2027-01-11', today)).toBe('11 Jan 2027')
  })

  it('reads "X to Y", or "From X" with no end', () => {
    expect(formatTeachingPeriod('2026-09-14', '2026-12-18', today)).toBe('14 Sep to 18 Dec')
    expect(formatTeachingPeriod('2026-01-11', null, today)).toBe('From 11 Jan')
  })

  it('keeps a value it cannot read as it is', () => {
    expect(formatDay('soon', today)).toBe('soon')
  })
})
