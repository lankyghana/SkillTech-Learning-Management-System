import { describe, it, expect, vi, beforeEach } from 'vitest'
import { act, fireEvent, render, screen, within } from '@testing-library/react'
import { AxiosError, type AxiosResponse } from 'axios'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import apiClient from '@/services/apiClient'
import type { QuizDetail, QuizQuestion } from '@/services/instructorQuizzes'
import { QuizEditor } from '@/pages/instructor/QuizEditor'
import { draftFrom, payloadFrom } from '@/pages/instructor/quiz/QuestionForm'

// Quiz authoring (#72): settings, questions, publication and the locked state of a quiz that has attempts.

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }))

const api = {
  get: vi.mocked(apiClient.get),
  post: vi.mocked(apiClient.post),
  put: vi.mocked(apiClient.put),
  delete: vi.mocked(apiClient.delete),
}

const choice: QuizQuestion = {
  id: 'q1', type: 'multiple_choice', marking: 'auto', needs_human_marking: false, prompt: 'Which tag makes a link?', marks: 2, order_index: 1,
  model_answer: null, correct_answer: null, accepted_answers: [], case_sensitive: false,
  options: [
    { id: 'o1', label: '<a>', is_correct: true, order_index: 1 },
    { id: 'o2', label: '<p>', is_correct: false, order_index: 2 },
  ],
}

const essay: QuizQuestion = {
  id: 'q2', type: 'essay', marking: 'manual', needs_human_marking: true, prompt: 'Explain the box model.', marks: 5, order_index: 2,
  model_answer: 'Content, padding, border, margin.', correct_answer: null, accepted_answers: [], case_sensitive: false, options: [],
}

const quiz = (changes: Partial<QuizDetail> = {}): QuizDetail => ({
  id: 'z1', course_id: 'c9', module_id: null, title: 'Week one quiz', instructions: null, status: 'draft',
  opens_at: null, closes_at: null, duration_minutes: 30, max_attempts: 2, attempt_scoring: 'highest', total_marks: 7, pass_marks: 4,
  shuffle_questions: false, results_release: 'manual', published_at: null, questions_count: 2, attempts_count: 0, locked: false, updated_at: null,
  questions: [choice, essay], ...changes,
})

const reply = (data: QuizDetail) => ({ data: { data } })

const refusal = (errors: Record<string, string[]>) =>
  new AxiosError('Request failed', 'ERR_BAD_REQUEST', undefined, undefined, { status: 422, data: { message: 'Invalid', errors } } as AxiosResponse)

const renderPage = () =>
  render(
    <MemoryRouter initialEntries={['/instructor/quizzes/z1']} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Routes>
        <Route path="/instructor/quizzes/:id" element={<QuizEditor />} />
        <Route path="/instructor/quizzes" element={<p>Quiz list</p>} />
      </Routes>
    </MemoryRouter>
  )

