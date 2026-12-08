import { useEffect, useState, type ReactNode } from 'react'
import { Link } from 'react-router-dom'
import clsx from 'clsx'
import { format } from 'date-fns'
import { PortalIcon } from '@/components/layouts/portal/PortalAssets'
import { shortDate } from '@/pages/student/dashboard/dates'
import { getStudentAnnouncements, type StudentAnnouncement } from '@/services/studentAnnouncements'
import { publicAssetUrl } from '@/utils/assets'

// Cards for the student dashboard, laid out after the Figma "Student / Dashboard" screen.

export type CourseRow = {
  courseId: string
  title: string
  enrolledAt: string | null
  progress: number
  balanceOwed: boolean
}

export type DueItem = { id: string; title: string; dueAt: Date; courseTitle?: string }

export type NextSession = { id: string; title: string; courseId: string; courseTitle: string; scheduledAt: Date }

const card = 'rounded-3xl bg-white p-[22px]'
const cardTitle = 'text-[17px] font-semibold text-slate-900'

const pillLink =
  'inline-flex items-center gap-1 rounded-full border border-blue-950 px-3 py-[5px] text-xs font-medium text-blue-950 transition hover:bg-blue-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary'

/* ------------------------------------------------------------------ Stats */

type StatCardProps = {
  label: string
  value: ReactNode
  note: string
  to: string
  highlight?: boolean
}

export const StatCard = ({ label, value, note, to, highlight }: StatCardProps) => (
  <div className={clsx('relative flex flex-col gap-2.5 overflow-hidden rounded-3xl p-[22px]', highlight ? 'bg-primary text-white' : 'bg-white text-slate-900')}>
    {highlight ? (
      <img src={publicAssetUrl('/portal/texture-rings.svg')} alt="" aria-hidden="true" className="pointer-events-none absolute -left-[37px] -top-[34px] h-[200px] w-[300px] max-w-none" />
    ) : null}
    <div className="relative flex items-center gap-3">
      <p className="flex-1 text-base font-semibold">{label}</p>
      <Link
        to={to}
        aria-label={`Open ${label.toLowerCase()}`}
        className={clsx(
          'flex h-10 w-10 shrink-0 items-center justify-center rounded-full transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2',
          highlight ? 'bg-white text-primary hover:bg-blue-50' : 'border border-slate-900 text-slate-900 hover:bg-slate-50'
        )}
      >
        <PortalIcon name="upright" size={18} />
      </Link>
    </div>
    <p className="relative text-[52px] font-bold leading-none tracking-[-0.03em]">{value}</p>
    <div className="relative flex items-center gap-2">
      <span className={clsx('rounded-md border px-1 py-px', highlight ? 'border-blue-100 text-blue-100' : 'border-primary text-primary')}>
        <PortalIcon name="up" size={12} />
      </span>
      <p className={clsx('text-xs', highlight ? 'text-blue-100' : 'text-primary')}>{note}</p>
    </div>
  </div>
)

/* ----------------------------------------------------------- Announcements */

const PREVIEW_LENGTH = 180

const AnnouncementItem = ({ item }: { item: StudentAnnouncement }) => {
  const [expanded, setExpanded] = useState(false)
  const long = item.content.length > PREVIEW_LENGTH
  const published = item.published_at ? new Date(item.published_at) : null

  return (
    <li className="rounded-2xl bg-slate-50 px-4 py-3">
      <p className="break-words text-sm font-semibold text-slate-900">{item.title}</p>
      <p className="mt-0.5 text-[11px] text-slate-600">
        {item.audience_name ?? 'SkillTech'}
        {published && !Number.isNaN(published.getTime()) ? ` · ${shortDate(published)}` : ''}
      </p>
      <p className="mt-1.5 whitespace-pre-line break-words text-[13px] text-slate-700">
        {long && !expanded ? `${item.content.slice(0, PREVIEW_LENGTH).trimEnd()}…` : item.content}
      </p>
      {long ? (
        <button
          type="button"
          aria-expanded={expanded}
          onClick={() => setExpanded((value) => !value)}
          className="mt-1 text-xs font-semibold text-blue-950 underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
        >
          {expanded ? 'Show less' : 'Read more'}
        </button>
      ) : null}
    </li>
  )
}

