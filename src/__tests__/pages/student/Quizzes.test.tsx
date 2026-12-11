import { describe, it, expect, vi, beforeEach } from 'vitest'
import { act, fireEvent, render, screen } from '@testing-library/react'
import { AxiosError, type AxiosResponse } from 'axios'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import apiClient from '@/services/apiClient'
import type { StudentQuiz } from '@/services/studentQuizzes'
import { StudentQuizzes } from '@/pages/student/Quizzes'
import { QuizDetails } from '@/pages/student/QuizDetails'

// The student's quiz list and a quiz's page (#58).

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn(), post: vi.fn() } }))

const api = { get: vi.mocked(apiClient.get), post: vi.mocked(apiClient.post) }

const quiz = (changes: Partial<StudentQuiz> = {}): StudentQuiz => ({
  id: 'z1', course_id: 'c1', course_title: 'Web Development', title: 'Week one quiz', availability: 'open',
  opens_at: null, closes_at: '2027-03-05T17:00:00Z', duration_minutes: 30, max_attempts: 2, attempts_used: 0, attempts_remaining: 2,
  total_marks: 8, questions_count: 4, in_progress_attempt_id: null, can_start: true, blocked: null,
  instructions: 'Read each question.', attempts: [], ...changes,
})

const refusal = (code: string, message: string) => new AxiosError('Forbidden', 'ERR_BAD_REQUEST', undefined, undefined, { status: 403, data: { code, message } } as AxiosResponse)

const renderAt = (path: string) =>
  render(
    <MemoryRouter initialEntries={[path]} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Routes>
        <Route path="/dashboard/quizzes" element={<StudentQuizzes />} />
        <Route path="/dashboard/quizzes/:id" element={<QuizDetails />} />
        <Route path="/dashboard/quiz-attempts/:id" element={<p>Attempt screen</p>} />
      </Routes>
    </MemoryRouter>
  )

describe('Student quizzes', () => {
  beforeEach(() => {
    api.get.mockReset()
    api.post.mockReset()
  })

  it('lists quizzes with their window, time limit and attempts used', async () => {
    api.get.mockResolvedValue({ data: { data: [quiz(), quiz({ id: 'z2', title: 'Midterm', availability: 'upcoming', opens_at: '2027-04-01T09:00:00Z', can_start: false, blocked: { code: 'QUIZ_NOT_OPEN', message: 'This quiz has not opened yet.' }, duration_minutes: null })] } })
    renderAt('/dashboard/quizzes')

    const first = (await screen.findByRole('heading', { name: 'Week one quiz' })).closest('div')!.parentElement!
    expect(first).toHaveTextContent('30 min · 0 of 2 attempts used')
    expect(screen.getByRole('heading', { name: 'Midterm' }).closest('div')!.parentElement!).toHaveTextContent('Opens')
    expect(screen.getByText('This quiz has not opened yet.')).toBeInTheDocument()
    expect(screen.getAllByRole('link', { name: 'View' })[0]).toHaveAttribute('href', '/dashboard/quizzes/z1')
  })

  it('offers to continue an attempt in progress', async () => {
    api.get.mockResolvedValue({ data: { data: [quiz({ in_progress_attempt_id: 'a1', attempts_used: 1 })] } })
    renderAt('/dashboard/quizzes')

    expect(await screen.findByRole('link', { name: 'Continue' })).toBeInTheDocument()
    expect(screen.getByText(/Attempt in progress/)).toBeInTheDocument()
  })

  it('says so when there are no quizzes, and shows an error with a retry when loading fails', async () => {
    api.get.mockResolvedValueOnce({ data: { data: [] } })
    const { unmount } = renderAt('/dashboard/quizzes')
    expect(await screen.findByText('You have no quizzes yet.')).toBeInTheDocument()
    unmount()

    api.get.mockRejectedValueOnce(new Error('offline')).mockResolvedValue({ data: { data: [] } })
    renderAt('/dashboard/quizzes')
    expect(await screen.findByRole('alert')).toHaveTextContent('We couldn’t load your quizzes.')
    expect(screen.queryByText('You have no quizzes yet.')).not.toBeInTheDocument()
    await act(async () => {
      fireEvent.click(screen.getByRole('button', { name: 'Try again' }))
    })
    expect(await screen.findByText('You have no quizzes yet.')).toBeInTheDocument()
  })

  it('starts a quiz and opens the attempt', async () => {
    api.get.mockResolvedValue({ data: { data: quiz() } })
    api.post.mockResolvedValue({ data: { data: { id: 'a9' } } })
    renderAt('/dashboard/quizzes/z1')

    const start = await screen.findByRole('button', { name: 'Start quiz' })
    expect(screen.getByText(/You have 30 minutes once you start/)).toBeInTheDocument()
    await act(async () => {
      fireEvent.click(start)
    })

    expect(api.post).toHaveBeenCalledWith('/api/student/quizzes/z1/attempts')
    expect(await screen.findByText('Attempt screen')).toBeInTheDocument()
  })

  it('explains why a quiz cannot be started and offers no button', async () => {
    api.get.mockResolvedValue({ data: { data: quiz({ can_start: false, attempts_used: 2, attempts_remaining: 0, blocked: { code: 'ATTEMPTS_EXHAUSTED', message: 'You have used all your attempts at this quiz.' }, attempts: [{ id: 'a1', attempt_no: 1, status: 'graded', started_at: '2027-03-01T10:00:00Z', submitted_at: '2027-03-01T10:20:00Z', timed_out: false, result: { score: 5, total_marks: 8, passed: null } }] }) } })
    renderAt('/dashboard/quizzes/z1')

    expect(await screen.findByText('You have used all your attempts at this quiz.')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Start quiz|Continue attempt/ })).not.toBeInTheDocument()
    expect(screen.getByText(/Attempt 1: Marked · 5 \/ 8/)).toBeInTheDocument()
  })

  it('shows the server’s refusal when the window closed while the page was open', async () => {
    api.get.mockResolvedValue({ data: { data: quiz() } })
    api.post.mockRejectedValue(refusal('QUIZ_CLOSED', 'This quiz has closed.'))
    renderAt('/dashboard/quizzes/z1')

    const start = await screen.findByRole('button', { name: 'Start quiz' })
    await act(async () => {
      fireEvent.click(start)
    })

    expect(await screen.findByRole('alert')).toHaveTextContent('This quiz has closed.')
    expect(screen.queryByText('Attempt screen')).not.toBeInTheDocument()
  })

  it('resumes an attempt in progress from the quiz page', async () => {
    api.get.mockResolvedValue({ data: { data: quiz({ in_progress_attempt_id: 'a1', attempts_used: 1 }) } })
    renderAt('/dashboard/quizzes/z1')

    expect(await screen.findByRole('button', { name: 'Continue attempt' })).toBeInTheDocument()
  })
})
