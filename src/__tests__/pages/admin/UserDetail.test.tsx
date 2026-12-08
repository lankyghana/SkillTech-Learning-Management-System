import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import UserDetail from '@/pages/admin/UserDetail'
import apiClient from '@/services/apiClient'
import { useAuthStore } from '@/store/authStore'

vi.mock('@/lib/api', () => ({ api: { get: vi.fn(), post: vi.fn() } }))
vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }))

const get = vi.mocked(apiClient.get)
const remove = vi.mocked(apiClient.delete)
const post = vi.mocked(apiClient.post)

const student = {
  id: 7,
  name: 'Kofi',
  full_name: 'Kofi Adjei',
  email: 'kofi@example.com',
  role: 'student',
  status: 'active',
  phone: '+233240000000',
  bio: 'Loves spreadsheets.',
  created_at: '2026-03-04T10:00:00Z',
}

const enrollments = [
  { id: 'e1', course_id: 'c1', payment_status: 'paid', enrolled_at: '2026-04-01T10:00:00Z' },
  { id: 'e2', course_id: 'c2', payment_status: 'pending', enrolled_at: '2026-05-02T10:00:00Z' },
  { id: 'e3', course_id: 'gone', payment_status: 'failed', enrolled_at: '2026-05-03T10:00:00Z' },
]

const serve = (overrides: Record<string, unknown> = {}) =>
  get.mockImplementation(async (url: string) => {
    if (url in overrides) {
      const value = overrides[url]
      if (value instanceof Error) throw value
      return { data: value } as never
    }
    if (url === '/api/users/7') return { data: student } as never
    if (url === '/api/users/7/enrollments') return { data: enrollments } as never
    if (url === '/api/admin/courses') return { data: [{ id: 'c1', title: 'Web Development' }, { id: 'c2', title: 'UX Research' }] } as never
    throw new Error('unexpected request ' + url)
  })

const renderAt = (path = '/admin/users/7') =>
  render(
    <MemoryRouter initialEntries={[path]} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Routes>
        <Route path="/admin/users" element={<p>users list</p>} />
        <Route path="/admin/users/:id" element={<UserDetail />} />
      </Routes>
    </MemoryRouter>
  )

