// Taking quizzes (#58): /api/student/quizzes and /api/student/quiz-attempts. Every rule (window,
// time limit, attempt limit) is enforced by the server on its own clock; this only shows what it
// says. `seconds_remaining` comes from the server and is the only source for the countdown.
import apiClient from '@/services/apiClient'

export type QuizAvailability = 'upcoming' | 'open' | 'closed'
export type AttemptStatus = 'in_progress' | 'submitted' | 'awaiting_review' | 'graded' | 'expired'
export type StudentQuestionType = 'multiple_choice' | 'multiple_response' | 'true_false' | 'short_answer' | 'essay'

export interface QuizBlock {
  code: string
  message: string
}

export interface AttemptResult {
  score: number
  total_marks: number
  passed: boolean | null
}

export interface AttemptSummary {
  id: string
  attempt_no: number
  status: AttemptStatus
  started_at: string
  submitted_at: string | null
  timed_out: boolean
  result: AttemptResult | null
}

export interface StudentQuiz {
  id: string
  course_id: string
  course_title: string | null
  title: string
  availability: QuizAvailability
  opens_at: string | null
  closes_at: string | null
  duration_minutes: number | null
  max_attempts: number
  attempts_used: number
  attempts_remaining: number
  total_marks: number
  questions_count: number
  in_progress_attempt_id: string | null
  can_start: boolean
  blocked: QuizBlock | null
  /** Details only. */
  instructions?: string | null
  attempts?: AttemptSummary[]
}

export interface AttemptQuestion {
  id: string
  type: StudentQuestionType
  prompt: string
  marks: number
  options: { id: string; label: string }[]
}

export interface SavedAnswer {
  selected_option_ids: string[]
  answer_text: string | null
}

export interface QuizAttempt {
  id: string
  attempt_no: number
  status: AttemptStatus
  started_at: string
  submitted_at: string | null
  timed_out: boolean
  quiz: { id: string; course_id: string; title: string; instructions: string | null; duration_minutes: number | null; total_marks: number }
  result: AttemptResult | null
  expires_at: string | null
  server_time: string
  /** Null when the attempt is over or has no time limit. */
  seconds_remaining: number | null
  /** Only while in progress. */
  questions?: AttemptQuestion[]
  answers?: Record<string, SavedAnswer>
}

export interface AnswerInput {
  question_id: string
  selected_option_ids?: string[]
  answer_text?: string | null
}

export interface SaveReceipt {
  expires_at: string | null
  server_time: string
  seconds_remaining: number | null
  saved_at: string
}

export const listQuizzes = async (signal?: AbortSignal) => (await apiClient.get<{ data: StudentQuiz[] }>('/api/student/quizzes', { signal })).data.data

export const getQuiz = async (id: string, signal?: AbortSignal) => (await apiClient.get<{ data: StudentQuiz }>(`/api/student/quizzes/${id}`, { signal })).data.data

/** Starts an attempt, or resumes the one in progress. */
export const startAttempt = async (quizId: string) => (await apiClient.post<{ data: QuizAttempt }>(`/api/student/quizzes/${quizId}/attempts`)).data.data

export const getAttempt = async (id: string, signal?: AbortSignal) => (await apiClient.get<{ data: QuizAttempt }>(`/api/student/quiz-attempts/${id}`, { signal })).data.data

export const saveAnswers = async (id: string, answers: AnswerInput[]) =>
  (await apiClient.put<{ data: SaveReceipt }>(`/api/student/quiz-attempts/${id}/answers`, { answers })).data.data

export const submitAttempt = async (id: string, answers: AnswerInput[]) =>
  (await apiClient.post<{ data: QuizAttempt }>(`/api/student/quiz-attempts/${id}/submit`, answers.length > 0 ? { answers } : {})).data.data