/** Loads on its own, so a failure here never hides the rest of the dashboard (#40). */
export const AnnouncementsCard = () => {
  const [items, setItems] = useState<StudentAnnouncement[] | null>(null)
  const [failed, setFailed] = useState(false)
  const [attempt, setAttempt] = useState(0)

  useEffect(() => {
    let current = true
    setFailed(false)
    getStudentAnnouncements()
      .then((result) => current && setItems(result))
      .catch(() => current && setFailed(true))
    return () => {
      current = false
    }
  }, [attempt])

  return (
    <section aria-label="Announcements" aria-busy={!failed && items === null} className={clsx(card, 'flex flex-col gap-3.5')}>
      <p className={cardTitle}>Announcements</p>
      {failed ? (
        <div role="alert" className="text-sm text-red-700">
          We couldn’t load your announcements.{' '}
          <button type="button" onClick={() => setAttempt((value) => value + 1)} className="font-semibold underline">
            Reload
          </button>
        </div>
      ) : items === null ? (
        <p className="text-sm text-slate-600">Loading…</p>
      ) : items.length === 0 ? (
        <div className="flex flex-1 flex-col items-center justify-center gap-2 rounded-2xl bg-slate-50 px-6 py-10 text-center">
          <PortalIcon name="note" size={28} className="text-slate-400" />
          <p className="text-sm font-semibold text-slate-900">No announcements yet</p>
          <p className="max-w-xs text-xs text-slate-600">Updates from your instructors and the SkillTech team will appear here.</p>
        </div>
      ) : (
        <ul className="flex max-h-[340px] flex-col gap-2.5 overflow-y-auto">
          {items.map((item) => (
            <AnnouncementItem key={item.id} item={item} />
          ))}
        </ul>
      )}
    </section>
  )
}

/* ----------------------------------------------------------------- Next up */

export const NextUpCard = ({ session }: { session: NextSession | null }) => (
  <section aria-label="Next up" className={clsx(card, 'flex flex-col gap-3.5')}>
    <p className={cardTitle}>Next up</p>
    {session ? (
      <>
        <p className="text-[26px] font-bold leading-[1.1] tracking-[-0.01em] text-primary">Live session: {session.title}</p>
        <p className="text-[13px] text-slate-600">
          {format(session.scheduledAt, 'EEE d MMM, HH:mm')} · {session.courseTitle}
        </p>
        <div className="flex-1" />
        <Link
          to={`/dashboard/courses/${session.courseId}/session/${session.id}`}
          className="flex w-full items-center justify-center gap-2.5 rounded-full bg-blue-950 px-5 py-3.5 text-[15px] font-semibold text-white transition hover:bg-blue-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2"
        >
          <PortalIcon name="video" size={18} />
          Join session
        </Link>
      </>
    ) : (
      <>
        <p className="text-[22px] font-bold leading-[1.15] text-slate-900">No live sessions scheduled</p>
        <p className="text-[13px] text-slate-600">Your next session will appear here as soon as your instructor schedules it.</p>
      </>
    )}
  </section>
)

/* ---------------------------------------------------------------- Due soon */

const DUE_TONES = ['bg-blue-50 text-primary', 'bg-purple-50 text-purple-600', 'bg-green-50 text-green-600', 'bg-amber-50 text-amber-600', 'bg-blue-100 text-blue-950']

export const DueSoonCard = ({ items, failed }: { items: DueItem[]; failed: boolean }) => (
  <section aria-label="Due soon" className={clsx(card, 'flex flex-col gap-3')}>
    <div className="flex items-center gap-3">
      <p className={clsx(cardTitle, 'flex-1')}>Due soon</p>
      <Link to="/dashboard/assignments" className={pillLink}>
        View all
      </Link>
    </div>
    {failed ? (
      <p role="alert" className="text-sm text-red-700">
        We couldn’t load your deadlines.
      </p>
    ) : items.length === 0 ? (
      <p className="text-sm text-slate-600">Nothing due in the next two weeks.</p>
    ) : (
      <ul className="flex flex-col gap-3">
        {items.map((item, index) => (
          <li key={item.id}>
            <Link to={`/dashboard/assignments/${item.id}`} className="flex items-center gap-3 rounded-2xl transition hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
              <span className={clsx('flex h-[46px] w-[46px] shrink-0 items-center justify-center rounded-[14px]', DUE_TONES[index % DUE_TONES.length])}>
                <PortalIcon name="clip" size={24} />
              </span>
              <span className="min-w-0 flex-1">
                <span className="block truncate text-sm font-medium text-slate-900">{item.title}</span>
                <span className="block text-[11px] text-slate-600">Due {shortDate(item.dueAt)}</span>
              </span>
            </Link>
          </li>
        ))}
      </ul>
    )}
  </section>
)

