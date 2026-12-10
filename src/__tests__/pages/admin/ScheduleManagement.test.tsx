import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { format } from 'date-fns'
import { MemoryRouter } from 'react-router-dom'
import { ScheduleManagement } from '@/pages/admin/ScheduleManagement'
import * as api from '@/services/sessions'
import type { AdminSession } from '@/services/sessions'
import { apiFailure, page } from '../../helpers/adminFixtures'

vi.mock('@/services/sessions', () => ({
  fetchSessions: vi.fn(),
  fetchCoursesForSession: vi.fn(),
  createSession: vi.fn(),
  updateSession: vi.fn(),
  cancelSession: vi.fn(),
}))

const list = vi.mocked(api.fetchSessions)
const courses = vi.mocked(api.fetchCoursesForSession)
const create = vi.mocked(api.createSession)
const update = vi.mocked(api.updateSession)
const cancel = vi.mocked(api.cancelSession)

const START = '2030-03-04T10:00:00+00:00'

const session = (overrides: Partial<AdminSession> = {}): AdminSession => ({
  id: 's1',
  course_id: 'c1',
  course: { id: 'c1', title: 'Data Analysis' },
  title: 'Live Q&A',
  description: null,
  meeting_link: 'https://meet.example.com/room-1',
  scheduled_at: START,
  ends_at: '2030-03-04T11:30:00+00:00',
  duration_minutes: 90,
  status: 'scheduled',
  created_at: null,
  updated_at: null,
  ...overrides,
})

const renderPage = () =>
  render(
    <MemoryRouter>
      <ScheduleManagement />
    </MemoryRouter>
  )

