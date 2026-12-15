// Live sessions, as an administrator schedules them: GET/POST /api/admin/sessions,
// PUT /api/admin/sessions/{id} and GET /api/admin/session-courses. The server decides which
// courses can have sessions, that a time is in the future, that the link is https, and tells the
// enrolled students; none of that is repeated here beyond what helps a person fill in the form.
// Students read sessions through /api/courses/{id}/sessions and /api/sessions/{id} (LiveSession).
import apiClient from '@/services/apiClient'
import type { Paginated } from '@/types/adminApi'

export type SessionStatus = 'scheduled' | 'live' | 'completed' | 'cancelled'

/** Upcoming: live now, or scheduled and not yet started. Past: everything else. */
export type SessionWhen = 'upcoming' | 'past' | 'all'

export interface AdminSession {
  id: string
  course_id: string
  course: { id: string; title: string } | null
  title: string
  description: string | null
  meeting_link: string | null
  /** ISO 8601 with an offset. */
  scheduled_at: string
  ends_at: string
  duration_minutes: number
  status: SessionStatus
  created_at: string | null
  updated_at: string | null
}

export interface SessionCourse {
  id: string
  title: string
  start_date: string | null
}

export interface SessionPayload {
  course_id: string
  title: string
  description?: string
  meeting_link: string
  /** ISO 8601, in the future. */
  scheduled_at: string
  duration_minutes?: number
}

/** Only what changed. The course of a session cannot be changed. */
export type SessionChanges = Partial<Omit<SessionPayload, 'course_id' | 'description'>> & {
  description?: string | null
  status?: SessionStatus
}

export const SESSIONS_PER_PAGE = 100

export const fetchSessions = async (when: SessionWhen = 'upcoming', signal?: AbortSignal): Promise<Paginated<AdminSession>> => {
  const { data } = await apiClient.get<Paginated<AdminSession>>('/api/admin/sessions', { params: { when, per_page: SESSIONS_PER_PAGE }, signal })
  // A web server's HTML error page arrives as a 200 string; it is not an empty list.
  if (!Array.isArray(data?.data)) throw new Error('Unexpected response')
  return data
}

export const fetchUpcomingSessions = async (signal?: AbortSignal): Promise<AdminSession[]> => (await fetchSessions('upcoming', signal)).data

export const fetchCoursesForSession = async (signal?: AbortSignal): Promise<SessionCourse[]> => {
  const { data } = await apiClient.get<{ data: SessionCourse[] }>('/api/admin/session-courses', { signal })
  if (!Array.isArray(data?.data)) throw new Error('Unexpected response')
  return data.data
}

export const createSession = async (payload: SessionPayload): Promise<AdminSession> =>
  (await apiClient.post<{ data: AdminSession }>('/api/admin/sessions', payload)).data.data

export const updateSession = async (id: string, changes: SessionChanges): Promise<AdminSession> =>
  (await apiClient.put<{ data: AdminSession }>(`/api/admin/sessions/${id}`, changes)).data.data

export const cancelSession = (id: string): Promise<AdminSession> => updateSession(id, { status: 'cancelled' })
