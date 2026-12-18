import apiClient from '@/services/apiClient'

// One enrolled course as its student sees it (#53). The server sends only published modules and
// lessons and only the instructors assigned to the course today.

export type CourseInstructor = { id: string; name: string; avatar_url: string | null; role: 'lead' | 'assistant' | string }

export type OutlineLesson = { id: string; title: string; order_index: number; /** Whether this student has completed it (#55). */ completed?: boolean }

export type OutlineModule = { id: string; title: string; description: string | null; order_index: number; lessons: OutlineLesson[] }

export type StudentCourseDetails = {
  course: { id: string; title: string; description: string | null; duration_value: number | null; duration_unit: string | null }
  instructors: CourseInstructor[]
  modules: OutlineModule[]
  /** Progress is worked out on the server, the same figure as the dashboard and course list (#55). */
  enrollment: { progress_percentage: number; completed_lessons?: number; total_lessons?: number }
}

export type CourseProgress = { progress_percentage: number; completed_lessons: number; total_lessons: number }

export type LessonCompletion = { lesson_id: string; completed: boolean; completed_at: string | null; progress: CourseProgress }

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

/** Marks a lesson complete or not complete for the signed-in student; repeating it changes nothing. */
export const setLessonCompletion = async (courseId: string, lessonId: string, completed: boolean) => {
  const response = completed
    ? await apiClient.put<{ data: LessonCompletion }>(`/api/student/courses/${courseId}/lessons/${lessonId}/completion`)
    : await apiClient.delete<{ data: LessonCompletion }>(`/api/student/courses/${courseId}/lessons/${lessonId}/completion`)
  return response.data.data
}

/** One lesson as its entitled student reads it: formatted text and an optional YouTube video. */
export type LessonDetail = {
  id: string
  title: string
  description: string | null
  /** Sanitised HTML, or plain text from before the editor existed. Null when the student may not read it. */
  content: string | null
  video_url: string | null
  video_title: string | null
  order_index: number
}

export type LessonModuleDetail = { id: string; title: string; order_index: number; lessons: LessonDetail[] }

export type CourseLessons = {
  course_id: string
  /** Lesson content, video included, is only sent when allowed is true. */
  content_access: { allowed: boolean; reason: string | null }
  modules: LessonModuleDetail[]
}

export const getCourseLessons = async (courseId: string, signal?: AbortSignal) =>
  (await apiClient.get<CourseLessons>(`/api/courses/${courseId}/curriculum`, { signal })).data
