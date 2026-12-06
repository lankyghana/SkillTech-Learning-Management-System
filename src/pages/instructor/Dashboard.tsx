import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { isSameDay, parseISO } from 'date-fns'
import { useAuthStore } from '@/store/authStore'
import { apiErrorMessage } from '@/lib/apiError'
import { StatCard } from '@/pages/student/dashboard/DashboardCards'
import {
  DeadlinesCard,
  GradingQueueCard,
  MarkingProgressCard,
  NextSessionCard,
  SubmissionsWeekCard,
  TeachingCoursesCard,
} from '@/pages/instructor/dashboard/DashboardCards'
import { getInstructorDashboard, type InstructorDashboardData } from '@/services/instructorDashboard'

// The instructor dashboard (#65), from the Figma "Instructor / Dashboard" screen. Everything comes
// from GET /api/instructor/dashboard, which only covers the courses the instructor teaches today.
// The design's "Avg progress" and "Quizzes open" cards need data the platform does not record yet
// (lesson progress, quizzes), so courses and deadlines this week are shown in their place.

type State = { status: 'loading' } | { status: 'error'; message: string } | { status: 'ready'; data: InstructorDashboardData }

const heroButton =
  'inline-flex items-center justify-center gap-2 rounded-full px-[22px] py-[13px] text-[15px] font-semibold transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2'

const plural = (count: number, word: string) => `${count} ${word}${count === 1 ? '' : 's'}`

const sessionNote = (data: InstructorDashboardData, now: Date) => {
  const session = data.next_session
  if (!session) return ''
  const start = parseISO(session.scheduled_at)
  if (session.status === 'live' || start <= now) return 'A live session is running now.'
  if (isSameDay(start, now)) return start.getHours() >= 17 ? 'One live session tonight.' : 'One live session today.'
  return ''
}

export const InstructorDashboard = () => {
  const { appUser } = useAuthStore()
  const [state, setState] = useState<State>({ status: 'loading' })
  const firstName = (appUser?.full_name || appUser?.name || '').split(/\s+/)[0]

  const load = useCallback((signal?: AbortSignal) => {
    setState({ status: 'loading' })
    getInstructorDashboard(signal)
      .then((data) => setState({ status: 'ready', data }))
      .catch((failure) => {
        if (!signal?.aborted) setState({ status: 'error', message: apiErrorMessage(failure, 'Please try again.') })
      })
  }, [])

  useEffect(() => {
    const controller = new AbortController()
    load(controller.signal)
    return () => controller.abort()
  }, [load])

  const now = new Date()
  const greeting = `Welcome back${firstName ? `, ${firstName}` : ''} 👋`
  const note = state.status === 'ready' ? sessionNote(state.data, now) : ''
  const teaching = state.status === 'ready' && state.data.courses.length > 0

  return (
    <div className="flex flex-col gap-5">
      <div className="flex flex-col gap-4 lg:flex-row lg:items-center">
        <div className="min-w-0 flex-1">
          <h1 className="text-4xl font-bold tracking-tight text-slate-900 sm:text-[44px] sm:leading-none">Dashboard</h1>
          <p className="mt-1.5 text-[15px] text-slate-600">
            {greeting}
            {note ? ` ${note}` : ''}
          </p>
        </div>
        {teaching ? (
          <div className="flex flex-wrap gap-3">
            <Link to="/instructor/assignments/new" className={`${heroButton} bg-blue-950 text-white hover:bg-blue-900`}>
              Create assignment
            </Link>
            <Link to="/instructor/courses" className={`${heroButton} border border-slate-300 bg-white text-slate-900 hover:bg-slate-50`}>
              My courses
            </Link>
          </div>
        ) : null}
      </div>

      {state.status === 'loading' ? (
        <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4" aria-busy="true" aria-label="Loading your dashboard">
          {[0, 1, 2, 3].map((i) => (
            <div key={i} className="h-[170px] animate-pulse rounded-3xl bg-white" />
          ))}
        </div>
      ) : null}

      {state.status === 'error' ? (
        <div role="alert" className="rounded-3xl border border-red-200 bg-red-50 p-5 text-sm text-red-800">
          <p className="font-semibold">We couldn’t load your dashboard.</p>
          <p className="mt-1">{state.message}</p>
          <button type="button" onClick={() => load()} className="mt-3 rounded-full border border-red-300 bg-white px-4 py-2 font-semibold text-red-800 hover:bg-red-100">
            Try again
          </button>
        </div>
      ) : null}

      {state.status === 'ready' && !teaching ? (
        <section className="flex flex-col items-start gap-2 rounded-3xl bg-white p-7">
          <h2 className="text-2xl font-bold text-slate-900">You’re not teaching any courses right now</h2>
          <p className="max-w-xl text-[15px] text-slate-600">
            An administrator assigns instructors to courses for a teaching period. Your courses, students and grading queue appear here once your period starts.
          </p>
        </section>
      ) : null}

      {state.status === 'ready' && teaching ? (
        <>
          <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <StatCard
              label="Waiting to grade"
              value={state.data.stats.waiting_to_grade}
              note={`${state.data.stats.submitted_today} came in today`}
              to="/instructor/assignments"
              highlight
            />
            <StatCard label="Students" value={state.data.stats.students} note={`Across ${plural(state.data.stats.courses, 'course')}`} to="/instructor/courses" />
            <StatCard label="Courses" value={state.data.stats.courses} note="Teaching now" to="/instructor/courses" />
            <StatCard label="Due this week" value={state.data.stats.due_this_week} note="Assignment deadlines" to="/instructor/assignments" />
          </div>

          <div className="grid gap-4 lg:grid-cols-2 xl:grid-cols-[minmax(0,1fr)_300px_330px]">
            <div className="lg:col-span-2 xl:col-span-1">
              <SubmissionsWeekCard days={state.data.submissions_this_week} today={now} />
            </div>
            <NextSessionCard session={state.data.next_session} now={now} />
            <DeadlinesCard items={state.data.deadlines} />
          </div>

          <div className="grid gap-4 lg:grid-cols-2 xl:grid-cols-[minmax(0,1fr)_330px_300px]">
            <div className="lg:col-span-2 xl:col-span-1">
              <GradingQueueCard items={state.data.grading_queue} waiting={state.data.stats.waiting_to_grade} />
            </div>
            <MarkingProgressCard marked={state.data.marking.marked} waiting={state.data.marking.waiting} />
            <TeachingCoursesCard courses={state.data.courses} />
          </div>
        </>
      ) : null}
    </div>
  )
}

export default InstructorDashboard
