import { beforeEach, describe, expect, it, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { format } from 'date-fns'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { LiveSession } from '@/pages/student/LiveSession'
import apiClient from '@/services/apiClient'
import { apiFailure } from '../../helpers/adminFixtures'

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn() } }))

const get = vi.mocked(apiClient.get)

const START = '2030-03-04T10:00:00+00:00'

const row = (overrides: Record<string, unknown> = {}) => ({
  id: 's1',
  title: 'Live Q&A',
  description: 'Bring your questions.',
  meeting_link: 'https://meet.example.com/room-1',
  scheduled_at: START,
  duration_minutes: 90,
  status: 'scheduled',
  recording_url: null,
  ...overrides,
})

const renderAt = (path: string) =>
  render(
    <MemoryRouter initialEntries={[path]}>
      <Routes>
        <Route path="/dashboard/courses/:id/sessions" element={<LiveSession />} />
        <Route path="/dashboard/courses/:id/session/:sessionId" element={<LiveSession />} />
      </Routes>
    </MemoryRouter>
  )

const label = `${format(new Date(START), 'EEE d MMM yyyy, HH:mm')} · 90 min`

describe('Student live sessions', () => {
  beforeEach(() => {
    get.mockReset()
  })

  describe('the list', () => {
    it('shows the sessions an administrator scheduled for the course, with time, length and state', async () => {
      get.mockResolvedValue({ data: [row(), row({ id: 's2', title: 'Office hours', status: 'cancelled' })] })

      renderAt('/dashboard/courses/c1/sessions')

      expect(await screen.findByRole('heading', { name: 'Live Q&A' })).toBeInTheDocument()
      expect(get).toHaveBeenCalledWith('/api/courses/c1/sessions')
      expect(screen.getAllByText(label)).toHaveLength(2)
      expect(screen.getByText('Scheduled')).toBeInTheDocument()
      expect(screen.getByText('Cancelled')).toBeInTheDocument()
    })

    it('links each session to its own page, on the route that exists', async () => {
      get.mockResolvedValue({ data: [row()] })
      renderAt('/dashboard/courses/c1/sessions')

      const link = await screen.findByRole('link', { name: 'View Details' })

      expect(link).toHaveAttribute('href', '/dashboard/courses/c1/session/s1')
    })

    it('says so when nothing is scheduled', async () => {
      get.mockResolvedValue({ data: [] })
      renderAt('/dashboard/courses/c1/sessions')

      expect(await screen.findByText('No live sessions scheduled for this course.')).toBeInTheDocument()
    })

    it('does not break on a reply that is not a list', async () => {
      get.mockResolvedValue({ data: '<html>Bad gateway</html>' })
      renderAt('/dashboard/courses/c1/sessions')

      expect(await screen.findByText('No live sessions scheduled for this course.')).toBeInTheDocument()
    })

    it('explains a refusal in the API’s words', async () => {
      get.mockRejectedValue(apiFailure(403, { message: 'This action is unauthorized.' }))
      renderAt('/dashboard/courses/c1/sessions')

      expect(await screen.findByRole('alert')).toHaveTextContent('This action is unauthorized.')
    })
  })

  describe('one session', () => {
    it('opens from the list and shows when it is and how to join', async () => {
      get.mockImplementation(async (url: string) => ({ data: url === '/api/sessions/s1' ? row() : [row()] }))
      renderAt('/dashboard/courses/c1/sessions')

      await userEvent.click(await screen.findByRole('link', { name: 'View Details' }))

      expect(await screen.findByRole('heading', { name: 'Live Q&A' })).toBeInTheDocument()
      expect(get).toHaveBeenCalledWith('/api/sessions/s1')
      expect(screen.getByText(label)).toBeInTheDocument()
      expect(screen.getByText('Bring your questions.')).toBeInTheDocument()
      const join = screen.getByRole('button', { name: 'Join Session' })
      expect(join.closest('a')).toHaveAttribute('href', 'https://meet.example.com/room-1')
      expect(screen.getByRole('link', { name: /All live sessions/ })).toHaveAttribute('href', '/dashboard/courses/c1/sessions')
    })

    it('does not offer to join a cancelled session', async () => {
      get.mockResolvedValue({ data: row({ status: 'cancelled' }) })
      renderAt('/dashboard/courses/c1/session/s1')

      expect(await screen.findByText('This session has been cancelled.')).toBeInTheDocument()
      expect(screen.queryByRole('button', { name: 'Join Session' })).not.toBeInTheDocument()
      expect(screen.getByRole('button', { name: 'Session cancelled' })).toBeDisabled()
    })

    it('does not offer to join one that has ended', async () => {
      get.mockResolvedValue({ data: row({ status: 'completed' }) })
      renderAt('/dashboard/courses/c1/session/s1')

      expect(await screen.findByRole('button', { name: 'Session ended' })).toBeDisabled()
    })

    it('can be joined while it is live', async () => {
      get.mockResolvedValue({ data: row({ status: 'live' }) })
      renderAt('/dashboard/courses/c1/session/s1')

      expect(await screen.findByText('Live now')).toBeInTheDocument()
      expect(screen.getByRole('button', { name: 'Join Session' })).toBeEnabled()
    })

    it('says when it has no link yet', async () => {
      get.mockResolvedValue({ data: row({ meeting_link: null }) })
      renderAt('/dashboard/courses/c1/session/s1')

      expect(await screen.findByRole('button', { name: 'No link yet' })).toBeDisabled()
    })
  })
})
