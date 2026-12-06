import { Link } from 'react-router-dom'
import { format, parseISO } from 'date-fns'
import type { StudentRestriction } from '@/services/studentRestrictions'

// The yellow strip from the Figma "Access paused" screen (#63). It sits above every student page
// while a course is paused, says which one, and that everything else keeps working.

const pausedSince = (restrictions: StudentRestriction[]) => {
  const dates = restrictions.map((r) => r.paused_since).filter((d): d is string => !!d).sort()
  return dates.length === restrictions.length && dates[0] ? ` since ${format(parseISO(dates[0]), 'd MMM')}` : ''
}

export const AccessPausedBanner = ({ restrictions }: { restrictions: StudentRestriction[] }) => {
  if (restrictions.length === 0) return null

  const what = restrictions.length === 1 ? restrictions[0].course_title : `${restrictions.length} courses`

  return (
    <div role="status" className="flex flex-col gap-3 rounded-2xl border border-amber-300 bg-amber-50 px-4 py-3 sm:flex-row sm:items-center">
      <span aria-hidden="true" className="hidden h-8 w-8 shrink-0 items-center justify-center rounded-full bg-amber-200 text-sm font-bold text-amber-900 sm:flex">
        !
      </span>
      <p className="flex-1 text-sm text-amber-950">
        <span className="font-semibold">
          Learning access to {what} {restrictions.length === 1 ? 'is' : 'are'} paused{pausedSince(restrictions)}.
        </span>{' '}
        Your other courses, payments and profile still work.
      </p>
      <Link
        to="/dashboard/access"
        className="inline-flex items-center justify-center rounded-full bg-amber-900 px-4 py-2 text-sm font-semibold text-white transition hover:bg-amber-950 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-amber-900 focus-visible:ring-offset-2"
      >
        See why
      </Link>
    </div>
  )
}