/* -------------------------------------------------------------- My courses */

const statusOf = (course: CourseRow) =>
  course.progress >= 100
    ? { label: 'Completed', className: 'bg-green-50 text-green-600' }
    : course.progress > 0
      ? { label: 'In progress', className: 'bg-blue-50 text-primary' }
      : { label: 'Not started', className: 'bg-slate-100 text-slate-700' }

const initialsOf = (title: string) =>
  title
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((word) => word.charAt(0).toUpperCase())
    .join('')

export const MyCoursesCard = ({ courses }: { courses: CourseRow[] }) => (
  <section aria-label="My courses" className={clsx(card, 'flex flex-col gap-3.5')}>
    <div className="flex items-center gap-3">
      <p className={clsx(cardTitle, 'flex-1')}>My courses</p>
      <Link to="/courses" className={pillLink}>
        <PortalIcon name="plus" size={14} />
        Enrol
      </Link>
    </div>
    <ul className="flex flex-col gap-3">
      {courses.map((course) => {
        const status = statusOf(course)
        return (
          <li key={course.courseId}>
            <Link to={`/dashboard/courses/${course.courseId}`} className="flex items-center gap-3 rounded-2xl transition hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
              <span aria-hidden="true" className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-slate-100 text-sm font-semibold text-slate-600">
                {initialsOf(course.title)}
              </span>
              <span className="min-w-0 flex-1">
                <span className="block truncate text-sm font-semibold text-slate-900">{course.title}</span>
                <span className="block text-xs text-slate-600">
                  {course.balanceOwed ? 'Balance outstanding' : course.enrolledAt ? `Enrolled ${shortDate(new Date(course.enrolledAt))}` : 'Enrolled'}
                  {` · ${course.progress}% complete`}
                </span>
              </span>
              <span className={clsx('shrink-0 rounded-full px-2.5 py-1 text-xs font-medium', status.className)}>{status.label}</span>
            </Link>
          </li>
        )
      })}
    </ul>
  </section>
)

/* ----------------------------------------------------------- Progress gauge */

const GAUGE_SWEEP = 260
const GAUGE_RADIUS = 92
const polar = (angle: number) => {
  const rad = ((angle - 90) * Math.PI) / 180
  return { x: 160 + GAUGE_RADIUS * Math.cos(rad), y: 118 + GAUGE_RADIUS * Math.sin(rad) }
}
const arc = (from: number, to: number) => {
  const start = polar(from)
  const end = polar(to)
  const large = to - from > 180 ? 1 : 0
  return `M ${start.x} ${start.y} A ${GAUGE_RADIUS} ${GAUGE_RADIUS} 0 ${large} 1 ${end.x} ${end.y}`
}

export const ProgressGaugeCard = ({ courses }: { courses: CourseRow[] }) => {
  const average = courses.length ? Math.round(courses.reduce((sum, c) => sum + c.progress, 0) / courses.length) : 0
  const startAngle = -GAUGE_SWEEP / 2
  const filledTo = startAngle + (GAUGE_SWEEP * Math.min(100, Math.max(0, average))) / 100
  const counts = {
    completed: courses.filter((c) => c.progress >= 100).length,
    inProgress: courses.filter((c) => c.progress > 0 && c.progress < 100).length,
    notStarted: courses.filter((c) => c.progress <= 0).length,
  }

  return (
    <section aria-label="Course progress" className={clsx(card, 'flex flex-col items-center gap-3.5')}>
      <p className={cardTitle}>Course progress</p>
      <svg viewBox="0 0 320 210" className="h-auto w-full max-w-[320px]" role="img" aria-label={`Average progress ${average}%`}>
        <defs>
          <pattern id="gauge-hatch" width="8" height="8" patternUnits="userSpaceOnUse" patternTransform="rotate(45)">
            <rect width="8" height="8" fill="#e2e8f0" />
            <line x1="0" y1="0" x2="0" y2="8" stroke="#94a3b8" strokeWidth="3" />
          </pattern>
        </defs>
        <path d={arc(startAngle, startAngle + GAUGE_SWEEP)} fill="none" stroke="url(#gauge-hatch)" strokeWidth="38" strokeLinecap="round" />
        {average > 0 ? <path d={arc(startAngle, filledTo)} fill="none" stroke="#2563eb" strokeWidth="38" strokeLinecap="round" /> : null}
        <text x="160" y="128" textAnchor="middle" className="fill-slate-900 font-portal text-[46px] font-semibold">
          {average}%
        </text>
        <text x="160" y="156" textAnchor="middle" className="fill-slate-600 font-portal text-[12px]">
          Average progress
        </text>
      </svg>
      <div className="flex flex-wrap justify-center gap-3 text-xs text-slate-600">
        <span className="flex items-center gap-1.5">
          <span className="h-3 w-3 rounded-full bg-primary" aria-hidden="true" />
          Completed ({counts.completed})
        </span>
        <span className="flex items-center gap-1.5">
          <span className="h-3 w-3 rounded-full bg-blue-950" aria-hidden="true" />
          In progress ({counts.inProgress})
        </span>
        <span className="flex items-center gap-1.5">
          <span className="h-3 w-3 rounded-full border border-slate-400 bg-slate-200" aria-hidden="true" />
          Not started ({counts.notStarted})
        </span>
      </div>
    </section>
  )
}

