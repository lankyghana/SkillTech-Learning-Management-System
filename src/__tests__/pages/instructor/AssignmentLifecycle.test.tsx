import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import InstructorAssignments from '@/pages/instructor/Assignments'
import AssignmentSubmissions from '@/pages/instructor/AssignmentSubmissions'
import { GradeSubmissionModal } from '@/components/instructor/GradeSubmissionModal'
import { assignmentsService } from '@/services/assignments'

// The assignment lifecycle (#69), submissions (#70) and grading/release (#71) screens.

vi.mock('@/services/assignments', () => ({
  assignmentsService: {
    listAssignments: vi.fn(), listArchived: vi.fn(), publishAssignment: vi.fn(), closeAssignment: vi.fn(), archiveAssignment: vi.fn(),
    getAssignment: vi.fn(), deleteAssignment: vi.fn(), listSubmissionsForAssignment: vi.fn(), listMissing: vi.fn(), releaseGrade: vi.fn(), releaseAllGrades: vi.fn(), gradeSubmission: vi.fn(),
  },
}))

const svc = vi.mocked(assignmentsService)
const router = { v7_startTransition: true, v7_relativeSplatPath: true } as const

const assignment = (id: string, status: string, changes = {}) =>
  ({ id, title: `Work ${id}`, status, course_id: 'c1', max_marks: 20, due_at: null, instructions: null, submissions_count: 3, graded_count: 1, ...changes }) as never

