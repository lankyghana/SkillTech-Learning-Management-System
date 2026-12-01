import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Routes, Route } from 'react-router-dom'
import { Login } from '@/pages/auth/Login'
import { AdminLogin } from '@/pages/auth/AdminLogin'
import { InstructorLogin } from '@/pages/auth/InstructorLogin'
import { useAuthStore, NextStepError, RoleMismatchError } from '@/store/authStore'

vi.mock('@/lib/api', () => ({ api: { get: vi.fn(), post: vi.fn() } }))

const original = useAuthStore.getState()
const signIn = vi.fn()
const initialize = vi.fn()

const portals = [
  { name: 'student', Page: Login, path: '/login', role: 'student', home: '/dashboard', submit: /^login$/i },
  { name: 'admin', Page: AdminLogin, path: '/admin-login', role: 'admin', home: '/admin', submit: /sign in/i },
  { name: 'instructor', Page: InstructorLogin, path: '/instructor-login', role: 'instructor', home: '/instructor', submit: /sign in/i },
] as const

const renderPortal = (Page: () => JSX.Element, path: string, home: string) =>
  render(
    <MemoryRouter initialEntries={[path]} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Routes>
        <Route path={path} element={<Page />} />
        <Route path={home} element={<div>portal home</div>} />
        <Route path="/select-course" element={<div>select course page</div>} />
      </Routes>
    </MemoryRouter>
  )

const fillAndSubmit = async (submit: RegExp, email = 'user@example.com', password = 'password1') => {
  const user = userEvent.setup()
  await user.type(screen.getByLabelText(/^email/i), email)
  await user.type(screen.getByLabelText(/^password/i), password)
  await user.click(screen.getByRole('button', { name: submit }))
}

beforeEach(() => {
  vi.clearAllMocks()
  signIn.mockResolvedValue(undefined)
  initialize.mockResolvedValue(undefined)
  useAuthStore.setState({ signIn, initialize })
})

afterEach(() => {
  useAuthStore.setState({ signIn: original.signIn, initialize: original.initialize })
})

describe.each(portals)('$name portal sign-in', ({ Page, path, role, home, submit }) => {
  it(`signs in as ${role} and opens the portal`, async () => {
    renderPortal(Page, path, home)

    await fillAndSubmit(submit)

    await waitFor(() => expect(screen.getByText('portal home')).toBeInTheDocument())
    expect(signIn).toHaveBeenCalledWith({ email: 'user@example.com', password: 'password1', login_as: role })
    expect(initialize).toHaveBeenCalled()
  })

  it('does not submit without an email and a password', async () => {
    renderPortal(Page, path, home)

    await userEvent.setup().click(screen.getByRole('button', { name: submit }))

    expect(await screen.findByText(/email is required/i)).toBeInTheDocument()
    expect(screen.getByText(/password is required/i)).toBeInTheDocument()
    expect(signIn).not.toHaveBeenCalled()
  })

  it('shows the reason when the credentials are refused and stays on the page', async () => {
    signIn.mockRejectedValue(new Error('Invalid credentials.'))
    renderPortal(Page, path, home)

    await fillAndSubmit(submit)

    expect(await screen.findByText('Invalid credentials.')).toBeInTheDocument()
    expect(screen.queryByText('portal home')).not.toBeInTheDocument()
  })

  it('explains a role mismatch and stays on the page', async () => {
    signIn.mockRejectedValue(new RoleMismatchError('This email is registered as student. Please use the student login.', role, 'student'))
    renderPortal(Page, path, home)

    await fillAndSubmit(submit)

    expect(await screen.findByText(/registered as student/i)).toBeInTheDocument()
    expect(screen.queryByText('portal home')).not.toBeInTheDocument()
  })
})

describe('student sign-in for someone who has not finished enrolling', () => {
  it('continues to course selection', async () => {
    signIn.mockRejectedValue(new NextStepError('Finish enrolling.', 'select-course', 'intent-1'))
    renderPortal(Login, '/login', '/dashboard')

    await fillAndSubmit(/^login$/i)

    await waitFor(() => expect(screen.getByText('select course page')).toBeInTheDocument())
  })
})

describe('student sign-in page', () => {
  it('links to registration and password reset', () => {
    renderPortal(Login, '/login', '/dashboard')

    expect(screen.getByRole('link', { name: /sign up/i })).toHaveAttribute('href', '/register')
    expect(screen.getByRole('link', { name: /forgot password/i })).toHaveAttribute('href', '/reset-password')
  })

  it('can show and hide the password', async () => {
    renderPortal(Login, '/login', '/dashboard')
    const user = userEvent.setup()

    expect(screen.getByLabelText('Password')).toHaveAttribute('type', 'password')
    await user.click(screen.getByRole('button', { name: /show password/i }))
    expect(screen.getByLabelText('Password')).toHaveAttribute('type', 'text')
  })

  it('does not call the API for a malformed email', async () => {
    renderPortal(Login, '/login', '/dashboard')

    await fillAndSubmit(/^login$/i, 'not-an-email')

    expect(signIn).not.toHaveBeenCalled()
    expect(screen.queryByText('portal home')).not.toBeInTheDocument()
  })
})
