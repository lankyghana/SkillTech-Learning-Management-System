// The instructor's own courses (#66): GET /api/instructor/courses and /api/instructor/courses/{id}.
// The server returns only courses the instructor holds a current assignment for, and refuses any
// other course with 403, so this list is the scope for every instructor screen.
import apiClient from '@/services/apiClient'
import type { AssignmentRole } from '@/services/instructorAssignments'

export interface TeachingAssignment {
  role: AssignmentRole
  /** YYYY-MM-DD */
  starts_on: string
  /** YYYY-MM-DD, or null when open-ended. */
  ends_on: string | null
}

export interface InstructorCourse {
  id: string
  title: string
  slug: string | null
  short_description: string | null
  thumbnail_url: string | null
  status: 'draft' | 'published' | 'archived' | string
  start_date: string | null
  end_date: string | null
  modules_count: number
  students_count: number
  assignment: TeachingAssignment | null
}

export interface InstructorCourseDetail extends InstructorCourse {
  description: string | null
  price: number | string | null
  currency: string | null
  max_students: number | null
}

export const listMyCourses = async (signal?: AbortSignal) =>
  (await apiClient.get<{ data: InstructorCourse[] }>('/api/instructor/courses', { signal })).data.data

export const getMyCourse = async (id: string, signal?: AbortSignal) =>
  (await apiClient.get<{ data: InstructorCourseDetail }>(`/api/instructor/courses/${id}`, { signal })).data.data
