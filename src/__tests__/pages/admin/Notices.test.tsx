import { beforeEach, describe, expect, it, vi } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { Notices } from '@/pages/admin/Notices'
import * as api from '@/services/adminApi'
import type { AdminNotice } from '@/types/adminApi'
import { page } from '../../helpers/adminFixtures'

// Issue #32: administrators place notices on a student's account and see them through to
// resolution and archive.

vi.mock('@/services/adminApi', () => ({
  listNotices: vi.fn(),
  listUsers: vi.fn(),
  createNotice: vi.fn(),
  updateNotice: vi.fn(),
  changeNotice: vi.fn(),
  deleteNotice: vi.fn(),
}))

const list = vi.mocked(api.listNotices)

const notice = (overrides: Partial<AdminNotice> = {}): AdminNotice => ({
  id: 'n1',
  title: 'Balance due',
  body: 'Please pay the balance.',
  category: 'payment',
  audience: 'student',
  student: { id: 7, name: 'Ama Owusu', email: 'ama@example.com' },
  course: null,
  status: 'draft',
  phase: 'draft',
  publish_at: null,
  expires_at: null,
  published_at: null,
  unpublished_at: null,
  resolved_at: null,
  protected: true,
  created_at: '2026-12-01T09:00:00Z',
  ...overrides,
})

const live = (overrides: Partial<AdminNotice> = {}) => notice({ status: 'published', phase: 'live', published_at: '2026-12-01T09:00:00Z', publish_at: '2026-12-01T09:00:00Z', ...overrides })

const renderPage = (path = '/admin/notices') =>
  render(
    <MemoryRouter initialEntries={[path]} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Notices />
    </MemoryRouter>
  )

