import { describe, expect, it } from 'vitest'
import { priceText } from '@/components/website/programs/programData'

describe('priceText', () => {
  it('says Free only for a course tagged free', () => {
    expect(priceText({ id: '1', title: 'A', price: 0, is_free: true })).toBe('Free')
  })

  it('shows the amount for a priced course, and 0 is not free without the tag', () => {
    expect(priceText({ id: '1', title: 'A', price: 300, currency: 'GHS', is_free: false })).toMatch(/300/)
    expect(priceText({ id: '1', title: 'A', price: 0, currency: 'GHS' })).not.toBe('Free')
  })

  it('shows a dash when there is no price at all', () => {
    expect(priceText({ id: '1', title: 'A' })).toBe('\u2014')
  })
})
