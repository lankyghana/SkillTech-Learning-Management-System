import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes, useParams } from 'react-router-dom'
import { StudentManagement } from '@/pages/admin/StudentManagement'
import apiClient from '@/services/apiClient'

// #30: account actions live on the user page, so Students links there instead of repeating them.

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn() } }))

const get = vi.mocked(apiClient.get)

const students = [
  { id: '7', full_name: 'Kofi Adjei', email: 'kofi@example.com', role: 'student', created_at: '2026-03-04T10:00:00Z' },
  { id: '9', full_name: 'Esi Boateng', email: 'esi@example.com', role: 'student', created_at: '2026-03-05T10:00:00Z' },
]

const UserPage = () => <p>account page for {useParams().id}</p>

const renderPage = () =>
  render(
    <MemoryRouter initialEntries={['/admin/students']} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Routes>
        <Route path="/admin/students" element={<StudentManagement />} />
        <Route path="/admin/users/:id" element={<UserPage />} />
      </Routes>
    </MemoryRouter>
  )

describe('Students page', () => {
  beforeEach(() => {
    get.mockReset().mockResolvedValue({ data: students } as never)
  })

  it("links each student to that student's own account page", async () => {
    renderPage()

    const links = await screen.findAllByRole('link', { name: 'Manage account' })
    expect(links.map((link) => link.getAttribute('href'))).toEqual(['/admin/users/7', '/admin/users/9'])

    await userEvent.click(links[1])
    expect(await screen.findByText('account page for 9')).toBeInTheDocument()
  })

  it('offers no deactivation of its own', async () => {
    renderPage()
    await screen.findAllByRole('link', { name: 'Manage account' })

    expect(screen.queryByRole('button', { name: /deactivate|reactivate/i })).not.toBeInTheDocument()
  })
})
