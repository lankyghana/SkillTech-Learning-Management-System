import { render, screen, within } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { AxiosError, AxiosHeaders } from 'axios'
import { CourseDashboard } from '@/pages/student/CourseDashboard'
import { getCourseMaterials, getStudentCourse, type StudentCourseDetails } from '@/services/studentCourse'

vi.mock('@/services/studentCourse', () => ({ getStudentCourse: vi.fn(), getCourseMaterials: vi.fn() }))

const getCourse = vi.mocked(getStudentCourse)
const getMaterials = vi.mocked(getCourseMaterials)

const details: StudentCourseDetails = {
  course: { id: 'c-1', title: 'Web Development', description: 'Build responsive sites.', duration_value: 16, duration_unit: 'weeks' },
  instructors: [
    { id: 'i-1', name: 'Kwabena Asare', avatar_url: null, role: 'lead' },
    { id: 'i-2', name: 'Esi Mensah', avatar_url: null, role: 'assistant' },
  ],
  modules: [
    { id: 'm-1', title: 'HTML that holds up', description: null, order_index: 1, lessons: [{ id: 'l-1', title: 'Semantic structure', order_index: 1 }] },
    {
      id: 'm-2', title: 'Layout', description: 'Boxes and flow.', order_index: 2,
      lessons: [
        { id: 'l-2', title: 'The box model', order_index: 1 },
        { id: 'l-3', title: 'Positioning', order_index: 2 },
      ],
    },
  ],
  enrollment: { progress_percentage: 0 },
}

const renderPage = () =>
  render(
    <MemoryRouter initialEntries={['/dashboard/courses/c-1']}>
      <Routes>
        <Route path="/dashboard/courses/:id" element={<CourseDashboard />} />
      </Routes>
    </MemoryRouter>
  )

describe('Student course details', () => {
  beforeEach(() => {
    getCourse.mockReset()
    getMaterials.mockReset()
    getMaterials.mockResolvedValue([
      { id: 'r-1', title: 'Flexbox cheatsheet', description: null, file_type: 'file', file_url: 'https://lms.test/api/resources/r-1/download?signature=x', file_name: 'flexbox.pdf', size_bytes: 1258291 },
      { id: 'r-2', title: 'MDN guide', description: null, file_type: 'link', file_url: 'https://developer.mozilla.org/en-US/docs/Learn' },
    ])
  })

  it('shows the description, instructors, outline and materials', async () => {
    getCourse.mockResolvedValue(details)
    renderPage()

    expect(await screen.findByRole('heading', { level: 1, name: 'Web Development' })).toBeInTheDocument()
    expect(screen.getByText('Build responsive sites.')).toBeInTheDocument()
    expect(screen.getByText('16 weeks')).toBeInTheDocument()
    expect(screen.getAllByText('3 lessons').length).toBeGreaterThan(0)

    const instructors = screen.getByRole('heading', { name: 'Your instructors' }).parentElement!
    expect(within(instructors).getByText('Kwabena Asare')).toBeInTheDocument()
    expect(within(instructors).getByText('Lead instructor')).toBeInTheDocument()
    expect(within(instructors).getByText('Assistant instructor')).toBeInTheDocument()

    const outline = screen.getByRole('list', { name: 'Course outline' })
    expect(within(outline).getByText('Module 2')).toBeInTheDocument()
    expect(within(outline).getByText('2.2 Positioning')).toBeInTheDocument()

    expect(await screen.findByRole('link', { name: 'Download Flexbox cheatsheet' })).toHaveAttribute('href', expect.stringContaining('/resources/r-1/download'))
    expect(screen.getByText('PDF, 1.2 MB')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Open MDN guide' })).toBeInTheDocument()
    expect(screen.getByText('Link, developer.mozilla.org')).toBeInTheDocument()
  })

  it('says so when nothing has been published or assigned yet', async () => {
    getCourse.mockResolvedValue({ ...details, instructors: [], modules: [] })
    getMaterials.mockResolvedValue([])
    renderPage()

    expect(await screen.findByText(/haven’t published any modules yet/)).toBeInTheDocument()
    expect(screen.getByText(/will be announced soon/)).toBeInTheDocument()
    expect(await screen.findByText(/No materials have been shared/)).toBeInTheDocument()
  })

  it('explains when the student is not enrolled', async () => {
    const response = { status: 404, statusText: '', headers: {}, config: { headers: new AxiosHeaders() }, data: { message: 'Course not found or you are not enrolled.' } }
    getCourse.mockRejectedValue(new AxiosError('Not found', '404', undefined, undefined, response))
    renderPage()

    expect(await screen.findByRole('heading', { name: 'You’re not enrolled in this course' })).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'My courses' })).toHaveAttribute('href', '/dashboard/courses')
  })
})
