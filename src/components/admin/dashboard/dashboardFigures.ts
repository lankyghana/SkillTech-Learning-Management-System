// Dates and money for the admin dashboard. Pure functions, so they can be tested without a screen.
//
// Money is never added across currencies: every list here keeps one entry per currency.
import type { Figure } from '@/components/admin/StatCard'
import { formatMinor } from '@/lib/money'
import type { CollectedTotals, OutstandingTotals } from '@/types/adminApi'

const pad = (value: number) => String(value).padStart(2, '0')

/** A local date as "2026-12-07", the form the API's `from` and `to` take. */
export const ymd = (date: Date) => `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`

export interface Period {
  from: string
  to: string
  /** "November", for sentences. */
  label: string
}

/** A whole calendar month, `offset` months from the one `now` is in (0 this month, -1 last month). */
export const monthPeriod = (now: Date, offset = 0): Period => {
  const start = new Date(now.getFullYear(), now.getMonth() + offset, 1)
  const end = new Date(start.getFullYear(), start.getMonth() + 1, 0)
  return { from: ymd(start), to: ymd(end), label: start.toLocaleDateString('en-GB', { month: 'long' }) }
}

/**
 * Last month up to the same day of the month as `now`, so a part-finished month is set against the
 * same number of days (1–7 November against 1–7 December), not against a whole month.
 */
export const previousMonthToDate = (now: Date): Period => {
  const whole = monthPeriod(now, -1)
  const lastDay = Number(whole.to.slice(8))
  const day = Math.min(now.getDate(), lastDay)
  if (day === lastDay) return whole

  return { from: whole.from, to: `${whole.to.slice(0, 8)}${pad(day)}`, label: `1–${day} ${whole.label}` }
}

/** ISO week number, so the chart's "W49" matches the calendar people use. */
export const isoWeek = (date: Date) => {
  const day = new Date(Date.UTC(date.getFullYear(), date.getMonth(), date.getDate()))
  day.setUTCDate(day.getUTCDate() + 4 - (day.getUTCDay() || 7))
  const yearStart = Date.UTC(day.getUTCFullYear(), 0, 1)
  return Math.ceil(((day.getTime() - yearStart) / 86_400_000 + 1) / 7)
}

export interface WeekPeriod extends Period {
  week: number
  /** The week that `now` is in. It is not over yet, so its figure is still growing. */
  current: boolean
}

/** The last `count` weeks, Monday to Sunday, oldest first, the last being this week. */
export const weekPeriods = (now: Date, count = 7): WeekPeriod[] => {
  const monday = new Date(now.getFullYear(), now.getMonth(), now.getDate() - ((now.getDay() + 6) % 7))

  return Array.from({ length: count }, (_, index) => {
    const back = count - 1 - index
    const start = new Date(monday.getFullYear(), monday.getMonth(), monday.getDate() - back * 7)
    const end = new Date(start.getFullYear(), start.getMonth(), start.getDate() + 6)
    return { from: ymd(start), to: ymd(end), label: `W${isoWeek(start)}`, week: isoWeek(start), current: back === 0 }
  })
}

const compactNumber = new Intl.NumberFormat('en-GB', { notation: 'compact', maximumFractionDigits: 1 })

/** "GHS 186k": short enough for a card. The exact amount is kept for the title and screen readers. */
export const compactMoney = (minor: number, currency: string) => `${currency} ${compactNumber.format(minor / 100).replace('K', 'k')}`

const successful = (totals: CollectedTotals[]) =>
  totals.filter((entry) => entry.currency && entry.successful_minor > 0).sort((a, b) => b.successful_minor - a.successful_minor)

/**
 * "Confirmed" for a month: successful payments only, in each currency, with the change on the
 * month before for the biggest currency. Payments are counted by the day they were started.
 */
export const confirmedFigure = (current: CollectedTotals[], previous: CollectedTotals[], month: string, previousMonth: string): Figure => {
  const lines = successful(current)
  if (lines.length === 0) return { status: 'ready', value: 0, hint: `Nothing confirmed in ${month} yet` }

  const [lead] = lines
  const before = previous.find((entry) => entry.currency === lead.currency)?.successful_minor ?? 0
  const where = lines.length > 1 ? `${lead.currency}: ` : ''
  let hint: string
  let trend: 'up' | 'down' | undefined
  if (before <= 0) {
    hint = `${where}nothing confirmed in ${previousMonth}`
  } else {
    const change = Math.round(((lead.successful_minor - before) / before) * 100)
    hint = `${where}${change > 0 ? `up ${change}%` : change < 0 ? `down ${Math.abs(change)}%` : 'level'} on ${previousMonth}`
    trend = change > 0 ? 'up' : change < 0 ? 'down' : undefined
  }

  return {
    status: 'money',
    lines: lines.map((entry) => ({
      currency: entry.currency,
      compact: compactMoney(entry.successful_minor, entry.currency),
      exact: formatMinor(entry.successful_minor, entry.currency),
    })),
    hint: hint.charAt(0).toUpperCase() + hint.slice(1),
    trend,
  }
}

/**
 * "Overdue": what students owe on enrolments whose payment deadline has passed, by currency.
 * This is the enrolment-level report, not the installment list, so the two can differ.
 */
export const overdueFigure = (outstanding: OutstandingTotals[]): Figure => {
  const lines = outstanding.filter((entry) => entry.currency && entry.overdue_minor > 0).sort((a, b) => b.overdue_minor - a.overdue_minor)
  const enrolments = outstanding.reduce((sum, entry) => sum + (entry.overdue_enrolments > 0 ? entry.overdue_enrolments : 0), 0)

  if (enrolments === 0 && lines.length === 0) return { status: 'ready', value: 0, hint: 'No enrolments past their payment deadline' }

  return {
    status: 'money',
    tone: 'alert',
    lines: lines.map((entry) => ({
      currency: entry.currency,
      compact: compactMoney(entry.overdue_minor, entry.currency),
      exact: formatMinor(entry.overdue_minor, entry.currency),
    })),
    hint: `${enrolments.toLocaleString('en-GB')} ${enrolments === 1 ? 'enrolment' : 'enrolments'} past their deadline`,
  }
}

export interface WeekTotal extends WeekPeriod {
  minor: number
}

export interface CollectionsSeries {
  currency: string | null
  weeks: WeekTotal[]
  /** True when payments came in in more than one currency, so the chart shows only the biggest. */
  otherCurrencies: boolean
}

/** One bar per week, in the currency with the most confirmed money over the whole period. */
export const collectionsSeries = (weeks: WeekPeriod[], totals: CollectedTotals[][]): CollectionsSeries => {
  const sums = new Map<string, number>()
  totals.forEach((week) => week.forEach((entry) => entry.currency && sums.set(entry.currency, (sums.get(entry.currency) ?? 0) + entry.successful_minor)))

  const ranked = [...sums.entries()].filter(([, minor]) => minor > 0).sort((a, b) => b[1] - a[1])
  const currency = ranked[0]?.[0] ?? null

  return {
    currency,
    otherCurrencies: ranked.length > 1,
    weeks: weeks.map((week, index) => ({
      ...week,
      minor: currency ? (totals[index]?.find((entry) => entry.currency === currency)?.successful_minor ?? 0) : 0,
    })),
  }
}