describe('User detail page', () => {
  beforeEach(() => {
    get.mockReset()
    remove.mockReset()
    post.mockReset()
    const admin = { id: 1, role: 'admin', name: 'Admin', full_name: 'Admin One', email: 'admin@example.com' }
    useAuthStore.setState({ user: admin as never, appUser: admin as never, loading: false, initialized: true })
  })

  afterEach(() => {
    vi.restoreAllMocks()
  })

  it('shows the account, its profile and its enrolments with course names', async () => {
    serve()
    renderAt()

    expect(await screen.findByRole('heading', { name: 'Kofi Adjei' })).toBeInTheDocument()
    expect(screen.getByText('kofi@example.com')).toBeInTheDocument()
    expect(screen.getByText('+233240000000')).toBeInTheDocument()
    expect(screen.getByText('Loves spreadsheets.')).toBeInTheDocument()

    const items = within(screen.getByRole('region', { name: 'Enrolments' })).getAllByRole('listitem')
    expect(items).toHaveLength(3)
    expect(items[0]).toHaveTextContent('Web Development')
    expect(items[0]).toHaveTextContent('Paid in full')
    expect(items[1]).toHaveTextContent('UX Research')
    expect(items[1]).toHaveTextContent('Balance due')
    expect(items[2]).toHaveTextContent('Course unavailable')
    expect(items[2]).toHaveTextContent('Failed')
    expect(screen.getByRole('link', { name: 'Users' })).toHaveAttribute('href', '/admin/users')
  })

  it('shows a loading state first', () => {
    get.mockReturnValue(new Promise(() => {}) as never)
    renderAt()

    expect(screen.getByText('Loading account')).toBeInTheDocument()
    expect(screen.queryByRole('heading')).not.toBeInTheDocument()
  })

  it('does not ask for enrolments of an instructor', async () => {
    serve({ '/api/users/7': { ...student, role: 'instructor' } })
    renderAt()

    expect(await screen.findByText('Enrolments apply to students only.')).toBeInTheDocument()
    expect(get).not.toHaveBeenCalledWith('/api/users/7/enrollments')
  })

  it('says when a student has no enrolments', async () => {
    serve({ '/api/users/7/enrollments': [] })
    renderAt()

    expect(await screen.findByText('No enrolments yet.')).toBeInTheDocument()
  })

  it('says when the account does not exist', async () => {
    get.mockRejectedValue({ isAxiosError: true, response: { status: 404, data: {} } })
    renderAt()

    expect(await screen.findByRole('heading', { name: 'Account not found' })).toBeInTheDocument()
  })

  it('reports a failed request, and can try again', async () => {
    serve({ '/api/users/7': new Error('offline') })
    renderAt()

    expect(await screen.findByRole('alert')).toHaveTextContent("couldn't load this account")

    serve()
    await userEvent.click(screen.getByRole('button', { name: 'Try again' }))

    expect(await screen.findByRole('heading', { name: 'Kofi Adjei' })).toBeInTheDocument()
  })

  it('keeps the account visible when only the enrolments fail', async () => {
    serve({ '/api/users/7/enrollments': new Error('offline') })
    renderAt()

    expect(await screen.findByRole('heading', { name: 'Kofi Adjei' })).toBeInTheDocument()
    expect(screen.getByRole('alert')).toHaveTextContent("couldn't load this student's enrolments")
    expect(screen.queryByText('No enrolments yet.')).not.toBeInTheDocument()
  })

  it('edits with the saved bio in the form, so saving does not wipe it', async () => {
    serve()
    renderAt()
    await screen.findByRole('heading', { name: 'Kofi Adjei' })

    await userEvent.click(screen.getByRole('button', { name: 'Edit profile' }))

    expect(screen.getByRole('heading', { name: 'Edit User' })).toBeInTheDocument()
    expect(screen.getByLabelText('Bio')).toHaveValue('Loves spreadsheets.')
  })

  it('deletes after confirmation and returns to the list', async () => {
    serve()
    remove.mockResolvedValue({ data: {} } as never)
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    renderAt()
    await screen.findByRole('heading', { name: 'Kofi Adjei' })

    await userEvent.click(screen.getByRole('button', { name: 'Delete user' }))

    await waitFor(() => expect(remove).toHaveBeenCalledWith('/api/users/7'))
    expect(await screen.findByText('users list')).toBeInTheDocument()
  })

  it('does nothing when the confirmation is declined', async () => {
    serve()
    vi.spyOn(window, 'confirm').mockReturnValue(false)
    renderAt()
    await screen.findByRole('heading', { name: 'Kofi Adjei' })

    await userEvent.click(screen.getByRole('button', { name: 'Delete user' }))

    expect(remove).not.toHaveBeenCalled()
    expect(screen.getByRole('heading', { name: 'Kofi Adjei' })).toBeInTheDocument()
  })

  it('shows the server reason when a delete is refused', async () => {
    serve()
    remove.mockRejectedValue({ isAxiosError: true, response: { status: 400, data: { message: 'Cannot delete this account' } } })
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    renderAt()
    await screen.findByRole('heading', { name: 'Kofi Adjei' })

    await userEvent.click(screen.getByRole('button', { name: 'Delete user' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('Cannot delete this account')
  })

  it('deactivates only after a reason is given, then shows the new status', async () => {
    serve()
    post.mockImplementation(async () => {
      serve({ '/api/users/7': { ...student, status: 'suspended' } })
      return { data: {} } as never
    })
    renderAt()
    await screen.findByRole('heading', { name: 'Kofi Adjei' })

    await userEvent.click(screen.getByRole('button', { name: 'Deactivate' }))
    const dialog = screen.getByRole('dialog')
    const confirmButton = within(dialog).getByRole('button', { name: 'Deactivate account' })
    expect(confirmButton).toBeDisabled()
    expect(post).not.toHaveBeenCalled()

    await userEvent.type(within(dialog).getByLabelText('Reason'), 'Left the programme')
    await userEvent.click(confirmButton)

    await waitFor(() => expect(post).toHaveBeenCalledWith('/api/users/7/deactivate', { reason: 'Left the programme' }))
    expect(await screen.findByRole('status')).toHaveTextContent('has been deactivated')
    expect(await screen.findByRole('button', { name: 'Reactivate' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Deactivate' })).not.toBeInTheDocument()
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
  })

  it('reactivates only after a reason is given, then shows the new status', async () => {
    serve({ '/api/users/7': { ...student, status: 'suspended' } })
    post.mockImplementation(async () => {
      serve()
      return { data: {} } as never
    })
    renderAt()
    await screen.findByRole('heading', { name: 'Kofi Adjei' })

    await userEvent.click(screen.getByRole('button', { name: 'Reactivate' }))
    expect(screen.getByRole('button', { name: 'Reactivate account' })).toBeDisabled()
    await userEvent.type(screen.getByLabelText('Reason'), 'Returned to study')
    await userEvent.click(screen.getByRole('button', { name: 'Reactivate account' }))

    await waitFor(() => expect(post).toHaveBeenCalledWith('/api/users/7/reactivate', { reason: 'Returned to study' }))
    expect(await screen.findByRole('status')).toHaveTextContent('has been reactivated')
    expect(await screen.findByRole('button', { name: 'Deactivate' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Reactivate' })).not.toBeInTheDocument()
  })

  it('sends nothing when the dialog is cancelled', async () => {
    serve()
    renderAt()
    await screen.findByRole('heading', { name: 'Kofi Adjei' })

    await userEvent.click(screen.getByRole('button', { name: 'Deactivate' }))
    await userEvent.click(screen.getByRole('button', { name: 'Cancel' }))

    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    expect(post).not.toHaveBeenCalled()
  })

  it('submits once while the request is running', async () => {
    serve()
    post.mockReturnValue(new Promise(() => {}) as never)
    renderAt()
    await screen.findByRole('heading', { name: 'Kofi Adjei' })

    await userEvent.click(screen.getByRole('button', { name: 'Deactivate' }))
    await userEvent.type(screen.getByLabelText('Reason'), 'Left the programme')
    await userEvent.click(screen.getByRole('button', { name: 'Deactivate account' }))
    await userEvent.click(screen.getByRole('button', { name: 'Saving…' }))

    expect(post).toHaveBeenCalledTimes(1)
  })

  it.each([
    [403, 'Unauthorized'],
    [409, 'This change would leave the platform without an active administrator.'],
  ])('keeps the dialog open and shows a %i refusal', async (code, message) => {
    serve()
    post.mockRejectedValue({ isAxiosError: true, response: { status: code, data: { message } } })
    renderAt()
    await screen.findByRole('heading', { name: 'Kofi Adjei' })

    await userEvent.click(screen.getByRole('button', { name: 'Deactivate' }))
    await userEvent.type(screen.getByLabelText('Reason'), 'Left the programme')
    await userEvent.click(screen.getByRole('button', { name: 'Deactivate account' }))

    expect(await within(screen.getByRole('dialog')).findByRole('alert')).toHaveTextContent(message)
    expect(screen.queryByRole('status')).not.toBeInTheDocument()
  })

  it('offers no deactivation for a protected administrator', async () => {
    serve({ '/api/users/7': { ...student, role: 'admin', is_protected: true } })
    renderAt()
    await screen.findByRole('heading', { name: 'Kofi Adjei' })

    expect(screen.queryByRole('button', { name: 'Deactivate' })).not.toBeInTheDocument()
    expect(screen.getByText(/protected administrator account/)).toBeInTheDocument()
  })

  it("offers no delete button on the administrator's own account", async () => {
    serve({ '/api/users/7': { ...student, id: 1, role: 'admin' } })
    renderAt('/admin/users/7')

    expect(await screen.findByRole('heading', { name: 'Kofi Adjei' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Delete user' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Deactivate' })).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Edit profile' })).toBeInTheDocument()
  })
})
