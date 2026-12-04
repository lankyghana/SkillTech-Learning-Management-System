import { format } from 'date-fns'

/** Short dashboard date, e.g. "Thu 26 Nov". */
export const shortDate = (date: Date) => format(date, 'EEE d MMM')