/* -------------------------------------------------------------- Focus timer */

const FOCUS_SECONDS = 25 * 60

const clock = (seconds: number) => {
  const h = Math.floor(seconds / 3600)
  const m = Math.floor((seconds % 3600) / 60)
  const s = seconds % 60
  return [h, m, s].map((part) => String(part).padStart(2, '0')).join(':')
}

export const FocusTimerCard = ({ label }: { label: string }) => {
  const [remaining, setRemaining] = useState(FOCUS_SECONDS)
  const [running, setRunning] = useState(false)

  useEffect(() => {
    if (!running) return
    const timer = window.setInterval(() => {
      setRemaining((value) => {
        if (value <= 1) {
          setRunning(false)
          return 0
        }
        return value - 1
      })
    }, 1000)
    return () => window.clearInterval(timer)
  }, [running])

  const stop = () => {
    setRunning(false)
    setRemaining(FOCUS_SECONDS)
  }

  return (
    <section aria-label="Focus timer" className="relative flex min-h-[260px] flex-col gap-2.5 overflow-hidden rounded-3xl bg-blue-950 p-[22px] text-white">
      <img src={publicAssetUrl('/portal/texture-swirl.svg')} alt="" aria-hidden="true" className="pointer-events-none absolute left-5 top-[27px] h-80 w-80 max-w-none" />
      <p className="relative text-[17px] font-semibold">Focus timer</p>
      <div className="flex-1" />
      <p className="relative font-portal-mono text-[44px] font-medium tracking-[-0.02em]" aria-live="polite" aria-atomic="true" role="timer">
        {clock(remaining)}
      </p>
      <p className="relative text-[13px] text-blue-100">{remaining === 0 ? 'Session done. Take a short break.' : label}</p>
      <div className="relative flex gap-2.5 pt-1.5">
        <button
          type="button"
          onClick={() => (remaining === 0 ? (setRemaining(FOCUS_SECONDS), setRunning(true)) : setRunning((value) => !value))}
          aria-label={running ? 'Pause focus timer' : 'Start focus timer'}
          className="flex h-11 w-11 items-center justify-center rounded-full bg-white transition hover:bg-blue-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white focus-visible:ring-offset-2 focus-visible:ring-offset-blue-950"
        >
          {running ? (
            <span className="flex gap-1" aria-hidden="true">
              <span className="h-3.5 w-1 rounded-[1px] bg-blue-950" />
              <span className="h-3.5 w-1 rounded-[1px] bg-blue-950" />
            </span>
          ) : (
            <span aria-hidden="true" className="ml-0.5 h-0 w-0 border-y-[7px] border-l-[11px] border-y-transparent border-l-blue-950" />
          )}
        </button>
        <button
          type="button"
          onClick={stop}
          aria-label="Stop and reset focus timer"
          className="flex h-11 w-11 items-center justify-center rounded-full bg-red-600 transition hover:bg-red-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white focus-visible:ring-offset-2 focus-visible:ring-offset-blue-950"
        >
          <span aria-hidden="true" className="h-3.5 w-3.5 rounded-[3px] bg-white" />
        </button>
      </div>
    </section>
  )
}
