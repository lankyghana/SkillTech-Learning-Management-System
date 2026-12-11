// Quiz authoring (#72): /api/courses/{courseId}/quizzes and /api/quizzes/{id}. Only the courses the
// instructor is assigned to are accepted; the server refuses the rest with 403. Every answer is the
// whole quiz, so the screen always shows what is stored. Rules (publication, the edit rule once a
// quiz has attempts) are enforced by the server: docs/QUIZ_AUTHORING.md.
import apiClient from '@/services/apiClient'

export type QuizStatus = 'draft' | 'published' | 'closed' | 'archived'
export type QuestionType = 'multiple_choice' | 'multiple_response' | 'true_false' | 'short_answer' | 'essay'
export type AttemptScoring = 'highest' | 'latest'
export type ResultsRelease = 'immediate' | 'after_close' | 'manual'

export interface QuizOption {
  id: string
  label: string
  is_correct: boolean
  order_index: number
}

export interface QuizQuestion {
  id: string
  type: QuestionType
  /** `manual` questions wait for an instructor to mark them. */
  marking: 'auto' | 'manual'
  needs_human_marking: boolean
  prompt: string
  marks: number
  order_index: number
  model_answer: string | null
  /** True/false questions only. */
  correct_answer: boolean | null
  accepted_answers: string[]
  case_sensitive: boolean
  options: QuizOption[]
}

export interface QuizSummary {
  id: string
  course_id: string
  module_id: string | null
  title: string
  instructions: string | null
  status: QuizStatus
  /** ISO 8601 */
  opens_at: string | null
  closes_at: string | null
  duration_minutes: number | null
  max_attempts: number
  attempt_scoring: AttemptScoring
  /** The sum of the question marks. */
  total_marks: number
  pass_marks: number | null
  shuffle_questions: boolean
  results_release: ResultsRelease
  published_at: string | null
  questions_count: number
  attempts_count: number
  /** True once students have attempted the quiz: scoring fields can no longer change. */
  locked: boolean
  updated_at: string | null
}

export interface QuizDetail extends QuizSummary {
  questions: QuizQuestion[]
}

export type QuizSettings = Partial<
  Pick<
    QuizSummary,
    'title' | 'instructions' | 'module_id' | 'opens_at' | 'closes_at' | 'duration_minutes' | 'max_attempts' | 'attempt_scoring' | 'pass_marks' | 'shuffle_questions' | 'results_release'
  >
>

export interface QuestionInput {
  type?: QuestionType
  prompt?: string
  marks?: number
  model_answer?: string | null
  options?: { label: string; is_correct: boolean }[]
  correct_answer?: boolean
  accepted_answers?: string[]
  case_sensitive?: boolean
}

type One = { data: QuizDetail }

export const listQuizzes = async (courseId: string, signal?: AbortSignal) =>
  (await apiClient.get<{ data: QuizSummary[] }>(`/api/courses/${courseId}/quizzes`, { signal })).data.data

export const createQuiz = async (courseId: string, body: QuizSettings & { title: string }) =>
  (await apiClient.post<One>(`/api/courses/${courseId}/quizzes`, body)).data.data

export const getQuiz = async (id: string, signal?: AbortSignal) => (await apiClient.get<One>(`/api/quizzes/${id}`, { signal })).data.data

export const updateQuiz = async (id: string, body: QuizSettings) => (await apiClient.put<One>(`/api/quizzes/${id}`, body)).data.data

export const deleteQuiz = async (id: string) =>
  (await apiClient.delete<{ data: { outcome: 'deleted' | 'archived' } }>(`/api/quizzes/${id}`)).data.data.outcome

export const publishQuiz = async (id: string) => (await apiClient.post<One>(`/api/quizzes/${id}/publish`)).data.data

export const unpublishQuiz = async (id: string) => (await apiClient.post<One>(`/api/quizzes/${id}/unpublish`)).data.data

export const addQuestion = async (id: string, body: QuestionInput) => (await apiClient.post<One>(`/api/quizzes/${id}/questions`, body)).data.data

export const updateQuestion = async (id: string, questionId: string, body: QuestionInput) =>
  (await apiClient.put<One>(`/api/quizzes/${id}/questions/${questionId}`, body)).data.data

export const removeQuestion = async (id: string, questionId: string) =>
  (await apiClient.delete<One>(`/api/quizzes/${id}/questions/${questionId}`)).data.data

export const reorderQuestions = async (id: string, ids: string[]) => (await apiClient.put<One>(`/api/quizzes/${id}/questions/order`, { ids })).data.data
