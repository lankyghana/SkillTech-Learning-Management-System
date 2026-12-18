// How long a course runs: a number and a unit an administrator chooses on the curriculum screen
// (minutes, hours, weeks or months). The older `duration_weeks` count is only a fallback for a course
// that was never given a unit; the server leaves it at 0 for a length in hours or minutes.

export const DURATION_UNITS = ['minutes', 'hours', 'weeks', 'months'] as const

export type DurationUnit = (typeof DURATION_UNITS)[number]

export const isDurationUnit = (value: string): value is DurationUnit => (DURATION_UNITS as readonly string[]).includes(value)

const plural = (count: number, unit: string) => `${count} ${count === 1 ? unit.replace(/s$/, '') : unit}`

/** "1 hour", "40 hours", "12 weeks"; the weeks count when there is no unit; null when nothing is known. */
export const durationText = (value: number | null | undefined, unit: string | null | undefined, weeks?: number | null): string | null => {
  const cleanUnit = (unit ?? '').trim()
  if (typeof value === 'number' && Number.isFinite(value) && value > 0 && cleanUnit) return plural(value, cleanUnit)
  if (typeof weeks === 'number' && Number.isFinite(weeks) && weeks > 0) return plural(weeks, 'weeks')
  return null
}
