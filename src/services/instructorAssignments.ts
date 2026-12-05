// Instructor assignments to courses (#37): GET/POST /api/admin/courses/{courseId}/instructors,
// PUT /api/admin/course-instructors/{id}, POST /api/admin/course-instructors/{id}/end and
// GET /api/admin/instructors. Access rules and periods are enforced by the server; the status of
// each assignment comes from it too.
import apiClient from '@/services/apiClient'

export type AssignmentRole = 'lead' | 'assistant'
export type AssignmentStatus = 'upcoming' | 'current' | 'ended' | 'cancelled'

export interface AssignablePerson {
  id: number
  name: string
  email: string
  avatar_url?: string | null
}

export interface InstructorAssignment {
  id: string
  course_id: string
  instructor: AssignablePerson | null
  role: AssignmentRole
  /** YYYY-MM-DD, first day with access. */
  starts_on: string
  /** YYYY-MM-DD, last day with access; null when open-ended. */
  ends_on: string | null
  status: AssignmentStatus
  assigned_by: { id: number; name: string } | null
}

export interface NewAssignment {
  instructor_id: number
  role: AssignmentRole
  starts_on: string
  ends_on?: string
  reason?: string
}

export const listAssignableInstructors = async (signal?: AbortSignal) =>
  (await apiClient.get<{ data: AssignablePerson[] }>('/api/admin/instructors', { signal })).data.data

export const listCourseAssignments = async (courseId: string, signal?: AbortSignal) =>
  (await apiClient.get<{ data: InstructorAssignment[] }>(`/api/admin/courses/${courseId}/instructors`, { signal })).data.data

export const assignInstructor = async (courseId: string, body: NewAssignment) =>
  (await apiClient.post<{ data: InstructorAssignment }>(`/api/admin/courses/${courseId}/instructors`, body)).data.data

export const updateAssignment = async (id: string, body: { role?: AssignmentRole; ends_on?: string | null; reason?: string }) =>
  (await apiClient.put<{ data: InstructorAssignment }>(`/api/admin/course-instructors/${id}`, body)).data.data

export const endAssignment = async (id: string, reason?: string) =>
  (await apiClient.post<{ data: InstructorAssignment }>(`/api/admin/course-instructors/${id}/end`, reason ? { reason } : {})).data.data
