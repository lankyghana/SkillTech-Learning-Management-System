import { formatCurrency } from '@/utils/format'

/** An amount in minor units (100 = 1.00) shown in its own currency. */
export const formatMinor = (minor: number, currency: string): string => formatCurrency(minor / 100, currency)

/**
 * Typed money ("1250", "1,250.5", "0.99") as an integer in minor units, or null when it is not a
 * positive amount with at most two decimals. Done on the text, never on a float.
 */
export const toMinor = (input: string): number | null => {
  const text = input.trim().replace(/,/g, '')
  const match = /^(\d+)(?:\.(\d{1,2}))?$/.exec(text)
  if (!match) return null

  const minor = Number(match[1]) * 100 + Number((match[2] ?? '').padEnd(2, '0'))
  return Number.isSafeInteger(minor) && minor > 0 ? minor : null
}

/** Minor units as editable text: 125000 becomes "1250.00". */
export const minorToInput = (minor: number): string => `${Math.floor(minor / 100)}.${String(minor % 100).padStart(2, '0')}`

/** Splits an amount into `count` parts that add up to it exactly; the first parts take the odd minor units. */
export const splitMinor = (total: number, count: number): number[] => {
  const base = Math.floor(total / count)
  const extra = total - base * count
  return Array.from({ length: count }, (_, index) => base + (index < extra ? 1 : 0))
}
