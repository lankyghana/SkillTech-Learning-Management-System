import { Link } from 'react-router-dom'
import clsx from 'clsx'
import { addMinutes, format, isSameDay, parseISO } from 'date-fns'
import { PortalAvatar, PortalIcon } from '@/components/layouts/portal/PortalAssets'
import { shortDate } from '@/pages/student/dashboard/dates'
import type { DashboardDeadline, DashboardSession, QueuedSubmission } from '@/services/instructorDashboard'
import type { InstructorCourse } from '@/services/instructorCourses'

// Cards for the instructor dashboard, laid out after the Figma "Instructor / Dashboard" screen.
// The stat cards come from the student dashboard, which uses the same design.

const card = 'rounded-3xl bg-white p-[22px]'
const cardTitle = 'text-[17px] font-semibold text-slate-900'
const pillLink =
  'inline-flex items-center gap-1 rounded-full border border-blue-950 px-3 py-[5px] text-xs font-medium text-blue-950 transition hover:bg-blue-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary'

const plural = (count: number, word: string) => `${count} ${word}${count === 1 ? '' : 's'}`

/* ---------------------------------------------------- Submissions this week */

const DAY_LETTERS = ['S', 'M', 'T', 'W', 'T', 'F', 'S']
const BAR_AREA = 196

export const SubmissionsWeekCard = ({ days, today = new Date() }: { days: { date: string; count: number }[]; today?: Date }) => {
  const total = days.reduce((sum, day) => sum + day.count, 0)
  const todayKey = format(today, 'yyyy-MM-dd')
  const max = Math.max(1, ...days.map((day) => day.count))
  const busiest = days.reduce((best, day) => (day.count > best.count ? day : best), days[0] ?? { date: '', count: 0 })
  const summary = days.map((day) => `${format(parseISO(day.date), 'EEE')} ${day.count}`).join(', ')

  return (
    <section aria-label="Submissions this week" className={clsx(card, 'flex flex-col gap-3.5')}>
      <div className="flex items-center gap-3">
        <p className={clsx(cardTitle, 'flex-1')}>Submissions this week</p>
        <p className="font-portal-mono text-xs font-medium text-slate-600">{total} so far</p>
      </div>
      <div role="img" aria-label={`Submissions per day: ${summary}`} className="flex h-[226px] items-end gap-2.5">
        {days.map((day, index) => {
          const future = day.date > todayKey
          const isToday = day.date === todayKey
          const height = future ? BAR_AREA * 0.45 : Math.max(10, (BAR_AREA * day.count) / max)
          return (
            <div key={day.date} className="flex min-w-0 flex-1 flex-col items-center gap-2.5">
              <div className="relative flex w-full max-w-[47px] flex-col items-center justify-end" style={{ height: BAR_AREA }}>
                {isToday ? (
                  <span className="mb-1.5 rounded-md border border-slate-200 bg-white px-1.5 py-0.5 font-portal-mono text-[10px] font-medium text-slate-900">{day.count}</span>
                ) : null}
                <span
                  aria-hidden="true"
                  className={clsx(
                    'w-full rounded-full',
                    future
                      ? 'bg-[repeating-linear-gradient(45deg,#cbd5e1_0_3px,#f1f5f9_3px_8px)]'
                      : isToday
                        ? 'bg-blue-300'
                        : day.count > 0 && day.date === busiest.date
                          ? 'bg-blue-950'
                          : day.count > 0
                            ? 'bg-primary'
                            : 'bg-slate-200'
                  )}
                  style={{ height }}
                />
              </div>
              <p className="text-[13px] text-slate-600">{DAY_LETTERS[index]}</p>
            </div>
          )
        })}
      </div>
    </section>
  )
}

/* ---------------------------------------------------------- Next session */

const sessionHeading = (session: DashboardSession, start: Date, end: Date, now: Date) => {
  if (session.status === 'live' || (start <= now && now < end)) return 'Live now'
  if (isSameDay(start, now)) return start.getHours() >= 17 ? 'Tonight' : 'Today'
  return 'Next session'
}

