import { describe, it, expect, vi, beforeEach } from 'vitest'
import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import apiClient from '@/services/apiClient'
import { useAuthStore } from '@/store/authStore'
import { Roster } from '@/pages/instructor/Roster'
import { Announcements } from '@/pages/instructor/Announcements'
import { Profile } from '@/pages/instructor/Profile'

// The instructor's roster (#74), course announcements (#75) and profile (#77).

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn() } }))

const api = { get: vi.mocked(apiClient.get), post: vi.mocked(apiClient.post), put: vi.mocked(apiClient.put) }
const router = { v7_startTransition: true, v7_relativeSplatPath: true } as const
const page = (node: React.ReactNode) => render(<MemoryRouter future={router}>{node}</MemoryRouter>)

const courses = { data: { data: [{ id: 'c1', title: 'Web Development' }, { id: 'c2', title: 'Data Basics' }] } }

describe('Roster', () => {
  const student = (id: number, name: string) => ({
    id, name, email: `${name.toLowerCase()}@example.test`, avatar_url: null, enrolled_at: '2026-10-01T00:00:00Z', status: 'active',
    progress: { progress_percentage: 50, completed_lessons: 2, total_lessons: 4 },
    assignments: { total: 3, submitted: 2, late: 1, missing: 1, awaiting_grade: 1 },
  })

  beforeEach(() => {
    api.get.mockReset()
    api.get.mockImplementation(async (url: string) => {
      if (url === '/api/instructor/courses') return courses
      if (url === '/api/instructor/courses/c1/students') {
        return { data: { data: [student(1, 'Ama'), student(2, 'Kofi')], meta: { total: 2, class_size: 2, current_page: 1, last_page: 1, per_page: 25 } } }
      }
      throw new Error(`Unexpected ${url}`)
    })
  })

  it('shows each student’s progress and assignment standing, and no payment columns', async () => {
    page(<Roster />)

    expect(await screen.findByText('Ama')).toBeInTheDocument()
    expect(screen.getByText('Students (2)')).toBeInTheDocument()
    expect(screen.getAllByText('50%')).toHaveLength(2)
    expect(screen.getAllByText('2 / 3')).toHaveLength(2)
    expect(screen.queryByText(/paid|balance|instalment|fee/i)).not.toBeInTheDocument()
  })

  it('searches by name or email and asks the server for it', async () => {
    page(<Roster />)

    fireEvent.change(await screen.findByLabelText('Find a student'), { target: { value: 'ama' } })

    await waitFor(() => expect(api.get).toHaveBeenCalledWith('/api/instructor/courses/c1/students', expect.objectContaining({ params: expect.objectContaining({ q: 'ama' }) })))
  })

  it('says so when a course has no students', async () => {
    api.get.mockImplementation(async (url: string) =>
      url === '/api/instructor/courses' ? courses : { data: { data: [], meta: { total: 0, class_size: 0, current_page: 1, last_page: 1, per_page: 25 } } })
    page(<Roster />)

    expect(await screen.findByText('No students have joined this course yet.')).toBeInTheDocument()
  })
})

