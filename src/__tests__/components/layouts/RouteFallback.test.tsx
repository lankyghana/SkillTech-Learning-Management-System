import { describe, it, expect, vi } from 'vitest'
import { lazy } from 'react'
import { render, screen, act, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { Link, MemoryRouter, Route, Routes } from 'react-router-dom'
import { AdminLayout } from '@/components/layouts/AdminLayout'
import { useAuthStore } from '@/store/authStore'

vi.mock('@/lib/api', () => ({ api: { get: vi.fn(), post: vi.fn() } }))
vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn() } }))
vi.mock('@/hooks/useAdminAlerts', () => ({ useAdminAlerts: () => ({ state: { status: 'loading' }, refresh: vi.fn() }) }))

describe('a portal page whose code has not arrived yet', () => {
  it('shows a skeleton inside the portal at once instead of leaving the old page', async () => {
    const user = { id: 1, role: 'admin', name: 'Efua', full_name: 'Efua Admin', email: 'e@example.com', avatar_url: null }
    useAuthStore.setState({ user: user as never, appUser: user as never, loading: false, initialized: true })

    let arrive: (page: { default: () => JSX.Element }) => void = () => {}
    const Slow = lazy(() => new Promise<{ default: () => JSX.Element }>((resolve) => (arrive = resolve)))

    render(
      // The same router settings as the app: no startTransition.
      <MemoryRouter initialEntries={['/admin']} future={{ v7_relativeSplatPath: true }}>
        <Routes>
          <Route element={<AdminLayout />}>
            <Route path="/admin" element={<Link to="/admin/slow">go to the slow page</Link>} />
            <Route path="/admin/slow" element={<Slow />} />
          </Route>
        </Routes>
      </MemoryRouter>
    )

    await userEvent.click(screen.getByRole('link', { name: 'go to the slow page' }))

    // The old page is gone, a skeleton stands in the content area, and the sidebar never left.
    expect(screen.queryByRole('link', { name: 'go to the slow page' })).not.toBeInTheDocument()
    expect(screen.getByRole('status', { name: 'Loading the page' })).toBeInTheDocument()
    expect(within(screen.getByRole('navigation', { name: 'Admin navigation' })).getAllByRole('link').length).toBeGreaterThan(3)

    await act(async () => arrive({ default: () => <p>slow page</p> }))

    expect(await screen.findByText('slow page')).toBeInTheDocument()
    expect(screen.queryByRole('status', { name: 'Loading the page' })).not.toBeInTheDocument()
  })
})
