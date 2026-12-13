// The notices placed on the student's own account and visible now (#62): GET /api/student/notices.
import apiClient from '@/services/apiClient'

export interface StudentNotice {
  id: string
  title: string
  /** Plain text. */
  body: string
  category: string
  published_at: string | null
  expires_at: string | null
}

export const getStudentNotices = async (): Promise<StudentNotice[]> => {
  const { data } = await apiClient.get<{ data?: StudentNotice[] }>('/api/student/notices')
  // A web server's HTML error page arrives as a 200 string; it must not read as "no notices".
  if (!Array.isArray(data?.data)) throw new Error('Unexpected response')
  return data.data
}

/** A notice an administrator has resolved: kept for the student as history. */
export interface ResolvedNotice extends StudentNotice {
  resolved_at: string | null
}

export const getResolvedNotices = async (): Promise<ResolvedNotice[]> => {
  const { data } = await apiClient.get<{ data?: ResolvedNotice[] }>('/api/student/notices', { params: { state: 'resolved' } })
  if (!Array.isArray(data?.data)) throw new Error('Unexpected response')
  return data.data
}

