import { useCallback, useEffect, useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import { addDays, isAfter, isBefore } from 'date-fns'
import { useAuthStore } from '@/store/authStore'
import apiClient from '@/services/apiClient'
import { apiErrorMessage } from '@/lib/apiError'
import {
  AnnouncementsCard,
  DueSoonCard,
  FocusTimerCard,
  MyCoursesCard,
  NextUpCard,
  ProgressGaugeCard,
  StatCard,
  type CourseRow,
  type DueItem,
  type NextSession,
} from '@/pages/student/dashboard/DashboardCards'
import { useAnnouncementsFeed } from '@/pages/student/dashboard/useAnnouncementsFeed'
import { shortDate } from '@/pages/student/dashboard/dates'

// Student dashboard (issue #51), laid out after the Figma "Student / Dashboard" screen.
//
// Everything comes from four requests, however many courses the student has. Three here:
//   GET /api/student/dashboard    enrolments with progress, upcoming sessions, new resources
//   GET /api/student/enrollments  course titles and payment status
//   GET /api/student/assignments  deadlines
// and the announcements card makes its own, GET /api/student/announcements (#40).
// A failed load is reported as an error, never as "not enrolled" (#52).

type DashboardResponse = {
  enrollments?: { course_id: string; progress_percentage?: number }[]
  sessions?: { id: string; title: string; scheduled_at: string; course_id: string; course_title?: string }[]
  resources?: { id: string }[]
}
type EnrollmentResponse = { course_id: string; course_title?: string; enrolled_at?: string; payment_status?: string }[]
type AssignmentResponse = { id: string; title: string; due_at: string | null; course?: { title?: string } | null }[]

type DashboardData = {
  courses: CourseRow[]
  sessions: NextSession[]
  resourceCount: number
  due: DueItem[]
  dueFailed: boolean
}

const DUE_HORIZON_DAYS = 14

const greeting = () => {
  const hour = new Date().getHours()
  return hour < 12 ? 'Good morning' : hour < 18 ? 'Good afternoon' : 'Good evening'
}

const buildData = (dashboard: DashboardResponse, enrollments: EnrollmentResponse, assignments: AssignmentResponse | null): DashboardData => {
  const now = new Date()
  const horizon = addDays(now, DUE_HORIZON_DAYS)
  const progressByCourse = new Map((dashboard.enrollments ?? []).map((e) => [String(e.course_id), Number(e.progress_percentage) || 0]))

  const courses: CourseRow[] = enrollments.map((e) => ({
    courseId: String(e.course_id),
    title: e.course_title || 'Untitled course',
    enrolledAt: e.enrolled_at ?? null,
    progress: progressByCourse.get(String(e.course_id)) ?? 0,
    balanceOwed: e.payment_status === 'pending',
  }))

  const sessions: NextSession[] = (dashboard.sessions ?? [])
    .map((s) => ({
      id: String(s.id),
      title: s.title,
      courseId: String(s.course_id),
      courseTitle: s.course_title || '',
      scheduledAt: new Date(s.scheduled_at),
    }))
    .filter((s) => !Number.isNaN(s.scheduledAt.getTime()))
    .sort((a, b) => a.scheduledAt.getTime() - b.scheduledAt.getTime())

  const due: DueItem[] = (assignments ?? [])
    .filter((a) => a.due_at)
    .map((a) => ({ id: String(a.id), title: a.title, dueAt: new Date(a.due_at as string), courseTitle: a.course?.title }))
    .filter((a) => !Number.isNaN(a.dueAt.getTime()) && isAfter(a.dueAt, now) && isBefore(a.dueAt, horizon))
    .sort((a, b) => a.dueAt.getTime() - b.dueAt.getTime())

  return { courses, sessions, resourceCount: (dashboard.resources ?? []).length, due, dueFailed: assignments === null }
}

const heroButton = 'inline-flex items-center rounded-full px-[22px] py-[13px] text-[15px] font-semibold transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2'

export const StudentDashboard = () => {
  const { user } = useAuthStore()
  const [data, setData] = useState<DashboardData | null>(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)

  const load = useCallback(async () => {
    setLoading(true)
    setError(null)
    const [dashboard, enrollments, assignments] = await Promise.allSettled([
      apiClient.get<DashboardResponse>('/api/student/dashboard'),
      apiClient.get<EnrollmentResponse>('/api/student/enrollments'),
      apiClient.get<AssignmentResponse>('/api/student/assignments'),
    ])

    if (dashboard.status === 'rejected' || enrollments.status === 'rejected') {
      const reason = dashboard.status === 'rejected' ? dashboard.reason : (enrollments as PromiseRejectedResult).reason
      setData(null)
      setError(apiErrorMessage(reason, ''))
    } else {
      setData(
        buildData(
          dashboard.value?.data ?? {},
          Array.isArray(enrollments.value?.data) ? enrollments.value.data : [],
          assignments.status === 'fulfilled' && Array.isArray(assignments.value?.data) ? assignments.value.data : null
        )
      )
    }
    setLoading(false)
  }, [])

  useEffect(() => {
    if (user) load()
  }, [user, load])

  // Started with the page, in parallel with the three requests above, not by the card once they are in.
  const announcements = useAnnouncementsFeed()

  const firstName = useMemo(() => (user?.full_name || user?.name || '').trim().split(/\s+/)[0] || '', [user?.full_name, user?.name])
  const courses = data?.courses ?? []
  const hasCourses = courses.length > 0
  const dueThisWeek = (data?.due ?? []).filter((item) => isBefore(item.dueAt, addDays(new Date(), 7)))
  const nextSession = data?.sessions[0] ?? null
  const owed = courses.filter((c) => c.balanceOwed)

  return (
    <div className="flex flex-col gap-5">
      <div className="flex flex-col gap-4 lg:flex-row lg:items-center">
        <div className="min-w-0 flex-1">
          <h1 className="text-4xl font-bold tracking-tight text-slate-900 sm:text-[44px] sm:leading-none">Dashboard</h1>
          <p className="mt-1.5 text-[15px] text-slate-600">
            {greeting()}
            {firstName ? `, ${firstName}` : ''} 👋
            {hasCourses ? ` You’re enrolled in ${courses.length} course${courses.length === 1 ? '' : 's'}.` : ''}
          </p>
        </div>
        <div className="flex flex-wrap gap-3">
          {hasCourses ? (
            <Link to={`/dashboard/courses/${courses[0].courseId}`} className={`${heroButton} bg-blue-950 text-white hover:bg-blue-900`}>
              Resume lesson
            </Link>
          ) : null}
          <Link to="/courses" className={`${heroButton} border border-slate-300 bg-white text-slate-900 hover:bg-slate-50`}>
            Browse catalogue
          </Link>
        </div>
      </div>

      {error !== null && !loading ? (
        <div role="alert" className="rounded-3xl border border-red-200 bg-red-50 p-5 text-sm text-red-800">
          <p className="font-semibold">We couldn’t load your courses.</p>
          {error ? <p className="mt-1">{error}</p> : null}
          <button type="button" onClick={load} className="mt-3 rounded-full border border-red-300 bg-white px-4 py-2 font-semibold text-red-800 hover:bg-red-100">
            Try again
          </button>
        </div>
      ) : null}

      {loading ? (
        <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4" aria-busy="true" aria-label="Loading your dashboard">
          {[0, 1, 2, 3].map((i) => (
            <div key={i} className="h-[170px] animate-pulse rounded-3xl bg-white" />
          ))}
        </div>
      ) : null}

      {data && !hasCourses ? (
        <>
          <section className="flex flex-col items-start gap-3 rounded-3xl bg-white p-7">
            <h2 className="text-2xl font-bold text-slate-900">You’re not enrolled in a course yet</h2>
            <p className="max-w-xl text-[15px] text-slate-600">
              Choose a programme to join a cohort. Your courses, sessions and deadlines will then show up here.
            </p>
            <Link to="/courses" className={`${heroButton} mt-2 bg-blue-950 text-white hover:bg-blue-900`}>
              Browse catalogue
            </Link>
          </section>
          <AnnouncementsCard feed={announcements} />
        </>
      ) : null}

      {data && hasCourses ? (
        <>
          {owed.length ? (
            <div role="status" className="flex flex-col gap-3 rounded-3xl border border-amber-200 bg-amber-50 p-5 sm:flex-row sm:items-center">
              <p className="flex-1 text-sm text-amber-900">
                <span className="font-semibold">You have an outstanding balance</span> on {owed.map((c) => c.title).join(', ')}.
              </p>
              <Link to={`/pay-balance/${owed[0].courseId}`} className={`${heroButton} bg-amber-600 text-white hover:bg-amber-700`}>
                Pay balance
              </Link>
            </div>
          ) : null}

          <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <StatCard highlight label="Courses enrolled" value={courses.length} note="View my courses" to="/dashboard/courses" />
            <StatCard
              label="Live sessions"
              value={data.sessions.length}
              note={nextSession ? `Next one ${shortDate(nextSession.scheduledAt)}` : 'None scheduled yet'}
              to="/dashboard/courses"
            />
            <StatCard
              label="Due this week"
              value={data.dueFailed ? '—' : dueThisWeek.length}
              note={dueThisWeek[0] ? `Next one ${shortDate(dueThisWeek[0].dueAt)}` : 'Nothing due this week'}
              to="/dashboard/assignments"
            />
            <StatCard
              label="New resources"
              value={data.resourceCount}
              note={data.resourceCount ? 'Shared in your courses' : 'None shared yet'}
              to={`/dashboard/courses/${courses[0].courseId}/resources`}
            />
          </div>

          <div className="grid gap-4 lg:grid-cols-2 xl:grid-cols-[minmax(0,1fr)_300px_330px]">
            <AnnouncementsCard feed={announcements} />
            <NextUpCard session={nextSession} />
            <DueSoonCard items={data.due.slice(0, 5)} failed={data.dueFailed} />
          </div>

          <div className="grid gap-4 lg:grid-cols-2 xl:grid-cols-[minmax(0,1fr)_330px_300px]">
            <MyCoursesCard courses={courses} />
            <ProgressGaugeCard courses={courses} />
            <FocusTimerCard label={`25-minute focus block · ${courses[0].title}`} />
          </div>
        </>
      ) : null}
    </div>
  )
}
