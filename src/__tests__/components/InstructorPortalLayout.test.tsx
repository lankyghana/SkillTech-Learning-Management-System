import { fireEvent, render, screen, within } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import apiClient from '@/services/apiClient'
import { useAuthStore } from '@/store/authStore'
import type { User } from '@/types'
import { InstructorLayout } from '@/components/layouts/InstructorLayout'

// Instructor portal frame (Figma "Instructor / Dashboard"): sidebar, top bar and page panel.

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn() } }))

const get = vi.mocked(apiClient.get)

const instructor = {
  id: '7',
  name: 'Kwabena Asare',
  full_name: 'Kwabena Asare',
  email: 'k.asare@example.com',
  avatar_url: null,
  role: 'instructor',
  created_at: '2026-09-12T10:00:00Z',
  updated_at: '2026-09-12T10:00:00Z',
} as User

const openAt = (path: string) =>
  render(
    <MemoryRouter initialEntries={[path]} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Routes>
        <Route element={<InstructorLayout />}>
          <Route path="/instructor" element={<p>Dashboard page</p>} />
          <Route path="/instructor/courses" element={<p>Courses page</p>} />
        </Route>
        <Route path="/login" element={<p>Login page</p>} />
      </Routes>
    </MemoryRouter>
  )

const sidebar = () => screen.getByRole('navigation', { name: 'Instructor navigation' })

beforeEach(() => {
  get.mockReset().mockResolvedValue({ data: { data: [{ id: 'c1' }, { id: 'c2' }, { id: 'c3' }] } })
  useAuthStore.getState().setUser(instructor)
})

afterEach(() => {
  useAuthStore.getState().setUser(null)
})

describe('Instructor portal frame', () => {
  it('renders the page inside the frame, with the instructor in the top bar', () => {
    openAt('/instructor')

    expect(screen.getByRole('main')).toHaveTextContent('Dashboard page')
    expect(screen.getByRole('button', { name: 'Account menu' })).toHaveTextContent('Kwabena Asare')
  })

  it('links the items that have pages, marks the current one and shows the rest as coming soon', async () => {
    openAt('/instructor/courses')

    const nav = sidebar()
    expect(within(nav).getByRole('link', { name: 'Dashboard' })).toHaveAttribute('href', '/instructor')
    expect(within(nav).getByRole('link', { name: /My courses/ })).toHaveAttribute('aria-current', 'page')
    expect(within(nav).getByRole('link', { name: 'Assignments' })).toHaveAttribute('href', '/instructor/assignments')
    expect(within(nav).getByRole('link', { name: 'Quizzes' })).toHaveAttribute('href', '/instructor/quizzes')
    expect(within(nav).getByRole('link', { name: 'Roster' })).toHaveAttribute('href', '/instructor/roster')
    expect(within(nav).getByRole('link', { name: 'Announcements' })).toHaveAttribute('href', '/instructor/announcements')
    expect(within(nav).getByRole('link', { name: 'Profile' })).toHaveAttribute('href', '/instructor/profile')
    for (const label of ['Schedule', 'Settings']) {
      expect(within(nav).getByTitle(`${label} is coming soon`)).toHaveAttribute('aria-disabled', 'true')
    }
  })

  it('counts the courses taught now from the instructor courses endpoint', async () => {
    openAt('/instructor')

    expect(await within(sidebar()).findByLabelText('3 courses')).toHaveTextContent('3')
    expect(get).toHaveBeenCalledWith('/api/instructor/courses', expect.anything())
  })

  it('logs out from the sidebar', async () => {
    const signOut = vi.fn().mockResolvedValue(undefined)
    useAuthStore.setState({ signOut })
    openAt('/instructor')

    fireEvent.click(within(sidebar()).getByRole('button', { name: 'Log out' }))

    expect(await screen.findByText('Login page')).toBeInTheDocument()
    expect(signOut).toHaveBeenCalled()
  })
})
