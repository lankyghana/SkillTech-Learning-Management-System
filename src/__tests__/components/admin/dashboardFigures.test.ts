import { describe, it, expect } from 'vitest'
import { collectionsSeries, compactMoney, isoWeek, monthPeriod, previousMonthToDate, weekPeriods, ymd } from '@/components/admin/dashboard/dashboardFigures'

const totals = (currency: string, successful_minor: number) => ({
  currency,
  successful_count: 1,
  successful_minor,
  pending_count: 0,
  pending_minor: 0,
  failed_count: 0,
  failed_minor: 0,
})

describe('dashboard dates', () => {
  it('formats local dates the way the API takes them', () => {
    expect(ymd(new Date(2026, 0, 5))).toBe('2026-01-05')
  })

  it('gives whole calendar months, including across a year end', () => {
    expect(monthPeriod(new Date(2026, 11, 7))).toEqual({ from: '2026-12-01', to: '2026-12-31', label: 'December' })
    expect(monthPeriod(new Date(2026, 0, 15), -1)).toEqual({ from: '2025-12-01', to: '2025-12-31', label: 'December' })
    expect(monthPeriod(new Date(2028, 1, 10))).toMatchObject({ from: '2028-02-01', to: '2028-02-29' })
  })

  it('numbers weeks as ISO weeks', () => {
    expect(isoWeek(new Date(2026, 11, 7))).toBe(50)
    expect(isoWeek(new Date(2026, 0, 1))).toBe(1)
    expect(isoWeek(new Date(2027, 0, 1))).toBe(53)
  })

  it('gives seven Monday-to-Sunday weeks, oldest first, the last being this week', () => {
    const weeks = weekPeriods(new Date(2026, 11, 9), 7)

    expect(weeks).toHaveLength(7)
    expect(weeks[6]).toMatchObject({ from: '2026-12-07', to: '2026-12-13', label: 'W50', current: true })
    expect(weeks[0]).toMatchObject({ from: '2026-10-26', to: '2026-11-01', label: 'W44', current: false })
    expect(weeks.filter((week) => week.current)).toHaveLength(1)
  })

  it('treats a Sunday as the end of its own week', () => {
    expect(weekPeriods(new Date(2026, 11, 13), 1)[0]).toMatchObject({ from: '2026-12-07', to: '2026-12-13' })
  })
})

describe('previousMonthToDate', () => {
  it('sets a part-finished month against the same days of the month before', () => {
    expect(previousMonthToDate(new Date(2026, 11, 7))).toEqual({ from: '2026-11-01', to: '2026-11-07', label: '1–7 November' })
  })

  it('uses the whole month when the day reaches the end of the month before', () => {
    expect(previousMonthToDate(new Date(2026, 11, 30))).toEqual({ from: '2026-11-01', to: '2026-11-30', label: 'November' })
    expect(previousMonthToDate(new Date(2026, 11, 31))).toEqual({ from: '2026-11-01', to: '2026-11-30', label: 'November' })
  })

  it('stops at the end of a shorter month, and crosses the year end', () => {
    expect(previousMonthToDate(new Date(2026, 2, 31))).toEqual({ from: '2026-02-01', to: '2026-02-28', label: 'February' })
    expect(previousMonthToDate(new Date(2027, 0, 12))).toEqual({ from: '2026-12-01', to: '2026-12-12', label: '1–12 December' })
  })
})

describe('collectionsSeries', () => {
  const weeks = weekPeriods(new Date(2026, 11, 7), 3)

  it('uses the currency with the most money overall and flags the others', () => {
    const series = collectionsSeries(weeks, [[totals('USD', 100)], [totals('GHS', 900), totals('USD', 50)], []])

    expect(series.currency).toBe('GHS')
    expect(series.otherCurrencies).toBe(true)
    expect(series.weeks.map((week) => week.minor)).toEqual([0, 900, 0])
  })

  it('has no currency when nothing was confirmed', () => {
    const series = collectionsSeries(weeks, [[], [], []])

    expect(series.currency).toBeNull()
    expect(series.weeks.every((week) => week.minor === 0)).toBe(true)
  })
})

describe('compactMoney', () => {
  it.each([
    [18_600_000, 'GHS 186k'],
    [2_380_000, 'GHS 23.8k'],
    [85_000, 'GHS 850'],
    [150_000_000, 'GHS 1.5M'],
  ])('shows %i minor units as %s', (minor, expected) => {
    expect(compactMoney(minor, 'GHS')).toBe(expected)
  })
})
