import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { AdminDashboard } from '@/pages/admin/Dashboard'
import apiClient from '@/services/apiClient'
import { useAuthStore } from '@/store/authStore'

vi.mock('@/lib/api', () => ({ api: { get: vi.fn(), post: vi.fn() } }))
vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn() } }))

const get = vi.mocked(apiClient.get)

const respond = (metrics: Record<string, unknown>) => get.mockResolvedValue({ data: { metrics } } as never)

const renderDashboard = () =>
  render(
    <MemoryRouter future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <AdminDashboard />
    </MemoryRouter>
  )

const card = (name: string) => screen.getByRole('article', { name })

describe('AdminDashboard', () => {
  beforeEach(() => {
    get.mockReset()
    const admin = { id: 1, role: 'admin', name: 'Efua', full_name: 'Efua Test Admin', email: 'efua@example.com' }
    useAuthStore.setState({ user: admin as never, appUser: admin as never, loading: false, initialized: true })
  })

  it('shows a loading state, not zeros, until the figures arrive', () => {
    get.mockReturnValue(new Promise(() => {}) as never)
    renderDashboard()

    expect(card('Students')).toHaveAttribute('aria-busy', 'true')
    expect(within(card('Students')).getByText('Loading')).toBeInTheDocument()
    expect(card('Students')).not.toHaveTextContent('0')
    expect(screen.queryByText(/Current totals as of/)).not.toBeInTheDocument()
  })

  it('shows the totals from the metrics endpoint', async () => {
    respond({ total_students: 7, total_enrollments: 1036, total_revenue: 98765 })
    renderDashboard()

    expect(await within(card('Students')).findByText('7')).toBeInTheDocument()
    expect(within(card('Enrolments')).getByText('1,036')).toBeInTheDocument()
    expect(card('Enrolments')).toHaveTextContent('All except failed, including part-paid')
    expect(card('Enrolments')).not.toHaveTextContent(/active/i)
    expect(screen.getByText(/Current totals as of/)).toBeInTheDocument()
    expect(get).toHaveBeenCalledWith('/api/admin/metrics')
  })

  it('greets the signed-in administrator by their own name', () => {
    get.mockReturnValue(new Promise(() => {}) as never)
    renderDashboard()

    expect(screen.getByText(/Welcome back, Efua/)).toBeInTheDocument()
  })

  it('never shows the mixed-currency revenue, and marks money figures unavailable', async () => {
    respond({ total_students: 7, total_enrollments: 3, total_revenue: 98765 })
    renderDashboard()
    await within(card('Students')).findByText('7')

    expect(document.body).not.toHaveTextContent(/98,?765/)
    expect(card('Confirmed')).toHaveTextContent('Not available yet')
    expect(card('Overdue')).toHaveTextContent('Not available yet')
    expect(card('Overdue')).not.toHaveTextContent(/\d/)
  })

  it('shows a genuine zero as zero', async () => {
    respond({ total_students: 0, total_enrollments: 0 })
    renderDashboard()

    expect(await within(card('Students')).findByText('0')).toBeInTheDocument()
    expect(card('Students')).toHaveTextContent('No student accounts yet')
    expect(card('Enrolments')).toHaveTextContent('No enrolments yet')
  })

  it('marks a missing figure unavailable instead of showing zero', async () => {
    respond({ total_enrollments: 3 })
    renderDashboard()

    expect(await within(card('Enrolments')).findByText('3')).toBeInTheDocument()
    expect(card('Students')).toHaveTextContent('Not available yet')
    expect(card('Students')).not.toHaveTextContent('0')
  })

  it('reports a failed request without zeros, and can try again', async () => {
    get.mockRejectedValueOnce(new Error('offline'))
    renderDashboard()

    expect(await screen.findByRole('alert')).toHaveTextContent("couldn't load the dashboard figures")
    expect(card('Students')).toHaveTextContent('Couldn')
    expect(card('Students')).not.toHaveTextContent('0')
    expect(screen.queryByText(/Current totals as of/)).not.toBeInTheDocument()

    respond({ total_students: 7, total_enrollments: 3 })
    await userEvent.click(screen.getByRole('button', { name: 'Try again' }))

    expect(await within(card('Students')).findByText('7')).toBeInTheDocument()
    expect(screen.queryByRole('alert')).not.toBeInTheDocument()
  })

  it('treats an unexpected response as an error', async () => {
    get.mockResolvedValue({ data: '<!doctype html>' } as never)
    renderDashboard()

    expect(await screen.findByRole('alert')).toHaveTextContent('unexpected response')
  })

  it('links only to pages that exist', () => {
    get.mockReturnValue(new Promise(() => {}) as never)
    renderDashboard()

    expect(screen.getByRole('link', { name: 'Add user' })).toHaveAttribute('href', '/admin/users?add=user')
    expect(screen.getByRole('link', { name: 'View payments' })).toHaveAttribute('href', '/admin/payments')
    expect(screen.getByRole('link', { name: 'View students' })).toHaveAttribute('href', '/admin/students')
    expect(within(card('Enrolments')).queryByRole('link')).not.toBeInTheDocument()
    expect(within(card('Overdue')).queryByRole('link')).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /export/i })).not.toBeInTheDocument()
  })
})