describe('Announcements', () => {
  const item = (changes = {}) => ({
    id: 'n1', title: 'Class moved', content: 'Now on Friday.', status: 'draft', phase: 'draft', was_live: false,
    publish_at: null, expires_at: null, published_at: null, unpublished_at: null, created_at: '2026-12-01T10:00:00Z', ...changes,
  })

  beforeEach(() => {
    api.get.mockReset()
    api.post.mockReset()
    api.put.mockReset()
    api.get.mockImplementation(async (url: string) => (url === '/api/instructor/courses' ? courses : { data: { data: [item()] } }))
  })

  it('saves a new announcement as a draft for the chosen course only', async () => {
    api.post.mockResolvedValue({ data: { data: item() } })
    page(<Announcements />)

    fireEvent.change(await screen.findByLabelText('Title'), { target: { value: 'Class moved' } })
    fireEvent.change(screen.getByLabelText('Message'), { target: { value: 'Now on Friday.' } })
    fireEvent.click(screen.getByRole('button', { name: 'Save draft' }))

    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/api/courses/c1/announcements', { title: 'Class moved', content: 'Now on Friday.' }))
    expect(await screen.findByText(/Saved as a draft/)).toBeInTheDocument()
  })

  it('publishes a draft', async () => {
    api.post.mockResolvedValue({ data: { data: item({ status: 'published' }) } })
    page(<Announcements />)

    fireEvent.click(await screen.findByRole('button', { name: 'Publish' }))

    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/api/announcements/n1/publish'))
    expect(await screen.findByText(/Published. Students have been notified/)).toBeInTheDocument()
  })

  it('withdraws a live one, offering no Publish button for it', async () => {
    api.get.mockImplementation(async (url: string) => (url === '/api/instructor/courses' ? courses : { data: { data: [item({ status: 'published', phase: 'live' })] } }))
    api.post.mockResolvedValue({ data: { data: item({ status: 'unpublished' }) } })
    page(<Announcements />)

    expect(screen.queryByRole('button', { name: 'Publish' })).not.toBeInTheDocument()
    fireEvent.click(await screen.findByRole('button', { name: 'Withdraw' }))

    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/api/announcements/n1/unpublish'))
  })

  it('shows the text as text, never as markup', async () => {
    api.get.mockImplementation(async (url: string) =>
      url === '/api/instructor/courses' ? courses : { data: { data: [item({ content: '<img src=x onerror=alert(1)>' })] } })
    const { container } = page(<Announcements />)

    expect(await screen.findByText('<img src=x onerror=alert(1)>')).toBeInTheDocument()
    expect(container.querySelector('img[src="x"]')).toBeNull()
  })

  it('shows what the server refused', async () => {
    api.post.mockRejectedValue({ isAxiosError: true, response: { status: 422, data: { errors: { title: ['The title field is required.'] } } } })
    page(<Announcements />)

    fireEvent.change(await screen.findByLabelText('Title'), { target: { value: 'Hi' } })
    fireEvent.change(screen.getByLabelText('Message'), { target: { value: 'x' } })
    fireEvent.click(screen.getByRole('button', { name: 'Save draft' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('The title field is required.')
  })
})

describe('Instructor profile', () => {
  beforeEach(() => {
    api.post.mockReset()
    useAuthStore.setState({
      user: { id: 7, name: 'Ivy Teach', full_name: 'Ivy Teach', email: 'ivy@example.test', role: 'instructor', status: 'active', phone: '0200000000', bio: 'I teach web.' },
      appUser: null,
    } as never)
  })

  it('shows the email and role read-only and sends only the permitted fields', async () => {
    api.post.mockResolvedValue({ data: { id: 7, name: 'Ivy T', full_name: 'Ivy T', email: 'ivy@example.test', role: 'instructor' } })
    page(<Profile />)

    expect(screen.getByText('ivy@example.test')).toBeInTheDocument()
    expect(screen.queryByLabelText('Email')).not.toBeInTheDocument()

    fireEvent.change(screen.getByLabelText('Full name'), { target: { value: 'Ivy T' } })
    fireEvent.click(screen.getByRole('button', { name: 'Save profile' }))

    await waitFor(() => expect(api.post).toHaveBeenCalledTimes(1))
    const [url, body] = api.post.mock.calls[0] as [string, FormData]
    expect(url).toBe('/api/user/profile')
    expect([...body.keys()].sort()).toEqual(['bio', 'full_name', 'phone'])
    expect(await screen.findByText('Your profile has been saved.')).toBeInTheDocument()
  })

  it('checks the new password before sending it', async () => {
    page(<Profile />)

    fireEvent.change(screen.getByLabelText('Current password'), { target: { value: 'oldpass123' } })
    fireEvent.change(screen.getByLabelText('New password'), { target: { value: 'short' } })
    fireEvent.click(screen.getByRole('button', { name: 'Change password' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('at least 8 characters')
    expect(api.post).not.toHaveBeenCalled()
  })

  it('changes the password with the confirmation', async () => {
    api.post.mockResolvedValue({ data: {} })
    page(<Profile />)

    fireEvent.change(screen.getByLabelText('Current password'), { target: { value: 'oldpass123' } })
    fireEvent.change(screen.getByLabelText('New password'), { target: { value: 'newpass456' } })
    fireEvent.change(screen.getByLabelText('Confirm new password'), { target: { value: 'newpass456' } })
    fireEvent.click(screen.getByRole('button', { name: 'Change password' }))

    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/api/user/password', { current_password: 'oldpass123', password: 'newpass456', password_confirmation: 'newpass456' }))
    expect(await screen.findByText('Your password has been changed.')).toBeInTheDocument()
  })
})
