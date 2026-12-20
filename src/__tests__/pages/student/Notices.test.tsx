import { act, fireEvent, render, screen, within } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import apiClient from '@/services/apiClient'
import { useAuthStore } from '@/store/authStore'
import { useNoticeStore } from '@/store/noticeStore'
import { useRestrictionStore } from '@/store/restrictionStore'
import type { StudentNotice } from '@/services/studentNotices'
import type { User } from '@/types'
import { DashboardLayout } from '@/components/layouts/DashboardLayout'
import { Notices } from '@/pages/student/Notices'

// Notices on the student's account (#62): the banner across the portal, the Notices page and the
// sidebar count.

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn() } }))

const get = vi.mocked(apiClient.get)

const student = { id: '2', name: 'Ama Owusu', full_name: 'Ama Owusu', email: 'ama@example.com', role: 'student' } as User
const other = { ...student, id: '3', name: 'Kofi Adjei', full_name: 'Kofi Adjei', email: 'kofi@example.com' } as User

const notice = (id: string, title: string, overrides: Partial<StudentNotice> = {}): StudentNotice => ({
  id,
  title,
  body: 'Please visit the office.\nBring a valid ID.',
  category: 'account',
  published_at: '2026-12-06T09:00:00+00:00',
  expires_at: null,
  ...overrides,
})

let notices: StudentNotice[] = []
let resolvedNotices: unknown[] = []
let resolvedFailing = false
let restricted = false
let failing = false

const respond = () =>
  get.mockImplementation(async (url: string, config?: { params?: unknown }) => {
    const state = (config?.params as { state?: string } | undefined)?.state
    if (url === '/api/student/notices') {
      if (failing || (resolvedFailing && state === 'resolved')) throw new Error('offline')
      return { data: { data: state === 'resolved' ? resolvedNotices : notices } }
    }
    if (url === '/api/student/restrictions') {
      const restrictions = restricted
        ? [{ course_id: 'c1', course_title: 'Web Development', cause: 'admin_hold', overdue: false, admin_hold: true, can_pay_to_release: false, currency: 'GHS', total_price: 100, amount_paid: 100, balance_due: 0, payment_deadline: null, paused_since: null, days_overdue: 0 }]
        : []
      return { data: { data: { restricted, restrictions } } }
    }
    return { data: [] }
  })

const openAt = (path: string) =>
  render(
    <MemoryRouter initialEntries={[path]}>
      <Routes>
        <Route element={<DashboardLayout />}>
          <Route path="/dashboard" element={<p>Dashboard page</p>} />
          <Route path="/dashboard/notices" element={<Notices />} />
        </Route>
      </Routes>
    </MemoryRouter>
  )

const banner = () => screen.queryByRole('region', { name: 'Account notices' })
const sidebar = () => screen.getByRole('navigation', { name: /student navigation/i })
/** The student comes back to the window, which checks again. */
const comeBack = () => act(async () => void fireEvent.focus(window))

beforeEach(() => {
  get.mockReset()
  notices = []
  resolvedNotices = []
  resolvedFailing = false
  restricted = false
  failing = false
  respond()
  useNoticeStore.setState({ owner: null, status: 'idle', notices: [], error: null })
  useRestrictionStore.setState({ status: 'idle', restrictions: [], error: null })
  useAuthStore.getState().setUser(student)
})

afterEach(() => {
  useAuthStore.getState().setUser(null)
})

