import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { act, fireEvent, render, screen } from '@testing-library/react'
import { AxiosError, type AxiosResponse } from 'axios'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import apiClient from '@/services/apiClient'
import type { QuizAttempt } from '@/services/studentQuizzes'
import { SAVE_DELAY_MS, StudentQuizAttempt, formatClock } from '@/pages/student/QuizAttempt'

// Taking a quiz (#58): the countdown comes from the server, answers autosave and survive a refresh,
// and when time is up the server's submitted attempt is shown.

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn() } }))

const api = { get: vi.mocked(apiClient.get), post: vi.mocked(apiClient.post), put: vi.mocked(apiClient.put) }

const attempt = (changes: Partial<QuizAttempt> = {}): QuizAttempt => ({
  id: 'a1', attempt_no: 1, status: 'in_progress', started_at: '2027-03-01T10:00:00Z', submitted_at: null, timed_out: false,
  quiz: { id: 'z1', course_id: 'c1', title: 'Week one quiz', instructions: 'Read each question.', duration_minutes: 30, total_marks: 8 },
  result: null, expires_at: '2027-03-01T10:30:00Z', server_time: '2027-03-01T10:00:00Z', seconds_remaining: 1800,
  questions: [
    { id: 'q1', type: 'multiple_choice', prompt: 'Which tag makes a link?', marks: 2, options: [{ id: 'o1', label: '<a>' }, { id: 'o2', label: '<p>' }] },
    { id: 'q2', type: 'essay', prompt: 'Explain the box model.', marks: 5, options: [] },
    { id: 'q3', type: 'multiple_response', prompt: 'Pick the headings', marks: 1, options: [{ id: 'o3', label: '<h1>' }, { id: 'o4', label: '<h2>' }] },
  ],
  answers: {},
  ...changes,
})

const receipt = (seconds: number | null) => ({ data: { data: { expires_at: null, server_time: '2027-03-01T10:00:05Z', seconds_remaining: seconds, saved_at: '2027-03-01T10:00:05Z' } } })

const conflict = () => new AxiosError('Conflict', 'ERR_BAD_REQUEST', undefined, undefined, { status: 409, data: { code: 'ATTEMPT_EXPIRED', message: 'Time is up.' } } as AxiosResponse)

const renderPage = () =>
  render(
    <MemoryRouter initialEntries={['/dashboard/quiz-attempts/a1']} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Routes>
        <Route path="/dashboard/quiz-attempts/:id" element={<StudentQuizAttempt />} />
        <Route path="/dashboard/quizzes/:id" element={<p>Quiz page</p>} />
      </Routes>
    </MemoryRouter>
  )

/** Renders and lets the first load finish. */
const open = async () => {
  renderPage()
  await act(async () => {
    await vi.advanceTimersByTimeAsync(0)
  })
}

const pass = async (ms: number) => {
  await act(async () => {
    await vi.advanceTimersByTimeAsync(ms)
  })
}

