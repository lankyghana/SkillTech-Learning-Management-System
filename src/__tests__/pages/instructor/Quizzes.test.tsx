import { describe, it, expect, vi, beforeEach } from 'vitest'
import { act, fireEvent, render, screen } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import apiClient from '@/services/apiClient'
import { Quizzes } from '@/pages/instructor/Quizzes'

// The instructor's quiz list (#72): only assigned courses are offered, and a quiz is created on one of them.

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn(), post: vi.fn() } }))

const api = { get: vi.mocked(apiClient.get), post: vi.mocked(apiClient.post) }

const course = (id: string, title: string) => ({ id, title })

const summary = (id: string, title: string, changes = {}) => ({
  id, course_id: 'c1', title, status: 'draft', questions_count: 2, total_marks: 7, attempts_count: 0, closes_at: null, ...changes,
})

const renderPage = (path = '/instructor/quizzes') =>
  render(
    <MemoryRouter initialEntries={[path]} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Routes>
        <Route path="/instructor/quizzes" element={<Quizzes />} />
        <Route path="/instructor/quizzes/:id" element={<p>Editor for the new quiz</p>} />
      </Routes>
    </MemoryRouter>
  )

describe('Instructor quizzes', () => {
  beforeEach(() => {
    api.get.mockReset()
    api.post.mockReset()
    api.get.mockImplementation(async (url: string) => {
      if (url === '/api/instructor/courses') return { data: { data: [course('c1', 'Web Development'), course('c2', 'Data Basics')] } }
      if (url === '/api/courses/c1/quizzes') return { data: { data: [summary('z1', 'Week one quiz'), summary('z2', 'Midterm', { status: 'published', attempts_count: 4 })] } }
      if (url === '/api/courses/c2/quizzes') return { data: { data: [] } }
      throw new Error(`Unexpected ${url}`)
    })
  })

  it('lists the course’s quizzes with their status and attempts', async () => {
    renderPage()

    expect(await screen.findByRole('link', { name: 'Week one quiz' })).toHaveAttribute('href', '/instructor/quizzes/z1')
    expect(screen.getByRole('link', { name: 'Midterm' }).closest('li')).toHaveTextContent('Published · 2 questions · 7 marks · 4 attempts')
    expect(screen.getByRole('link', { name: 'Week one quiz' }).closest('li')).toHaveTextContent('Draft')
    expect(screen.getByLabelText('Course')).toHaveValue('c1')
  })

  it('offers only the instructor’s own courses and switches between them', async () => {
    renderPage()

    const select = await screen.findByLabelText('Course')
    expect(Array.from((select as HTMLSelectElement).options).map((option) => option.text)).toEqual(['Web Development', 'Data Basics'])
    fireEvent.change(select, { target: { value: 'c2' } })

    expect(await screen.findByText(/No quizzes in this course yet/)).toBeInTheDocument()
    expect(api.get).toHaveBeenCalledWith('/api/courses/c2/quizzes', expect.anything())
  })

  it('creates a quiz on the selected course and opens its editor', async () => {
    api.post.mockResolvedValue({ data: { data: { id: 'new1' } } })
    renderPage('/instructor/quizzes?course=c2')

    await screen.findByLabelText('New quiz title')
    fireEvent.change(screen.getByLabelText('New quiz title'), { target: { value: ' Final ' } })
    await act(async () => {
      fireEvent.click(screen.getByRole('button', { name: 'Create quiz' }))
    })

    expect(api.post).toHaveBeenCalledWith('/api/courses/c2/quizzes', { title: 'Final' })
    expect(await screen.findByText('Editor for the new quiz')).toBeInTheDocument()
  })

  it('says so when the instructor has no courses', async () => {
    api.get.mockResolvedValue({ data: { data: [] } })
    renderPage()

    expect(await screen.findByText(/not assigned to any course/)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Create quiz' })).not.toBeInTheDocument()
  })

  it('shows an error and retries when the courses cannot be loaded', async () => {
    api.get.mockRejectedValueOnce(new Error('offline'))
    renderPage()

    expect(await screen.findByRole('alert')).toHaveTextContent('We couldn’t load your courses.')
    await act(async () => {
      fireEvent.click(screen.getByRole('button', { name: 'Try again' }))
    })
    expect(await screen.findByLabelText('Course')).toBeInTheDocument()
  })
})
