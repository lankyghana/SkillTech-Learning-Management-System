import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { AuditLog } from '@/pages/admin/AuditLog'
import apiClient from '@/services/apiClient'

// The audit log screen (#9), through the real API functions with the HTTP client faked.
vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }))

const get = vi.mocked(apiClient.get)

const entry = {
  id: 7,
  event: 'restriction.overridden',
  category: 'restriction',
  actor: { id: 1, email: 'admin@example.com' },
  subject: { id: 2, email: 'student@example.com' },
  target: { type: 'restriction', id: 'r-1' },
  reason: 'Payment promised in writing',
  source: 'api',
  ip_address: '10.0.0.1',
  context: { before: { released_at: null }, after: { release_type: 'admin_override' }, scope: 'account' },
  created_at: '2026-12-08T09:30:00+00:00',
}

const page = (data: unknown[]) => ({ data, current_page: 1, per_page: 25, total: data.length, last_page: 1, from: 1, to: data.length })

const serve = (data: unknown[] = [entry]) =>
  get.mockImplementation((url: string) =>
    Promise.resolve({
      data: url.endsWith('/events') ? { data: ['notice.published', 'restriction.overridden', 'user.created'] } : page(data),
    })
  )

const listParams = () => get.mock.calls.filter(([url]) => url === '/api/admin/audit-logs').map(([, config]) => config?.params)

const renderAt = (path = '/admin/audit-logs') =>
  render(
    <MemoryRouter initialEntries={[path]} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <AuditLog />
    </MemoryRouter>
  )

describe('Audit log', () => {
  beforeEach(() => {
    get.mockReset()
  })

  it('lists who did what to whom', async () => {
    serve()
    renderAt()

    const row = (await screen.findByText('student@example.com')).closest('tr') as HTMLElement
    expect(within(row).getByText('admin@example.com')).toBeInTheDocument()
    expect(within(row).getByText('Restriction overridden')).toBeInTheDocument()
    expect(within(row).getByText('Payment promised in writing')).toBeInTheDocument()
  })

  it('shows the values before and after, the reason and the origin of an entry', async () => {
    serve()
    renderAt()

    await userEvent.click(await screen.findByRole('button', { name: /^Details of Restriction overridden/ }))

    const dialog = screen.getByRole('dialog', { name: 'Restriction overridden' })
    expect(within(dialog).getByText('api (10.0.0.1)')).toBeInTheDocument()
    expect(within(dialog).getByText('Payment promised in writing')).toBeInTheDocument()
    expect(within(dialog).getByRole('row', { name: 'release_type — admin_override' })).toBeInTheDocument()
    expect(within(dialog).getByText('account')).toBeInTheDocument()
  })

  it('offers no way to change or remove an entry', async () => {
    serve()
    renderAt()
    await screen.findByText('student@example.com')

    expect(screen.queryByRole('button', { name: /delete|remove|edit/i })).not.toBeInTheDocument()
  })

  it('filters by area and action', async () => {
    serve()
    renderAt()
    await screen.findByRole('option', { name: 'Notice' })

    await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Area' }), 'notice')

    await waitFor(() => expect(listParams().at(-1)).toMatchObject({ category: 'notice' }))
    const actions = screen.getByRole('combobox', { name: 'Action' })
    expect(within(actions).queryByRole('option', { name: 'User created' })).not.toBeInTheDocument()

    await userEvent.selectOptions(actions, 'notice.published')

    await waitFor(() => expect(listParams().at(-1)).toMatchObject({ category: 'notice', event: 'notice.published' }))
  })

  it('reads the filters from the address and can clear them', async () => {
    serve([])
    renderAt('/admin/audit-logs?q=ama&from=2026-12-01&page=2')

    expect(await screen.findByText('No entry matches these filters.')).toBeInTheDocument()
    expect(listParams()[0]).toEqual({ q: 'ama', from: '2026-12-01', page: 2, per_page: 25 })

    await userEvent.click(screen.getByRole('button', { name: 'Clear filters' }))

    expect(await screen.findByText('Nothing has been recorded yet.')).toBeInTheDocument()
  })

  it('does not call a failed load an empty log', async () => {
    get.mockRejectedValue(new Error('network'))
    renderAt()

    expect(await screen.findByRole('alert')).toHaveTextContent("couldn't load the audit log")
    expect(screen.queryByText('Nothing has been recorded yet.')).not.toBeInTheDocument()
  })
})
