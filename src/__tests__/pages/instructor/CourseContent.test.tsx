import { describe, it, expect, vi, beforeEach } from 'vitest'
import { act, fireEvent, render, screen, within } from '@testing-library/react'
import { AxiosError, type AxiosResponse } from 'axios'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import apiClient from '@/services/apiClient'
import type { CurriculumLesson, CurriculumModule, CurriculumOutline } from '@/services/curriculum'
import { CourseContent } from '@/pages/instructor/CourseContent'

// The instructor's modules and lessons editor (#68).

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }))

const api = {
  get: vi.mocked(apiClient.get),
  post: vi.mocked(apiClient.post),
  put: vi.mocked(apiClient.put),
  delete: vi.mocked(apiClient.delete),
}

const course = {
  id: 'c9',
  title: 'Web Development Foundations',
  slug: 'web',
  short_description: null,
  description: null,
  thumbnail_url: null,
  status: 'published',
  start_date: null,
  end_date: null,
  modules_count: 2,
  students_count: 42,
  assignment: null,
  price: 100,
  currency: 'GHS',
  max_students: null,
}

const lesson = (id: string, moduleId: string, title: string, published: boolean, modulePublished: boolean): CurriculumLesson => ({
  id,
  module_id: moduleId,
  title,
  description: null,
  content: `<p>${title}</p>`,
  video_url: null,
  video_title: null,
  published,
  visible_to_students: published && modulePublished,
  position: 1,
  updated_at: null,
})

const module = (id: string, title: string, published: boolean, lessons: CurriculumLesson[]): CurriculumModule => ({
  id,
  title,
  description: null,
  published,
  position: 1,
  lessons,
})

const outline = (modules: CurriculumModule[]): { data: { data: CurriculumOutline } } => ({ data: { data: { course_id: 'c9', modules } } })

const layout = module('m1', 'Layout', true, [lesson('l1', 'm1', 'The box model', true, true), lesson('l2', 'm1', 'CSS Grid basics', false, true)])
const responsive = module('m2', 'Responsive design', false, [lesson('l3', 'm2', 'Fluid type', true, false)])

const renderPage = () =>
  render(
    <MemoryRouter initialEntries={['/instructor/courses/c9/curriculum']} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Routes>
        <Route path="/instructor/courses/:id/curriculum" element={<CourseContent />} />
      </Routes>
    </MemoryRouter>
  )