describe('Notices page', () => {
  beforeEach(() => {
    list.mockReset().mockResolvedValue(page([notice()]))
    vi.mocked(api.listUsers).mockReset().mockResolvedValue({ ...page([{ id: 7, name: 'Ama Owusu', full_name: 'Ama Owusu', email: 'ama@example.com', role: 'student', created_at: '' }]), counts: { all: 1, student: 1, instructor: 0, admin: 0 } } as never)
    vi.mocked(api.deleteNotice).mockReset().mockResolvedValue({ message: 'Notice deleted.' })
    for (const call of [api.createNotice, api.updateNotice, api.changeNotice]) {
      vi.mocked(call).mockReset().mockResolvedValue(notice())
    }
  })

  it('lists notices with their student, category and state', async () => {
    list.mockResolvedValue(page([live(), notice({ id: 'n2', title: 'Old matter', status: 'resolved', phase: 'resolved', resolved_at: '2026-12-05T09:00:00Z' })]))
    renderPage()

    const row = (await screen.findByText('Balance due')).closest('tr') as HTMLElement
    expect(within(row).getByRole('link', { name: 'Ama Owusu' })).toHaveAttribute('href', '/admin/users/7')
    expect(within(row).getByText('Payment')).toBeInTheDocument()
    expect(within(row).getByText('Active')).toBeInTheDocument()
    expect(within(screen.getByText('Old matter').closest('tr') as HTMLElement).getByText('Resolved')).toBeInTheDocument()
  })

  it('places a notice on a student found by search, as a draft', async () => {
    renderPage()
    await userEvent.click(await screen.findByRole('button', { name: 'Place a notice' }))
    const dialog = screen.getByRole('dialog')

    expect(within(dialog).getByRole('button', { name: 'Save draft' })).toBeDisabled()
    await userEvent.type(within(dialog).getByLabelText('Find a student'), 'ama')
    await userEvent.click(await within(dialog).findByRole('button', { name: /Ama Owusu/ }))
    await userEvent.type(within(dialog).getByLabelText('Subject'), 'Bring your ID')
    await userEvent.type(within(dialog).getByLabelText('Message'), 'Visit the office.')
    await userEvent.selectOptions(within(dialog).getByLabelText('Category'), 'account')
    await userEvent.click(within(dialog).getByRole('button', { name: 'Save draft' }))

    expect(api.createNotice).toHaveBeenCalledWith({ title: 'Bring your ID', body: 'Visit the office.', category: 'account', audience: 'student', user_id: 7 })
  })

  it('opens with the student already chosen when reached from their account page', async () => {
    renderPage('/admin/notices?student_id=7&student_name=Ama%20Owusu&new=1')

    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByText('Ama Owusu')).toBeInTheDocument()
    expect(list).toHaveBeenCalledWith(expect.objectContaining({ student_id: '7' }), expect.anything())
  })

  it('offers the right moves for each state', async () => {
    list.mockResolvedValue(page([
      notice({ id: 'd', title: 'A draft' }),
      live({ id: 'p', title: 'A live one' }),
      notice({ id: 'r', title: 'A resolved one', status: 'resolved', phase: 'resolved', published_at: '2026-12-01T09:00:00Z' }),
      notice({ id: 'a', title: 'An archived one', status: 'archived', phase: 'archived' }),
    ]))
    renderPage()

    const buttons = async (title: string) => within((await screen.findByText(title)).closest('tr') as HTMLElement).queryAllByRole('button').map((button) => button.textContent)

    expect(await buttons('A draft')).toEqual(['Edit', 'Publish', 'Archive'])
    expect(await buttons('A live one')).toEqual(['Edit', 'Resolve', 'Withdraw', 'Archive'])
    expect(await buttons('A resolved one')).toEqual(['Reopen', 'Archive'])
    expect(await buttons('An archived one')).toEqual([])
  })

  it('resolves a notice after asking, sending the reason', async () => {
    list.mockResolvedValue(page([live()]))
    renderPage()

    await userEvent.click(await screen.findByRole('button', { name: 'Resolve Balance due' }))
    expect(api.changeNotice).not.toHaveBeenCalled()
    const dialog = screen.getByRole('dialog')
    await userEvent.type(within(dialog).getByLabelText(/Reason/), 'Paid in full')
    await userEvent.click(within(dialog).getByRole('button', { name: 'Resolve' }))

    expect(api.changeNotice).toHaveBeenCalledWith('n1', 'resolve', 'Paid in full')
  })

  it('archives, and reopens a resolved one by publishing it again', async () => {
    list.mockResolvedValue(page([live(), notice({ id: 'r', title: 'Done', status: 'resolved', phase: 'resolved', published_at: '2026-12-01T09:00:00Z' })]))
    renderPage()

    await userEvent.click(await screen.findByRole('button', { name: 'Archive Balance due' }))
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Archive' }))
    expect(api.changeNotice).toHaveBeenCalledWith('n1', 'archive', undefined)

    await userEvent.click(await screen.findByRole('button', { name: 'Reopen Done' }))
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Reopen' }))
    expect(api.changeNotice).toHaveBeenCalledWith('r', 'publish', undefined)
  })

  it('lets only the expiry change once the student has seen it', async () => {
    list.mockResolvedValue(page([live()]))
    renderPage()

    await userEvent.click(await screen.findByRole('button', { name: 'Edit Balance due' }))
    const dialog = screen.getByRole('dialog')
    expect(within(dialog).getByLabelText('Subject')).toBeDisabled()
    expect(within(dialog).getByLabelText('Message')).toBeDisabled()
    expect(within(dialog).queryByLabelText(/Show from/)).not.toBeInTheDocument()
    await userEvent.type(within(dialog).getByLabelText(/Hide after/), '2027-01-15T10:00')
    await userEvent.click(within(dialog).getByRole('button', { name: 'Save changes' }))

    expect(api.updateNotice).toHaveBeenCalledTimes(1)
    const [id, body] = vi.mocked(api.updateNotice).mock.calls[0]
    expect(id).toBe('n1')
    expect(Object.keys(body)).toEqual(['expires_at'])
  })

  it('offers Delete only for a notice the server would let go, after asking', async () => {
    list.mockResolvedValue(page([
      notice({ id: 'free', title: 'Never shown', protected: false }),
      notice({ id: 'kept', title: 'Was shown', protected: true }),
    ]))
    renderPage()

    expect(await screen.findByRole('button', { name: 'Delete Never shown' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Delete Was shown' })).not.toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: 'Delete Never shown' }))
    expect(api.deleteNotice).not.toHaveBeenCalled()
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Delete' }))

    expect(api.deleteNotice).toHaveBeenCalledWith('free')
    expect(list).toHaveBeenCalledTimes(2)
  })

  it('shows why the server would not delete a notice', async () => {
    vi.mocked(api.deleteNotice).mockRejectedValue({ isAxiosError: true, response: { status: 409, data: { message: 'This notice was published or concerns payment or the account, so it is kept. Archive it instead.' } } })
    list.mockResolvedValue(page([notice({ protected: false })]))
    renderPage()

    await userEvent.click(await screen.findByRole('button', { name: 'Delete Balance due' }))
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Delete' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('so it is kept. Archive it instead.')
  })

  it('shows what the server refused', async () => {
    vi.mocked(api.changeNotice).mockRejectedValue({ isAxiosError: true, response: { status: 409, data: { message: 'A scheduled notice has nothing to resolve.' } } })
    list.mockResolvedValue(page([live()]))
    renderPage()

    await userEvent.click(await screen.findByRole('button', { name: 'Resolve Balance due' }))
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Resolve' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('A scheduled notice has nothing to resolve.')
  })

  it('filters by state, and says so when nothing matches', async () => {
    renderPage()
    await screen.findByText('Balance due')

    list.mockResolvedValue(page([]))
    await userEvent.click(screen.getByRole('button', { name: 'Resolved' }))

    expect(await screen.findByText('No notice matches these filters.')).toBeInTheDocument()
    expect(list).toHaveBeenLastCalledWith(expect.objectContaining({ phase: 'resolved' }), expect.anything())
  })
})
