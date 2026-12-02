import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import UserManagement from '@/pages/admin/UserManagement'
import apiClient from '@/services/apiClient'

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn(), post: vi.fn() } }))

const get = vi.mocked(apiClient.get)

type Fixture = { id: number; name: string; email: string; role: string; status?: string; has_active_enrollment?: boolean; full_name?: string }

const person = (id: number, overrides: Partial<Fixture> = {}): Fixture => ({
  id,
  name: `Person ${id}`,
  email: `person${id}@example.com`,
  role: 'student',
  status: 'active',
  has_active_enrollment: true,
  created_at: '2026-03-04T10:00:00Z',
  ...overrides,
}) as Fixture

const respond = (users: Fixture[]) => get.mockResolvedValue({ data: users } as never)

const renderPage = () =>
  render(
    <MemoryRouter future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <UserManagement />
    </MemoryRouter>
  )

const rows = () => within(screen.getByRole('table')).getAllByRole('row').slice(1)

describe('Users page', () => {
  beforeEach(() => {
    get.mockReset()
  })

  it('shows a loading state with no counts until the accounts arrive', () => {
    get.mockReturnValue(new Promise(() => {}) as never)
    renderPage()

    expect(screen.getByText('Loading users')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /^All/ })).toHaveTextContent(/^All$/)
    expect(screen.getByText('Accounts across every role.')).toBeInTheDocument()
    expect(screen.queryByRole('table')).not.toBeInTheDocument()
  })

  it('shows the counts, and one row for each account', async () => {
    respond([
      person(1, { full_name: 'Ama Boateng' }),
      person(2, { role: 'instructor', has_active_enrollment: undefined }),
      person(3, { role: 'admin' }),
      person(4, { status: 'pending', has_active_enrollment: false }),
    ])
    renderPage()

    expect(await screen.findByText('4 accounts across every role.')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'All 4' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Students 2' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Instructors 1' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Admins 1' })).toBeInTheDocument()

    const [first, instructor, , pending] = rows()
    expect(within(first).getByText('Ama Boateng')).toBeInTheDocument()
    expect(within(first).getByText('person1@example.com')).toBeInTheDocument()
    // One "Active" for the enrolment and one for the account.
    expect(within(first).getAllByText('Active')).toHaveLength(2)
    expect(within(first).getByRole('link', { name: 'Manage Ama Boateng' })).toHaveAttribute('href', '/admin/users/1')
    expect(within(instructor).getByText('Not applicable')).toBeInTheDocument()
    expect(within(pending).getByText('Not active')).toBeInTheDocument()
    expect(within(pending).getByText('Pending')).toBeInTheDocument()
    expect(get).toHaveBeenCalledWith('/api/users')
  })

  it('filters by role, by account status and by name', async () => {
    respond([
      person(1, { full_name: 'Ama Boateng' }),
      person(2, { role: 'instructor' }),
      person(3, { status: 'suspended' }),
    ])
    renderPage()
    await screen.findByRole('table')

    await userEvent.click(screen.getByRole('button', { name: /^Instructors/ }))
    expect(rows()).toHaveLength(1)
    expect(rows()[0]).toHaveTextContent('person2@example.com')

    await userEvent.click(screen.getByRole('button', { name: /^All/ }))
    await userEvent.selectOptions(screen.getByLabelText('Account status'), 'suspended')
    expect(rows()).toHaveLength(1)
    expect(rows()[0]).toHaveTextContent('Suspended')

    await userEvent.selectOptions(screen.getByLabelText('Account status'), 'all')
    await userEvent.type(screen.getByLabelText('Filter users by name or email'), 'boateng')
    expect(rows()).toHaveLength(1)
    expect(rows()[0]).toHaveTextContent('Ama Boateng')
  })

  it('says when nothing matches and clears the filters', async () => {
    respond([person(1)])
    renderPage()
    await screen.findByRole('table')

    await userEvent.type(screen.getByLabelText('Filter users by name or email'), 'zzz')
    expect(screen.getByText('No users match these filters.')).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: 'Clear filters' }))
    expect(rows()).toHaveLength(1)
  })

  it('pages through long lists', async () => {
    respond(Array.from({ length: 23 }, (_, index) => person(index + 1)))
    renderPage()
    await screen.findByRole('table')

    expect(rows()).toHaveLength(10)
    expect(screen.getByText('Showing 1 to 10 of 23')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Previous page' })).toBeDisabled()

    await userEvent.click(screen.getByRole('button', { name: 'Page 3' }))
    expect(rows()).toHaveLength(3)
    expect(screen.getByText('Showing 21 to 23 of 23')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Page 3' })).toHaveAttribute('aria-current', 'page')
    expect(screen.getByRole('button', { name: 'Next page' })).toBeDisabled()
  })

  it('goes back to the first page when a filter changes', async () => {
    respond(Array.from({ length: 23 }, (_, index) => person(index + 1)))
    renderPage()
    await screen.findByRole('table')

    await userEvent.click(screen.getByRole('button', { name: 'Page 3' }))
    await userEvent.type(screen.getByLabelText('Filter users by name or email'), 'person1')

    expect(screen.getByText(/^Showing 1 to \d+ of \d+$/)).toBeInTheDocument()
  })

  it('reports a failed request instead of an empty list, and can try again', async () => {
    get.mockRejectedValueOnce(new Error('offline'))
    renderPage()

    expect(await screen.findByRole('alert')).toHaveTextContent("couldn't load the users")
    expect(screen.queryByText('There are no accounts yet.')).not.toBeInTheDocument()
    expect(screen.queryByRole('table')).not.toBeInTheDocument()

    respond([person(1)])
    await userEvent.click(screen.getByRole('button', { name: 'Try again' }))

    expect(await screen.findByRole('table')).toBeInTheDocument()
    expect(screen.queryByRole('alert')).not.toBeInTheDocument()
  })

  it('treats an unexpected response as an error', async () => {
    get.mockResolvedValue({ data: '<!doctype html>' } as never)
    renderPage()

    expect(await screen.findByRole('alert')).toHaveTextContent('unexpected response')
  })

  it('says so when there are no accounts at all', async () => {
    respond([])
    renderPage()

    expect(await screen.findByText('There are no accounts yet.')).toBeInTheDocument()
  })

  it('opens the create form from Add user', async () => {
    respond([person(1)])
    renderPage()
    await screen.findByRole('table')

    await userEvent.click(screen.getByRole('button', { name: 'Add user' }))

    expect(screen.getByRole('heading', { name: 'Create New User' })).toBeInTheDocument()
  })
})
