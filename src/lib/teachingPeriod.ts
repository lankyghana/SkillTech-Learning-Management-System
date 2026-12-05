// Wording for an instructor assignment period (#37), as in the Figma "Cohorts & courses" table:
// "14 Sep to 18 Dec", or "From 11 Jan" when it has no end. The year is shown only when a date is
// not in the current year, so most rows stay short.

const parseDay = (day: string): Date | null => {
  const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(day)
  if (!match) return null
  return new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3]))
}

// Fixed three-letter names, as in the design: browsers differ ("Sep" or "Sept").
const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']

/** "14 Sep", or "14 Sep 2027" outside the current year. */
export const formatDay = (day: string, today: Date = new Date()): string => {
  const date = parseDay(day)
  if (!date) return day
  const label = `${date.getDate()} ${MONTHS[date.getMonth()]}`
  return date.getFullYear() === today.getFullYear() ? label : `${label} ${date.getFullYear()}`
}

/** "14 Sep to 18 Dec", or "From 11 Jan" when open-ended. */
export const formatTeachingPeriod = (startsOn: string, endsOn: string | null | undefined, today: Date = new Date()): string =>
  endsOn ? `${formatDay(startsOn, today)} to ${formatDay(endsOn, today)}` : `From ${formatDay(startsOn, today)}`

/** Today as YYYY-MM-DD in local time, for date inputs. */
export const localToday = (): string => {
  const now = new Date()
  return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`
}
