import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import { MemoryRouter, Routes, Route } from 'react-router-dom'
import { ProtectedRoute } from '@/components/auth/ProtectedRoute'
import { AdminRoute } from '@/components/auth/AdminRoute'
import { ProtectedInstructorRoute } from '@/components/auth/ProtectedInstructorRoute'
import { useAuthStore } from '@/store/authStore'

vi.mock('@/lib/api', () => ({ api: { get: vi.fn(), post: vi.fn() } }))

type Role = 'student' | 'instructor' | 'admin'

const signIn = (role: Role) =>
  useAuthStore.setState({
    user: { id: 'u1', role } as never,
    appUser: { id: 'u1', role } as never,
    loading: false,
    initialized: true,
    enrollmentIntentId: null,
  })

const signedOut = (enrollmentIntentId: string | null = null) =>
  useAuthStore.setState({ user: null, appUser: null, loading: false, initialized: true, enrollmentIntentId })

const renderAt = (path: string, guard: JSX.Element, guardedPath: string) =>
  render(
    <MemoryRouter initialEntries={[path]} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Routes>
        <Route path={guardedPath} element={guard} />
        <Route path="/login" element={<div>student login page</div>} />
        <Route path="/select-course" element={<div>select course page</div>} />
        <Route path="/admin-login" element={<div>admin login page</div>} />
        <Route path="/instructor-login" element={<div>instructor login page</div>} />
        <Route path="/admin" element={<div>admin home</div>} />
        <Route path="/instructor" element={<div>instructor home</div>} />
        <Route path="/dashboard" element={<div>student home</div>} />
      </Routes>
    </MemoryRouter>
  )

describe('ProtectedRoute (student portal)', () => {
  const guard = (
    <ProtectedRoute>
      <div>student content</div>
    </ProtectedRoute>
  )

  beforeEach(() => signedOut())

  it('shows a loading state until authentication is initialised', () => {
    useAuthStore.setState({ loading: true, initialized: false, user: null, appUser: null, initialize: vi.fn() })
    renderAt('/dashboard', guard, '/dashboard')

    expect(screen.getByText('Loading...')).toBeInTheDocument()
    expect(screen.queryByText('student content')).not.toBeInTheDocument()
  })

  it('initialises authentication when it has not happened yet', () => {
    const initialize = vi.fn().mockResolvedValue(undefined)
    useAuthStore.setState({ loading: true, initialized: false, initialize })

    renderAt('/dashboard', guard, '/dashboard')

    expect(initialize).toHaveBeenCalled()
  })

  it('sends a guest to the student login', () => {
    renderAt('/dashboard', guard, '/dashboard')

    expect(screen.getByText('student login page')).toBeInTheDocument()
  })

  it('sends someone who has not finished enrolling to course selection', () => {
    signedOut('intent-1')
    renderAt('/dashboard', guard, '/dashboard')

    expect(screen.getByText('select course page')).toBeInTheDocument()
  })

  it('shows the content to a student', () => {
    signIn('student')
    renderAt('/dashboard', guard, '/dashboard')

    expect(screen.getByText('student content')).toBeInTheDocument()
  })

  it('keeps an administrator out and sends them to the admin portal', () => {
    signIn('admin')
    renderAt('/dashboard', guard, '/dashboard')

    expect(screen.getByText('admin home')).toBeInTheDocument()
    expect(screen.queryByText('student content')).not.toBeInTheDocument()
  })

  it('keeps an instructor out and sends them to the instructor portal', () => {
    signIn('instructor')
    renderAt('/dashboard', guard, '/dashboard')

    expect(screen.getByText('instructor home')).toBeInTheDocument()
    expect(screen.queryByText('student content')).not.toBeInTheDocument()
  })

  it('sends a user with an unknown role to the login', () => {
    useAuthStore.setState({ user: { id: 'u1', role: 'guest' } as never, appUser: { id: 'u1', role: 'guest' } as never })
    renderAt('/dashboard', guard, '/dashboard')

    expect(screen.getByText('student login page')).toBeInTheDocument()
  })
})

describe('AdminRoute (admin portal)', () => {
  const guard = (
    <AdminRoute>
      <div>admin content</div>
    </AdminRoute>
  )

  beforeEach(() => signedOut())

  it('shows a loading state until authentication is initialised', () => {
    useAuthStore.setState({ loading: true, initialized: false, initialize: vi.fn() })
    renderAt('/admin', guard, '/admin')

    expect(screen.getByText('Loading...')).toBeInTheDocument()
  })

  it('sends a guest to the admin login', () => {
    renderAt('/admin', guard, '/admin')

    expect(screen.getByText('admin login page')).toBeInTheDocument()
  })

  it('shows the content to an administrator', () => {
    signIn('admin')
    renderAt('/admin', guard, '/admin')

    expect(screen.getByText('admin content')).toBeInTheDocument()
  })

  it('sends a student to their dashboard', () => {
    signIn('student')
    renderAt('/admin', guard, '/admin')

    expect(screen.getByText('student home')).toBeInTheDocument()
    expect(screen.queryByText('admin content')).not.toBeInTheDocument()
  })

  it('sends an instructor to the instructor portal', () => {
    signIn('instructor')
    renderAt('/admin', guard, '/admin')

    expect(screen.getByText('instructor home')).toBeInTheDocument()
    expect(screen.queryByText('admin content')).not.toBeInTheDocument()
  })
})

describe('ProtectedInstructorRoute (instructor portal)', () => {
  const guard = (
    <ProtectedInstructorRoute>
      <div>instructor content</div>
    </ProtectedInstructorRoute>
  )

  beforeEach(() => signedOut())

  it('shows a loading state until authentication is initialised', () => {
    useAuthStore.setState({ loading: true, initialized: false, initialize: vi.fn() })
    renderAt('/instructor', guard, '/instructor')

    expect(screen.getByText('Loading...')).toBeInTheDocument()
  })

  it('sends a guest to the instructor login', () => {
    renderAt('/instructor', guard, '/instructor')

    expect(screen.getByText('instructor login page')).toBeInTheDocument()
  })

  it('shows the content to an instructor', () => {
    signIn('instructor')
    renderAt('/instructor', guard, '/instructor')

    expect(screen.getByText('instructor content')).toBeInTheDocument()
  })

  it('sends an administrator to the admin portal', () => {
    signIn('admin')
    renderAt('/instructor', guard, '/instructor')

    expect(screen.getByText('admin home')).toBeInTheDocument()
    expect(screen.queryByText('instructor content')).not.toBeInTheDocument()
  })

  it('sends a student to their dashboard', () => {
    signIn('student')
    renderAt('/instructor', guard, '/instructor')

    expect(screen.getByText('student home')).toBeInTheDocument()
    expect(screen.queryByText('instructor content')).not.toBeInTheDocument()
  })
})