describe('Quiz editor', () => {
  beforeEach(() => {
    Object.values(api).forEach((mock) => mock.mockReset())
    api.get.mockResolvedValue(reply(quiz()))
  })

  it('shows a draft as hidden from students, with each question marked auto or by an instructor', async () => {
    renderPage()

    expect(await screen.findByRole('heading', { level: 2, name: 'Week one quiz' })).toBeInTheDocument()
    expect(screen.getByTestId('quiz-status')).toHaveTextContent('Draft')
    expect(screen.getByText(/students cannot see it/)).toBeInTheDocument()
    expect(screen.getByTestId('total-marks')).toHaveTextContent('7')
    expect(screen.getByLabelText('Time limit (minutes, optional)')).toHaveValue(30)
    expect(screen.getByLabelText('Attempts allowed')).toHaveValue(2)

    const items = screen.getAllByRole('listitem').filter((item) => item.textContent?.includes('Marked'))
    expect(items[0]).toHaveTextContent('Marked automatically')
    expect(items[1]).toHaveTextContent('Marked by an instructor')
  })

  it('saves the settings, including the availability window, as ISO times', async () => {
    api.put.mockResolvedValue(reply(quiz({ title: 'Renamed', max_attempts: 3 })))
    renderPage()

    await screen.findByLabelText('Title')
    fireEvent.change(screen.getByLabelText('Title'), { target: { value: 'Renamed' } })
    fireEvent.change(screen.getByLabelText('Attempts allowed'), { target: { value: '3' } })
    fireEvent.change(screen.getByLabelText('Opens'), { target: { value: '2027-01-10T09:00' } })
    fireEvent.change(screen.getByLabelText('Closes'), { target: { value: '2027-01-12T17:30' } })
    await act(async () => {
      fireEvent.click(screen.getByRole('button', { name: 'Save settings' }))
    })

    expect(api.put).toHaveBeenCalledWith('/api/quizzes/z1', expect.objectContaining({
      title: 'Renamed',
      max_attempts: 3,
      duration_minutes: 30,
      pass_marks: 4,
      opens_at: new Date('2027-01-10T09:00').toISOString(),
      closes_at: new Date('2027-01-12T17:30').toISOString(),
    }))
    expect(screen.getByRole('status')).toHaveTextContent('Settings saved.')
  })

  it('publishes, and says why when the server refuses', async () => {
    api.post.mockRejectedValueOnce(refusal({ quiz: ['Add at least one question.'] }))
    renderPage()

    const publish = await screen.findByRole('button', { name: 'Publish' })
    await act(async () => {
      fireEvent.click(publish)
    })
    expect(screen.getByRole('alert')).toHaveTextContent('Add at least one question.')
    expect(screen.getByTestId('quiz-status')).toHaveTextContent('Draft')

    api.post.mockResolvedValueOnce(reply(quiz({ status: 'published', published_at: '2026-12-11T10:00:00Z' })))
    await act(async () => {
      fireEvent.click(screen.getByRole('button', { name: 'Publish' }))
    })

    expect(api.post).toHaveBeenLastCalledWith('/api/quizzes/z1/publish')
    expect(screen.getByTestId('quiz-status')).toHaveTextContent('Published')
    expect(screen.getByRole('button', { name: 'Unpublish' })).toBeEnabled()
    expect(screen.queryByRole('alert')).not.toBeInTheDocument()
  })

  it('adds a multiple choice question with one correct option', async () => {
    api.post.mockResolvedValue(reply(quiz({ questions_count: 3, total_marks: 9 })))
    renderPage()

    fireEvent.click(await screen.findByRole('button', { name: 'Add question' }))
    const form = screen.getByRole('form', { name: 'New question' })
    expect(within(form).getByTestId('marking-note')).toHaveTextContent('Marked automatically')
    fireEvent.change(within(form).getByLabelText('Question'), { target: { value: 'Pick the heading tag' } })
    fireEvent.change(within(form).getByLabelText('Marks'), { target: { value: '2' } })
    fireEvent.change(within(form).getByLabelText('Option 1'), { target: { value: '<h1>' } })
    fireEvent.change(within(form).getByLabelText('Option 2'), { target: { value: '<b>' } })
    await act(async () => {
      fireEvent.click(within(form).getByRole('button', { name: 'Add question' }))
    })

    expect(api.post).toHaveBeenCalledWith('/api/quizzes/z1/questions', {
      type: 'multiple_choice', prompt: 'Pick the heading tag', model_answer: null, marks: 2,
      options: [{ label: '<h1>', is_correct: true }, { label: '<b>', is_correct: false }],
    })
    expect(screen.getByTestId('total-marks')).toHaveTextContent('9')
    expect(screen.queryByRole('form', { name: 'New question' })).not.toBeInTheDocument()
  })

  it('flags an essay as marked by an instructor while it is being written', async () => {
    renderPage()

    fireEvent.click(await screen.findByRole('button', { name: 'Add question' }))
    const form = screen.getByRole('form', { name: 'New question' })
    fireEvent.change(within(form).getByLabelText('Question type'), { target: { value: 'essay' } })

    expect(within(form).getByTestId('marking-note')).toHaveTextContent('Marked by an instructor')
    expect(within(form).queryByLabelText('Option 1')).not.toBeInTheDocument()
    expect(within(form).getByLabelText('Model answer (only you see this)')).toBeInTheDocument()

    fireEvent.change(within(form).getByLabelText('Question type'), { target: { value: 'short_answer' } })
    expect(within(form).getByTestId('marking-note')).toHaveTextContent('Marked by an instructor')
    fireEvent.change(within(form).getByLabelText('Accepted answers (one per line, optional)'), { target: { value: 'Accra' } })
    expect(within(form).getByTestId('marking-note')).toHaveTextContent('Marked automatically')
  })

  it('moves a question down and saves the new order', async () => {
    api.put.mockResolvedValue(reply(quiz({ questions: [essay, choice] })))
    renderPage()

    const down = await screen.findByRole('button', { name: 'Move question 1 down' })
    await act(async () => {
      fireEvent.click(down)
    })

    expect(api.put).toHaveBeenCalledWith('/api/quizzes/z1/questions/order', { ids: ['q2', 'q1'] })
  })

  describe('once students have attempted the quiz', () => {
    beforeEach(() => {
      api.get.mockResolvedValue(reply(quiz({ status: 'published', locked: true, attempts_count: 3 })))
    })

    it('locks scoring fields, hides add and remove, and cannot go back to draft', async () => {
      renderPage()

      expect(await screen.findByRole('note')).toHaveTextContent('3 attempts so far')
      expect(screen.getByLabelText('Pass mark (optional)')).toBeDisabled()
      expect(screen.getByLabelText('Score counted')).toBeDisabled()
      expect(screen.getByLabelText('Attempts allowed')).toHaveAttribute('min', '2')
      expect(screen.getByLabelText('Time limit (minutes, optional)')).toBeEnabled()
      expect(screen.queryByRole('button', { name: 'Add question' })).not.toBeInTheDocument()
      expect(screen.queryByRole('button', { name: 'Remove' })).not.toBeInTheDocument()
      expect(screen.getByRole('button', { name: 'Unpublish' })).toBeDisabled()
    })

    it('lets only the wording of a question change', async () => {
      api.put.mockResolvedValue(reply(quiz({ status: 'published', locked: true, attempts_count: 3 })))
      renderPage()

      fireEvent.click((await screen.findAllByRole('button', { name: 'Edit' }))[0])
      const form = screen.getByRole('form', { name: 'Edit question' })
      expect(within(form).getByLabelText('Marks')).toBeDisabled()
      expect(within(form).getByLabelText('Option 1')).toBeDisabled()
      fireEvent.change(within(form).getByLabelText('Question'), { target: { value: 'Which tag creates a hyperlink?' } })
      await act(async () => {
        fireEvent.click(within(form).getByRole('button', { name: 'Save question' }))
      })

      expect(api.put).toHaveBeenCalledWith('/api/quizzes/z1/questions/q1', { prompt: 'Which tag creates a hyperlink?', model_answer: null })
    })
  })

  it('offers a retry when the quiz cannot be loaded', async () => {
    api.get.mockRejectedValueOnce(new Error('offline'))
    renderPage()

    expect(await screen.findByRole('alert')).toHaveTextContent('We couldn’t load this quiz.')
    await act(async () => {
      fireEvent.click(screen.getByRole('button', { name: 'Try again' }))
    })
    expect(await screen.findByRole('heading', { level: 2, name: 'Week one quiz' })).toBeInTheDocument()
  })
})

describe('Question payloads', () => {
  it('sends the right fields for each type', () => {
    const base = draftFrom()
    expect(payloadFrom({ ...base, type: 'true_false', prompt: 'Sky is blue', correctAnswer: false }, false)).toEqual({
      type: 'true_false', prompt: 'Sky is blue', model_answer: null, marks: 1, correct_answer: false,
    })
    expect(payloadFrom({ ...base, type: 'short_answer', prompt: 'Capital?', acceptedAnswers: 'Accra\n\n accra ', caseSensitive: true }, false)).toEqual({
      type: 'short_answer', prompt: 'Capital?', model_answer: null, marks: 1, accepted_answers: ['Accra', 'accra'], case_sensitive: true,
    })
    expect(payloadFrom({ ...base, type: 'essay', prompt: 'Discuss', modelAnswer: ' Notes ' }, false)).toEqual({
      type: 'essay', prompt: 'Discuss', model_answer: 'Notes', marks: 1,
    })
    expect(payloadFrom({ ...base, type: 'essay', prompt: 'Discuss', marks: '9' }, true)).toEqual({ prompt: 'Discuss', model_answer: null })
  })
})