describe('Admin schedule management', () => {
  beforeEach(() => {
    list.mockReset().mockResolvedValue(page([session()]))
    courses.mockReset().mockResolvedValue([{ id: 'c1', title: 'Data Analysis', start_date: null }])
    create.mockReset()
    update.mockReset()
    cancel.mockReset()
  })

  it('lists upcoming sessions with course, time, length and state', async () => {
    renderPage()
    expect(screen.getByText('Loading sessions…')).toBeInTheDocument()

    expect(await screen.findByRole('heading', { name: 'Live Q&A' })).toBeInTheDocument()
    expect(screen.getByText('Data Analysis')).toBeInTheDocument()
    expect(screen.getByText(`${format(new Date(START), 'EEE d MMM yyyy, HH:mm')} · 90 min`)).toBeInTheDocument()
    expect(screen.getByText('Scheduled')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: /join link/i })).toHaveAttribute('href', 'https://meet.example.com/room-1')
    expect(list).toHaveBeenCalledWith('upcoming', expect.anything())
  })

  it('says so when nothing is scheduled', async () => {
    list.mockResolvedValue(page([]))
    renderPage()

    expect(await screen.findByText(/No upcoming sessions yet/)).toBeInTheDocument()
  })

  it('shows past and cancelled sessions on their own tab, without a join link or a cancel button', async () => {
    renderPage()
    await screen.findByRole('heading', { name: 'Live Q&A' })
    list.mockResolvedValue(page([session({ id: 's2', title: 'Missed one', status: 'cancelled' })]))

    await userEvent.click(screen.getByRole('button', { name: 'Past and cancelled' }))

    expect(await screen.findByRole('heading', { name: 'Missed one' })).toBeInTheDocument()
    expect(list).toHaveBeenLastCalledWith('past', expect.anything())
    expect(screen.getByText('Cancelled')).toBeInTheDocument()
    expect(screen.queryByRole('link', { name: /join link/i })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Cancel Missed one' })).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Edit Missed one' })).toBeInTheDocument()
  })

  it('offers to try again when the list cannot be loaded', async () => {
    list.mockRejectedValueOnce(apiFailure(500, { message: 'Server error' }))
    renderPage()

    expect(await screen.findByRole('alert')).toHaveTextContent('Server error')

    await userEvent.click(screen.getByRole('button', { name: 'Try again' }))
    expect(await screen.findByRole('heading', { name: 'Live Q&A' })).toBeInTheDocument()
  })

  describe('scheduling', () => {
    const open = async () => {
      renderPage()
      await screen.findByRole('heading', { name: 'Live Q&A' })
      await userEvent.click(screen.getByRole('button', { name: /create session/i }))
      await screen.findByRole('option', { name: 'Data Analysis' })
    }

    const fill = async (link = 'https://meet.example.com/clinic') => {
      await userEvent.selectOptions(screen.getByLabelText('Course'), 'c1')
      await userEvent.type(screen.getByLabelText('Session title'), 'Weekly clinic')
      fireEvent.change(screen.getByLabelText('Session date'), { target: { value: '2099-01-15' } })
      fireEvent.change(screen.getByLabelText('Start time'), { target: { value: '10:30' } })
      await userEvent.type(screen.getByLabelText('Meeting link'), link)
    }

    it('loads the courses a session can be scheduled for, sends the form, and refreshes the list', async () => {
      await open()
      await fill()
      create.mockResolvedValue(session({ id: 's2', title: 'Weekly clinic' }))

      await userEvent.click(screen.getByRole('button', { name: 'Schedule session' }))

      await waitFor(() =>
        expect(create).toHaveBeenCalledWith({
          course_id: 'c1',
          title: 'Weekly clinic',
          description: undefined,
          meeting_link: 'https://meet.example.com/clinic',
          // The time typed is the viewer's own; the server gets the instant.
          scheduled_at: new Date('2099-01-15T10:30').toISOString(),
          duration_minutes: 60,
        })
      )
      await waitFor(() => expect(screen.queryByRole('button', { name: 'Schedule session' })).not.toBeInTheDocument())
      expect(list).toHaveBeenCalledTimes(2)
    })

    it('checks the form before sending anything', async () => {
      await open()
      await userEvent.click(screen.getByRole('button', { name: 'Schedule session' }))

      expect(screen.getByText('Select a course', { selector: 'p' })).toBeInTheDocument()
      expect(screen.getByText('Title is required')).toBeInTheDocument()
      expect(screen.getByText('Select a date')).toBeInTheDocument()
      expect(screen.getByText('Select a time')).toBeInTheDocument()
      expect(screen.getByText(/starting with https/)).toBeInTheDocument()
      expect(create).not.toHaveBeenCalled()
    })

    it('refuses a link that is not https, and a time that has passed', async () => {
      await open()
      await fill('http://meet.example.com/clinic')
      fireEvent.change(screen.getByLabelText('Session date'), { target: { value: '2020-01-01' } })

      await userEvent.click(screen.getByRole('button', { name: 'Schedule session' }))

      expect(screen.getByText(/starting with https/)).toBeInTheDocument()
      expect(screen.getByText('Choose a time in the future')).toBeInTheDocument()
      expect(create).not.toHaveBeenCalled()
    })

    it('shows the API’s explanation next to the field it is about', async () => {
      await open()
      await fill()
      create.mockRejectedValue(apiFailure(422, { message: 'Invalid', errors: { course_id: ['Choose a published course.'] } }))

      await userEvent.click(screen.getByRole('button', { name: 'Schedule session' }))

      expect(await screen.findByText('Choose a published course.')).toBeInTheDocument()
      // The form stays open with what was typed.
      expect(screen.getByLabelText('Session title')).toHaveValue('Weekly clinic')
    })

    it('shows any other failure at the bottom of the form', async () => {
      await open()
      await fill()
      create.mockRejectedValue(apiFailure(500, { message: 'The server is down.' }))

      await userEvent.click(screen.getByRole('button', { name: 'Schedule session' }))

      expect(await screen.findByRole('alert')).toHaveTextContent('The server is down.')
    })

    it('says when there is no course to schedule a session for', async () => {
      courses.mockResolvedValue([])
      renderPage()
      await screen.findByRole('heading', { name: 'Live Q&A' })

      await userEvent.click(screen.getByRole('button', { name: /create session/i }))

      expect(await screen.findByText('No published courses to schedule a session for.')).toBeInTheDocument()
      expect(screen.getByRole('button', { name: 'Schedule session' })).toBeDisabled()
    })
  })

  describe('changing a session', () => {
    it('opens it filled in, with its course fixed, and sends only what changed', async () => {
      update.mockResolvedValue(session({ title: 'Renamed' }))
      renderPage()
      await screen.findByRole('heading', { name: 'Live Q&A' })

      await userEvent.click(screen.getByRole('button', { name: 'Edit Live Q&A' }))

      expect(await screen.findByText('Edit live session')).toBeInTheDocument()
      expect(screen.getByLabelText('Course')).toBeDisabled()
      expect(screen.getByLabelText('Session title')).toHaveValue('Live Q&A')
      expect(screen.getByLabelText('Meeting link')).toHaveValue('https://meet.example.com/room-1')
      expect(screen.getByLabelText('Duration (minutes)')).toHaveValue(90)
      expect(courses).not.toHaveBeenCalled()

      await userEvent.clear(screen.getByLabelText('Session title'))
      await userEvent.type(screen.getByLabelText('Session title'), 'Renamed')
      await userEvent.click(screen.getByRole('button', { name: 'Save changes' }))

      // No time and no link: they did not change, so they are not sent (and not re-announced).
      await waitFor(() => expect(update).toHaveBeenCalledWith('s1', { title: 'Renamed' }))
      expect(list).toHaveBeenCalledTimes(2)
    })

    it('sends the new time when it is changed', async () => {
      update.mockResolvedValue(session())
      renderPage()
      await screen.findByRole('heading', { name: 'Live Q&A' })
      await userEvent.click(screen.getByRole('button', { name: 'Edit Live Q&A' }))
      await screen.findByText('Edit live session')

      fireEvent.change(screen.getByLabelText('Session date'), { target: { value: '2099-06-01' } })
      fireEvent.change(screen.getByLabelText('Start time'), { target: { value: '14:00' } })
      await userEvent.click(screen.getByRole('button', { name: 'Save changes' }))

      await waitFor(() => expect(update).toHaveBeenCalledWith('s1', { scheduled_at: new Date('2099-06-01T14:00').toISOString() }))
    })

    it('can mark a session completed', async () => {
      update.mockResolvedValue(session({ status: 'completed' }))
      renderPage()
      await screen.findByRole('heading', { name: 'Live Q&A' })
      await userEvent.click(screen.getByRole('button', { name: 'Edit Live Q&A' }))
      await screen.findByText('Edit live session')

      await userEvent.selectOptions(screen.getByLabelText('Status'), 'completed')
      await userEvent.click(screen.getByRole('button', { name: 'Save changes' }))

      await waitFor(() => expect(update).toHaveBeenCalledWith('s1', { status: 'completed' }))
    })

    it('does not call the API when nothing changed', async () => {
      renderPage()
      await screen.findByRole('heading', { name: 'Live Q&A' })
      await userEvent.click(screen.getByRole('button', { name: 'Edit Live Q&A' }))
      await screen.findByText('Edit live session')

      await userEvent.click(screen.getByRole('button', { name: 'Save changes' }))

      await waitFor(() => expect(screen.queryByText('Edit live session')).not.toBeInTheDocument())
      expect(update).not.toHaveBeenCalled()
    })
  })

  describe('cancelling', () => {
    it('asks first, then cancels the session and refreshes the list', async () => {
      cancel.mockResolvedValue(session({ status: 'cancelled' }))
      renderPage()
      await screen.findByRole('heading', { name: 'Live Q&A' })

      await userEvent.click(screen.getByRole('button', { name: 'Cancel Live Q&A' }))
      const dialog = await screen.findByRole('dialog', { name: 'Cancel this session?' })
      expect(dialog).toHaveTextContent('students enrolled in Data Analysis are told')
      expect(cancel).not.toHaveBeenCalled()

      await userEvent.click(within(dialog).getByRole('button', { name: 'Cancel session' }))

      await waitFor(() => expect(cancel).toHaveBeenCalledWith('s1'))
      await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
      expect(list).toHaveBeenCalledTimes(2)
    })

    it('keeps the session when the question is declined', async () => {
      renderPage()
      await screen.findByRole('heading', { name: 'Live Q&A' })

      await userEvent.click(screen.getByRole('button', { name: 'Cancel Live Q&A' }))
      await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Keep session' }))

      expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
      expect(cancel).not.toHaveBeenCalled()
    })

    it('shows why it failed and leaves the dialog open', async () => {
      cancel.mockRejectedValue(apiFailure(500, { message: 'Could not cancel.' }))
      renderPage()
      await screen.findByRole('heading', { name: 'Live Q&A' })

      await userEvent.click(screen.getByRole('button', { name: 'Cancel Live Q&A' }))
      const dialog = await screen.findByRole('dialog')
      await userEvent.click(within(dialog).getByRole('button', { name: 'Cancel session' }))

      expect(await within(dialog).findByRole('alert')).toHaveTextContent('Could not cancel.')
    })
  })
})
