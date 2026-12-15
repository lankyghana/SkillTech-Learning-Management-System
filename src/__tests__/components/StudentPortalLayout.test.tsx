import { fireEvent, render, screen, within } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import apiClient from '@/services/apiClient'
import { useAuthStore } from '@/store/authStore'
import type { User } from '@/types'
import { DashboardLayout } from '@/components/layouts/DashboardLayout'

// New student portal frame (Figma redesign): sidebar, top bar and page panel.

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn() } }))

const get = vi.mocked(apiClient.get)

const student = {
  id: '2',
  name: 'Ama Owusu',
  full_name: 'Ama Owusu',
  email: 'ama@example.com',
  avatar_url: null,
  role: 'student',
  created_at: '2026-09-12T10:00:00Z',
  updated_at: '2026-09-12T10:00:00Z',
} as User

const openAt = (path: string) =>
  render(
    <MemoryRouter initialEntries={[path]}>
      <Routes>
        <Route element={<DashboardLayout />}>
          <Route path="/dashboard" element={<p>Dashboard page</p>} />
          <Route path="/dashboard/profile" element={<p>Profile page</p>} />
        </Route>
        <Route path="/login" element={<p>Login page</p>} />
      </Routes>
    </MemoryRouter>
  )

const sidebar = () => screen.getByRole('navigation', { name: /student navigation/i })

beforeEach(() => {
  get.mockReset().mockResolvedValue({ data: [{ id: 'c1' }, { id: 'c2' }, { id: 'c3' }] })
  useAuthStore.getState().setUser(student)
})

afterEach(() => {
  useAuthStore.getState().setUser(null)
})

describe('Student portal frame', () => {
  it('renders the page inside the frame', () => {
    openAt('/dashboard')

    expect(screen.getByRole('main')).toHaveTextContent('Dashboard page')
  })

  it('links the menu items that have pages, and marks the current one', () => {
    openAt('/dashboard/profile')

    const nav = sidebar()
    expect(within(nav).getByRole('link', { name: /^dashboard$/i })).toHaveAttribute('href', '/dashboard')
    expect(within(nav).getByRole('link', { name: /my courses/i })).toHaveAttribute('href', '/dashboard/courses')
    expect(within(nav).getByRole('link', { name: /assignments/i })).toHaveAttribute('href', '/dashboard/assignments')
    expect(within(nav).getByRole('link', { name: /quizzes/i })).toHaveAttribute('href', '/dashboard/quizzes')
    expect(within(nav).getByRole('link', { name: /payments/i })).toHaveAttribute('href', '/dashboard/payments')
    expect(within(nav).getByRole('link', { name: /profile/i })).toHaveAttribute('aria-current', 'page')
    expect(within(nav).getByRole('link', { name: /^dashboard$/i })).not.toHaveAttribute('aria-current')
  })

  it('shows pages that do not exist yet as coming soon, not as links', () => {
    openAt('/dashboard')

    const nav = sidebar()
    for (const label of ['Settings']) {
      expect(within(nav).queryByRole('link', { name: new RegExp(label, 'i') })).not.toBeInTheDocument()
      expect(within(nav).getByTitle(`${label} is coming soon`)).toHaveAttribute('aria-disabled', 'true')
    }
  })

  it('shows how many courses the student is enrolled in', async () => {
    openAt('/dashboard')

    const myCourses = within(sidebar()).getByRole('link', { name: /my courses/i })
    expect(await within(myCourses).findByText('3')).toBeInTheDocument()
    expect(get).toHaveBeenCalledWith('/api/student/courses')
  })

  it('shows the student’s name and email in the top bar, with an account menu', () => {
    openAt('/dashboard')

    const account = screen.getByRole('button', { name: /account menu/i })
    expect(account).toHaveTextContent('Ama Owusu')
    expect(account).toHaveTextContent('ama@example.com')

    fireEvent.click(account)
    const menu = screen.getByRole('menu', { name: /account/i })
    expect(within(menu).getByRole('menuitem', { name: /profile/i })).toHaveAttribute('href', '/dashboard/profile')
    expect(within(menu).getByRole('menuitem', { name: /certificates/i })).toHaveAttribute('href', '/dashboard/certificates')
  })

  it('keeps search and messages disabled until they exist', () => {
    openAt('/dashboard')

    expect(screen.getByRole('searchbox', { name: /search lessons/i })).toBeDisabled()
    expect(screen.getByRole('button', { name: /messages \(coming soon\)/i })).toBeDisabled()
  })

  it('signs the student out from the sidebar', async () => {
    const signOut = vi.fn().mockResolvedValue(undefined)
    useAuthStore.setState({ signOut })
    openAt('/dashboard')

    fireEvent.click(within(sidebar()).getByRole('button', { name: /log out/i }))

    expect(await screen.findByText('Login page')).toBeInTheDocument()
    expect(signOut).toHaveBeenCalled()
  })
})
