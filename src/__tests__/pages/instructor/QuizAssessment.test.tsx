import { describe, it, expect, vi, beforeEach } from 'vitest'
import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import apiClient from '@/services/apiClient'
import { QuizAttempts } from '@/pages/instructor/QuizAttempts'
import { QuizAttemptMarking } from '@/pages/instructor/QuizAttemptMarking'

// Reviewing attempts, marking the questions that need a person, and releasing results (#73).

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn(), post: vi.fn() } }))

const api = { get: vi.mocked(apiClient.get), post: vi.mocked(apiClient.post) }

const router = { v7_startTransition: true, v7_relativeSplatPath: true } as const

const attempt = (id: string, name: string, changes = {}) => ({
  id, attempt_no: 1, status: 'graded', student: { id: 1, name, email: `${name.toLowerCase()}@example.test` },
  started_at: null, submitted_at: '2026-12-01T10:00:00Z', auto_score: 4, score: 4, total_marks: 10, needs_marking: 0, ...changes,
})

const listing = (changes = {}, quiz = {}) => ({
  data: {
    data: [attempt('a1', 'Ama', { status: 'awaiting_review', score: null, needs_marking: 1 }), attempt('a2', 'Kofi')],
    quiz: { id: 'q1', title: 'Midterm', total_marks: 10, results_release: 'manual', results_released: false, results_released_at: null, ...quiz },
    awaiting_review: 1,
    ...changes,
  },
})

const renderAttempts = () =>
  render(
    <MemoryRouter initialEntries={['/instructor/quizzes/q1/attempts']} future={router}>
      <Routes><Route path="/instructor/quizzes/:id/attempts" element={<QuizAttempts />} /></Routes>
    </MemoryRouter>,
  )

describe('Quiz attempts', () => {
  beforeEach(() => {
    api.get.mockReset()
    api.post.mockReset()
    api.get.mockResolvedValue(listing())
  })

  it('lists attempts, putting what needs marking first with a way in', async () => {
    renderAttempts()

    expect(await screen.findByText('Ama')).toBeInTheDocument()
    expect(screen.getByText(/1 attempt waiting to be marked/)).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Mark Ama, attempt 1' })).toHaveAttribute('href', '/instructor/quiz-attempts/a1')
    expect(screen.getByRole('link', { name: 'Review Kofi, attempt 1' })).toBeInTheDocument()
    expect(screen.getByText('4 / 10')).toBeInTheDocument()
  })

  it('releases results for a quiz that is released by hand, and warns that some are unmarked', async () => {
    api.post.mockResolvedValue({ data: { data: { released: true } } })
    renderAttempts()

    expect(await screen.findByText(/1 attempt is not marked yet/)).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Release results' }))

    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/api/quizzes/q1/results/release'))
    expect(await screen.findByText('Results are now visible to students.')).toBeInTheDocument()
  })

  it('offers no release button when results are released by themselves', async () => {
    api.get.mockResolvedValue(listing({}, { results_release: 'immediate' }))
    renderAttempts()

    expect(await screen.findByText(/Released automatically/)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Release results' })).not.toBeInTheDocument()
  })

  it('says so when the server refuses to release', async () => {
    api.post.mockRejectedValue({ isAxiosError: true, response: { status: 409, data: { message: 'This quiz releases its results by itself.' } } })
    renderAttempts()

    fireEvent.click(await screen.findByRole('button', { name: 'Release results' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('This quiz releases its results by itself.')
  })
})

const question = (id: string, changes = {}) => ({
  question_id: id, type: 'essay', prompt: 'Explain closures.', marks: 5, marking: 'manual', options: [], selected_option_ids: [],
  answer_text: 'A closure keeps its scope.', is_correct: null, marks_awarded: null, feedback: null, marked_at: null, needs_marking: true, ...changes,
})

const detail = (changes = {}) => ({
  id: 'a1', attempt_no: 1, status: 'awaiting_review', student: { id: 1, name: 'Ama', email: 'ama@example.test' },
  quiz: { id: 'q1', title: 'Midterm', total_marks: 10 }, submitted_at: null, auto_score: 4, score: null,
  questions: [
    question('essay1'),
    question('mc1', {
      type: 'multiple_choice', marking: 'auto', prompt: 'Pick one', marks: 5, answer_text: null, marks_awarded: 4, needs_marking: false,
      options: [{ id: 'o1', label: 'Right', is_correct: true }, { id: 'o2', label: 'Wrong', is_correct: false }], selected_option_ids: ['o1'],
    }),
  ],
  ...changes,
})

const renderMarking = () =>
  render(
    <MemoryRouter initialEntries={['/instructor/quiz-attempts/a1']} future={router}>
      <Routes><Route path="/instructor/quiz-attempts/:id" element={<QuizAttemptMarking />} /></Routes>
    </MemoryRouter>,
  )

describe('Marking an attempt', () => {
  beforeEach(() => {
    api.get.mockReset()
    api.post.mockReset()
    api.get.mockResolvedValue({ data: { data: detail() } })
  })

  it('shows the student’s answers and takes marks only for questions that need a person', async () => {
    renderMarking()

    expect(await screen.findByText('A closure keeps its scope.')).toBeInTheDocument()
    expect(screen.getByLabelText('Marks (0–5)')).toBeInTheDocument()
    expect(screen.getAllByLabelText(/^Marks \(/)).toHaveLength(1)
    expect(screen.getByText('Marked by the system: 4 / 5.')).toBeInTheDocument()
  })

  it('refuses marks above what the question is worth before sending anything', async () => {
    renderMarking()

    fireEvent.change(await screen.findByLabelText('Marks (0–5)'), { target: { value: '9' } })
    fireEvent.click(screen.getByRole('button', { name: 'Save marks' }))

    expect(screen.getAllByRole('alert')[0]).toHaveTextContent('Marks must be between 0 and 5.')
    expect(api.post).not.toHaveBeenCalled()
  })

  it('sends the marks and feedback, then shows the final result', async () => {
    api.post.mockResolvedValue({ data: { data: detail({ status: 'graded', score: 8, questions: [question('essay1', { marks_awarded: 4, needs_marking: false }), detail().questions[1]] }) } })
    renderMarking()

    fireEvent.change(await screen.findByLabelText('Marks (0–5)'), { target: { value: '4' } })
    fireEvent.change(screen.getByLabelText('Feedback (optional)'), { target: { value: 'Good start.' } })
    fireEvent.click(screen.getByRole('button', { name: 'Save marks' }))

    await waitFor(() =>
      expect(api.post).toHaveBeenCalledWith('/api/quiz-attempts/a1/marks', { marks: [{ question_id: 'essay1', marks_awarded: 4, feedback: 'Good start.' }] }),
    )
    expect(await screen.findByText('Marks saved. This attempt is fully marked.')).toBeInTheDocument()
    expect(screen.getByText(/Final score 8 \/ 10/)).toBeInTheDocument()
  })

  it('does not show a mark form when nothing in the quiz needs marking', async () => {
    api.get.mockResolvedValue({ data: { data: detail({ status: 'graded', questions: [detail().questions[1]] }) } })
    renderMarking()

    expect(await screen.findByText(/marked by the system, so there is nothing to mark by hand/)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Save marks' })).not.toBeInTheDocument()
  })
})
