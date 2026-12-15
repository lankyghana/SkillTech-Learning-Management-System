// An instructor's announcements to the students of one course they teach (#75). The audience is
// always that course; the server refuses anything else. Content is plain text: show it as text.
import apiClient from '@/services/apiClient'

export type AnnouncementPhase = 'draft' | 'scheduled' | 'live' | 'expired' | 'unpublished' | 'archived' | string

export interface CourseAnnouncement {
  id: string
  title: string
  content: string
  status: 'draft' | 'published' | 'unpublished' | 'archived' | string
  /** What recipients would experience now. */
  phase: AnnouncementPhase
  was_live: boolean
  publish_at: string | null
  expires_at: string | null
  published_at: string | null
  unpublished_at: string | null
  created_at: string | null
}

export interface AnnouncementInput {
  title?: string
  content?: string
  publish_at?: string | null
  expires_at?: string | null
}

type One = { data: CourseAnnouncement }

export const listCourseAnnouncements = async (courseId: string, signal?: AbortSignal) =>
  (await apiClient.get<{ data: CourseAnnouncement[] }>(`/api/courses/${courseId}/announcements`, { signal })).data.data

export const createCourseAnnouncement = async (courseId: string, body: AnnouncementInput & { title: string; content: string }) =>
  (await apiClient.post<One>(`/api/courses/${courseId}/announcements`, body)).data.data

export const updateCourseAnnouncement = async (id: string, body: AnnouncementInput) =>
  (await apiClient.put<One>(`/api/announcements/${id}`, body)).data.data

export const publishAnnouncement = async (id: string) => (await apiClient.post<One>(`/api/announcements/${id}/publish`)).data.data

export const withdrawAnnouncement = async (id: string) => (await apiClient.post<One>(`/api/announcements/${id}/unpublish`)).data.data

export const archiveAnnouncement = async (id: string) => (await apiClient.post<One>(`/api/announcements/${id}/archive`)).data.data
