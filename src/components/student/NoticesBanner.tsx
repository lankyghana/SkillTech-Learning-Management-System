import { Link } from 'react-router-dom'
import type { StudentNotice } from '@/services/studentNotices'

// Sits above every student page while a notice is on the account (#62), so it is not missed.

export const NoticesBanner = ({ notices }: { notices: StudentNotice[] }) => {
  if (notices.length === 0) return null

  const [latest] = notices
  const heading = notices.length === 1 ? 'You have a notice from SkillTech' : `You have ${notices.length} notices from SkillTech`

  return (
    <section aria-label="Account notices" className="flex flex-col gap-3 rounded-2xl border border-blue-300 bg-blue-50 px-4 py-3 sm:flex-row sm:items-center">
      <span aria-hidden="true" className="hidden h-8 w-8 shrink-0 items-center justify-center rounded-full bg-blue-200 text-sm font-bold text-blue-950 sm:flex">
        i
      </span>
      <p className="min-w-0 flex-1 break-words text-sm text-blue-950">
        <span className="font-semibold">{heading}.</span> {notices.length === 1 ? latest.title : `Latest: ${latest.title}`}
      </p>
      <Link
        to="/dashboard/notices"
        className="inline-flex items-center justify-center rounded-full bg-blue-950 px-4 py-2 text-sm font-semibold text-white transition hover:bg-blue-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-950 focus-visible:ring-offset-2"
      >
        {notices.length === 1 ? 'Read notice' : 'Read notices'}
      </Link>
    </section>
  )
}
