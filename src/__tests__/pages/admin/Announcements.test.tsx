import { beforeEach, describe, expect, it, vi } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { Announcements } from '@/pages/admin/Announcements'
import * as api from '@/services/adminApi'
import type { AdminAnnouncement } from '@/types/adminApi'
import { page } from '../../helpers/adminFixtures'

// Issue #40: administrators write, publish, edit and withdraw announcements.

vi.mock('@/services/adminApi', () => ({
  listAnnouncements: vi.fn(),
  listCohorts: vi.fn(),
  createAnnouncement: vi.fn(),
  updateAnnouncement: vi.fn(),
  changeAnnouncement: vi.fn(),
}))

const list = vi.mocked(api.listAnnouncements)

const announcement = (overrides: Partial<AdminAnnouncement> = {}): AdminAnnouncement => ({
  id: 'n1',
  title: 'Holiday',
  content: 'Closed on Friday.',
  audience: 'platform',
  course: null,
  cohort: null,
  status: 'draft',
  was_live: false,
  phase: 'draft',
  publish_at: null,
  expires_at: null,
  ...overrides,
})

const renderPage = () =>
  render(
    <MemoryRouter future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Announcements />
    </MemoryRouter>
  )

describe('Announcements page', () => {
  beforeEach(() => {
    list.mockReset().mockResolvedValue(page([announcement()]))
    vi.mocked(api.listCohorts)
      .mockReset()
      .mockResolvedValue(page([{ id: 'co1', code: 'JAN', name: 'January web' } as never]))
    for (const call of [api.createAnnouncement, api.updateAnnouncement, api.changeAnnouncement]) {
      vi.mocked(call).mockReset().mockResolvedValue(announcement())
    }
  })

  it('saves a draft for one cohort, and will not save until the cohort is chosen', async () => {
    renderPage()
    await userEvent.click(await screen.findByRole('button', { name: 'New announcement' }))
    const dialog = screen.getByRole('dialog')

    await userEvent.type(within(dialog).getByLabelText('Title'), 'Timetable')
    await userEvent.type(within(dialog).getByLabelText('Message'), 'Classes start at nine.')
    await userEvent.selectOptions(within(dialog).getByLabelText('Audience'), 'cohort')
    expect(within(dialog).getByRole('button', { name: 'Save draft' })).toBeDisabled()

    await within(dialog).findByRole('option', { name: 'January web (JAN)' })
    await userEvent.selectOptions(within(dialog).getByLabelText('Cohort'), 'co1')
    await userEvent.click(within(dialog).getByRole('button', { name: 'Save draft' }))

    expect(api.createAnnouncement).toHaveBeenCalledWith({ title: 'Timetable', content: 'Classes start at nine.', audience: 'cohort', cohort_id: 'co1' })
  })

  it('asks before publishing', async () => {
    renderPage()
    await userEvent.click(await screen.findByRole('button', { name: 'Publish Holiday' }))
    expect(api.changeAnnouncement).not.toHaveBeenCalled()

    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Publish' }))
    expect(api.changeAnnouncement).toHaveBeenCalledWith('n1', 'publish')
  })

  it('edits only the wording of a published one, and can withdraw it', async () => {
    list.mockResolvedValue(page([announcement({ status: 'published', phase: 'live', was_live: true, publish_at: '2026-12-01T09:00:00Z' })]))
    renderPage()

    await userEvent.click(await screen.findByRole('button', { name: 'Edit Holiday' }))
    const dialog = screen.getByRole('dialog')
    expect(within(dialog).queryByLabelText('Audience')).not.toBeInTheDocument()
    expect(within(dialog).queryByLabelText(/Show from/)).not.toBeInTheDocument()

    await userEvent.clear(within(dialog).getByLabelText('Message'))
    await userEvent.type(within(dialog).getByLabelText('Message'), 'Closed on Monday.')
    await userEvent.click(within(dialog).getByRole('button', { name: 'Save changes' }))
    expect(api.updateAnnouncement).toHaveBeenCalledWith('n1', { title: 'Holiday', content: 'Closed on Monday.' })

    await userEvent.click(await screen.findByRole('button', { name: 'Withdraw Holiday' }))
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Withdraw' }))
    expect(api.changeAnnouncement).toHaveBeenCalledWith('n1', 'unpublish')
  })

  it('offers nothing to change on an archived one', async () => {
    list.mockResolvedValue(page([announcement({ status: 'archived', phase: 'archived' })]))
    renderPage()

    await screen.findByText('Closed on Friday.')
    expect(screen.queryByRole('button', { name: /Holiday/ })).not.toBeInTheDocument()
  })
})
