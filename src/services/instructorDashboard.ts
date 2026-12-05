// The instructor dashboard (#65): GET /api/instructor/dashboard. Everything in it is limited by the
// server to the courses the instructor teaches today (#66).
import apiClient from '@/services/apiClient'
import type { InstructorCourse } from '@/services/instructorCourses'

export interface DashboardStats {
  courses: number
  /** Distinct students with an active enrolment in those courses. */
  students: number
  waiting_to_grade: number
  submitted_today: number
  due_this_week: number
}

export interface DashboardSession {
  id: string
  title: string
  course_id: string
  course_title: string | null
  scheduled_at: string
  duration_minutes: number
  status: 'scheduled' | 'live'
  meeting_link: string | null
}

export interface DashboardDeadline {
  id: string
  title: string
  course_id: string
  course_title: string | null
  due_at: string
  submissions_count: number
}

export interface QueuedSubmission {
  submission_id: string
  assignment_id: string
  assignment_title: string | null
  course_title: string | null
  student: { id: number; name: string; avatar_url: string | null } | null
  submitted_at: string | null
  /** 0 when on time. */
  late_by_minutes: number
}

export interface InstructorDashboardData {
  courses: InstructorCourse[]
  stats: DashboardStats
  /** Sunday to Saturday of the current week. */
  submissions_this_week: { date: string; count: number }[]
  marking: { marked: number; waiting: number }
  next_session: DashboardSession | null
  deadlines: DashboardDeadline[]
  grading_queue: QueuedSubmission[]
}

export const getInstructorDashboard = async (signal?: AbortSignal) =>
  (await apiClient.get<InstructorDashboardData>('/api/instructor/dashboard', { signal })).data
