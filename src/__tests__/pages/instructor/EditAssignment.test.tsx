import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import NewAssignment from '@/pages/instructor/NewAssignment'
import { assignmentsService } from '@/services/assignments'
import { listMyCourses } from '@/services/instructorCourses'

// Issue #185: an instructor can edit an assignment, and the form shows what the server will not let
// them change once work has been handed in or marked.

vi.mock('@/services/assignments', () => ({
  assignmentsService: { getAssignment: vi.fn(), updateAssignment: vi.fn(), createAssignment: vi.fn() },
}))
vi.mock('@/services/instructorCourses', () => ({ listMyCourses: vi.fn() }))

const svc = vi.mocked(assignmentsService)
const router = { v7_startTransition: true, v7_relativeSplatPath: true } as const

const assignment = (changes = {}) =>
  ({
    id: 'a1', course_id: 'c1', title: 'Essay', instructions: 'Write it', max_marks: '50.00', status: 'published',
    opens_at: null, due_at: '2027-01-15T10:30:00Z', submission_type: 'file', allow_late: false,
    submissions_count: 0, graded_count: 0, course: { id: 'c1', title: 'Web Development' }, ...changes,
  }) as never

const renderEdit = () =>
  render(
    <MemoryRouter initialEntries={['/instructor/assignments/a1/edit']} future={router}>
      <Routes>
        <Route path="/instructor/assignments/:id/edit" element={<NewAssignment />} />
        <Route path="/instructor/assignments" element={<p>Assignments list</p>} />
      </Routes>
    </MemoryRouter>
  )

describe('Edit assignment', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    vi.mocked(listMyCourses).mockResolvedValue([{ id: 'c1', title: 'Web Development' }, { id: 'c2', title: 'Data Analysis' }] as never)
    svc.getAssignment.mockResolvedValue(assignment())
    svc.updateAssignment.mockResolvedValue(assignment())
  })

  it('fills the form from the assignment and saves only the changes it is given', async () => {
    renderEdit()

    expect(await screen.findByRole('heading', { name: 'Edit assignment' })).toBeInTheDocument()
    expect(await screen.findByDisplayValue('Essay')).toBeInTheDocument()
    expect(screen.getByLabelText('Maximum marks')).toHaveValue(50)
    expect(screen.getByLabelText('Students hand in')).toHaveValue('file')
    expect(screen.queryByLabelText(/Publish now/)).not.toBeInTheDocument()

    fireEvent.change(screen.getByLabelText('Title'), { target: { value: 'Essay, second draft' } })
    fireEvent.click(screen.getByRole('button', { name: 'Save changes' }))

    await waitFor(() => expect(svc.updateAssignment).toHaveBeenCalledTimes(1))
    const [id, body] = svc.updateAssignment.mock.calls[0]
    expect(id).toBe('a1')
    expect(body).toMatchObject({ title: 'Essay, second draft', max_marks: 50, course_id: 'c1', submission_type: 'file', allow_late: false, opens_at: null })
    // The due date goes back as the same moment it came in.
    expect(new Date(body.due_at as string).toISOString()).toBe('2027-01-15T10:30:00.000Z')
    expect(await screen.findByText('Assignments list')).toBeInTheDocument()
  })

  it('locks the course once work is handed in, and the maximum marks once any is marked', async () => {
    svc.getAssignment.mockResolvedValue(assignment({ submissions_count: 4, graded_count: 2 }))
    renderEdit()

    await screen.findByDisplayValue('Essay')
    expect(screen.getByLabelText('Course')).toBeDisabled()
    expect(screen.getByLabelText('Maximum marks')).toBeDisabled()
    expect(screen.getByText(/stays in its course/)).toBeInTheDocument()
    expect(screen.getByText(/can no longer change/)).toBeInTheDocument()

    fireEvent.click(screen.getByRole('button', { name: 'Save changes' }))
    await waitFor(() => expect(svc.updateAssignment).toHaveBeenCalledTimes(1))
    const body = svc.updateAssignment.mock.calls[0][1]
    expect(body).not.toHaveProperty('course_id')
    expect(body).not.toHaveProperty('max_marks')
  })

  it('allows the course to change while nothing has been handed in', async () => {
    renderEdit()

    await screen.findByDisplayValue('Essay')
    fireEvent.change(screen.getByLabelText('Course'), { target: { value: 'c2' } })
    fireEvent.click(screen.getByRole('button', { name: 'Save changes' }))

    await waitFor(() => expect(svc.updateAssignment).toHaveBeenCalled())
    expect(svc.updateAssignment.mock.calls[0][1]).toMatchObject({ course_id: 'c2' })
  })

  it('shows what the server refused and stays on the form', async () => {
    svc.updateAssignment.mockRejectedValue({ isAxiosError: true, response: { status: 409, data: { message: 'The maximum marks cannot change once any work has been graded.' } } })
    renderEdit()

    await screen.findByDisplayValue('Essay')
    fireEvent.click(screen.getByRole('button', { name: 'Save changes' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('The maximum marks cannot change once any work has been graded.')
    expect(screen.queryByText('Assignments list')).not.toBeInTheDocument()
  })

  it('does not open an archived assignment for editing', async () => {
    svc.getAssignment.mockResolvedValue(assignment({ status: 'archived' }))
    renderEdit()

    expect(await screen.findByText(/An archived assignment cannot be edited/)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Save changes' })).not.toBeInTheDocument()
  })
})
