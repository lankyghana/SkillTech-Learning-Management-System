// The students of one course the instructor teaches (#74): GET /api/instructor/courses/{id}/students.
// A row carries identity, enrolment date and status, course progress and assignment standing. It
// never carries payment details: those are not an instructor's to see (docs/INSTRUCTOR_BOUNDARY.md).
import apiClient from '@/services/apiClient'

export interface RosterStudent {
  id: number
  name: string
  email: string
  avatar_url: string | null
  enrolled_at: string | null
  status: string | null
  progress: { progress_percentage: number; completed_lessons: number; total_lessons: number }
  assignments: { total: number; submitted: number; late: number; missing: number; awaiting_grade: number }
}

export interface Roster {
  data: RosterStudent[]
  meta: { total: number; class_size: number; current_page: number; last_page: number; per_page: number }
}

export const listRoster = async (courseId: string, params: { q?: string; page?: number } = {}, signal?: AbortSignal) =>
  (await apiClient.get<Roster>(`/api/instructor/courses/${courseId}/students`, { params, signal })).data
