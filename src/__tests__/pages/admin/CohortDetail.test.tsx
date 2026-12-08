import { beforeEach, describe, expect, it, vi } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { CohortDetail } from '@/pages/admin/CohortDetail'
import apiClient from '@/services/apiClient'
import * as api from '@/services/adminApi'
import type { CohortDetail as Cohort } from '@/types/adminApi'
import { apiFailure, enrollment, page } from '../../helpers/adminFixtures'

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn() } }))
vi.mock('@/services/adminApi', () => ({
  getCohort: vi.fn(),
  listEnrollments: vi.fn(),
  updateCohort: vi.fn(),
  createCohort: vi.fn(),
  activateCohort: vi.fn(),
  archiveCohort: vi.fn(),
  addCohortCourse: vi.fn(),
  removeCohortCourse: vi.fn(),
  addCohortEnrollments: vi.fn(),
  removeCohortEnrollment: vi.fn(),
}))

const read = vi.mocked(api.getCohort)
const members = vi.mocked(api.listEnrollments)

const cohort = (overrides: Partial<Cohort> = {}): Cohort => ({
  id: 'co1',
  code: '2027-JAN-WEB',
  name: 'January web',
  description: null,
  starts_on: '2027-01-11',
  ends_on: null,
  status: 'draft',
  archived_at: null,
  courses_count: 1,
  enrollments_count: 0,
  courses: [{ id: 'c1', title: 'Data Analysis', status: 'published', enrollments_count: 0 }],
  ...overrides,
})

const renderPage = () =>
  render(
    <MemoryRouter initialEntries={['/admin/cohorts/co1']} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Routes>
        <Route path="/admin/cohorts/:id" element={<CohortDetail />} />
      </Routes>
    </MemoryRouter>
  )

const ready = () => screen.findByRole('heading', { name: 'January web' })
const section = (name: string) => screen.getByRole('region', { name })

