import { beforeEach, describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { CourseCurriculum } from '@/pages/admin/CourseCurriculum'
import apiClient from '@/services/apiClient'

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn(), post: vi.fn() } }))

const get = vi.mocked(apiClient.get)
const post = vi.mocked(apiClient.post)

const curriculum = (duration_value: number | null, duration_unit: string | null) => ({
  data: { course_id: 'c1', duration_value, duration_unit, content_access: { allowed: true }, modules: [{ id: 'm1', title: 'Intro', description: null, order_index: 0, published: true, lessons: [] }] },
})

const renderPage = () =>
  render(
    <MemoryRouter initialEntries={['/admin/courses/c1/curriculum']} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Routes>
        <Route path="/admin/courses/:id/curriculum" element={<CourseCurriculum />} />
      </Routes>
    </MemoryRouter>
  )

describe('Course curriculum duration', () => {
  beforeEach(() => {
    get.mockReset().mockResolvedValue(curriculum(4, 'weeks') as never)
    post.mockReset().mockImplementation(async (_url, body) => ({ data: { ...curriculum(null, null).data, duration_value: (body as { duration_value: number }).duration_value, duration_unit: (body as { duration_unit: string }).duration_unit } }) as never)
  })

  it('offers minutes, hours, weeks and months, plus none', async () => {
    renderPage()

    const unit = await screen.findByLabelText('Duration unit')
    expect(within(unit).getAllByRole('option').map((option) => option.textContent)).toEqual(['(none)', 'minutes', 'hours', 'weeks', 'months'])
    expect(unit).toHaveValue('weeks')
  })

  it.each(['minutes', 'hours'])('saves a length in %s', async (choice) => {
    renderPage()

    await userEvent.selectOptions(await screen.findByLabelText('Duration unit'), choice)
    await userEvent.click(screen.getByRole('button', { name: 'Save' }))

    await waitFor(() => expect(post).toHaveBeenCalledTimes(1))
    expect(post.mock.calls[0][0]).toBe('/api/admin/courses/c1/curriculum')
    expect(post.mock.calls[0][1]).toMatchObject({ duration_value: 4, duration_unit: choice })
    expect(screen.getByLabelText('Duration unit')).toHaveValue(choice)
  })

  it('shows a saved length in hours when the page opens', async () => {
    get.mockResolvedValue(curriculum(40, 'hours') as never)
    renderPage()

    expect(await screen.findByLabelText('Duration unit')).toHaveValue('hours')
  })
})
