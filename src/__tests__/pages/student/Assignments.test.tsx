import { fireEvent, render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import apiClient from '@/services/apiClient'
import StudentAssignments from '@/pages/student/Assignments'

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn() } }))

const get = vi.mocked(apiClient.get)

const open = () =>
  render(
    <MemoryRouter>
      <StudentAssignments />
    </MemoryRouter>,
  )

describe('student assignments page', () => {
  beforeEach(() => {
    get.mockReset()
    vi.spyOn(console, 'error').mockImplementation(() => {})
  })

  afterEach(() => {
    vi.restoreAllMocks()
  })

  it('says so when there are no assignments', async () => {
    get.mockResolvedValue({ data: [] })

    open()

    expect(screen.queryByText('You have no assignments yet.')).not.toBeInTheDocument()
    expect(await screen.findByText('You have no assignments yet.')).toBeInTheDocument()
  })

  it('lists the assignments without the empty message', async () => {
    get.mockResolvedValue({ data: [{ id: 'a1', title: 'Inbox triage', instructions: 'Sort the inbox.' }] })

    open()

    expect(await screen.findByText('Inbox triage')).toBeInTheDocument()
    expect(screen.queryByText('You have no assignments yet.')).not.toBeInTheDocument()
  })

  it('shows an error, not the empty message, when loading fails, and can retry', async () => {
    get.mockRejectedValueOnce(new Error('offline')).mockResolvedValue({ data: [] })

    open()

    expect(await screen.findByRole('alert')).toHaveTextContent('We couldn’t load your assignments.')
    expect(screen.queryByText('You have no assignments yet.')).not.toBeInTheDocument()

    fireEvent.click(screen.getByRole('button', { name: 'Try again' }))

    expect(await screen.findByText('You have no assignments yet.')).toBeInTheDocument()
  })
})