describe('Taking a quiz', () => {
  beforeEach(() => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'setInterval', 'clearInterval', 'performance'] })
    Object.values(api).forEach((mock) => mock.mockReset())
    api.get.mockResolvedValue({ data: { data: attempt() } })
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('formats the clock', () => {
    expect(formatClock(1800)).toBe('30:00')
    expect(formatClock(65)).toBe('1:05')
    expect(formatClock(0)).toBe('0:00')
  })

  it('shows the questions and a countdown from the server’s seconds', async () => {
    await open()

    expect(screen.getByRole('heading', { name: 'Week one quiz' })).toBeInTheDocument()
    expect(screen.getByRole('timer')).toHaveTextContent('30:00')
    expect(screen.getByText(/Which tag makes a link/)).toBeInTheDocument()
    expect(screen.getAllByRole('radio')).toHaveLength(2)
    expect(screen.getAllByRole('checkbox')).toHaveLength(2)

    await pass(5000)
    expect(screen.getByRole('timer')).toHaveTextContent('29:55')
  })

  it('restores answers saved before a refresh', async () => {
    api.get.mockResolvedValue({ data: { data: attempt({ answers: { q1: { selected_option_ids: ['o2'], answer_text: null }, q2: { selected_option_ids: [], answer_text: 'Four boxes.' } } }) } })
    await open()

    expect(screen.getByRole('radio', { name: '<p>' })).toBeChecked()
    expect(screen.getByRole('radio', { name: '<a>' })).not.toBeChecked()
    expect(screen.getByLabelText('Answer to question 2')).toHaveValue('Four boxes.')
  })

  it('saves a changed answer shortly after, re-syncs the clock, and says so', async () => {
    api.put.mockResolvedValue(receipt(1700))
    await open()

    fireEvent.click(screen.getByRole('radio', { name: '<a>' }))
    fireEvent.change(screen.getByLabelText('Answer to question 2'), { target: { value: 'Content' } })
    expect(api.put).not.toHaveBeenCalled()

    await pass(SAVE_DELAY_MS)

    expect(api.put).toHaveBeenCalledTimes(1)
    expect(api.put).toHaveBeenCalledWith('/api/student/quiz-attempts/a1/answers', {
      answers: [{ question_id: 'q1', selected_option_ids: ['o1'] }, { question_id: 'q2', answer_text: 'Content' }],
    })
    expect(screen.getByTestId('save-state')).toHaveTextContent('All answers saved')
    expect(screen.getByRole('timer')).toHaveTextContent('28:20')
  })

  it('collects several quick changes into one save, with the latest value', async () => {
    api.put.mockResolvedValue(receipt(1790))
    await open()

    const box = screen.getByLabelText('Answer to question 2')
    for (const text of ['C', 'Co', 'Con']) {
      fireEvent.change(box, { target: { value: text } })
      await pass(200)
    }
    await pass(SAVE_DELAY_MS)

    expect(api.put).toHaveBeenCalledTimes(1)
    expect(api.put).toHaveBeenCalledWith('/api/student/quiz-attempts/a1/answers', { answers: [{ question_id: 'q2', answer_text: 'Con' }] })
  })

  it('keeps what was typed and retries when a save fails', async () => {
    api.put.mockRejectedValueOnce(new Error('offline')).mockResolvedValue(receipt(1700))
    await open()

    fireEvent.change(screen.getByLabelText('Answer to question 2'), { target: { value: 'Draft' } })
    await pass(SAVE_DELAY_MS)
    expect(screen.getByTestId('save-state')).toHaveTextContent('Not saved yet')
    expect(screen.getByLabelText('Answer to question 2')).toHaveValue('Draft')

    await pass(5000)
    expect(api.put).toHaveBeenCalledTimes(2)
    expect(screen.getByTestId('save-state')).toHaveTextContent('All answers saved')
  })

  it('asks the server when the countdown ends and shows the submitted attempt', async () => {
    await open()
    api.get.mockResolvedValue({ data: { data: attempt({ status: 'graded', timed_out: true, seconds_remaining: null, questions: undefined, answers: undefined }) } })

    await pass(1800 * 1000)

    expect(api.get).toHaveBeenCalledTimes(2)
    expect(screen.getByRole('status')).toHaveTextContent('Time ran out. Your attempt was submitted with the answers you had saved.')
    expect(screen.queryByRole('timer')).not.toBeInTheDocument()
    expect(screen.queryByRole('radio')).not.toBeInTheDocument()
  })

  it('shows the finished attempt when the server refuses a save because time is up', async () => {
    api.put.mockRejectedValue(conflict())
    await open()
    api.get.mockResolvedValue({ data: { data: attempt({ status: 'awaiting_review', timed_out: true, seconds_remaining: null, questions: undefined, answers: undefined }) } })

    fireEvent.change(screen.getByLabelText('Answer to question 2'), { target: { value: 'Too late' } })
    await pass(SAVE_DELAY_MS)

    expect(screen.getByRole('status')).toHaveTextContent('Time ran out')
    expect(api.put).toHaveBeenCalledTimes(1)
  })

  it('asks for confirmation, then submits every answer and shows the result', async () => {
    api.post.mockResolvedValue({
      data: { data: attempt({ status: 'graded', seconds_remaining: null, questions: undefined, answers: undefined, result: { score: 6, total_marks: 8, passed: true } }) },
    })
    await open()

    fireEvent.click(screen.getByRole('radio', { name: '<a>' }))
    fireEvent.click(screen.getByRole('checkbox', { name: '<h1>' }))
    fireEvent.click(screen.getByRole('button', { name: 'Submit quiz' }))
    expect(api.post).not.toHaveBeenCalled()
    expect(screen.getByRole('group', { name: 'Confirm submission' })).toBeInTheDocument()

    await act(async () => {
      fireEvent.click(screen.getByRole('button', { name: 'Yes, submit' }))
      await vi.advanceTimersByTimeAsync(0)
    })

    expect(api.post).toHaveBeenCalledWith('/api/student/quiz-attempts/a1/submit', {
      answers: [
        { question_id: 'q1', selected_option_ids: ['o1'] },
        { question_id: 'q2', answer_text: '' },
        { question_id: 'q3', selected_option_ids: ['o3'] },
      ],
    })
    expect(screen.getByText(/You scored 6 out of 8 — passed/)).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Back to the quiz' })).toHaveAttribute('href', '/dashboard/quizzes/z1')
  })

  it('keeps the quiz open and says so when a submit fails', async () => {
    api.post.mockRejectedValue(new Error('offline'))
    await open()

    fireEvent.click(screen.getByRole('button', { name: 'Submit quiz' }))
    await act(async () => {
      fireEvent.click(screen.getByRole('button', { name: 'Yes, submit' }))
      await vi.advanceTimersByTimeAsync(0)
    })

    expect(screen.getByRole('alert')).toHaveTextContent('Your answers are saved; try again.')
    expect(screen.getByRole('timer')).toBeInTheDocument()
  })

  it('shows an attempt that is already over, with no timer', async () => {
    api.get.mockResolvedValue({ data: { data: attempt({ status: 'awaiting_review', seconds_remaining: null, questions: undefined, answers: undefined }) } })
    await open()

    expect(screen.getByRole('status')).toHaveTextContent('waiting to be marked')
    expect(screen.queryByRole('timer')).not.toBeInTheDocument()
  })

  it('has no timer for a quiz without a time limit', async () => {
    api.get.mockResolvedValue({ data: { data: attempt({ expires_at: null, seconds_remaining: null }) } })
    await open()

    expect(screen.queryByRole('timer')).not.toBeInTheDocument()
    expect(screen.getByText(/Which tag makes a link/)).toBeInTheDocument()
  })
})
