import apiClient from '@/services/apiClient'
import { assignmentsService } from '@/services/assignments'

// Issue #103: pins each assignment call to its Laravel route (backend/routes/api.php).

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn() } }))

const get = vi.mocked(apiClient.get)
const post = vi.mocked(apiClient.post)
const put = vi.mocked(apiClient.put)

beforeEach(() => {
  get.mockReset()
  post.mockReset()
  put.mockReset()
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
  it('moves an assignment through its lifecycle with the lifecycle routes', async () => {
    post.mockResolvedValue({ data: { id: 'a1' } })

    await assignmentsService.publishAssignment('a1')
    await assignmentsService.closeAssignment('a1')
    await assignmentsService.archiveAssignment('a1')

    expect(post.mock.calls.map((call) => call[0])).toEqual(['/api/assignments/a1/publish', '/api/assignments/a1/close', '/api/assignments/a1/archive'])
  })

  it('updates with PUT /api/assignments/{id}, sending only what was given', async () => {
    put.mockResolvedValueOnce({ data: { id: 'a1' } })

    await assignmentsService.updateAssignment('a1', { title: 'New title' })

    expect(put).toHaveBeenCalledWith('/api/assignments/a1', { title: 'New title' })
  })

  it('lists archived work, missing work, and releases grades', async () => {
    get.mockResolvedValue({ data: [] })
    post.mockResolvedValue({ data: {} })

    await assignmentsService.listArchived()
    await assignmentsService.listMissing('a1')
    await assignmentsService.releaseGrade('s1')
    await assignmentsService.releaseAllGrades('a1')

    expect(get.mock.calls.map((call) => call[0])).toEqual(['/api/assignments?status=archived', '/api/assignments/a1/missing'])
    expect(post.mock.calls.map((call) => call[0])).toEqual(['/api/submissions/s1/grade/release', '/api/assignments/a1/grades/release'])
  })

  it('asks for a grade to be released as it is saved', async () => {
    post.mockResolvedValueOnce({ data: { score: 9 } })

    await assignmentsService.gradeSubmission('s1', { score: 9, release: true })

    expect(post).toHaveBeenCalledWith('/api/submissions/s1/grade', { score: 9, release: true })
  })
})