describe('Student notices', () => {
  it('announces a notice on every page, with a count in the menu', async () => {
    notices = [notice('n1', 'Bring your ID')]
    openAt('/dashboard')

    const strip = await screen.findByRole('region', { name: 'Account notices' })
    expect(strip).toHaveTextContent('You have a notice from SkillTech. Bring your ID')
    expect(within(strip).getByRole('link', { name: 'Read notice' })).toHaveAttribute('href', '/dashboard/notices')
    expect(within(sidebar()).getByRole('link', { name: /^Notices ?1$/ })).toHaveAttribute('href', '/dashboard/notices')
  })

  it('opens the full text from the banner', async () => {
    notices = [notice('n1', 'Bring your ID', { expires_at: '2027-01-15T09:00:00+00:00' }), notice('n2', 'Timetable change', { category: 'academic' })]
    openAt('/dashboard')

    expect(await screen.findByRole('region', { name: 'Account notices' })).toHaveTextContent('You have 2 notices from SkillTech. Latest: Bring your ID')
    fireEvent.click(screen.getByRole('link', { name: 'Read notices' }))

    const first = await screen.findByRole('article', { name: 'Bring your ID' })
    expect(first).toHaveTextContent('Your account')
    expect(first).toHaveTextContent('Please visit the office. Bring a valid ID.')
    expect(first).toHaveTextContent('Posted 6 Dec 2026')
    expect(first).toHaveTextContent('Applies until 15 Jan 2027')
    expect(screen.getByRole('article', { name: 'Timetable change' })).toHaveTextContent('Academic')
    // The page is the notices themselves, so the banner is not repeated above it.
    expect(banner()).not.toBeInTheDocument()
  })

  it('shows markup in a notice as text', async () => {
    notices = [notice('n1', 'Careful', { body: '<img src=x onerror="alert(1)"><b>bold</b>' })]
    openAt('/dashboard/notices')

    const article = await screen.findByRole('article', { name: 'Careful' })
    expect(article).toHaveTextContent('<img src=x onerror="alert(1)"><b>bold</b>')
    expect(article.querySelector('img, b')).toBeNull()
  })

  it('drops a notice that has been lifted, without signing out', async () => {
    notices = [notice('n1', 'Bring your ID')]
    openAt('/dashboard')
    await screen.findByRole('region', { name: 'Account notices' })

    notices = []
    await comeBack()

    expect(banner()).not.toBeInTheDocument()
    expect(within(sidebar()).getByRole('link', { name: /^Notices$/ })).toBeInTheDocument()
  })

  it('shows notices to a student whose course is paused', async () => {
    restricted = true
    notices = [notice('n1', 'Why your course is on hold')]
    openAt('/dashboard')

    expect(await screen.findByRole('region', { name: 'Account notices' })).toHaveTextContent('Why your course is on hold')
    expect(await screen.findByText(/Learning access to Web Development is paused/)).toBeInTheDocument()
    fireEvent.click(screen.getByRole('link', { name: 'Read notice' }))

    expect(await screen.findByRole('article', { name: 'Why your course is on hold' })).toBeInTheDocument()
  })

  it('says when there are none', async () => {
    openAt('/dashboard/notices')

    expect(await screen.findByText('You have no notices.')).toBeInTheDocument()
    expect(banner()).not.toBeInTheDocument()
  })

  it('reports a failed load instead of saying there are none, and can try again', async () => {
    failing = true
    openAt('/dashboard/notices')

    expect(await screen.findByRole('alert')).toHaveTextContent('We couldn’t load your notices.')
    expect(screen.queryByText('You have no notices.')).not.toBeInTheDocument()

    failing = false
    notices = [notice('n1', 'Bring your ID')]
    fireEvent.click(screen.getByRole('button', { name: 'Try again' }))

    expect(await screen.findByRole('article', { name: 'Bring your ID' })).toBeInTheDocument()
    expect(screen.queryByRole('alert')).not.toBeInTheDocument()
  })

  it('keeps the notices on screen when a later check fails', async () => {
    notices = [notice('n1', 'Bring your ID')]
    openAt('/dashboard/notices')
    await screen.findByRole('article', { name: 'Bring your ID' })

    failing = true
    await comeBack()

    expect(screen.getByRole('article', { name: 'Bring your ID' })).toBeInTheDocument()
  })

  it('never carries one account’s notices over to another', async () => {
    notices = [notice('n1', 'Private to Ama')]
    openAt('/dashboard')
    await screen.findByRole('region', { name: 'Account notices' })

    // A reply for the first account is still on its way when the second signs in.
    let late: (value: unknown) => void = () => {}
    get.mockImplementationOnce(() => new Promise((resolve) => (late = resolve)) as never)
    await comeBack()
    notices = [notice('n2', 'Private to Kofi')]
    await act(async () => useAuthStore.getState().setUser(other))
    await act(async () => late({ data: { data: [notice('n1', 'Private to Ama')] } }))

    // The second account is checked at once and sees only its own.
    expect(banner()).toHaveTextContent('Private to Kofi')
    expect(banner()).not.toHaveTextContent('Private to Ama')
    expect(useNoticeStore.getState().notices.map((item) => item.title)).toEqual(['Private to Kofi'])
  })

  it('forgets the notices when the student signs out', async () => {
    notices = [notice('n1', 'Private to Ama')]
    openAt('/dashboard')
    await screen.findByRole('region', { name: 'Account notices' })

    await act(async () => useAuthStore.getState().setUser(null))

    expect(useNoticeStore.getState().notices).toEqual([])
  })
  describe('resolved notices', () => {
    it('shows them as history on the Notices page, apart from the active ones', async () => {
      notices = [notice('n1', 'Still active')]
      resolvedNotices = [{ ...notice('n2', 'Balance cleared'), resolved_at: '2026-12-10T09:00:00+00:00' }]
      openAt('/dashboard/notices')

      const history = await screen.findByRole('region', { name: 'Resolved' })
      expect(within(history).getByText('Balance cleared')).toBeInTheDocument()
      expect(within(history).getByText(/Resolved 10 Dec 2026/)).toBeInTheDocument()
      expect(screen.getByText('Still active')).toBeInTheDocument()
      expect(within(history).queryByText('Still active')).not.toBeInTheDocument()
    })

    it('keeps them out of the banner and the active list', async () => {
      resolvedNotices = [{ ...notice('n2', 'Balance cleared'), resolved_at: '2026-12-10T09:00:00+00:00' }]
      openAt('/dashboard')

      await screen.findByText('Dashboard page')
      expect(screen.queryByRole('region', { name: 'Account notices' })).not.toBeInTheDocument()
      expect(useNoticeStore.getState().notices).toEqual([])
    })

    it('still shows the active notices when the history cannot be loaded', async () => {
      notices = [notice('n1', 'Still active')]
      resolvedFailing = true
      openAt('/dashboard/notices')

      expect(await screen.findByText('Still active')).toBeInTheDocument()
      expect(screen.queryByRole('region', { name: 'Resolved' })).not.toBeInTheDocument()
    })
  })
})