describe('Cohort page', () => {
  beforeEach(() => {
    vi.mocked(apiClient.get).mockReset().mockResolvedValue({
      data: [
        { id: 'c1', title: 'Data Analysis', price: 1000, currency: 'GHS', status: 'published' },
        { id: 'c2', title: 'Web Design', price: 800, currency: 'GHS', status: 'published' },
      ],
    })
    read.mockReset().mockResolvedValue(cohort())
    members.mockReset().mockResolvedValue(page([]))
    for (const call of [api.activateCohort, api.archiveCohort, api.addCohortCourse, api.removeCohortCourse, api.addCohortEnrollments, api.removeCohortEnrollment, api.updateCohort]) {
      vi.mocked(call).mockReset().mockResolvedValue({ added: 1 } as never)
    }
  })

  it('shows the empty states of a new cohort', async () => {
    read.mockResolvedValue(cohort({ courses: [], courses_count: 0 }))
    renderPage()
    await ready()

    expect(section('Courses')).toHaveTextContent('This cohort offers no course yet.')
    expect(await screen.findByText('No enrolment belongs to this cohort.')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Add enrolments' })).toBeDisabled()
  })

  it('says when the cohort does not exist', async () => {
    read.mockRejectedValue(apiFailure(404, { message: 'Not found' }))
    renderPage()

    expect(await screen.findByRole('heading', { name: 'Cohort not found' })).toBeInTheDocument()
  })

  it('activates a draft and reads it again', async () => {
    read.mockResolvedValueOnce(cohort()).mockResolvedValue(cohort({ status: 'active' }))
    renderPage()
    await ready()

    await userEvent.click(screen.getByRole('button', { name: 'Activate' }))

    expect(api.activateCohort).toHaveBeenCalledWith('co1')
    expect(await screen.findByRole('status')).toHaveTextContent('The cohort is active.')
    expect(await screen.findByText('Active')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Activate' })).not.toBeInTheDocument()
  })

  it('archives only with a reason', async () => {
    renderPage()
    await ready()
    await userEvent.click(screen.getByRole('button', { name: 'Archive' }))
    const dialog = screen.getByRole('dialog')
    const confirm = within(dialog).getByRole('button', { name: 'Archive cohort' })
    expect(confirm).toBeDisabled()

    await userEvent.type(within(dialog).getByLabelText('Reason'), 'Intake finished')
    await userEvent.click(confirm)

    expect(api.archiveCohort).toHaveBeenCalledWith('co1', 'Intake finished')
    expect(await screen.findByRole('status')).toHaveTextContent('The cohort was archived.')
  })

  it('offers no change on an archived cohort', async () => {
    read.mockResolvedValue(cohort({ status: 'archived', archived_at: '2027-05-01T10:00:00+00:00' }))
    members.mockResolvedValue(page([enrollment()]))
    renderPage()
    await ready()
    await screen.findByRole('link', { name: 'Ama Mensah' })

    expect(screen.getByText(/cannot be changed/)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /edit|activate|archive|add|remove/i })).not.toBeInTheDocument()
    expect(screen.queryByRole('combobox', { name: 'Course to add' })).not.toBeInTheDocument()
  })

  it('adds a course that is not offered yet', async () => {
    renderPage()
    await ready()
    const select = screen.getByRole('combobox', { name: 'Course to add' })
    await within(select).findByRole('option', { name: 'Web Design' })
    expect(within(select).queryByRole('option', { name: 'Data Analysis' })).not.toBeInTheDocument()

    await userEvent.selectOptions(select, 'c2')
    await userEvent.click(screen.getByRole('button', { name: 'Add course' }))

    expect(api.addCohortCourse).toHaveBeenCalledWith('co1', 'c2')
    expect(await screen.findByRole('status')).toHaveTextContent('The course was added.')
  })

  it('does not offer to remove a course that enrolments in the cohort are for', async () => {
    read.mockResolvedValue(cohort({ courses: [{ id: 'c1', title: 'Data Analysis', status: 'published', enrollments_count: 2 }] }))
    renderPage()
    await ready()

    expect(screen.getByRole('button', { name: 'Remove course Data Analysis' })).toBeDisabled()
  })

  it('shows why the server refused a change', async () => {
    vi.mocked(api.removeCohortCourse).mockRejectedValue(apiFailure(409, { message: 'Enrolments in this cohort are for this course, so it cannot be removed.' }))
    renderPage()
    await ready()

    await userEvent.click(screen.getByRole('button', { name: 'Remove course Data Analysis' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('so it cannot be removed')
  })

  it('adds chosen enrolments of an offered course that have no cohort, with a reason', async () => {
    members.mockImplementation(async (params) => (params.cohort_id === 'none' ? page([enrollment(), enrollment({ id: 'e2', student: { id: 13, name: 'Kofi Boateng', email: 'kofi@example.com' } })]) : page([])))
    renderPage()
    await ready()
    await userEvent.click(screen.getByRole('button', { name: 'Add enrolments' }))
    const dialog = screen.getByRole('dialog')
    const submit = within(dialog).getByRole('button', { name: 'Add to cohort' })

    // The cohort's only course is chosen already.
    await userEvent.click(await within(dialog).findByRole('checkbox', { name: /Kofi Boateng/ }))
    expect(submit).toBeDisabled()
    await userEvent.type(within(dialog).getByLabelText('Reason'), 'Joined this intake')
    await userEvent.click(submit)

    expect(members).toHaveBeenCalledWith({ course_id: 'c1', cohort_id: 'none', search: '', per_page: 100 }, expect.anything())
    expect(api.addCohortEnrollments).toHaveBeenCalledWith('co1', ['e2'], 'Joined this intake')
    expect(await screen.findByRole('status')).toHaveTextContent('1 enrolment was added to the cohort.')
  })

  it('removes an enrolment from the cohort with a reason', async () => {
    members.mockResolvedValue(page([enrollment()]))
    renderPage()
    await ready()

    await userEvent.click(await screen.findByRole('button', { name: 'Remove Ama Mensah from the cohort' }))
    const dialog = screen.getByRole('dialog')
    await userEvent.type(within(dialog).getByLabelText('Reason'), 'Wrong intake')
    await userEvent.click(within(dialog).getByRole('button', { name: 'Remove from cohort' }))

    expect(api.removeCohortEnrollment).toHaveBeenCalledWith('co1', 'e1', 'Wrong intake')
    expect(await screen.findByRole('status')).toHaveTextContent('removed from the cohort')
  })
})
