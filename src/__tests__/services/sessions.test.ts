import apiClient from '@/services/apiClient'
import { cancelSession, createSession, fetchCoursesForSession, fetchSessions, fetchUpcomingSessions, updateSession } from '@/services/sessions'

// Pins each session call to its Laravel route (backend/routes/api.php).

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn() } }))

const get = vi.mocked(apiClient.get)
const post = vi.mocked(apiClient.post)
const put = vi.mocked(apiClient.put)

const row = { id: 's1', title: 'Live Q&A' }

beforeEach(() => {
  get.mockReset()
  post.mockReset()
  put.mockReset()
})

describe('sessions service', () => {
  it('lists upcoming sessions from GET /api/admin/sessions', async () => {
    get.mockResolvedValueOnce({ data: { data: [row], total: 1 } })

    await expect(fetchUpcomingSessions()).resolves.toEqual([row])
    expect(get).toHaveBeenCalledWith('/api/admin/sessions', { params: { when: 'upcoming', per_page: 100 }, signal: undefined })
  })

  it('asks for past sessions when told to, and returns the whole page', async () => {
    const body = { data: [row], total: 40, current_page: 1 }
    get.mockResolvedValueOnce({ data: body })

    await expect(fetchSessions('past')).resolves.toEqual(body)
    expect(get).toHaveBeenCalledWith('/api/admin/sessions', expect.objectContaining({ params: { when: 'past', per_page: 100 } }))
  })

  it('refuses a response that is not a list, such as a web server’s error page', async () => {
    get.mockResolvedValueOnce({ data: '<html>Bad gateway</html>' })

    await expect(fetchSessions()).rejects.toThrow('Unexpected response')
  })

  it('loads the courses a session can be scheduled for from GET /api/admin/session-courses', async () => {
    get.mockResolvedValueOnce({ data: { data: [{ id: 'c1', title: 'Data Analysis', start_date: null }] } })

    await expect(fetchCoursesForSession()).resolves.toEqual([{ id: 'c1', title: 'Data Analysis', start_date: null }])
    expect(get).toHaveBeenCalledWith('/api/admin/session-courses', { signal: undefined })
  })

  it('refuses a course list that is not a list', async () => {
    get.mockResolvedValueOnce({ data: {} })

    await expect(fetchCoursesForSession()).rejects.toThrow('Unexpected response')
  })

  it('schedules with POST /api/admin/sessions and returns the session', async () => {
    post.mockResolvedValueOnce({ data: { data: row } })
    const payload = { course_id: 'c1', title: 'Live Q&A', meeting_link: 'https://meet.example.com/x', scheduled_at: '2030-03-04T10:00:00.000Z', duration_minutes: 90 }

    await expect(createSession(payload)).resolves.toEqual(row)
    expect(post).toHaveBeenCalledWith('/api/admin/sessions', payload)
  })

  it('changes a session with PUT /api/admin/sessions/{id}, sending only what it is given', async () => {
    put.mockResolvedValueOnce({ data: { data: row } })

    await expect(updateSession('s1', { title: 'Renamed' })).resolves.toEqual(row)
    expect(put).toHaveBeenCalledWith('/api/admin/sessions/s1', { title: 'Renamed' })
  })

  it('cancels by setting the status; a session is never deleted', async () => {
    put.mockResolvedValueOnce({ data: { data: { ...row, status: 'cancelled' } } })

    await cancelSession('s1')

    expect(put).toHaveBeenCalledWith('/api/admin/sessions/s1', { status: 'cancelled' })
  })
})
