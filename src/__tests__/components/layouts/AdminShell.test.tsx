import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { AdminRoute } from '@/components/auth/AdminRoute'
import { AdminLayout } from '@/components/layouts/AdminLayout'
import { useAuthStore } from '@/store/authStore'

vi.mock('@/lib/api', () => ({ api: { get: vi.fn(), post: vi.fn() } }))
vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn() } }))
// The bell has its own tests; here it only needs to be present.
vi.mock('@/hooks/useAdminAlerts', () => ({ useAdminAlerts: () => ({ state: { status: 'loading' }, refresh: vi.fn() }) }))

const signOut = vi.fn().mockResolvedValue(undefined)

const signIn = (role: 'admin' | 'student' | 'instructor') => {
  const user = { id: 1, role, name: 'Efua', full_name: 'Efua Test Admin', email: 'efua@example.com', avatar_url: null }
  useAuthStore.setState({ user: user as never, appUser: user as never, loading: false, initialized: true, signOut })
}

const renderAt = (path: string) =>
  render(
    <MemoryRouter initialEntries={[path]} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Routes>
        <Route
          element={
            <AdminRoute>
              <AdminLayout />
            </AdminRoute>
          }
        >
          <Route path="/admin" element={<p>dashboard page</p>} />
          <Route path="/admin/students" element={<p>students page</p>} />
          <Route path="/admin/courses/new" element={<p>new course page</p>} />
          <Route path="/admin/cohorts" element={<p>cohorts page</p>} />
          <Route path="/admin/cohorts/:id" element={<p>cohort page</p>} />
          <Route path="/admin/enrollments/:id" element={<p>enrolment page</p>} />
          <Route path="/admin/installment-plans/:id" element={<p>plan page</p>} />
          <Route path="/admin/payment-gateway" element={<p>gateway page</p>} />
        </Route>
        <Route path="/login" element={<p>login page</p>} />
        <Route path="/admin-login" element={<p>admin login page</p>} />
        <Route path="/dashboard" element={<p>student home</p>} />
        <Route path="/instructor" element={<p>instructor home</p>} />
      </Routes>
    </MemoryRouter>
  )

const sidebar = () => screen.getByRole('navigation', { name: 'Admin navigation' })

const currentLinks = () =>
  within(sidebar())
    .getAllByRole('link')
    .filter((link) => link.getAttribute('aria-current') === 'page')
    .map((link) => link.textContent)

describe('Admin shell', () => {
  beforeEach(() => {
    signOut.mockClear()
    signIn('admin')
  })

  it.each([
    ['Dashboard', '/admin'],
    ['Users', '/admin/users'],
    ['Cohorts & courses', '/admin/courses'],
    ['Payments', '/admin/payments'],
    ['Audit log', '/admin/audit-logs'],
    ['Enrolments', '/admin/enrollments'],
    ['Installment plans', '/admin/installment-plans'],
    ['Students', '/admin/students'],
    ['Schedule', '/admin/schedule'],
    ['Certificates', '/admin/certificates'],
    ['Payment gateway', '/admin/payment-gateway'],
  ])('links %s to %s', (name, href) => {
    renderAt('/admin')

    expect(within(sidebar()).getByRole('link', { name })).toHaveAttribute('href', href)
  })

  it('has no Help item in the sidebar', () => {
    renderAt('/admin')

    expect(within(sidebar()).queryByText('Help')).not.toBeInTheDocument()
  })

  it('links Notices now that the page exists', () => {
    renderAt('/admin')

    expect(within(sidebar()).getByRole('link', { name: /Notices/ })).toHaveAttribute('href', '/admin/notices')
  })

  it.each(['Settings'])(
    'shows %s as unavailable rather than linking it',
    (name) => {
      renderAt('/admin')

      expect(within(sidebar()).queryByRole('link', { name: new RegExp(name) })).not.toBeInTheDocument()
      expect(within(sidebar()).getByText(name).closest('[aria-disabled="true"]')).toHaveTextContent('not available yet')
    }
  )

  it.each([
    ['/admin', 'Dashboard'],
    ['/admin/students', 'Students'],
    ['/admin/enrollments/abc', 'Enrolments'],
    ['/admin/installment-plans/new', 'Installment plans'],
    ['/admin/courses/new', 'Cohorts & courses'],
    ['/admin/cohorts', 'Cohorts & courses'],
    ['/admin/cohorts/abc', 'Cohorts & courses'],
    ['/admin/payment-gateway', 'Payment gateway'],
  ])('marks only the matching item active on %s', (path, label) => {
    renderAt(path)

    expect(currentLinks()).toEqual([label])
  })

  it('shows the administrator and the notifications bell, with no control or count for messages', () => {
    renderAt('/admin')

    expect(screen.getByRole('button', { name: 'Account menu for Efua Test Admin' })).toHaveTextContent('efua@example.com')
    expect(screen.getByRole('button', { name: 'Notifications' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /messages/i })).not.toBeInTheDocument()
    expect(screen.getByRole('banner')).not.toHaveTextContent(/\d/)
  })

  it('signs out from the profile menu', async () => {
    renderAt('/admin')

    await userEvent.click(screen.getByRole('button', { name: /Account menu/ }))
    await userEvent.click(within(screen.getByRole('banner')).getByRole('button', { name: 'Log out' }))

    expect(signOut).toHaveBeenCalledTimes(1)
    expect(await screen.findByText('login page')).toBeInTheDocument()
  })

  it('closes the profile menu with Escape', async () => {
    renderAt('/admin')
    const trigger = screen.getByRole('button', { name: /Account menu/ })

    await userEvent.click(trigger)
    await userEvent.keyboard('{Escape}')

    expect(trigger).toHaveAttribute('aria-expanded', 'false')
    expect(trigger).toHaveFocus()
  })

  it('opens the mobile menu, keeps focus in it and returns focus on Escape', async () => {
    renderAt('/admin')
    const opener = screen.getByRole('button', { name: 'Open menu' })
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()

    await userEvent.click(opener)
    const drawer = screen.getByRole('dialog', { name: 'Admin menu' })
    const close = within(drawer).getByRole('button', { name: 'Close menu' })
    expect(close).toHaveFocus()

    await userEvent.tab({ shift: true })
    expect(drawer).toContainElement(document.activeElement as HTMLElement)

    await userEvent.keyboard('{Escape}')
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    expect(opener).toHaveFocus()
  })

  it('closes the mobile menu after following a link', async () => {
    renderAt('/admin')

    await userEvent.click(screen.getByRole('button', { name: 'Open menu' }))
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('link', { name: 'Students' }))

    // The routes load lazily, which can take longer than the 1 s default when the whole suite runs at once.
    expect(await screen.findByText('students page', undefined, { timeout: 5000 })).toBeInTheDocument()
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
  })

  it.each([
    ['student', 'student home'],
    ['instructor', 'instructor home'],
  ] as const)('never shows the shell to a %s', (role, destination) => {
    signIn(role)
    renderAt('/admin')

    expect(screen.getByText(destination)).toBeInTheDocument()
    expect(screen.queryByRole('navigation', { name: 'Admin navigation' })).not.toBeInTheDocument()
  })

  it('sends a guest to the admin login', () => {
    useAuthStore.setState({ user: null, appUser: null })
    renderAt('/admin')

    expect(screen.getByText('admin login page')).toBeInTheDocument()
    expect(screen.queryByRole('navigation', { name: 'Admin navigation' })).not.toBeInTheDocument()
  })
})
