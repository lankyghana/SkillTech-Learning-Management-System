import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, useLocation } from 'react-router-dom'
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

/** One page as the server sends it; `total` is how many match, not how many are on the page. */
const page = (users: Fixture[], overrides: Record<string, unknown> = {}) => ({
  data: {
    data: users,
    current_page: 1,
    per_page: 10,
    total: users.length,
    last_page: 1,
    counts: { all: users.length, student: users.length, instructor: 0, admin: 0 },
    ...overrides,
  },
})

const respond = (users: Fixture[], overrides: Record<string, unknown> = {}) => get.mockResolvedValue(page(users, overrides) as never)

/** The query sent with the latest request. */
const asked = () => (get.mock.calls.at(-1)?.[1] as { params: Record<string, unknown> }).params

const Address = () => <p data-testid="address">{useLocation().search}</p>

const renderAt = (path = '/admin/users') =>
  render(
    <MemoryRouter initialEntries={[path]} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <UserManagement />
      <Address />
    </MemoryRouter>
  )

const rows = () => within(screen.getByRole('table')).getAllByRole('row').slice(1)

describe('Users page', () => {
  beforeEach(() => {
    get.mockReset()
  })

  it('shows a loading state with no counts until the accounts arrive', () => {
    get.mockReturnValue(new Promise(() => {}) as never)
    renderAt()

    expect(screen.getByText('Loading users')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /^All/ })).toHaveTextContent(/^All$/)
    expect(screen.getByText('Accounts across every role.')).toBeInTheDocument()
    expect(screen.queryByRole('table')).not.toBeInTheDocument()
  })

  it('asks for the first page and shows the counts and one row for each account', async () => {
    respond(
      [
        person(1, { full_name: 'Ama Boateng' }),
        person(2, { role: 'instructor', has_active_enrollment: undefined }),
        person(3, { status: 'pending', has_active_enrollment: false }),
      ],
      { counts: { all: 40, student: 30, instructor: 8, admin: 2 } }
    )
    renderAt()

    expect(await screen.findByText('40 accounts across every role.')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'All 40' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Students 30' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Instructors 8' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Admins 2' })).toBeInTheDocument()

    const [first, instructor, pending] = rows()
    expect(within(first).getByText('Ama Boateng')).toBeInTheDocument()
    expect(within(first).getByText('person1@example.com')).toBeInTheDocument()
    // One "Active" for the enrolment and one for the account.
    expect(within(first).getAllByText('Active')).toHaveLength(2)
    expect(within(first).getByRole('link', { name: 'Manage Ama Boateng' })).toHaveAttribute('href', '/admin/users/1')
    expect(within(instructor).getByText('Not applicable')).toBeInTheDocument()
    expect(within(pending).getByText('Not active')).toBeInTheDocument()
    expect(within(pending).getByText('Pending')).toBeInTheDocument()

    expect(get).toHaveBeenCalledWith('/api/admin/users', expect.anything())
    expect(asked()).toEqual({ page: 1, per_page: 10 })
  })

  it('sends role, status and search to the server together', async () => {
    respond([person(1)])
    renderAt()
    await screen.findByRole('table')

    await userEvent.click(screen.getByRole('button', { name: /^Instructors/ }))
    await waitFor(() => expect(asked()).toEqual({ role: 'instructor', page: 1, per_page: 10 }))

    await userEvent.selectOptions(screen.getByLabelText('Account status'), 'suspended')
    await waitFor(() => expect(asked()).toEqual({ role: 'instructor', status: 'suspended', page: 1, per_page: 10 }))

    await userEvent.type(screen.getByLabelText('Filter users by name or email'), 'boateng')
    await waitFor(() => expect(asked()).toEqual({ search: 'boateng', role: 'instructor', status: 'suspended', page: 1, per_page: 10 }))
  })

  it('reads the filters from the address and ignores values the server would refuse', async () => {
    respond([person(1)])
    renderAt('/admin/users?role=owner&status=suspended&page=2')
    await screen.findByRole('table')

    expect(asked()).toEqual({ status: 'suspended', page: 2, per_page: 10 })
  })

  it('says when nothing matches and clears the filters', async () => {
    respond([], { counts: { all: 3, student: 3, instructor: 0, admin: 0 } })
    renderAt('/admin/users?search=zzz&status=pending')

    expect(await screen.findByText('No users match these filters.')).toBeInTheDocument()
    respond([person(1)])
    await userEvent.click(screen.getByRole('button', { name: 'Clear filters' }))

    expect(await screen.findByRole('table')).toBeInTheDocument()
    expect(asked()).toEqual({ page: 1, per_page: 10 })
  })

  it('asks the server for another page, and returns to the first when a filter changes', async () => {
    const ten = Array.from({ length: 10 }, (_, index) => person(index + 1))
    respond(ten, { total: 23, last_page: 3 })
    renderAt()
    await screen.findByRole('table')
    expect(screen.getByText('Showing 1 to 10 of 23')).toBeInTheDocument()

    respond([person(21), person(22), person(23)], { current_page: 3, total: 23, last_page: 3 })
    await userEvent.click(screen.getByRole('button', { name: 'Page 3' }))

    await waitFor(() => expect(screen.getByText('Showing 21 to 23 of 23')).toBeInTheDocument())
    expect(asked()).toEqual({ page: 3, per_page: 10 })
    expect(screen.getByRole('button', { name: 'Next page' })).toBeDisabled()

    await userEvent.click(screen.getByRole('button', { name: /^Students/ }))
    await waitFor(() => expect(asked()).toEqual({ role: 'student', page: 1, per_page: 10 }))
  })

  it('moves to the last page when the one asked for is past the end', async () => {
    get.mockImplementation(async (_url, config) => {
      const asked = (config as { params: { page: number } }).params.page
      return (asked > 2 ? page([], { current_page: asked, total: 12, last_page: 2 }) : page([person(11), person(12)], { current_page: 2, total: 12, last_page: 2 })) as never
    })
    renderAt('/admin/users?page=9')

    expect(await screen.findByText('Showing 11 to 12 of 12')).toBeInTheDocument()
    expect(screen.getByTestId('address').textContent).toBe('?page=2')
  })

  it('reports a failed request instead of an empty list, and can try again', async () => {
    get.mockRejectedValueOnce(new Error('offline'))
    renderAt()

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
    renderAt()

    expect(await screen.findByRole('alert')).toHaveTextContent("couldn't load the users")
  })

  it('says so when there are no accounts at all', async () => {
    respond([])
    renderAt()

    expect(await screen.findByText('There are no accounts yet.')).toBeInTheDocument()
  })

  it('opens the create form from Add user', async () => {
    respond([person(1)])
    renderAt()
    await screen.findByRole('table')

    await userEvent.click(screen.getByRole('button', { name: 'Add user' }))

    expect(screen.getByRole('heading', { name: 'Create New User' })).toBeInTheDocument()
  })
})