describe('Instructor assignments list', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    svc.listAssignments.mockResolvedValue([assignment('d', 'draft'), assignment('p', 'published'), assignment('c', 'closed')])
  })

  const renderList = () => render(<MemoryRouter future={router}><InstructorAssignments /></MemoryRouter>)

  it('offers only the moves that make sense for each status', async () => {
    renderList()

    const row = async (title: string) => (await screen.findByText(title)).closest('li') as HTMLElement
    const buttons = (li: HTMLElement) => Array.from(li.querySelectorAll('button')).map((b) => b.textContent)

    expect(buttons(await row('Work d'))).toEqual(expect.arrayContaining(['Publish', 'Archive']))
    expect(buttons(await row('Work p'))).toEqual(expect.arrayContaining(['Close', 'Archive']))
    expect(buttons(await row('Work p'))).not.toContain('Publish')
    expect(buttons(await row('Work c'))).toContain('Reopen')
    expect(screen.getAllByText('3 submitted · 1 marked')).toHaveLength(3)
  })

  it('publishes a draft and reloads', async () => {
    svc.publishAssignment.mockResolvedValue(assignment('d', 'published'))
    renderList()

    fireEvent.click(await screen.findByRole('button', { name: 'Publish' }))

    await waitFor(() => expect(svc.publishAssignment).toHaveBeenCalledWith('d'))
    expect(svc.listAssignments).toHaveBeenCalledTimes(2)
  })

  it('asks before archiving and does nothing when declined', async () => {
    vi.spyOn(window, 'confirm').mockReturnValue(false)
    renderList()

    fireEvent.click((await screen.findAllByRole('button', { name: 'Archive' }))[0])

    expect(svc.archiveAssignment).not.toHaveBeenCalled()
  })

  it('shows the server’s reason when a move is refused', async () => {
    svc.publishAssignment.mockRejectedValue({ isAxiosError: true, response: { status: 422, data: { message: 'Choose a course before publishing.' } } })
    renderList()

    fireEvent.click(await screen.findByRole('button', { name: 'Publish' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('Choose a course before publishing.')
  })

  it('links to editing, except for an archived assignment', async () => {
    renderList()

    expect(await screen.findByRole('link', { name: 'Edit Work d' })).toHaveAttribute('href', '/instructor/assignments/d/edit')
  })

  it('deletes an assignment nobody has handed work in for, after asking', async () => {
    svc.listAssignments.mockResolvedValue([assignment('e', 'draft', { submissions_count: 0, graded_count: 0 })])
    svc.deleteAssignment.mockResolvedValue(undefined)
    const confirm = vi.spyOn(window, 'confirm').mockReturnValueOnce(false).mockReturnValueOnce(true)
    renderList()

    fireEvent.click(await screen.findByRole('button', { name: 'Delete Work e' }))
    expect(svc.deleteAssignment).not.toHaveBeenCalled()

    fireEvent.click(screen.getByRole('button', { name: 'Delete Work e' }))
    await waitFor(() => expect(svc.deleteAssignment).toHaveBeenCalledWith('e'))
    expect(confirm).toHaveBeenCalledTimes(2)
    expect(svc.listAssignments).toHaveBeenCalledTimes(2)
  })

  it('does not offer Delete once students have handed work in, and says why', async () => {
    renderList()

    await screen.findByText('Work p')
    expect(screen.queryByRole('button', { name: /^Delete/ })).not.toBeInTheDocument()
    expect(screen.getAllByText(/Cannot be deleted: students have handed work in/)).toHaveLength(3)
  })

  it('shows the server’s reason when a delete is refused', async () => {
    svc.listAssignments.mockResolvedValue([assignment('e', 'draft', { submissions_count: 0, graded_count: 0 })])
    svc.deleteAssignment.mockRejectedValue({ isAxiosError: true, response: { status: 409, data: { message: 'This assignment cannot be deleted because students have submitted work for it.' } } })
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    renderList()

    fireEvent.click(await screen.findByRole('button', { name: 'Delete Work e' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('cannot be deleted because students have submitted work')
  })

  it('switches to the archive', async () => {
    svc.listArchived.mockResolvedValue([assignment('x', 'archived')])
    renderList()

    fireEvent.click(await screen.findByLabelText('Show archived assignments instead'))

    expect(await screen.findByText('Work x')).toBeInTheDocument()
  })
})

describe('Assignment submissions', () => {
  const sub = (id: string, changes = {}) => ({ id, user_id: id, user: { name: `Student ${id}`, email: `${id}@x.test` }, submitted_at: '2026-12-01T10:00:00Z', body: `Answer ${id}`,
    is_late: false, is_graded: false, grade_released: false, ...changes })

  beforeEach(() => {
    vi.resetAllMocks()
    svc.getAssignment.mockResolvedValue(assignment('a1', 'published', { course: { id: 'c1', title: 'Web' } }))
    svc.listSubmissionsForAssignment.mockResolvedValue([
      sub('s1', { is_late: true }),
      sub('s2', { is_graded: true, grade: { score: 15, max_score: 20, feedback: null } }),
    ] as never)
    svc.listMissing.mockResolvedValue({ past_deadline: true, students: [{ id: 9, name: 'Absent Amy', email: 'amy@x.test' }] } as never)
  })

  const renderPage = () =>
    render(<MemoryRouter initialEntries={['/instructor/assignments/a1']} future={router}>
      <Routes><Route path="/instructor/assignments/:id" element={<AssignmentSubmissions />} /></Routes>
    </MemoryRouter>)

  it('shows late and unmarked work, text answers and who has not handed in', async () => {
    renderPage()

    expect(await screen.findByText('Answer s1')).toBeInTheDocument()
    expect(screen.getByText('Late')).toBeInTheDocument()
    expect(screen.getByText('Marked, not released')).toBeInTheDocument()
    expect(screen.getByText('Marks: 15/20')).toBeInTheDocument()
    expect(screen.getByText('Absent Amy')).toBeInTheDocument()
  })

  it('releases every marked grade at once', async () => {
    svc.releaseAllGrades.mockResolvedValue({ released: 1 })
    renderPage()

    fireEvent.click(await screen.findByRole('button', { name: 'Release all grades (1)' }))

    await waitFor(() => expect(svc.releaseAllGrades).toHaveBeenCalledWith('a1'))
  })

  it('releases one grade', async () => {
    svc.releaseGrade.mockResolvedValue({} as never)
    renderPage()

    fireEvent.click(await screen.findByRole('button', { name: 'Release' }))

    await waitFor(() => expect(svc.releaseGrade).toHaveBeenCalledWith('s2'))
  })
})

describe('Grade modal', () => {
  const submission = { id: 's1', grade: null, grade_released: false } as never

  beforeEach(() => {
    vi.resetAllMocks()
  })

  const open = (onGraded = vi.fn()) => {
    render(<GradeSubmissionModal submission={submission} maxMarks={20} onGraded={onGraded} />)
    fireEvent.click(screen.getByRole('button', { name: 'Grade' }))
    return onGraded
  }

  it('refuses marks above the assignment’s total without calling the server', () => {
    open()

    fireEvent.change(screen.getByLabelText(/Marks \(out of 20\)/), { target: { value: '25' } })
    fireEvent.click(screen.getByRole('button', { name: 'Save Grade' }))

    expect(screen.getByRole('alert')).toHaveTextContent('Marks must be between 0 and 20.')
    expect(svc.gradeSubmission).not.toHaveBeenCalled()
  })

  it('saves marks and releases them when asked', async () => {
    svc.gradeSubmission.mockResolvedValue({ data: {} } as never)
    const onGraded = open()

    fireEvent.change(screen.getByLabelText(/Marks \(out of 20\)/), { target: { value: '18' } })
    fireEvent.click(screen.getByLabelText('Release to student now'))
    fireEvent.click(screen.getByRole('button', { name: 'Save Grade' }))

    await waitFor(() => expect(svc.gradeSubmission).toHaveBeenCalledWith('s1', { score: 18, feedback: '', release: true }))
    await waitFor(() => expect(onGraded).toHaveBeenCalled())
  })
})