describe('Instructor modules and lessons', () => {
  beforeEach(() => {
    api.get.mockReset()
    api.post.mockReset()
    api.put.mockReset()
    api.delete.mockReset()
    api.get.mockImplementation(async (url: string) => {
      if (url === '/api/instructor/courses/c9') return { data: { data: course } }
      if (url === '/api/courses/c9/modules') return outline([layout, responsive])
      throw new Error(`Unexpected ${url}`)
    })
  })

  it('shows the saved outline with each module’s status and opens the first lesson', async () => {
    renderPage()

    expect(await screen.findByRole('heading', { level: 1, name: 'Web Development Foundations' })).toBeInTheDocument()
    expect(screen.getByText('2 modules, 3 lessons, 42 students.')).toBeInTheDocument()

    const first = screen.getByRole('listitem', { name: 'Layout' })
    expect(within(first).getAllByText('Published')[0]).toBeInTheDocument()
    expect(within(first).getByRole('button', { name: '1.2 CSS Grid basics' })).toBeInTheDocument()
    expect(within(screen.getByRole('listitem', { name: 'Responsive design' })).getAllByText('Draft')[0]).toBeInTheDocument()

    const editor = screen.getByRole('region', { name: 'Lesson 1.1' })
    expect(within(editor).getByLabelText('Lesson title')).toHaveValue('The box model')
    expect(screen.getByRole('link', { name: 'Course details and materials' })).toHaveAttribute('href', '/instructor/courses/c9/edit')
  })

  it('adds a module, which starts as a draft', async () => {
    api.post.mockResolvedValue(outline([layout, responsive, module('m3', 'Accessibility', false, [])]))
    renderPage()

    fireEvent.click(await screen.findByRole('button', { name: '+ Module' }))
    const form = screen.getByRole('form', { name: 'Module title' })
    fireEvent.change(within(form).getByLabelText('Module title'), { target: { value: 'Accessibility' } })
    await act(async () => {
      fireEvent.click(within(form).getByRole('button', { name: 'Add module' }))
    })

    expect(api.post).toHaveBeenCalledWith('/api/courses/c9/modules', { title: 'Accessibility' })
    expect(within(screen.getByRole('listitem', { name: 'Accessibility' })).getByText('Draft')).toBeInTheDocument()
    expect(screen.queryByRole('form', { name: 'Module title' })).not.toBeInTheDocument()
  })

  it('publishes a draft lesson with its edits', async () => {
    const published = module('m1', 'Layout', true, [layout.lessons[0], { ...layout.lessons[1], title: 'Grid', published: true, visible_to_students: true }])
    api.put.mockResolvedValue(outline([published, responsive]))
    renderPage()

    fireEvent.click(await screen.findByRole('button', { name: '1.2 CSS Grid basics' }))
    const editor = screen.getByRole('region', { name: 'Lesson 1.2' })
    expect(within(editor).getByText('Draft')).toBeInTheDocument()
    fireEvent.change(within(editor).getByLabelText('Lesson title'), { target: { value: 'Grid' } })
    expect(within(editor).getByRole('status')).toHaveTextContent('Unsaved changes')

    await act(async () => {
      fireEvent.click(within(editor).getByRole('button', { name: 'Publish lesson' }))
    })

    expect(api.put).toHaveBeenCalledWith('/api/courses/c9/lessons/l2', { title: 'Grid', description: null, content: '<p>CSS Grid basics</p>', video_url: null, video_title: null, published: true })
    expect(within(editor).getByRole('status')).toHaveTextContent('Saved')
    expect(within(editor).getByRole('button', { name: 'Unpublish' })).toBeInTheDocument()
  })

  it('saves a YouTube video and its title with the lesson, in the one form the server keeps', async () => {
    api.put.mockResolvedValue(outline([layout, responsive]))
    renderPage()

    fireEvent.click(await screen.findByRole('button', { name: '1.2 CSS Grid basics' }))
    const editor = screen.getByRole('region', { name: 'Lesson 1.2' })
    expect(within(editor).getByRole('toolbar', { name: 'Formatting' })).toBeInTheDocument()
    fireEvent.change(within(editor).getByLabelText('YouTube link'), { target: { value: 'https://youtu.be/dQw4w9WgXcQ?t=5' } })
    fireEvent.change(within(editor).getByLabelText('Video title'), { target: { value: ' Grid in ten minutes ' } })
    expect(within(editor).getByTitle('Grid in ten minutes')).toHaveAttribute('src', 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ?rel=0')

    await act(async () => {
      fireEvent.click(within(editor).getByRole('button', { name: 'Save draft' }))
    })

    expect(api.put).toHaveBeenCalledWith('/api/courses/c9/lessons/l2', {
      title: 'CSS Grid basics',
      description: null,
      content: '<p>CSS Grid basics</p>',
      video_url: 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
      video_title: 'Grid in ten minutes',
    })
  })

  it('will not save a video link that is not from YouTube', async () => {
    renderPage()

    fireEvent.click(await screen.findByRole('button', { name: '1.2 CSS Grid basics' }))
    const editor = screen.getByRole('region', { name: 'Lesson 1.2' })
    fireEvent.change(within(editor).getByLabelText('YouTube link'), { target: { value: 'https://vimeo.com/123' } })

    expect(within(editor).getByRole('alert')).toHaveTextContent('not a YouTube link')
    expect(within(editor).getByRole('button', { name: 'Save draft' })).toBeDisabled()
    expect(within(editor).getByRole('button', { name: 'Publish lesson' })).toBeDisabled()
    expect(document.querySelector('iframe')).toBeNull()
  })

  it('shows a saved video, and a lesson with none shows no player', async () => {
    const withVideo = { ...layout.lessons[0], video_url: 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', video_title: 'Box model basics' }
    api.get.mockImplementation(async (url: string) => {
      if (url === '/api/instructor/courses/c9') return { data: { data: course } }
      if (url === '/api/courses/c9/modules') return outline([module('m1', 'Layout', true, [withVideo, layout.lessons[1]]), responsive])
      throw new Error(`Unexpected ${url}`)
    })
    renderPage()

    const first = await screen.findByRole('region', { name: 'Lesson 1.1' })
    expect(within(first).getByLabelText('YouTube link')).toHaveValue('https://www.youtube.com/watch?v=dQw4w9WgXcQ')
    expect(within(first).getByLabelText('Video title')).toHaveValue('Box model basics')
    // Unchanged from what the server sent: nothing to save.
    expect(within(first).getByRole('button', { name: 'Save changes' })).toBeDisabled()

    fireEvent.click(screen.getByRole('button', { name: '1.2 CSS Grid basics' }))
    expect(document.querySelector('iframe')).toBeNull()
  })

  it('says why a published lesson is still hidden from students', async () => {
    renderPage()

    fireEvent.click(await screen.findByRole('button', { name: '2.1 Fluid type' }))
    const settings = screen.getByRole('region', { name: 'Lesson settings' })
    expect(settings).toHaveTextContent('Module “Responsive design” is still a draft')
  })

  it('moves a module and sends the full new order', async () => {
    api.put.mockResolvedValue(outline([responsive, layout]))
    renderPage()

    const button = await screen.findByRole('button', { name: 'Move Responsive design up' })
    await act(async () => {
      fireEvent.click(button)
    })

    expect(api.put).toHaveBeenCalledWith('/api/courses/c9/modules/order', { ids: ['m2', 'm1'] })
    const names = screen.getAllByRole('heading', { level: 3 }).map((heading) => heading.textContent)
    expect(names).toEqual(['Responsive design', 'Layout'])
  })

  it('removes a lesson only after confirming, and says progress is kept', async () => {
    api.delete.mockResolvedValue(outline([module('m1', 'Layout', true, [layout.lessons[1]]), responsive]))
    renderPage()

    const editor = await screen.findByRole('region', { name: 'Lesson 1.1' })
    fireEvent.click(within(editor).getByRole('button', { name: 'Remove lesson' }))
    expect(editor).toHaveTextContent('Student progress is kept.')
    expect(api.delete).not.toHaveBeenCalled()

    await act(async () => {
      fireEvent.click(within(editor).getAllByRole('button', { name: 'Remove lesson' })[0])
    })

    expect(api.delete).toHaveBeenCalledWith('/api/courses/c9/lessons/l1')
    expect(screen.queryByRole('button', { name: /The box model/ })).not.toBeInTheDocument()
    expect(screen.getByText('Choose a lesson to edit it, or add one to a module.')).toBeInTheDocument()
  })

  it('shows the server’s reason when a change is refused', async () => {
    const refusal = { status: 403, data: { message: 'You are not assigned to teach this course.' } } as AxiosResponse
    api.put.mockRejectedValue(new AxiosError('Forbidden', 'ERR_BAD_REQUEST', undefined, undefined, refusal))
    renderPage()

    const button = await screen.findByRole('button', { name: 'Unpublish Layout' })
    await act(async () => {
      fireEvent.click(button)
    })

    expect(screen.getByRole('alert')).toHaveTextContent('You are not assigned to teach this course.')
  })

  it('refuses a course the instructor does not teach instead of loading forever', async () => {
    const refusal = { status: 403, data: { message: 'You are not assigned to teach this course.' } } as AxiosResponse
    api.get.mockRejectedValue(new AxiosError('Forbidden', 'ERR_BAD_REQUEST', undefined, undefined, refusal))
    renderPage()

    expect(await screen.findByRole('alert')).toHaveTextContent('You are not assigned to teach this course.')
    expect(screen.getByRole('link', { name: 'Back to my courses' })).toHaveAttribute('href', '/instructor/courses')
  })
})
