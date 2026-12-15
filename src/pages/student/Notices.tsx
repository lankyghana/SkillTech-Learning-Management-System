import { useEffect, useState } from 'react'
import { format, parseISO } from 'date-fns'
import { getResolvedNotices, type ResolvedNotice } from '@/services/studentNotices'
import { useNoticeStore } from '@/store/noticeStore'

// The notices on the student's account (#62), each in full. Bodies are plain text.

const CATEGORIES: Record<string, string> = {
  informational: 'Information',
  academic: 'Academic',
  payment: 'Payment',
  account: 'Your account',
}

const day = (iso: string) => format(parseISO(iso), 'd MMM yyyy')

export const Notices = () => {
  const { status, notices, error, refresh } = useNoticeStore()
  // Resolved notices are history. They are read here only, so the banner and sidebar count, which
  // are about what is still active, never include them. A failure to load them leaves the rest alone.
  const [resolved, setResolved] = useState<ResolvedNotice[]>([])

  // Check again on arrival, so a notice just placed or lifted shows at once.
  useEffect(() => {
    void refresh()
    let current = true
    getResolvedNotices()
      .then((list) => {
        if (current) setResolved(list)
      })
      .catch(() => {
        if (current) setResolved([])
      })
    return () => {
      current = false
    }
  }, [refresh])

  return (
    <div className="flex flex-col gap-5">
      <div>
        <h1 className="text-4xl font-bold tracking-tight text-slate-900 sm:text-[44px] sm:leading-none">Notices</h1>
        <p className="mt-2 max-w-2xl text-[15px] text-slate-600">Messages from SkillTech about your account.</p>
      </div>

      {status === 'idle' || status === 'loading' ? (
        <div aria-busy="true" aria-label="Loading your notices" className="h-[160px] animate-pulse rounded-3xl bg-white" />
      ) : null}

      {status === 'error' ? (
        <div role="alert" className="rounded-3xl border border-red-200 bg-red-50 p-5 text-sm text-red-800">
          <p className="font-semibold">We couldn’t load your notices.</p>
          <p className="mt-1">{error}</p>
          <button type="button" onClick={() => void refresh()} className="mt-3 rounded-full border border-red-300 bg-white px-4 py-2 font-semibold text-red-800 hover:bg-red-100">
            Try again
          </button>
        </div>
      ) : null}

      {status === 'ready' && notices.length === 0 ? (
        <p className="rounded-3xl bg-white p-7 text-[15px] text-slate-600">You have no notices.</p>
      ) : null}

      {notices.map((notice) => (
        <article key={notice.id} aria-labelledby={`notice-${notice.id}`} className="rounded-3xl bg-white p-[22px]">
          <p className="text-xs font-medium uppercase tracking-[0.08em] text-slate-500">{CATEGORIES[notice.category] ?? notice.category}</p>
          <h2 id={`notice-${notice.id}`} className="mt-1 break-words text-xl font-semibold text-slate-900">
            {notice.title}
          </h2>
          <p className="mt-3 whitespace-pre-line break-words text-[15px] text-slate-700">{notice.body}</p>
          <p className="mt-3 text-sm text-slate-500">
            {notice.published_at ? `Posted ${day(notice.published_at)}` : null}
            {notice.expires_at ? ` · Applies until ${day(notice.expires_at)}` : null}
          </p>
        </article>
      ))}

      {resolved.length > 0 ? (
        <section aria-labelledby="resolved-notices" className="mt-3 flex flex-col gap-4">
          <h2 id="resolved-notices" className="text-lg font-semibold text-slate-900">
            Resolved
          </h2>
          {resolved.map((notice) => (
            <article key={notice.id} aria-labelledby={`notice-${notice.id}`} className="rounded-3xl bg-white/70 p-[22px]">
              <p className="text-xs font-medium uppercase tracking-[0.08em] text-slate-500">
                {CATEGORIES[notice.category] ?? notice.category} · Resolved{notice.resolved_at ? ` ${day(notice.resolved_at)}` : ''}
              </p>
              <h3 id={`notice-${notice.id}`} className="mt-1 break-words text-lg font-semibold text-slate-700">
                {notice.title}
              </h3>
              <p className="mt-2 whitespace-pre-line break-words text-[15px] text-slate-600">{notice.body}</p>
            </article>
          ))}
        </section>
      ) : null}
    </div>
  )
}

export default Notices
