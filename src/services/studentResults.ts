import apiClient from '@/services/apiClient'

export interface StudentQuestionResult {
  question_id: string
  prompt: string
  score: string | number | null
  max_score: string | number
  is_correct: boolean | null
  feedback: string | null
}

export interface StudentResult {
  id: string
  type: 'assignment' | 'quiz'
  title: string
  score: string | number
  max_score: string | number
  feedback: string | null
  released_at: string
  /** The grade was changed after it was released. */
  amended?: boolean
  questions?: StudentQuestionResult[]
}

export interface StudentCourseResults {
  course_id: string
  course_title: string
  results: StudentResult[]
}

export const getStudentResults = async (signal?: AbortSignal): Promise<StudentCourseResults[]> => {
  const { data } = await apiClient.get<StudentCourseResults[]>('/api/student/results', { signal })
  return Array.isArray(data) ? data : []
}
