import { fireEvent, render, screen } from '@testing-library/react'
import StudentResults from '@/pages/student/Results'
import { getStudentResults, type StudentCourseResults } from '@/services/studentResults'

vi.mock('@/services/studentResults', () => ({ getStudentResults: vi.fn() }))

const getResults = vi.mocked(getStudentResults)

const courseResults: StudentCourseResults[] = [{
  course_id: 'course-1',
  course_title: 'Web Development',
  results: [
    { id: 'grade-1', type: 'assignment', title: 'Accessible page', score: '82.00', max_score: '100.00', feedback: 'Good reasoning.', released_at: '2026-12-08T12:00:00Z' },
    {
      id: 'grade-2', type: 'quiz', title: 'HTML quiz', score: '8.00', max_score: '10.00', feedback: 'Review semantic elements.', released_at: '2026-12-08T12:00:00Z',
      questions: [{ question_id: 'question-1', prompt: 'Which element is a page heading?', score: '2.00', max_score: '2.00', is_correct: true, feedback: 'Correct.' }],
    },
  ],
}]

describe('Student results', () => {
  beforeEach(() => getResults.mockReset())

  it('shows course results, grade feedback, and quiz question outcomes', async () => {
    getResults.mockResolvedValue(courseResults)
    render(<StudentResults />)

    expect(await screen.findByRole('heading', { name: 'Web Development' })).toBeInTheDocument()
    expect(screen.getByText('82.00 / 100.00')).toBeInTheDocument()
    expect(screen.getByText('Good reasoning.')).toBeInTheDocument()
    expect(screen.getByText('Review semantic elements.')).toBeInTheDocument()
    fireEvent.click(screen.getByText('Question results'))
    expect(screen.getByText('Which element is a page heading?')).toBeInTheDocument()
    expect(screen.getByText('Correct.')).toBeInTheDocument()
  })

  it('shows an empty state when no released results are available', async () => {
    getResults.mockResolvedValue([])
    render(<StudentResults />)

    expect(await screen.findByText('No released results yet.')).toBeInTheDocument()
  })

})
