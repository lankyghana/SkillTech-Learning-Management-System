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

const enrollment = (id: string, title: string | null, overrides: Record<string, unknown> = {}) => ({
  id,
  course: title ? { id: `c-${id}`, title } : null,
  cohort: null,
  status: 'active',
  payment_status: 'paid',
  enrolled_at: '2026-04-01T10:00:00Z',
  currency: 'GHS',
  balance_minor: 0,
  access: { withdrawn: false, overdue: false, manually_restricted: false },
  ...overrides,
})

const enrollments = [
  enrollment('e1', 'Web Development', { cohort: { id: 'k1', code: 'JAN-27', name: 'January intake', status: 'active' } }),
  enrollment('e2', 'UX Research', { payment_status: 'pending', balance_minor: 25000 }),
  enrollment('e3', null, { payment_status: 'failed' }),
]

const detail = (overrides: Record<string, unknown> = {}) => ({ ...student, enrollments, notices: [], restrictions: [], ...overrides })

/** Answers the one request the page makes with this account, or fails it. */
const serve = (account: Record<string, unknown> | Error = {}) =>
  get.mockImplementation(async (url: string) => {
    if (url !== '/api/admin/users/7') throw new Error('unexpected request ' + url)
    if (account instanceof Error) throw account
    return { data: { data: detail(account) } } as never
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

  it('shows the profile and each enrolment with its cohort and payment status', async () => {
    serve()
    renderAt()

    expect(await screen.findByRole('heading', { name: 'Kofi Adjei' })).toBeInTheDocument()
    expect(screen.getByText('kofi@example.com')).toBeInTheDocument()
    expect(screen.getByText('+233240000000')).toBeInTheDocument()
    expect(screen.getByText('Loves spreadsheets.')).toBeInTheDocument()

    const items = within(screen.getByRole('region', { name: 'Enrolments' })).getAllByRole('listitem')
    expect(items).toHaveLength(3)
    expect(items[0]).toHaveTextContent('Web Development')
    expect(items[0]).toHaveTextContent('January intake (JAN-27)')
    expect(items[0]).toHaveTextContent('Paid in full')
    expect(within(items[0]).getByRole('link', { name: 'Web Development' })).toHaveAttribute('href', '/admin/enrollments/e1')
    expect(items[1]).toHaveTextContent('No cohort')
    expect(items[1]).toHaveTextContent('Balance due')
    expect(items[1]).toHaveTextContent(/GHS 250 outstanding/)
    expect(items[2]).toHaveTextContent('Course unavailable')
    expect(items[2]).toHaveTextContent('Failed')
    expect(screen.getByRole('link', { name: 'Users' })).toHaveAttribute('href', '/admin/users')
  })

  it('says when there are no restrictions or notices', async () => {
    serve()
    renderAt()

    expect(await screen.findByText('No restrictions on this account.')).toBeInTheDocument()
    expect(screen.getByText('No active notices on this account.')).toBeInTheDocument()
  })

  it('shows a deactivated account, its paused courses and its open restriction records', async () => {
    serve({
      status: 'suspended',
      enrollments: [
        enrollment('e1', 'Web Development', { access: { withdrawn: false, overdue: true, manually_restricted: true } }),
        // A withdrawn enrolment is not "paused": it is gone.
        enrollment('e2', 'UX Research', { status: 'withdrawn', access: { withdrawn: true, overdue: false, manually_restricted: true } }),
      ],
      restrictions: [
        { id: 'r1', scope: 'account', reason: 'policy', note: 'Shared a password', release_condition: 'admin_only', restricted_at: '2026-06-01T10:00:00Z', restricted_by: { id: 1, name: 'Admin One' }, course: null },
        { id: 'r2', scope: 'enrollment', reason: 'overdue_installment', note: null, release_condition: 'overdue_settled', restricted_at: '2026-06-02T10:00:00Z', restricted_by: null, course: { id: 'c-e1', title: 'Web Development' } },
      ],
    })
    renderAt()

    const card = await screen.findByRole('region', { name: 'Restrictions' })
    expect(card).toHaveTextContent('Deactivated: this account cannot sign in.')
    expect(card).toHaveTextContent('Administrator hold')
    expect(card).toHaveTextContent('Overdue balance')
    expect(card).not.toHaveTextContent('UX Research')
    expect(card).toHaveTextContent('Whole account · Conduct or policy')
    expect(card).toHaveTextContent('Shared a password')
    expect(card).toHaveTextContent('by Admin One')
    expect(card).toHaveTextContent('Web Development · Overdue instalment')
    expect(card).toHaveTextContent('by the system')
    expect(card).not.toHaveTextContent('No restrictions')
  })

  it('shows the active notices on the account', async () => {
    serve({
      notices: [
        { id: 'n1', title: 'Bring your ID', body: 'Visit the office this week.', category: 'account', published_at: '2026-06-01T10:00:00Z', expires_at: '2026-07-01T10:00:00Z', created_by: { id: 1, name: 'Admin One' } },
      ],
    })
    renderAt()

    const card = await screen.findByRole('region', { name: 'Active notices' })
    expect(card).toHaveTextContent('Bring your ID')
    expect(card).toHaveTextContent('Visit the office this week.')
    expect(card).toHaveTextContent('by Admin One')
    expect(card).toHaveTextContent('expires 1 Jul 2026')
  })

  it('shows a loading state first', () => {
    get.mockReturnValue(new Promise(() => {}) as never)
    renderAt()

    expect(screen.getByText('Loading account')).toBeInTheDocument()
    expect(screen.queryByRole('heading')).not.toBeInTheDocument()
  })

  it('says that enrolments are for students when an instructor has none', async () => {
    serve({ role: 'instructor', enrollments: [] })
    renderAt()

    expect(await screen.findByText('Enrolments apply to students only.')).toBeInTheDocument()
  })

  it('says when a student has no enrolments', async () => {
    serve({ enrollments: [] })
    renderAt()

    expect(await screen.findByText('No enrolments yet.')).toBeInTheDocument()
  })

  it('says when the account does not exist', async () => {
    get.mockRejectedValue({ isAxiosError: true, response: { status: 404, data: {} } })
    renderAt()

    expect(await screen.findByRole('heading', { name: 'Account not found' })).toBeInTheDocument()
  })

  it('reports a failed request, and can try again', async () => {
    serve(new Error('offline'))
    renderAt()

    expect(await screen.findByRole('alert')).toHaveTextContent("couldn't load this account")

    serve()
    await userEvent.click(screen.getByRole('button', { name: 'Try again' }))

    expect(await screen.findByRole('heading', { name: 'Kofi Adjei' })).toBeInTheDocument()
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
      serve({ status: 'suspended' })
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
    serve({ status: 'suspended' })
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

  it('sends a notification to the account, with the title and message typed', async () => {
    serve()
    post.mockResolvedValue({ data: { data: { id: 'n1' } } } as never)
    renderAt()
    await screen.findByRole('heading', { name: 'Kofi Adjei' })

    await userEvent.click(screen.getByRole('button', { name: 'Send notification' }))
    const dialog = screen.getByRole('dialog')
    const send = within(dialog).getByRole('button', { name: 'Send notification' })
    expect(send).toBeDisabled()
    await userEvent.type(within(dialog).getByLabelText('Title'), 'Your balance is due')
    await userEvent.type(within(dialog).getByLabelText(/Message/), 'Please pay by Friday.')
    await userEvent.click(send)

    await waitFor(() => expect(post).toHaveBeenCalledWith('/api/admin/notifications', { user_id: 7, title: 'Your balance is due', body: 'Please pay by Friday.' }))
    expect(await screen.findByRole('status')).toHaveTextContent('Notification sent to Kofi Adjei.')
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
  })

  it('shows why a notification was refused and keeps what was typed', async () => {
    serve()
    post.mockRejectedValue({ isAxiosError: true, response: { status: 422, data: { message: 'The link must be a path inside the application, such as /dashboard.', errors: { link: ['The link must be a path inside the application, such as /dashboard.'] } } } })
    renderAt()
    await screen.findByRole('heading', { name: 'Kofi Adjei' })

    await userEvent.click(screen.getByRole('button', { name: 'Send notification' }))
    const dialog = screen.getByRole('dialog')
    await userEvent.type(within(dialog).getByLabelText('Title'), 'Hello')
    await userEvent.type(within(dialog).getByLabelText(/Link/), 'https://elsewhere.test')
    await userEvent.click(within(dialog).getByRole('button', { name: 'Send notification' }))

    expect(await within(dialog).findByRole('alert')).toHaveTextContent('The link must be a path inside the application')
    expect(within(dialog).getByLabelText('Title')).toHaveValue('Hello')
    expect(screen.queryByRole('status')).not.toBeInTheDocument()
  })

  it('offers no notification to yourself', async () => {
    useAuthStore.setState({ appUser: { ...student, id: 7 } as never })
    serve()
    renderAt()
    await screen.findByRole('heading', { name: 'Kofi Adjei' })

    expect(screen.queryByRole('button', { name: 'Send notification' })).not.toBeInTheDocument()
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
    serve({ role: 'admin', is_protected: true })
    renderAt()
    await screen.findByRole('heading', { name: 'Kofi Adjei' })

    expect(screen.queryByRole('button', { name: 'Deactivate' })).not.toBeInTheDocument()
    expect(screen.getByText(/protected administrator account/)).toBeInTheDocument()
  })

  it("offers no delete button on the administrator's own account", async () => {
    serve({ id: 1, role: 'admin' })
    renderAt('/admin/users/7')

    expect(await screen.findByRole('heading', { name: 'Kofi Adjei' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Delete user' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Deactivate' })).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Edit profile' })).toBeInTheDocument()
  })
})
