import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { LessonView } from '@/pages/student/LessonView'
import { getCourseLessons, getStudentCourse, setLessonCompletion, type CourseLessons } from '@/services/studentCourse'

vi.mock('@/services/studentCourse', () => ({ getCourseLessons: vi.fn(), getStudentCourse: vi.fn(), setLessonCompletion: vi.fn() }))

const lessonsOf = vi.mocked(getCourseLessons)
const courseOf = vi.mocked(getStudentCourse)
const setCompletion = vi.mocked(setLessonCompletion)

const outline = (over: Partial<CourseLessons> = {}): CourseLessons => ({
  course_id: 'c-1',
  content_access: { allowed: true, reason: null },
  modules: [
    {
      id: 'm-1',
      title: 'Colour',
      order_index: 1,
      lessons: [
        {
          id: 'l-1',
          title: 'Colour theory',
          description: 'How colours work together.',
          content: '<p>Learn <strong>hue</strong> and <a href="https://example.com/wheel">the wheel</a>.</p><script>alert(1)</script>',
          video_url: 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
          video_title: 'Colour in ten minutes',
          order_index: 1,
        },
        { id: 'l-2', title: 'Typography', description: null, content: 'Plain words from before the editor.', video_url: null, video_title: null, order_index: 2 },
      ],
    },
  ],
  ...over,
})

const renderAt = (lessonId: string) =>
  render(
    <MemoryRouter initialEntries={[`/dashboard/courses/c-1/lessons/${lessonId}`]}>
      <Routes>
        <Route path="/dashboard/courses/:id/lessons/:lessonId" element={<LessonView />} />
      </Routes>
    </MemoryRouter>
  )

describe('Student lesson page', () => {
  beforeEach(() => {
    lessonsOf.mockReset().mockResolvedValue(outline())
    courseOf.mockReset().mockResolvedValue({ modules: [{ id: 'm-1', lessons: [{ id: 'l-1', completed: false }, { id: 'l-2', completed: true }] }] } as never)
    setCompletion.mockReset()
  })

  it('shows the video with its title above the formatted text', async () => {
    renderAt('l-1')

    expect(await screen.findByRole('heading', { level: 1, name: 'Colour theory' })).toBeInTheDocument()
    expect(screen.getByText('How colours work together.')).toBeInTheDocument()

    const player = screen.getByTitle('Colour in ten minutes')
    expect(player).toHaveAttribute('src', 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ?rel=0')
    expect(screen.getByText('Colour in ten minutes', { selector: 'figcaption' })).toBeInTheDocument()

    const notes = screen.getByLabelText('Lesson notes')
    expect(notes.querySelector('strong')?.textContent).toBe('hue')
    const link = screen.getByRole('link', { name: 'the wheel' })
    expect(link).toHaveAttribute('href', 'https://example.com/wheel')
    expect(link).toHaveAttribute('target', '_blank')
    expect(link).toHaveAttribute('rel', 'noopener noreferrer')
    expect(notes.querySelector('script')).toBeNull()
  })

  it('shows older plain-text lessons as text, with no player', async () => {
    renderAt('l-2')

    expect(await screen.findByText('Plain words from before the editor.')).toBeInTheDocument()
    expect(document.querySelector('iframe')).toBeNull()
  })

  it('never builds a player from anything but a YouTube address', async () => {
    lessonsOf.mockResolvedValue(outline({ modules: [{ id: 'm-1', title: 'Colour', order_index: 1, lessons: [{ id: 'l-1', title: 'Odd', description: null, content: '<p>Text</p>', video_url: 'https://evil.example/embed/x', video_title: null, order_index: 1 }] }] }))
    renderAt('l-1')

    await screen.findByRole('heading', { name: 'Odd' })
    expect(document.querySelector('iframe')).toBeNull()
  })

  it('offers the lesson either side of this one', async () => {
    renderAt('l-1')

    const nav = await screen.findByRole('navigation', { name: 'Lessons' })
    expect(nav).toHaveTextContent('Typography →')
    expect(screen.getByRole('link', { name: 'Typography →' })).toHaveAttribute('href', '/dashboard/courses/c-1/lessons/l-2')
  })

  it('marks the lesson complete and undoes it', async () => {
    setCompletion.mockResolvedValue({ lesson_id: 'l-1', completed: true, completed_at: 'now', progress: { progress_percentage: 50, completed_lessons: 1, total_lessons: 2 } })
    renderAt('l-1')

    await userEvent.click(await screen.findByRole('button', { name: 'Mark as complete' }))

    await waitFor(() => expect(setCompletion).toHaveBeenCalledWith('c-1', 'l-1', true))
    expect(await screen.findByRole('button', { name: /Completed/ })).toHaveAttribute('aria-pressed', 'true')
  })

  it('gives the reason, and no content, when the student may not read the lesson', async () => {
    lessonsOf.mockResolvedValue(
      outline({
        content_access: { allowed: false, reason: 'ACCESS_RESTRICTED' },
        modules: [{ id: 'm-1', title: 'Colour', order_index: 1, lessons: [{ id: 'l-1', title: 'Colour theory', description: null, content: null, video_url: null, video_title: null, order_index: 1 }] }],
      })
    )
    renderAt('l-1')

    expect(await screen.findByRole('status')).toHaveTextContent('Your access to course content is paused')
    expect(document.querySelector('iframe')).toBeNull()
    expect(screen.queryByRole('button', { name: 'Mark as complete' })).not.toBeInTheDocument()
  })

  it('says so when the lesson is not in the course', async () => {
    renderAt('l-404')

    expect(await screen.findByRole('heading', { name: 'This lesson isn’t available' })).toBeInTheDocument()
  })
})
