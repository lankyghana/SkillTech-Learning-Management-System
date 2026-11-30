import { fireEvent, render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { AxiosError, AxiosHeaders } from 'axios'
import apiClient from '@/services/apiClient'
import { useAuthStore } from '@/store/authStore'
import type { User } from '@/types'
import { MyCourses } from '@/pages/student/MyCourses'
import { StudentDashboard } from '@/pages/student/Dashboard'

// Issue #52: a failed request must never be shown to a student as "you are not enrolled".

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn() } }))

const get = vi.mocked(apiClient.get)

const student = { id: 2, email: 'student@example.com', role: 'student', full_name: 'Test Student' } as unknown as User

const serverError = () =>
  new AxiosError('Request failed with status code 500', 'ERR_BAD_RESPONSE', undefined, undefined, {
    status: 500,
    statusText: 'Server Error',
    headers: {},
    config: { headers: new AxiosHeaders() },
    data: { message: 'Server Error' },
  })

const enrolledCourse = {
  id: 'course-1',
  title: 'Frontend Foundations',
  short_description: 'Short intro',
  enrollment_id: 'enrollment-1',
  progress_percentage: 40,
}

const open = (page: JSX.Element) => render(<MemoryRouter>{page}</MemoryRouter>)

// jsdom has no IntersectionObserver, which the dashboard's fade-in sections use.
class NoopIntersectionObserver {
  observe() {}
  unobserve() {}
  disconnect() {}
  takeRecords() {
    return []
  }
}

beforeAll(() => {
  vi.stubGlobal('IntersectionObserver', NoopIntersectionObserver)
})

beforeEach(() => {
  get.mockReset()
  useAuthStore.getState().setUser(student)
})

afterEach(() => {
  useAuthStore.getState().setUser(null)
})

describe('My Courses (#52)', () => {
  it('lists the courses the student is enrolled in', async () => {
    get.mockResolvedValueOnce({ data: [enrolledCourse] })

    open(<MyCourses />)

    expect(await screen.findByRole('heading', { name: 'Frontend Foundations' })).toBeInTheDocument()
    expect(get).toHaveBeenCalledWith('/api/student/courses')
  })

  it('shows an error, not "not enrolled", when the courses cannot be loaded', async () => {
    get.mockRejectedValueOnce(serverError())

    open(<MyCourses />)

    expect(await screen.findByRole('alert')).toHaveTextContent(/couldn.t load your courses/i)
    expect(screen.queryByText(/not enrolled/i)).not.toBeInTheDocument()
  })

  it('loads the courses again when the student retries', async () => {
    get.mockRejectedValueOnce(serverError()).mockResolvedValueOnce({ data: [enrolledCourse] })

    open(<MyCourses />)
    fireEvent.click(await screen.findByRole('button', { name: /try again/i }))

    expect(await screen.findByRole('heading', { name: 'Frontend Foundations' })).toBeInTheDocument()
    expect(screen.queryByRole('alert')).not.toBeInTheDocument()
  })

  it('does not claim the student is unenrolled before their account has loaded', () => {
    useAuthStore.getState().setUser(null)

    open(<MyCourses />)

    expect(screen.queryByText(/not enrolled/i)).not.toBeInTheDocument()
  })
})

describe('Student dashboard (#52)', () => {
  it('shows an error, not "no enrollment", when the dashboard cannot be loaded', async () => {
    get.mockRejectedValueOnce(serverError())

    open(<StudentDashboard />)

    expect(await screen.findByRole('alert')).toHaveTextContent(/couldn.t load your courses/i)
    expect(screen.queryByText(/no active enrollment/i)).not.toBeInTheDocument()
    expect(screen.queryByText(/not enrolled yet/i)).not.toBeInTheDocument()
  })
})
