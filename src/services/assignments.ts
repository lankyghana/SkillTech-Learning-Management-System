// Assignment calls to the Laravel API (backend/routes/api.php):
// - getAssignments                → GET  /api/student/assignments           (student: assignments in enrolled courses)
// - listAssignments               → GET  /api/assignments[?mine_only=1]     (instructor/admin)
// - createAssignment              → POST /api/assignments                   (instructor/admin)
// - listSubmissionsForAssignment  → GET  /api/assignments/{id}/submissions  (instructor/admin)
// - gradeSubmission               → POST /api/submissions/{id}/grade        (instructor/admin)
// - getAssignment / updateAssignment / deleteAssignment → GET/PUT/DELETE /api/assignments/{id} (instructor/admin)
// - publishAssignment / closeAssignment / archiveAssignment → POST /api/assignments/{id}/publish|close|archive
// - listMissing                   → GET  /api/assignments/{id}/missing      (students who handed nothing in)
// - releaseGrade / releaseAllGrades → POST /api/submissions/{id}/grade/release, POST /api/assignments/{id}/grades/release
// Student submissions are sent from src/pages/student/AssignmentView.tsx.
import apiClient from './apiClient'
import { apiErrorMessage } from '@/lib/apiError'
import type { Assignment, SubmissionWithFiles, Grade } from '@/types'

export interface AssignmentInput {
  title: string
  instructions?: string
  /** null clears the date. */
  due_at?: string | null
  opens_at?: string | null
  course_id?: string
  max_marks?: number
  submission_type?: 'text' | 'file' | 'text_and_file'
  allow_late?: boolean
  /** Create and publish in one step. */
  publish?: boolean
}

export interface MissingWork {
  past_deadline: boolean
  students: { id: number; name: string; email: string }[]
}

/** Only what was given goes to the server, so an edit never blanks a field it did not touch. */
const assignmentBody = (payload: Partial<AssignmentInput>) => {
  const body: Record<string, unknown> = {}
  for (const [key, value] of Object.entries(payload)) {
    if (value !== undefined && value !== '') body[key] = value
  }
  return body
}

type ServiceResult<T> = Promise<{ error?: Error; data?: T }>

export const assignmentsService = {
  getAssignments: async (): ServiceResult<Assignment[]> => {
    try {
      const { data } = await apiClient.get('/api/student/assignments')
      return { data: (data ?? []) as Assignment[] }
    } catch (err: unknown) {
      return { error: err instanceof Error ? err : new Error('Failed to load assignments') }
    }
  },

  listAssignments: async (options: { mineOnly: boolean }): Promise<Assignment[]> => {
    try {
      const qs = options.mineOnly ? '?mine_only=1' : ''
      const { data } = await apiClient.get(`/api/assignments${qs}`)
      return (data ?? []) as Assignment[]
    } catch (err) {
      console.error('listAssignments error', err)
      return []
    }
  },

  createAssignment: async (payload: AssignmentInput): ServiceResult<Assignment> => {
    try {
      const { data } = await apiClient.post('/api/assignments', assignmentBody(payload))
      return { data: data as Assignment }
    } catch (err: unknown) {
      return { error: new Error(apiErrorMessage(err, 'Failed to create assignment')) }
    }
  },

  getAssignment: async (id: string): Promise<Assignment> => (await apiClient.get(`/api/assignments/${id}`)).data as Assignment,

  updateAssignment: async (id: string, payload: Partial<AssignmentInput>): Promise<Assignment> =>
    (await apiClient.put(`/api/assignments/${id}`, assignmentBody(payload))).data as Assignment,

  /** Refused with 409 `ASSIGNMENT_HAS_SUBMISSIONS` once any student has handed work in. */
  deleteAssignment: async (id: string): Promise<void> => {
    await apiClient.delete(`/api/assignments/${id}`)
  },

  publishAssignment: async (id: string): Promise<Assignment> => (await apiClient.post(`/api/assignments/${id}/publish`)).data as Assignment,

  closeAssignment: async (id: string): Promise<Assignment> => (await apiClient.post(`/api/assignments/${id}/close`)).data as Assignment,

  archiveAssignment: async (id: string): Promise<Assignment> => (await apiClient.post(`/api/assignments/${id}/archive`)).data as Assignment,

  listArchived: async (): Promise<Assignment[]> => ((await apiClient.get('/api/assignments?status=archived')).data ?? []) as Assignment[],

  listMissing: async (id: string): Promise<MissingWork> => (await apiClient.get(`/api/assignments/${id}/missing`)).data as MissingWork,

  releaseGrade: async (submissionId: string): Promise<Grade> => (await apiClient.post(`/api/submissions/${submissionId}/grade/release`)).data as Grade,

  releaseAllGrades: async (id: string): Promise<{ released: number }> =>
    (await apiClient.post(`/api/assignments/${id}/grades/release`)).data as { released: number },

  listSubmissionsForAssignment: async (assignmentId: string): Promise<SubmissionWithFiles[]> => {
    try {
      const { data } = await apiClient.get(`/api/assignments/${assignmentId}/submissions`)
      return (data ?? []) as SubmissionWithFiles[]
    } catch (err) {
      console.error('listSubmissionsForAssignment', err)
      return []
    }
  },

  gradeSubmission: async (
    submissionId: string,
    payload: { score: number; maxScore?: number; feedback?: string; release?: boolean }
  ): ServiceResult<Grade> => {
    try {
      const body: { score: number; max_score?: number; feedback?: string; release?: boolean } = {
        score: payload.score,
      }
      if (payload.maxScore !== undefined) body.max_score = payload.maxScore
      if (payload.feedback !== undefined) body.feedback = payload.feedback
      if (payload.release) body.release = true

      const { data } = await apiClient.post(`/api/submissions/${submissionId}/grade`, body)
      return { data: data as Grade }
    } catch (err: unknown) {
      return { error: new Error(apiErrorMessage(err, 'Failed to grade submission')) }
    }
  },
}

