import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import { AxiosError, type AxiosResponse } from 'axios'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { CourseEdit } from '@/pages/instructor/CourseEdit'
import apiClient from '@/services/apiClient'

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn(), put: vi.fn() } }))

const get = vi.mocked(apiClient.get)

const renderPage = () =>
  render(
    <MemoryRouter initialEntries={['/instructor/courses/c9/edit']} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Routes>
        <Route path="/instructor/courses/:id/edit" element={<CourseEdit />} />
      </Routes>
    </MemoryRouter>
  )

describe('Instructor course edit page', () => {
  beforeEach(() => {
    get.mockReset()
  })

  it('loads the course through the instructor scope, not the public catalogue', async () => {
    get.mockReturnValue(new Promise(() => {}) as never)
    renderPage()

    expect(get.mock.calls[0][0]).toBe('/api/instructor/courses/c9')
    expect(screen.getByText('Loading course details…')).toBeInTheDocument()
  })

  it('shows the refusal for a course the instructor does not teach, instead of loading forever', async () => {
    const refusal = { status: 403, data: { message: 'You are not assigned to teach this course.' } } as AxiosResponse
    get.mockRejectedValue(new AxiosError('Forbidden', 'ERR_BAD_REQUEST', undefined, undefined, refusal))
    renderPage()

    expect(await screen.findByRole('alert')).toHaveTextContent('You are not assigned to teach this course.')
    expect(screen.getByRole('link', { name: 'Back to my courses' })).toHaveAttribute('href', '/instructor/courses')
    expect(screen.queryByText('Loading course details…')).not.toBeInTheDocument()
  })
})
