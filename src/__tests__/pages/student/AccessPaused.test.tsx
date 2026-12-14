import { act, fireEvent, render, screen, within } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { AxiosError, type AxiosResponse } from 'axios'
import apiClient from '@/services/apiClient'
import { useAuthStore } from '@/store/authStore'
import { useRestrictionStore } from '@/store/restrictionStore'
import type { StudentRestriction } from '@/services/studentRestrictions'
import type { User } from '@/types'
import { DashboardLayout } from '@/components/layouts/DashboardLayout'
import { AccessPaused } from '@/pages/student/AccessPaused'

// The restricted-account interface (#63): the banner across the student portal, the
// "Access paused" page, and release without signing out.

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn() } }))

const get = vi.mocked(apiClient.get)

const student = { id: '2', name: 'Ama Owusu', full_name: 'Ama Owusu', email: 'ama@example.com', role: 'student' } as User

const overdue: StudentRestriction = {
  course_id: 'c1',
  course_title: 'Web Development',
  cause: 'overdue_balance',
  overdue: true,
  admin_hold: false,
  can_pay_to_release: true,
  currency: 'GHS',
  total_price: 1200,
  amount_paid: 350,
  balance_due: 850,
  payment_deadline: '2026-12-05T00:00:00+00:00',
  paused_since: '2026-12-05T00:00:00+00:00',
  days_overdue: 10,
}

const hold: StudentRestriction = {
  ...overdue,
  course_id: 'c2',
  course_title: 'Data Analysis',
  cause: 'admin_hold',
  overdue: false,
  admin_hold: true,
  can_pay_to_release: false,
  balance_due: 0,
  payment_deadline: null,
  paused_since: null,
  days_overdue: 0,
}

let restrictions: StudentRestriction[] = []

const respond = () =>
  get.mockImplementation(async (url: string) => {
    if (url === '/api/student/restrictions') {
      return { data: { data: { restricted: restrictions.length > 0, restrictions } } }
    }
    return { data: [] }
  })

const openAt = (path: string) =>
  render(
    <MemoryRouter initialEntries={[path]}>
      <Routes>
        <Route element={<DashboardLayout />}>
          <Route path="/dashboard" element={<p>Dashboard page</p>} />
          <Route path="/dashboard/access" element={<AccessPaused />} />
        </Route>
        <Route path="/pay-balance/:courseId" element={<p>Pay balance page</p>} />
        <Route path="/help-center" element={<p>Help page</p>} />
      </Routes>
    </MemoryRouter>
  )

beforeEach(() => {
  get.mockReset()
  restrictions = []
  respond()
  useRestrictionStore.setState({ status: 'idle', restrictions: [], error: null })
  useAuthStore.getState().setUser(student)
  sessionStorage.clear()
})

afterEach(() => {
  useAuthStore.getState().setUser(null)
})

describe('Access paused banner', () => {
  it('names the paused course and says the rest still works', async () => {
    restrictions = [overdue]
    openAt('/dashboard')

    const banner = await screen.findByRole('status')
    expect(banner).toHaveTextContent('Learning access to Web Development is paused since 5 Dec.')
    expect(banner).toHaveTextContent(/payments and profile still work/i)
    expect(within(banner).getByRole('link', { name: /see why/i })).toHaveAttribute('href', '/dashboard/access')
    // The page itself is not locked.
    expect(screen.getByText('Dashboard page')).toBeInTheDocument()
  })

  it('shows nothing when no course is paused', async () => {
    openAt('/dashboard')

    await act(async () => {})
    expect(get).toHaveBeenCalledWith('/api/student/restrictions', expect.anything())
    expect(screen.queryByRole('status')).not.toBeInTheDocument()
  })

  it('disappears once the balance is paid, without signing out', async () => {
    restrictions = [overdue]
    openAt('/dashboard')
    expect(await screen.findByRole('status')).toBeInTheDocument()

    restrictions = []
    await act(async () => {
      fireEvent.focus(window)
    })

    expect(screen.queryByRole('status')).not.toBeInTheDocument()
  })

  it('offers the payment in the sidebar while it would release access', async () => {
    restrictions = [overdue]
    openAt('/dashboard')

    const nav = await screen.findByText(/to restore access/i)
    expect(nav).toHaveTextContent(/pay GHS\s*850 to restore access/i)
    expect(screen.getByRole('link', { name: /pay now/i })).toHaveAttribute('href', '/pay-balance/c1')
  })
})

describe('Access paused page', () => {
  it('explains an overdue balance and links straight to paying it', async () => {
    restrictions = [overdue]
    openAt('/dashboard/access')

    expect(screen.getByRole('heading', { level: 1, name: /your course access is paused, not gone/i })).toBeInTheDocument()
    const card = await screen.findByRole('article', { name: 'Web Development' })
    expect(card).toHaveTextContent('Overdue balance')
    expect(card).toHaveTextContent('10 days late')
    expect(card).toHaveTextContent(/due on 5 Dec 2026/i)
    expect(card).toHaveTextContent(/GHS\s*850/)

    // The banner is not repeated on the page that explains it.
    expect(screen.queryByRole('status')).not.toBeInTheDocument()
    expect(screen.getByRole('heading', { name: /paused until payment is confirmed/i })).toBeInTheDocument()
    expect(screen.getByRole('heading', { name: /what stays safe/i })).toBeInTheDocument()

    // Payment history and the instalment schedule stay reachable from here.
    expect(within(card).getByRole('link', { name: /see my payments and schedule/i })).toHaveAttribute('href', '/dashboard/payments')

    fireEvent.click(within(card).getByRole('link', { name: /pay GHS\s*850/i }))
    expect(await screen.findByText('Pay balance page')).toBeInTheDocument()
    expect(sessionStorage.getItem('balance_next')).toBe('/dashboard/courses/c1')
  })

  it('says an administrator’s hold is not lifted by paying', async () => {
    restrictions = [hold]
    openAt('/dashboard/access')

    const card = await screen.findByRole('article', { name: 'Data Analysis' })
    expect(card).toHaveTextContent('Held by an administrator')
    expect(card).toHaveTextContent(/paying does not lift a hold/i)
    expect(within(card).queryByRole('link', { name: /^pay/i })).not.toBeInTheDocument()
    expect(within(card).getByRole('link', { name: /contact the team/i })).toHaveAttribute('href', '/help-center')
    expect(screen.queryByRole('link', { name: /pay now/i })).not.toBeInTheDocument()
  })

  it('says access is open when nothing is paused', async () => {
    openAt('/dashboard/access')

    expect(await screen.findByRole('heading', { level: 1, name: /your course access is open/i })).toBeInTheDocument()
    expect(screen.getByRole('link', { name: /go to my courses/i })).toHaveAttribute('href', '/dashboard/courses')
  })

  it('shows an error with a retry when the check fails', async () => {
    get.mockImplementation(async (url: string) => {
      if (url === '/api/student/restrictions') {
        throw new AxiosError('Server error', 'ERR_BAD_RESPONSE', undefined, undefined, {
          status: 500,
          data: { message: 'The server is busy.' },
        } as AxiosResponse)
      }
      return { data: [] }
    })
    openAt('/dashboard/access')

    const alert = await screen.findByRole('alert')
    expect(alert).toHaveTextContent('The server is busy.')

    restrictions = [overdue]
    respond()
    fireEvent.click(within(alert).getByRole('button', { name: /try again/i }))
    expect(await screen.findByRole('article', { name: 'Web Development' })).toBeInTheDocument()
  })
})
