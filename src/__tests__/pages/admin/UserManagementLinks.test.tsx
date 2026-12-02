import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import { MemoryRouter, useLocation } from 'react-router-dom'
import UserManagement from '@/pages/admin/UserManagement'
import apiClient from '@/services/apiClient'

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }))

const get = vi.mocked(apiClient.get)

const user = (id: number, name: string) => ({
  id,
  name,
  email: `${name.toLowerCase()}@example.com`,
  role: 'student',
  created_at: '2026-01-01T00:00:00Z',
})

const Address = () => {
  const { pathname, search } = useLocation()
  return <p data-testid="address">{pathname + search}</p>
}

const renderAt = (path: string) =>
  render(
    <MemoryRouter initialEntries={[path]} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <UserManagement />
      <Address />
    </MemoryRouter>
  )

describe('UserManagement links from the admin shell', () => {
  beforeEach(() => {
    get.mockResolvedValue({ data: [user(1, 'Kofi'), user(2, 'Abena')] } as never)
  })

  it('filters the list from a search link', async () => {
    renderAt('/admin/users?search=kofi%40example.com')

    expect(await screen.findByText('kofi@example.com')).toBeInTheDocument()
    expect(screen.queryByText('abena@example.com')).not.toBeInTheDocument()
    expect(screen.getByPlaceholderText('Search by name or email...')).toHaveValue('kofi@example.com')
  })

  it('opens the create form from "Add user" and drops the parameter', async () => {
    renderAt('/admin/users?add=user')

    expect(await screen.findByRole('heading', { name: 'Create New User' })).toBeInTheDocument()
    expect(screen.getByTestId('address').textContent).toBe('/admin/users')
  })

  it('behaves as before without either parameter', async () => {
    renderAt('/admin/users')

    expect(await screen.findByText('abena@example.com')).toBeInTheDocument()
    expect(screen.getByText('kofi@example.com')).toBeInTheDocument()
    expect(screen.queryByRole('heading', { name: 'Create New User' })).not.toBeInTheDocument()
  })
})
