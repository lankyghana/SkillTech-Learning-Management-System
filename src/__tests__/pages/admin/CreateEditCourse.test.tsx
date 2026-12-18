import { beforeEach, describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { CreateEditCourse } from '@/pages/admin/CreateEditCourse'
import { useAuthStore } from '@/store/authStore'
import apiClient from '@/services/apiClient'

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn(), post: vi.fn() } }))

const get = vi.mocked(apiClient.get)
const post = vi.mocked(apiClient.post)

const renderPage = (path: string) =>
  render(
    <MemoryRouter initialEntries={[path]} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Routes>
        <Route path="/admin/courses/new" element={<CreateEditCourse />} />
        <Route path="/admin/courses/:id/edit" element={<CreateEditCourse />} />
        <Route path="/admin/courses" element={<div>course list</div>} />
      </Routes>
    </MemoryRouter>
  )

const sent = () => post.mock.calls[0][1] as FormData

describe('Course form: the free tag', () => {
  beforeEach(() => {
    get.mockReset()
    post.mockReset().mockResolvedValue({ data: {} } as never)
    useAuthStore.setState({ user: { id: 'a1', role: 'admin', name: 'Admin' } as never })
  })

  it('tags a course free, locks the price at 0 and sends both', async () => {
    const user = userEvent.setup()
    renderPage('/admin/courses/new')

    await user.type(screen.getByLabelText(/title/i), 'Intro')
    await user.type(screen.getByLabelText(/^description/i), 'Basics')
    await user.type(screen.getByLabelText(/start date/i), '2030-01-01T09:00')
    await user.clear(screen.getByLabelText('Price'))
    await user.type(screen.getByLabelText('Price'), '50')

    await user.click(screen.getByRole('checkbox', { name: /free course/i }))
    expect(screen.getByLabelText('Price')).toBeDisabled()
    expect(screen.getByLabelText('Price')).toHaveValue(0)

    await user.click(screen.getByRole('button', { name: /create|save/i }))

    await waitFor(() => expect(post).toHaveBeenCalled())
    expect(sent().get('is_free')).toBe('1')
    expect(sent().get('price')).toBe('0')
  })

  it('loads an existing free course with the box ticked, and untagging sends 0', async () => {
    get.mockResolvedValue({ data: { id: 'c1', title: 'Intro', description: 'Basics', price: 0, is_free: true, currency: 'GHS', status: 'draft', start_date: '2030-01-01T09:00:00Z' } } as never)
    const user = userEvent.setup()
    renderPage('/admin/courses/c1/edit')

    const box = await screen.findByRole('checkbox', { name: /free course/i })
    await waitFor(() => expect(box).toBeChecked())

    await user.click(box)
    expect(screen.getByLabelText('Price')).toBeEnabled()
    await user.click(screen.getByRole('button', { name: /update|save/i }))

    await waitFor(() => expect(post).toHaveBeenCalled())
    expect(sent().get('is_free')).toBe('0')
  })

  it('sends the description as formatted HTML', async () => {
    const user = userEvent.setup()
    renderPage('/admin/courses/new')

    await user.type(screen.getByLabelText(/title/i), 'Intro')
    await user.click(screen.getByRole('textbox', { name: 'Description' }))
    await user.click(screen.getByRole('button', { name: 'Heading' }))
    await user.keyboard('Overview{Enter}')
    await user.click(screen.getByRole('button', { name: 'Bold' }))
    await user.keyboard('Learn')
    await user.type(screen.getByLabelText(/start date/i), '2030-01-01T09:00')
    await user.click(screen.getByRole('button', { name: /create|save/i }))

    await waitFor(() => expect(post).toHaveBeenCalled())
    expect(sent().get('description')).toBe('<h2>Overview</h2><p><strong>Learn</strong></p>')
  })

  it('shows an existing description formatted, and refuses to save an empty one', async () => {
    get.mockResolvedValue({ data: { id: 'c1', title: 'Intro', description: '<p>Keep <em>this</em></p>', price: 10, currency: 'GHS', status: 'draft', start_date: '2030-01-01T09:00:00Z' } } as never)
    const user = userEvent.setup()
    renderPage('/admin/courses/c1/edit')

    const box = await screen.findByRole('textbox', { name: 'Description' })
    await waitFor(() => expect(box.querySelector('em')).toHaveTextContent('this'))

    await user.click(box)
    await user.keyboard('{Control>}a{/Control}{Backspace}')
    await user.click(screen.getByRole('button', { name: /update|save/i }))

    expect(await screen.findByText(/add a description/i)).toBeInTheDocument()
    expect(post).not.toHaveBeenCalled()
  })
})
