import { durationText } from '@/lib/courseDuration'
import { publicAssetUrl } from '@/utils/assets'
import { formatCurrency } from '@/utils/format'

// Helpers shared by the public Programs pages (catalog and course detail).

export type ProgramCourse = {
  id: string
  title: string
  short_description?: string | null
  description?: string | null
  price?: number | string | null
  price_minor?: number | null
  /** Tagged free by an administrator. A price of 0 alone does not make a course free. */
  is_free?: boolean | null
  currency?: string | null
  duration_weeks?: number | null
  duration_value?: number | null
  duration_unit?: string | null
  thumbnail_url?: string | null
  banner_url?: string | null
  published?: boolean
  status?: string | null
  slug?: string | null
  enrollment_count?: number | null
  start_date?: string | null
  instructor?: { name?: string | null; avatar_url?: string | null } | null
  /** Everyone teaching the course today: name, photo and the bio they chose to show (#77). */
  instructors?: { id: number; name: string; avatar_url: string | null; bio: string | null; role: string }[]
}

export const formatDuration = (course: ProgramCourse): string => {
  return durationText(course.duration_value, course.duration_unit, course.duration_weeks) ?? '—'
}

export const resolvePrice = (course: ProgramCourse): { amount: number; currency?: string } | null => {
  const currency = course.currency ?? undefined

  if (typeof course.price === 'number' && Number.isFinite(course.price)) {
    return { amount: course.price, currency }
  }
  if (typeof course.price === 'string' && course.price.trim() !== '') {
    const parsed = Number(course.price)
    if (Number.isFinite(parsed)) return { amount: parsed, currency }
  }
  if (typeof course.price_minor === 'number' && Number.isFinite(course.price_minor)) {
    return { amount: course.price_minor / 100, currency }
  }
  return null
}

/** What to show as the price: "Free" for a course tagged free, the amount otherwise, or a dash. */
export const priceText = (course: ProgramCourse): string => {
  if (course.is_free) return 'Free'
  const price = resolvePrice(course)
  return price ? formatCurrency(price.amount, price.currency) : '—'
}

export const isPublished = (course: ProgramCourse) => course.published === true || course.status === 'published'

/** "Mon 11 Jan", as the design writes dates. */
export const formatShortDate = (value?: string | null): string | null => {
  if (!value) return null
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return null
  return new Intl.DateTimeFormat('en-GB', { weekday: 'short', day: 'numeric', month: 'short' }).format(date).replace(',', '')
}

/** "11 Jan" for the payment plan tiles. */
export const formatDayMonth = (date: Date): string => new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'short' }).format(date)

const words = ['zero', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten', 'eleven', 'twelve']

export const numberWord = (n: number): string => words[n] ?? String(n)

/** Artwork from the design, used when a course has no thumbnail of its own. */
export const programImage = (course: Pick<ProgramCourse, 'title' | 'thumbnail_url'>): string => {
  if (course.thumbnail_url) return course.thumbnail_url
  const title = course.title.toLowerCase()
  if (/ui|ux|design/.test(title)) return publicAssetUrl('/website/programs/card-uiux.jpg')
  if (/python|data/.test(title)) return publicAssetUrl('/website/programs/card-python.jpg')
  if (/back-?end|api|server/.test(title)) return publicAssetUrl('/website/programs/card-backend.jpg')
  if (/assistant|admin|marketing|business/.test(title)) return publicAssetUrl('/website/programs/card-va.jpg')
  return publicAssetUrl('/website/programs/card-web.jpg')
}

export type ProgramCategory = 'All' | 'Development' | 'Design' | 'Business'

export const PROGRAM_CATEGORIES: ProgramCategory[] = ['All', 'Development', 'Design', 'Business']

/** Courses have no category field yet, so the filter chips match on the title. */
export const matchesCategory = (course: ProgramCourse, category: ProgramCategory): boolean => {
  if (category === 'All') return true
  const title = course.title.toLowerCase()
  if (category === 'Design') return /design|ui|ux|graphic/.test(title)
  if (category === 'Business') return /business|marketing|assistant|management|sales|finance/.test(title)
  return /develop|programming|python|code|coding|web|backend|frontend|stack|data|software|javascript/.test(title)
}
