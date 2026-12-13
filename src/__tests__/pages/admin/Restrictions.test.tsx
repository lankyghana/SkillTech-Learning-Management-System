import { beforeEach, describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { Restrictions } from '@/pages/admin/Restrictions'
import * as api from '@/services/adminApi'
import type { AdminRestriction } from '@/types/adminApi'
import { page } from '../../helpers/adminFixtures'

// Issue #33: administrators restrict a student's learning access, see every restriction, and lift
// one with a reason. The record stays as history.

vi.mock('@/services/adminApi', () => ({
  listRestrictions: vi.fn(),
  applyRestriction: vi.fn(),
  releaseRestriction: vi.fn(),
  listUsers: vi.fn(),
}))

const list = vi.mocked(api.listRestrictions)

const restriction = (overrides: Partial<AdminRestriction> = {}): AdminRestriction => ({
  id: 'r1',
  status: 'active',
  scope: 'enrollment',
  category: 'manual',
  note: 'Fees unresolved after two reminders',
  release_condition: 'admin_only',
  student: { id: 7, name: 'Ama Owusu', email: 'ama@example.com' },
  enrollment_id: 'e1',
  course: { id: 'c1', title: 'Web Development' },
  restricted_at: '2026-12-10T09:00:00Z',
  restricted_by: { id: 1, name: 'Kojo Admin' },
  released_at: null,
  release_type: null,
  release_note: null,
  released_by: null,
  can_release: true,
  ...overrides,
})

const lifted = (overrides: Partial<AdminRestriction> = {}) =>
  restriction({ id: 'r2', status: 'released', released_at: '2026-12-11T09:00:00Z', release_type: 'admin_override', release_note: 'Payment plan agreed', released_by: { id: 1, name: 'Kojo Admin' }, can_release: false, ...overrides })

const renderPage = (path = '/admin/restrictions') =>
  render(
    <MemoryRouter initialEntries={[path]} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Restrictions />
    </MemoryRouter>
  )

describe('Restrictions page', () => {
  beforeEach(() => {
    list.mockReset().mockResolvedValue(page([restriction()]))
    vi.mocked(api.applyRestriction).mockReset().mockResolvedValue([restriction()])
    vi.mocked(api.releaseRestriction).mockReset().mockResolvedValue(lifted())
    vi.mocked(api.listUsers)
      .mockReset()
      .mockResolvedValue({ ...page([{ id: 7, name: 'Ama Owusu', full_name: 'Ama Owusu', email: 'ama@example.com', role: 'student', created_at: '' }]), counts: { all: 1, student: 1, instructor: 0, admin: 0 } } as never)
  })

  it('shows what is in force by default, with who placed it and why', async () => {
    renderPage()

    const row = (await screen.findByText('Ama Owusu')).closest('tr') as HTMLElement
    expect(within(row).getByText('Web Development')).toBeInTheDocument()
    expect(within(row).getByText('Fees unresolved after two reminders')).toBeInTheDocument()
    expect(within(row).getByText(/Kojo Admin/)).toBeInTheDocument()
    expect(within(row).getByText('In force')).toBeInTheDocument()
    expect(list).toHaveBeenCalledWith(expect.objectContaining({ status: 'active' }), expect.anything())
  })

  it('shows a lifted restriction as history, with who lifted it and why', async () => {
    list.mockResolvedValue(page([lifted()]))
    renderPage('/admin/restrictions?status=released')

    const row = (await screen.findByText('Ama Owusu')).closest('tr') as HTMLElement
    expect(within(row).getByText('Lifted')).toBeInTheDocument()
    expect(within(row).getByText('Payment plan agreed')).toBeInTheDocument()
    // Who placed it, and who lifted it.
    expect(within(row).getAllByText(/Kojo Admin/)).toHaveLength(2)
    expect(within(row).queryByRole('button', { name: /Lift/ })).not.toBeInTheDocument()
  })

  it('asks for every restriction when "All" is chosen', async () => {
    renderPage()
    await screen.findByText('Ama Owusu')
    await userEvent.click(screen.getByRole('button', { name: 'All' }))

    await waitFor(() => expect(list).toHaveBeenLastCalledWith(expect.objectContaining({ status: '' }), expect.anything()))
  })

  it('will not lift one without a reason, then lifts it and says so', async () => {
    renderPage()
    await userEvent.click(await screen.findByRole('button', { name: 'Lift restriction for Ama Owusu' }))
    const dialog = screen.getByRole('dialog')
    const confirm = within(dialog).getByRole('button', { name: 'Lift restriction' })

    expect(confirm).toBeDisabled()
    await userEvent.type(within(dialog).getByLabelText(/Reason/), 'ab')
    expect(confirm).toBeDisabled()
    await userEvent.type(within(dialog).getByLabelText(/Reason/), 'c plan agreed')
    await userEvent.click(confirm)

    await waitFor(() => expect(api.releaseRestriction).toHaveBeenCalledWith('r1', 'abc plan agreed'))
    expect(await screen.findByRole('status')).toHaveTextContent('Restriction lifted')
    expect(list.mock.calls.length).toBeGreaterThan(1)
  })

  it('keeps the dialog open and shows the server’s message when lifting fails', async () => {
    vi.mocked(api.releaseRestriction).mockRejectedValue({ isAxiosError: true, response: { status: 409, data: { message: 'That restriction has already been lifted.' } } })
    renderPage()
    await userEvent.click(await screen.findByRole('button', { name: 'Lift restriction for Ama Owusu' }))
    const dialog = screen.getByRole('dialog')
    await userEvent.type(within(dialog).getByLabelText(/Reason/), 'Payment plan agreed')
    await userEvent.click(within(dialog).getByRole('button', { name: 'Lift restriction' }))

    expect(await within(dialog).findByRole('alert')).toHaveTextContent('already been lifted')
  })

  it('has no Lift button on an account-wide restriction and says how to end it', async () => {
    list.mockResolvedValue(page([restriction({ scope: 'account', course: null, enrollment_id: null, can_release: false })]))
    renderPage()

    expect(await screen.findByText('Whole account')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Lift restriction/ })).not.toBeInTheDocument()
    expect(screen.getByText(/Reactivate the account/)).toBeInTheDocument()
  })

  it('restricts a student found by search, only with a reason', async () => {
    renderPage()
    await userEvent.click(await screen.findByRole('button', { name: 'Restrict access' }))
    const dialog = screen.getByRole('dialog')

    expect(within(dialog).getByText(/can still sign in, see their payments, read notices and pay/)).toBeInTheDocument()
    await userEvent.type(within(dialog).getByLabelText('Find a student'), 'Ama')
    await userEvent.click(await within(dialog).findByRole('button', { name: /Ama Owusu/ }))
    const confirm = within(dialog).getByRole('button', { name: 'Restrict access' })

    expect(confirm).toBeDisabled()
    await userEvent.type(within(dialog).getByLabelText(/Reason/), 'Account under review')
    await userEvent.click(confirm)

    await waitFor(() => expect(api.applyRestriction).toHaveBeenCalledWith({ student_id: 7, reason: 'Account under review', category: 'manual' }))
    expect(await screen.findByRole('status')).toHaveTextContent('Access restricted on 1 enrolment.')
  })

  it('opens aimed at one enrolment when reached from a student’s page', async () => {
    renderPage('/admin/restrictions?enrollment_id=e9&course_title=Data%20Basics&new=1')
    const dialog = await screen.findByRole('dialog')

    expect(within(dialog).getByText('Data Basics')).toBeInTheDocument()
    await userEvent.type(within(dialog).getByLabelText(/Reason/), 'Policy breach')
    await userEvent.selectOptions(within(dialog).getByLabelText('Kind'), 'policy')
    await userEvent.click(within(dialog).getByRole('button', { name: 'Restrict access' }))

    await waitFor(() => expect(api.applyRestriction).toHaveBeenCalledWith({ enrollment_id: 'e9', reason: 'Policy breach', category: 'policy' }))
  })

  it('shows the server’s refusal when applying fails', async () => {
    vi.mocked(api.applyRestriction).mockRejectedValue({ isAxiosError: true, response: { status: 409, data: { message: 'That enrolment is already restricted.' } } })
    renderPage('/admin/restrictions?enrollment_id=e9&course_title=Data%20Basics&new=1')
    const dialog = await screen.findByRole('dialog')
    await userEvent.type(within(dialog).getByLabelText(/Reason/), 'Policy breach')
    await userEvent.click(within(dialog).getByRole('button', { name: 'Restrict access' }))

    expect(await within(dialog).findByRole('alert')).toHaveTextContent('already restricted')
  })

  it('says so when nothing is in force, and offers a retry when the list will not load', async () => {
    list.mockResolvedValue(page([]))
    renderPage()
    expect(await screen.findByText('No restriction is in force.')).toBeInTheDocument()
  })

  it('shows an error with a retry when the list cannot be loaded', async () => {
    list.mockRejectedValueOnce(new Error('network'))
    renderPage()

    expect(await screen.findByText(/couldn't load the restrictions/)).toBeInTheDocument()
    list.mockResolvedValue(page([restriction()]))
    await userEvent.click(screen.getByRole('button', { name: /try again|retry/i }))
    expect(await screen.findByText('Ama Owusu')).toBeInTheDocument()
  })
})
