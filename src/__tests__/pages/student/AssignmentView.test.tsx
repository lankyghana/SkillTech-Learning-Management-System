import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { AxiosError, AxiosHeaders } from 'axios'
import AssignmentView from '@/pages/student/AssignmentView'
import apiClient from '@/services/apiClient'

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn(), post: vi.fn() } }))
vi.mock('@/store/authStore', () => ({ useAuthStore: () => ({ user: { id: 'student-1' } }) }))

const get = vi.mocked(apiClient.get)
const post = vi.mocked(apiClient.post)

const assignment = { id: 'a-1', title: 'Accessible page', instructions: 'Build it.', status: 'published', my_submission: null }

const renderView = () =>
  render(
    <MemoryRouter initialEntries={['/dashboard/assignments/a-1']}>
      <Routes>
        <Route path="/dashboard/assignments/:id" element={<AssignmentView />} />
      </Routes>
    </MemoryRouter>
  )

const pick = (file: File) => fireEvent.change(screen.getByLabelText('File'), { target: { files: [file] } })

describe('Student assignment submission', () => {
  beforeEach(() => {
    get.mockReset()
    post.mockReset()
    get.mockResolvedValue({ data: assignment })
  })

  it('sends the file with the submission and links the stored copy', async () => {
    post.mockResolvedValue({
      data: {
        id: 's-1', body: null, submitted_at: '2026-12-09T12:00:00Z',
        submission_files: [{ id: 'f-1', original_name: 'report.pdf', download_url: 'https://lms.test/api/submission-files/f-1/download?signature=x' }],
      },
    })
    renderView()
    expect(await screen.findByText('Accessible page')).toBeInTheDocument()
    expect(screen.getByText(/up to 10 MB/)).toBeInTheDocument()

    pick(new File(['%PDF-1.4'], 'report.pdf', { type: 'application/pdf' }))
    fireEvent.click(screen.getByRole('button', { name: 'Submit' }))

    await waitFor(() => expect(post).toHaveBeenCalledTimes(1))
    const [url, body] = post.mock.calls[0]
    expect(url).toBe('/api/student/assignments/a-1/submissions')
    expect(body).toBeInstanceOf(FormData)
    expect((body as FormData).get('file')).toBeInstanceOf(File)
    expect((body as FormData).has('file_url')).toBe(false)
    expect(await screen.findByRole('link', { name: 'report.pdf' })).toHaveAttribute('href', expect.stringContaining('/submission-files/f-1/download'))
  })

  it('refuses a disallowed or oversized file before sending anything', async () => {
    renderView()
    await screen.findByText('Accessible page')

    pick(new File(['MZ'], 'setup.exe'))
    expect(screen.getByRole('alert')).toHaveTextContent('This type of file is not accepted')

    pick(new File([new Uint8Array(10 * 1024 * 1024 + 1)], 'big.pdf'))
    expect(screen.getByRole('alert')).toHaveTextContent('at most 10 MB')

    fireEvent.click(screen.getByRole('button', { name: 'Submit' }))
    expect(screen.getByRole('alert')).toHaveTextContent('Add some text or attach a file.')
    expect(post).not.toHaveBeenCalled()
  })

  it('shows the reason the server gives for refusing a file', async () => {
    const response = { status: 422, statusText: '', headers: {}, config: { headers: new AxiosHeaders() }, data: { errors: { file: ["The file's content does not match its name. Check that it is a genuine .pdf file."] } } }
    post.mockRejectedValue(new AxiosError('Request failed', '422', undefined, undefined, response))
    renderView()
    await screen.findByText('Accessible page')

    pick(new File(['not a pdf'], 'report.pdf'))
    fireEvent.click(screen.getByRole('button', { name: 'Submit' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('genuine .pdf file')
  })

  it('shows earlier work from the assignment itself', async () => {
    get.mockResolvedValue({
      data: { ...assignment, my_submission: { id: 's-1', body: 'My first answer', submitted_at: '2026-12-08T12:00:00Z', submission_files: [] } },
    })
    renderView()

    expect(await screen.findByText('My first answer')).toBeInTheDocument()
    expect(get).toHaveBeenCalledTimes(1)
  })
})

describe('Student view of an assignment that is not open', () => {
  beforeEach(() => {
    get.mockReset()
    post.mockReset()
  })

  it('shows a closed assignment without a submit form, with released feedback', async () => {
    get.mockResolvedValue({
      data: {
        ...assignment, status: 'closed', accepts_submissions: false,
        my_submission: { id: 's-1', body: 'Mine', is_graded: true, grade: { score: '15.00', max_score: '20.00', feedback: 'Well done', amended: true } },
      },
    })
    renderView()

    expect(await screen.findByText('Accessible page')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Submit' })).not.toBeInTheDocument()
    expect(screen.getByText(/Score: 15\/20/)).toHaveTextContent('updated by your instructor')
    expect(screen.getByText('Feedback: Well done')).toBeInTheDocument()
  })

  it('tells a student who has not handed in that nothing is being taken', async () => {
    get.mockResolvedValue({ data: { ...assignment, status: 'closed', accepts_submissions: false, my_submission: null } })
    renderView()

    expect(await screen.findByText('This assignment is not taking submissions right now.')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Submit' })).not.toBeInTheDocument()
  })

  it('asks only for a file when that is all the assignment takes', async () => {
    get.mockResolvedValue({ data: { ...assignment, submission_type: 'file', accepts_submissions: true } })
    renderView()

    expect(await screen.findByLabelText('File')).toBeInTheDocument()
    expect(screen.queryByLabelText('Text submission')).not.toBeInTheDocument()
  })

  it('treats a draft as not found', async () => {
    get.mockResolvedValue({ data: { ...assignment, status: 'draft' } })
    renderView()

    await waitFor(() => expect(screen.queryByText('Accessible page')).not.toBeInTheDocument())
    expect(screen.queryByRole('button', { name: 'Submit' })).not.toBeInTheDocument()
  })
})
