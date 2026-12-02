import { toMinor } from '@/lib/money'

export interface PlanRow {
  /** What was typed, e.g. "250.00". */
  amount: string
  /** `YYYY-MM-DD`, or empty. */
  due: string
}

export const MIN_ITEMS = 2
export const MAX_ITEMS = 24

export interface PlanCheck {
  /** Sum of the amounts that could be read, in minor units. */
  totalMinor: number
  /** Fee minus total: zero when the plan adds up. */
  differenceMinor: number
  /** Why the plan cannot be saved yet, in plain words. Empty when it can. */
  problems: string[]
  /** The rows as the API wants them, only when there are no problems. */
  items: { amount_minor: number; due_on: string }[] | null
}

/**
 * Checks installment rows the way the API will (contracts section 2): 2 to 24 items, each a positive
 * amount, dates present and strictly increasing, and the amounts adding up to the course fee exactly.
 * The server checks again and has the last word; this only avoids sending what is certain to be refused.
 */
export const checkPlanRows = (rows: PlanRow[], feeMinor: number): PlanCheck => {
  const problems: string[] = []
  const parsed = rows.map((row) => toMinor(row.amount))
  const totalMinor = parsed.reduce<number>((sum, minor) => sum + (minor ?? 0), 0)

  if (rows.length < MIN_ITEMS) problems.push(`A plan needs at least ${MIN_ITEMS} installments.`)
  if (rows.length > MAX_ITEMS) problems.push(`A plan can have at most ${MAX_ITEMS} installments.`)
  if (parsed.some((minor) => minor === null)) problems.push('Every installment needs an amount above zero, with at most two decimals.')
  if (rows.some((row) => !row.due)) problems.push('Every installment needs a due date.')

  const dates = rows.map((row) => row.due).filter(Boolean)
  if (dates.some((date, index) => index > 0 && date <= dates[index - 1])) problems.push('Due dates must be in order, each later than the one before.')

  const differenceMinor = feeMinor - totalMinor
  if (differenceMinor !== 0 && !parsed.some((minor) => minor === null)) {
    problems.push('The installments must add up exactly to the course fee.')
  }

  return {
    totalMinor,
    differenceMinor,
    problems,
    items: problems.length === 0 ? rows.map((row, index) => ({ amount_minor: parsed[index] as number, due_on: row.due })) : null,
  }
}
