import { describe, expect, it } from 'vitest'
import { minorToInput, splitMinor, toMinor } from '@/lib/money'
import { checkPlanRows } from '@/lib/planItems'

describe('toMinor', () => {
  it.each([
    ['250', 25000],
    ['250.5', 25050],
    ['250.05', 25005],
    ['0.99', 99],
    ['1,250.00', 125000],
    [' 10 ', 1000],
  ])('reads %s as %i minor units', (text, minor) => {
    expect(toMinor(text)).toBe(minor)
  })

  it.each(['', '0', '0.00', '-5', '1.234', '12.', '.5', 'abc', '1e3', '9999999999999999999'])('refuses %j', (text) => {
    expect(toMinor(text)).toBeNull()
  })

  it('does no floating point arithmetic on the text', () => {
    // 0.1 + 0.2 style errors cannot happen: 19.99 is exactly 1999.
    expect(toMinor('19.99')).toBe(1999)
    expect(toMinor('1.15')).toBe(115)
  })
})

describe('minorToInput and splitMinor', () => {
  it('round-trips an amount', () => {
    expect(minorToInput(125005)).toBe('1250.05')
    expect(toMinor(minorToInput(125005))).toBe(125005)
    expect(minorToInput(5)).toBe('0.05')
  })

  it('splits so that the parts add up to the total exactly', () => {
    expect(splitMinor(100000, 3)).toEqual([33334, 33333, 33333])
    expect(splitMinor(100001, 4).reduce((sum, part) => sum + part, 0)).toBe(100001)
    expect(splitMinor(10, 3)).toEqual([4, 3, 3])
  })
})

describe('checkPlanRows', () => {
  const rows = (...pairs: [string, string][]) => pairs.map(([amount, due]) => ({ amount, due }))

  it('accepts rows that add up to the fee, in date order', () => {
    const check = checkPlanRows(rows(['400', '2026-12-01'], ['600', '2027-01-01']), 100000)

    expect(check.problems).toEqual([])
    expect(check.differenceMinor).toBe(0)
    expect(check.items).toEqual([
      { amount_minor: 40000, due_on: '2026-12-01' },
      { amount_minor: 60000, due_on: '2027-01-01' },
    ])
  })

  it('refuses rows that do not add up, and says by how much', () => {
    const check = checkPlanRows(rows(['400', '2026-12-01'], ['500', '2027-01-01']), 100000)

    expect(check.items).toBeNull()
    expect(check.differenceMinor).toBe(10000)
    expect(check.problems).toContain('The installments must add up exactly to the course fee.')
  })

  it('refuses a single installment, a missing amount or date, and dates out of order or repeated', () => {
    expect(checkPlanRows(rows(['1000', '2026-12-01']), 100000).problems).toContain('A plan needs at least 2 installments.')
    expect(checkPlanRows(rows(['', '2026-12-01'], ['1000', '2027-01-01']), 100000).problems).toContain('Every installment needs an amount above zero, with at most two decimals.')
    expect(checkPlanRows(rows(['400', ''], ['600', '2027-01-01']), 100000).problems).toContain('Every installment needs a due date.')
    expect(checkPlanRows(rows(['400', '2027-01-01'], ['600', '2026-12-01']), 100000).problems).toContain('Due dates must be in order, each later than the one before.')
    expect(checkPlanRows(rows(['400', '2027-01-01'], ['600', '2027-01-01']), 100000).items).toBeNull()
  })

  it('refuses more than 24 installments', () => {
    const many = Array.from({ length: 25 }, (_, index) => ({ amount: '40', due: `2027-01-${String(index + 1).padStart(2, '0')}` }))

    expect(checkPlanRows(many, 100000).problems).toContain('A plan can have at most 24 installments.')
  })
})
