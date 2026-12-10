import apiClient from '@/services/apiClient'

// One enrolled course as its student sees it (#53). The server sends only published modules and
// lessons and only the instructors assigned to the course today.

export type CourseInstructor = { id: string; name: string; avatar_url: string | null; role: 'lead' | 'assistant' | string }

export type OutlineLesson = { id: string; title: string; order_index: number }

export type OutlineModule = { id: string; title: string; description: string | null; order_index: number; lessons: OutlineLesson[] }

export type StudentCourseDetails = {
  course: { id: string; title: string; description: string | null; duration_value: number | null; duration_unit: string | null }
  instructors: CourseInstructor[]
  modules: OutlineModule[]
  enrollment: { progress_percentage: number }
}

/** Published course material. Stored files come with a private link signed for this student. */
export type CourseMaterialLink = {
  id: string
  title: string
  description: string | null
  file_type: 'file' | 'link' | string | null
  file_url: string | null
  file_name?: string | null
  size_bytes?: number | null
}

export const getStudentCourse = async (courseId: string, signal?: AbortSignal) =>
  (await apiClient.get<StudentCourseDetails>(`/api/student/courses/${courseId}/dashboard`, { signal })).data

export const getCourseMaterials = async (courseId: string, signal?: AbortSignal) =>
  (await apiClient.get<CourseMaterialLink[]>(`/api/courses/${courseId}/resources`, { signal })).data
