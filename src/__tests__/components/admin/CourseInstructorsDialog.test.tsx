import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { CourseInstructorsDialog } from '@/components/admin/CourseInstructorsDialog'
import * as service from '@/services/instructorAssignments'
import type { InstructorAssignment } from '@/services/instructorAssignments'

vi.mock('@/services/instructorAssignments', () => ({
  listAssignableInstructors: vi.fn(),
  listCourseAssignments: vi.fn(),
  assignInstructor: vi.fn(),
  updateAssignment: vi.fn(),
  endAssignment: vi.fn(),
}))

const api = vi.mocked(service)
const course = { id: 'course-1', title: 'Web Development' }

const assignment = (overrides: Partial<InstructorAssignment>): InstructorAssignment => ({
  id: 'a1',
  course_id: course.id,
  instructor: { id: 2, name: 'Kwabena Asare', email: 'k@example.com' },
  role: 'lead',
  starts_on: '2026-09-14',
  ends_on: '2026-12-18',
  status: 'current',
  assigned_by: null,
  ...overrides,
})

const renderDialog = (onChanged = vi.fn()) => {
  render(<CourseInstructorsDialog course={course} onClose={vi.fn()} onChanged={onChanged} />)
  return { onChanged }
}

describe('Course instructors dialog', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    api.listAssignableInstructors.mockResolvedValue([
      { id: 2, name: 'Kwabena Asare', email: 'k@example.com' },
      { id: 3, name: 'Efua Darko', email: 'e@example.com' },
    ])
  })

  it('lists current and upcoming instructors, and keeps ended ones in the history', async () => {
    api.listCourseAssignments.mockResolvedValue([
      assignment({}),
      assignment({ id: 'a2', instructor: { id: 3, name: 'Efua Darko', email: 'e@example.com' }, role: 'assistant', starts_on: '2027-01-11', ends_on: null, status: 'upcoming' }),
      assignment({ id: 'a3', instructor: { id: 4, name: 'Yaw Mensah', email: 'y@example.com' }, starts_on: '2026-01-05', ends_on: '2026-04-30', status: 'ended' }),
    ])
    renderDialog()

    const current = await screen.findByRole('region', { name: 'Current and upcoming' })
    expect(within(current).getByText('Kwabena Asare')).toBeInTheDocument()
    expect(within(current).getByText(/Lead instructor · 14 Sep to 18 Dec/)).toBeInTheDocument()
    expect(within(current).getByText('Teaching now')).toBeInTheDocument()
    expect(within(current).getByText(/Assistant · From 11 Jan 2027/)).toBeInTheDocument()
    expect(within(current).getByText('Starts later')).toBeInTheDocument()
    expect(within(current).getByRole('button', { name: 'End the assignment for Efua Darko' })).toHaveTextContent('Cancel')
    expect(within(current).queryByText('Yaw Mensah')).not.toBeInTheDocument()

    expect(screen.getByText('Past assignments (1)')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Yaw Mensah/ })).not.toBeInTheDocument()
  })

  it('says so when nobody is assigned', async () => {
    api.listCourseAssignments.mockResolvedValue([])
    renderDialog()

    expect(await screen.findByText('No instructor is assigned to this course right now.')).toBeInTheDocument()
  })

  it('assigns an instructor for a period and refreshes the list', async () => {
    const user = userEvent.setup()
    api.listCourseAssignments.mockResolvedValueOnce([]).mockResolvedValueOnce([assignment({ instructor: { id: 3, name: 'Efua Darko', email: 'e@example.com' } })])
    api.assignInstructor.mockResolvedValue(assignment({}))
    const { onChanged } = renderDialog()

    await screen.findByRole('option', { name: 'Efua Darko (e@example.com)' })
    const submit = screen.getByRole('button', { name: 'Assign instructor' })
    expect(submit).toBeDisabled()

    await user.selectOptions(screen.getByLabelText('Instructor'), '3')
    await user.selectOptions(screen.getByLabelText('Role'), 'assistant')
    const start = screen.getByLabelText('First teaching day')
    await user.clear(start)
    await user.type(start, '2026-09-14')
    await user.type(screen.getByLabelText(/Last teaching day/), '2026-12-18')
    await user.type(screen.getByLabelText(/Reason/), 'New term')
    await user.click(submit)

    expect(api.assignInstructor).toHaveBeenCalledWith(course.id, {
      instructor_id: 3, role: 'assistant', starts_on: '2026-09-14', ends_on: '2026-12-18', reason: 'New term',
    })
    expect(await screen.findByText('Efua Darko')).toBeInTheDocument()
    expect(onChanged).toHaveBeenCalledTimes(1)
  })

  it('refuses a last day before the first, without calling the server', async () => {
    const user = userEvent.setup()
    api.listCourseAssignments.mockResolvedValue([])
    renderDialog()

    await screen.findByRole('option', { name: 'Efua Darko (e@example.com)' })
    await user.selectOptions(screen.getByLabelText('Instructor'), '3')
    const start = screen.getByLabelText('First teaching day')
    await user.clear(start)
    await user.type(start, '2026-09-14')
    await user.type(screen.getByLabelText(/Last teaching day/), '2026-09-01')

    expect(screen.getByRole('button', { name: 'Assign instructor' })).toBeDisabled()
    expect(api.assignInstructor).not.toHaveBeenCalled()
  })

  it('shows the server refusal, such as an overlapping assignment', async () => {
    const user = userEvent.setup()
    api.listCourseAssignments.mockResolvedValue([])
    api.assignInstructor.mockRejectedValue({
      isAxiosError: true,
      response: { status: 409, data: { message: 'This instructor already has an assignment for this course in that period.' } },
    })
    const { onChanged } = renderDialog()

    await screen.findByRole('option', { name: 'Efua Darko (e@example.com)' })
    await user.selectOptions(screen.getByLabelText('Instructor'), '3')
    await user.click(screen.getByRole('button', { name: 'Assign instructor' }))

    expect(await screen.findByRole('alert')).toHaveTextContent(/already has an assignment/)
    expect(onChanged).not.toHaveBeenCalled()
  })

  it('ends an assignment now, with a reason', async () => {
    const user = userEvent.setup()
    api.listCourseAssignments.mockResolvedValueOnce([assignment({})]).mockResolvedValueOnce([assignment({ status: 'ended', ends_on: '2026-12-04' })])
    api.endAssignment.mockResolvedValue(assignment({ status: 'ended' }))
    const { onChanged } = renderDialog()

    await user.click(await screen.findByRole('button', { name: 'End the assignment for Kwabena Asare' }))
    expect(screen.getByText(/loses access to this course straight away/)).toBeInTheDocument()
    await user.type(screen.getByLabelText(/Reason/, { selector: '#reason-a1' }), 'Left the school')
    await user.click(screen.getByRole('button', { name: 'End assignment' }))

    expect(api.endAssignment).toHaveBeenCalledWith('a1', 'Left the school')
    expect(await screen.findByText('Past assignments (1)')).toBeInTheDocument()
    expect(onChanged).toHaveBeenCalledTimes(1)
  })

  it('changes or clears the end date', async () => {
    const user = userEvent.setup()
    api.listCourseAssignments.mockResolvedValue([assignment({})])
    api.updateAssignment.mockResolvedValue(assignment({ ends_on: null }))
    renderDialog()

    await user.click(await screen.findByRole('button', { name: 'Change the end date for Kwabena Asare' }))
    await user.clear(screen.getByLabelText(/Last teaching day/, { selector: '#ends-a1' }))
    await user.click(screen.getByRole('button', { name: 'Save end date' }))

    expect(api.updateAssignment).toHaveBeenCalledWith('a1', { ends_on: null, reason: undefined })
  })

  it('offers to try again when the list does not load', async () => {
    const user = userEvent.setup()
    api.listCourseAssignments.mockRejectedValueOnce(new Error('offline')).mockResolvedValueOnce([])
    renderDialog()

    expect(await screen.findByText("We couldn't load this course's instructors.")).toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Try again' }))
    expect(await screen.findByText('No instructor is assigned to this course right now.')).toBeInTheDocument()
  })
})