export const NextSessionCard = ({ session, now = new Date() }: { session: DashboardSession | null; now?: Date }) => {
  if (!session) {
    return (
      <section aria-label="Next session" className={clsx(card, 'flex flex-col gap-3.5')}>
        <p className={cardTitle}>Next session</p>
        <p className="text-[22px] font-bold leading-[1.15] text-slate-900">No live sessions scheduled</p>
        <p className="text-[13px] text-slate-600">Sessions scheduled for your courses will appear here.</p>
      </section>
    )
  }

  const start = parseISO(session.scheduled_at)
  const end = addMinutes(start, session.duration_minutes)
  const heading = sessionHeading(session, start, end, now)

  return (
    <section aria-label={heading} className={clsx(card, 'flex flex-col gap-3.5')}>
      <p className={cardTitle}>{heading}</p>
      <p className="text-[26px] font-bold leading-[1.1] tracking-[-0.01em] text-primary">Live session: {session.title}</p>
      <p className="text-[13px] text-slate-600">
        {format(start, 'EEE d MMM, HH:mm')} to {format(end, 'HH:mm')}
        {session.course_title ? ` · ${session.course_title}` : ''}
      </p>
      <div className="flex-1" />
      {session.meeting_link ? (
        <a
          href={session.meeting_link}
          target="_blank"
          rel="noopener noreferrer"
          className="flex w-full items-center justify-center gap-2.5 rounded-full bg-blue-950 px-5 py-3.5 text-[15px] font-semibold text-white transition hover:bg-blue-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2"
        >
          <PortalIcon name="video" size={18} />
          Start session
          <span className="sr-only"> (opens in a new tab)</span>
        </a>
      ) : (
        <p className="rounded-full bg-slate-100 px-5 py-3.5 text-center text-sm font-semibold text-slate-600">No meeting link yet</p>
      )}
    </section>
  )
}

/* -------------------------------------------------------------- Deadlines */

const TILE_TONES = ['bg-blue-50 text-primary', 'bg-purple-50 text-purple-600', 'bg-green-50 text-green-600', 'bg-amber-50 text-amber-600', 'bg-blue-100 text-blue-950']

export const DeadlinesCard = ({ items }: { items: DashboardDeadline[] }) => (
  <section aria-label="Deadlines" className={clsx(card, 'flex flex-col gap-3')}>
    <div className="flex items-center gap-3">
      <p className={clsx(cardTitle, 'flex-1')}>Deadlines</p>
      <Link to="/instructor/assignments/new" className={pillLink} aria-label="New assignment">
        <PortalIcon name="plus" size={14} />
        New
      </Link>
    </div>
    {items.length === 0 ? (
      <p className="text-sm text-slate-600">No upcoming deadlines in your courses.</p>
    ) : (
      <ul className="flex flex-col gap-3">
        {items.map((item, index) => (
          <li key={item.id}>
            <Link
              to={`/instructor/assignments/${item.id}`}
              className="flex items-center gap-3 rounded-2xl transition hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
            >
              <span className={clsx('flex h-[46px] w-[46px] shrink-0 items-center justify-center rounded-[14px]', TILE_TONES[index % TILE_TONES.length])}>
                <PortalIcon name="clip" size={24} />
              </span>
              <span className="min-w-0 flex-1">
                <span className="block truncate text-sm font-medium text-slate-900">{item.title}</span>
                <span className="block text-[11px] text-slate-600">
                  {item.course_title ? `${item.course_title}, ` : ''}due {shortDate(parseISO(item.due_at))} · {plural(item.submissions_count, 'submission')}
                </span>
              </span>
            </Link>
          </li>
        ))}
      </ul>
    )}
  </section>
)

/* ---------------------------------------------------------- Grading queue */

const lateLabel = (minutes: number) => {
  if (minutes <= 0) return 'On time'
  if (minutes < 60) return `Late, ${minutes}m`
  if (minutes < 60 * 24) return `Late, ${Math.round(minutes / 60)}h`
  return `Late, ${Math.round(minutes / (60 * 24))}d`
}

export const GradingQueueCard = ({ items, waiting }: { items: QueuedSubmission[]; waiting: number }) => (
  <section aria-label="Grading queue" className={clsx(card, 'flex flex-col gap-3.5')}>
    <div className="flex flex-wrap items-center gap-3">
      <p className={cardTitle}>Grading queue</p>
      {waiting > 0 ? <span className="rounded-full bg-primary px-2.5 py-1 text-xs font-semibold text-white">Needs your action</span> : null}
      <span className="flex-1" />
      <Link to="/instructor/assignments" className={pillLink}>
        Open all
      </Link>
    </div>
    {items.length === 0 ? (
      <div className="flex flex-1 flex-col items-center justify-center gap-1 rounded-2xl bg-slate-50 px-6 py-8 text-center">
        <p className="text-sm font-semibold text-slate-900">You’re all caught up</p>
        <p className="text-xs text-slate-600">New submissions waiting for a grade will appear here.</p>
      </div>
    ) : (
      <>
        <ul className="flex flex-col gap-3">
          {items.map((item) => {
            const name = item.student?.name ?? 'Former student'
            const late = item.late_by_minutes > 0
            return (
              <li key={item.submission_id}>
                <Link
                  to={`/instructor/assignments/${item.assignment_id}`}
                  className="flex items-center gap-3 rounded-2xl transition hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                >
                  <PortalAvatar name={name} src={item.student?.avatar_url} size={40} />
                  <span className="min-w-0 flex-1">
                    <span className="block truncate text-sm font-semibold text-slate-900">{name}</span>
                    <span className="block truncate text-xs text-slate-600">Submitted {item.assignment_title ?? 'an assignment'}</span>
                  </span>
                  <span className={clsx('shrink-0 rounded-full px-2.5 py-1 text-xs font-medium', late ? 'bg-amber-50 text-amber-700' : 'bg-blue-50 text-primary')}>
                    {lateLabel(item.late_by_minutes)}
                  </span>
                </Link>
              </li>
            )
          })}
        </ul>
        {waiting > items.length ? <p className="text-xs text-slate-600">{plural(waiting - items.length, 'more submission')} waiting.</p> : null}
      </>
    )}
  </section>
)

