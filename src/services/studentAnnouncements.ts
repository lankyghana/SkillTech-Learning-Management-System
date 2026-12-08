// The live announcements addressed to the signed-in student (#40).
import apiClient from '@/services/apiClient'

export interface StudentAnnouncement {
  id: string
  title: string
  /** Plain text. */
  content: string
  audience: string
  /** The course or cohort it was written for, or null. */
  audience_name: string | null
  published_at: string | null
}

export const getStudentAnnouncements = async (): Promise<StudentAnnouncement[]> => {
  const response = await apiClient.get<{ data?: unknown }>('/api/student/announcements')
  const items = response?.data?.data
  // Anything else is a failure, not "no announcements".
  if (!Array.isArray(items)) throw new Error('Unexpected announcements response')
  return items as StudentAnnouncement[]
}
