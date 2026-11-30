import apiClient from '@/services/apiClient'
import { assignmentsService } from '@/services/assignments'

// Issue #103: pins each assignment call to its Laravel route (backend/routes/api.php).

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn(), post: vi.fn() } }))

const get = vi.mocked(apiClient.get)
const post = vi.mocked(apiClient.post)

beforeEach(() => {
  get.mockReset()
  post.mockReset()
})

describe('assignmentsService', () => {
  it('loads a student’s assignments from GET /api/student/assignments', async () => {
    get.mockResolvedValueOnce({ data: [{ id: 'a1' }] })

    const result = await assignmentsService.getAssignments()

    expect(get).toHaveBeenCalledWith('/api/student/assignments')
    expect(result).toEqual({ data: [{ id: 'a1' }] })
  })

  it('lists an instructor’s own assignments from GET /api/assignments?mine_only=1', async () => {
    get.mockResolvedValueOnce({ data: [{ id: 'a1' }] })

    await expect(assignmentsService.listAssignments({ mineOnly: true })).resolves.toEqual([{ id: 'a1' }])
    expect(get).toHaveBeenCalledWith('/api/assignments?mine_only=1')
  })

  it('creates an assignment with POST /api/assignments', async () => {
    post.mockResolvedValueOnce({ data: { id: 'a1' } })

    await assignmentsService.createAssignment({ title: 'Essay', instructions: 'Write 300 words', due_at: '2026-12-01T10:00' })

    expect(post).toHaveBeenCalledWith('/api/assignments', {
      title: 'Essay',
      instructions: 'Write 300 words',
      due_at: '2026-12-01T10:00',
    })
  })

  it('loads submissions from GET /api/assignments/{id}/submissions', async () => {
    get.mockResolvedValueOnce({ data: [{ id: 's1' }] })

    await expect(assignmentsService.listSubmissionsForAssignment('a1')).resolves.toEqual([{ id: 's1' }])
    expect(get).toHaveBeenCalledWith('/api/assignments/a1/submissions')
  })

  it('grades with POST /api/submissions/{id}/grade using the API’s field names', async () => {
    post.mockResolvedValueOnce({ data: { score: 85 } })

    await assignmentsService.gradeSubmission('s1', { score: 85, maxScore: 100, feedback: 'Good work' })

    expect(post).toHaveBeenCalledWith('/api/submissions/s1/grade', { score: 85, max_score: 100, feedback: 'Good work' })
  })
})