/* ------------------------------------------------------- Marking progress */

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

export const MarkingProgressCard = ({ marked, waiting }: { marked: number; waiting: number }) => {
  const total = marked + waiting
  const percent = total ? Math.round((marked / total) * 100) : 0
  const startAngle = -GAUGE_SWEEP / 2
  const filledTo = startAngle + (GAUGE_SWEEP * percent) / 100

  return (
    <section aria-label="Marking progress" className={clsx(card, 'flex flex-col items-center gap-3.5')}>
      <p className={cardTitle}>Marking progress</p>
      <svg viewBox="0 0 320 210" className="h-auto w-full max-w-[320px]" role="img" aria-label={`${percent}% of this week's submissions marked`}>
        <defs>
          <pattern id="marking-hatch" width="8" height="8" patternUnits="userSpaceOnUse" patternTransform="rotate(45)">
            <rect width="8" height="8" fill="#e2e8f0" />
            <line x1="0" y1="0" x2="0" y2="8" stroke="#94a3b8" strokeWidth="3" />
          </pattern>
        </defs>
        <path d={arc(startAngle, startAngle + GAUGE_SWEEP)} fill="none" stroke="url(#marking-hatch)" strokeWidth="38" strokeLinecap="round" />
        {percent > 0 ? <path d={arc(startAngle, filledTo)} fill="none" stroke="#2563eb" strokeWidth="38" strokeLinecap="round" /> : null}
        <text x="160" y="128" textAnchor="middle" className="fill-slate-900 font-portal text-[46px] font-semibold">
          {percent}%
        </text>
        <text x="160" y="156" textAnchor="middle" className="fill-slate-600 font-portal text-[12px]">
          {total ? 'of this week marked' : 'Nothing submitted yet'}
        </text>
      </svg>
      <div className="flex flex-wrap justify-center gap-3 text-xs text-slate-600">
        <span className="flex items-center gap-1.5">
          <span className="h-3 w-3 rounded-full bg-primary" aria-hidden="true" />
          Marked ({marked})
        </span>
        <span className="flex items-center gap-1.5">
          <span className="h-3 w-3 rounded-full border border-slate-400 bg-slate-200" aria-hidden="true" />
          Waiting ({waiting})
        </span>
      </div>
    </section>
  )
}

/* -------------------------------------------------------------- My courses */

const initialsOf = (title: string) =>
  title
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((word) => word.charAt(0).toUpperCase())
    .join('')

export const TeachingCoursesCard = ({ courses }: { courses: InstructorCourse[] }) => (
  <section aria-label="My courses" className={clsx(card, 'flex flex-col gap-3.5')}>
    <div className="flex items-center gap-3">
      <p className={clsx(cardTitle, 'flex-1')}>My courses</p>
      <Link to="/instructor/courses" className={pillLink}>
        View all
      </Link>
    </div>
    <ul className="flex flex-col gap-3">
      {courses.map((course) => (
        <li key={course.id}>
          <Link
            to={`/instructor/courses/${course.id}/curriculum`}
            className="flex items-center gap-3 rounded-2xl transition hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
          >
            <span aria-hidden="true" className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-slate-100 text-sm font-semibold text-slate-600">
              {initialsOf(course.title)}
            </span>
            <span className="min-w-0 flex-1">
              <span className="block truncate text-sm font-semibold text-slate-900">{course.title}</span>
              <span className="block text-xs text-slate-600">
                {plural(course.students_count, 'student')}
                {course.assignment ? ` · ${course.assignment.role === 'lead' ? 'Lead instructor' : 'Assistant'}` : ''}
              </span>
            </span>
            {course.status !== 'published' ? (
              <span className="shrink-0 rounded-full bg-amber-50 px-2.5 py-1 text-xs font-medium text-amber-700">{course.status === 'draft' ? 'Draft' : 'Archived'}</span>
            ) : null}
          </Link>
        </li>
      ))}
    </ul>
  </section>
)
