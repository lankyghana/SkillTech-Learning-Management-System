import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Routes, Route, useLocation } from 'react-router-dom'
import { ProtectedRoute } from '@/components/auth/ProtectedRoute'
import { AdminRoute } from '@/components/auth/AdminRoute'
import { ProtectedInstructorRoute } from '@/components/auth/ProtectedInstructorRoute'
import { Login } from '@/pages/auth/Login'
import { AdminLogin } from '@/pages/auth/AdminLogin'
import { InstructorLogin } from '@/pages/auth/InstructorLogin'
import { useAuthStore } from '@/store/authStore'

// End-to-end portal routing (#5): guard -> sign-in -> back to the deep link or the role's home.

vi.mock('@/lib/api', () => ({ api: { get: vi.fn(), post: vi.fn() } }))

type Role = 'student' | 'instructor' | 'admin'

const original = useAuthStore.getState()
const initialize = vi.fn()

/** A sign-in that succeeds as `role`, whatever portal's login page is used. */
const signInAs = (role: Role) =>
  vi.fn(async () => {
    useAuthStore.setState({ user: { id: 'u1', role } as never, appUser: { id: 'u1', role } as never })
  })

const signedOut = () =>
  useAuthStore.setState({ user: null, appUser: null, loading: false, initialized: true, enrollmentIntentId: null })

const signedInAs = (role: Role) =>
  useAuthStore.setState({
    user: { id: 'u1', role } as never,
    appUser: { id: 'u1', role } as never,
    loading: false,
    initialized: true,
  })

/** Shows the current URL so tests can assert exactly where the user ended up. */
const Where = ({ label }: { label: string }) => {
  const location = useLocation()
  return <div>{`${label} at ${location.pathname}${location.search}`}</div>
}

const renderApp = (path: string) =>
  render(
    <MemoryRouter initialEntries={[path]} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Routes>
        <Route path="/login" element={<Login />} />
        <Route path="/admin-login" element={<AdminLogin />} />
        <Route path="/instructor-login" element={<InstructorLogin />} />
        <Route path="/select-course" element={<div>select course page</div>} />
        <Route
          path="/dashboard/*"
          element={
            <ProtectedRoute>
              <Where label="student portal" />
            </ProtectedRoute>
          }
        />
        <Route
          path="/admin/*"
          element={
            <AdminRoute>
              <Where label="admin portal" />
            </AdminRoute>
          }
        />
        <Route
          path="/instructor/*"
          element={
            <ProtectedInstructorRoute>
              <Where label="instructor portal" />
            </ProtectedInstructorRoute>
          }
        />
      </Routes>
    </MemoryRouter>
  )

const submitLogin = async (button: RegExp) => {
  const user = userEvent.setup()
  await user.type(screen.getByLabelText(/^email/i), 'user@example.com')
  await user.type(screen.getByLabelText(/^password/i), 'password1')
  await user.click(screen.getByRole('button', { name: button }))
}

beforeEach(() => {
  vi.clearAllMocks()
  initialize.mockResolvedValue(undefined)
  signedOut()
  useAuthStore.setState({ initialize })
})

afterEach(() => {
  useAuthStore.setState({ signIn: original.signIn, initialize: original.initialize })
})

describe('after signing in, each role lands on its own dashboard', () => {
  it.each([
    ['student', '/login', /^login$/i, 'student portal at /dashboard'],
    ['instructor', '/instructor-login', /sign in/i, 'instructor portal at /instructor'],
    ['admin', '/admin-login', /sign in/i, 'admin portal at /admin'],
  ] as const)('%s', async (role, loginPath, button, expected) => {
    useAuthStore.setState({ signIn: signInAs(role) })
    renderApp(loginPath)

    await submitLogin(button)

    await waitFor(() => expect(screen.getByText(expected)).toBeInTheDocument())
  })
})

describe('a protected deep link survives signing in', () => {
  it('returns a student to the page they opened before signing in', async () => {
    useAuthStore.setState({ signIn: signInAs('student') })
    renderApp('/dashboard/assignments/5?tab=brief')

    // The guard sends the guest to the student login without showing the page.
    expect(screen.getByRole('button', { name: /^login$/i })).toBeInTheDocument()
    expect(screen.queryByText(/student portal/)).not.toBeInTheDocument()

    await submitLogin(/^login$/i)

    await waitFor(() =>
      expect(screen.getByText('student portal at /dashboard/assignments/5?tab=brief')).toBeInTheDocument()
    )
  })

  it('returns an administrator to the admin page they opened', async () => {
    useAuthStore.setState({ signIn: signInAs('admin') })
    renderApp('/admin/payments/8')

    await submitLogin(/sign in/i)

    await waitFor(() => expect(screen.getByText('admin portal at /admin/payments/8')).toBeInTheDocument())
  })

  it('returns an instructor to the instructor page they opened', async () => {
    useAuthStore.setState({ signIn: signInAs('instructor') })
    renderApp('/instructor/assignments/3')

    await submitLogin(/sign in/i)

    await waitFor(() =>
      expect(screen.getByText('instructor portal at /instructor/assignments/3')).toBeInTheDocument()
    )
  })
})

describe('an already signed-in user who opens a login page', () => {
  it.each([
    ['student', '/login', 'student portal at /dashboard'],
    ['instructor', '/instructor-login', 'instructor portal at /instructor'],
    ['admin', '/admin-login', 'admin portal at /admin'],
    ['student', '/admin-login', 'student portal at /dashboard'],
  ] as const)('%s opening %s goes to their own portal', (role, loginPath, expected) => {
    signedInAs(role)
    renderApp(loginPath)

    expect(screen.getByText(expected)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /login|sign in/i })).not.toBeInTheDocument()
  })
})

describe('a signed-in user typing another portal URL', () => {
  it.each([
    ['student', '/admin/users', 'student portal at /dashboard', /admin portal/],
    ['student', '/instructor/courses', 'student portal at /dashboard', /instructor portal/],
    ['instructor', '/admin/payments', 'instructor portal at /instructor', /admin portal/],
    ['instructor', '/dashboard/courses', 'instructor portal at /instructor', /student portal/],
    ['admin', '/dashboard', 'admin portal at /admin', /student portal/],
    ['admin', '/instructor', 'admin portal at /admin', /instructor portal/],
  ] as const)('%s at %s is sent home without seeing the page', (role, path, expected, forbidden) => {
    signedInAs(role)
    renderApp(path)

    expect(screen.getByText(expected)).toBeInTheDocument()
    expect(screen.queryByText(forbidden)).not.toBeInTheDocument()
  })
})
