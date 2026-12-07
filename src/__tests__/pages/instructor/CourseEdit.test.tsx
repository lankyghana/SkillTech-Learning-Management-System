import { describe, it, expect, vi, beforeEach } from 'vitest'
import { fireEvent, render, screen, within } from '@testing-library/react'
import { AxiosError, type AxiosResponse } from 'axios'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { CourseEdit } from '@/pages/instructor/CourseEdit'
import apiClient from '@/services/apiClient'
import type { CourseMaterial } from '@/services/courseMaterials'

// The instructor course page (#67): permitted course fields, administrator-only fields shown
// read-only, and learning materials.

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn(), put: vi.fn(), post: vi.fn(), delete: vi.fn() } }))

const get = vi.mocked(apiClient.get)
const put = vi.mocked(apiClient.put)
const post = vi.mocked(apiClient.post)
const del = vi.mocked(apiClient.delete)

const course = {
  id: 'c9',
  title: 'Web Development Foundations',
  slug: 'web-development-foundations',
  short_description: 'Build real pages.',
  description: 'A practical first course.',
  thumbnail_url: null,
  status: 'published',
  start_date: '2026-09-01T00:00:00Z',
  end_date: null,
  modules_count: 4,
  students_count: 42,
  assignment: null,
  price: 1200,
  currency: 'GHS',
  max_students: null,
}

const material = (overrides: Partial<CourseMaterial>): CourseMaterial => ({
  id: 'm1',
  course_id: 'c9',
  title: 'Grid cheatsheet',
  description: null,
  type: 'file',
  published: true,
  position: 1,
  file_name: 'grid-cheatsheet.pdf',
  file_extension: 'pdf',
  size_bytes: 943718,
  url: 'https://api.test/signed',
  updated_at: null,
  ...overrides,
})

let materials: CourseMaterial[] = []

const respond = () =>
  get.mockImplementation(async (url: string) => {
    if (url === '/api/instructor/courses/c9') return { data: { data: course } }
    if (url === '/api/courses/c9/materials') return { data: { data: materials } }
    throw new Error(`Unexpected ${url}`)
  })

const refusal = (status: number, data: Record<string, unknown>) =>
  new AxiosError('Request failed', 'ERR_BAD_REQUEST', undefined, undefined, { status, data } as AxiosResponse)

const renderPage = () =>
  render(
    <MemoryRouter initialEntries={['/instructor/courses/c9/edit']} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Routes>
        <Route path="/instructor/courses/:id/edit" element={<CourseEdit />} />
      </Routes>
    </MemoryRouter>
  )

const file = (name: string, size = 1000) => {
  const f = new File(['%PDF'], name, { type: 'application/pdf' })
  Object.defineProperty(f, 'size', { value: size })
  return f
}

describe('Instructor course page', () => {
  beforeEach(() => {
    get.mockReset()
    put.mockReset()
    post.mockReset()
    del.mockReset()
    materials = []
    respond()
  })

  it('loads the course through the instructor scope, not the public catalogue', async () => {
    get.mockReturnValue(new Promise(() => {}) as never)
    renderPage()

    expect(get.mock.calls[0][0]).toBe('/api/instructor/courses/c9')
    expect(screen.getByText('Loading course details…')).toBeInTheDocument()
  })

  it('shows the refusal for a course the instructor does not teach, instead of loading forever', async () => {
    get.mockRejectedValue(refusal(403, { message: 'You are not assigned to teach this course.' }))
    renderPage()

    expect(await screen.findByRole('alert')).toHaveTextContent('You are not assigned to teach this course.')
    expect(screen.getByRole('link', { name: 'Back to my courses' })).toHaveAttribute('href', '/instructor/courses')
    expect(screen.queryByText('Loading course details…')).not.toBeInTheDocument()
  })

  it('saves only the fields an instructor may change, and shows the rest read-only', async () => {
    put.mockResolvedValue({ data: {} })
    renderPage()

    expect(await screen.findByRole('heading', { level: 1, name: 'Web Development Foundations' })).toBeInTheDocument()
    const admin = screen.getByRole('region', { name: /set by administrators/i })
    expect(admin).toHaveTextContent(/GHS\s*1,200/)
    expect(admin).toHaveTextContent('1 Sep 2026')
    expect(within(admin).queryByRole('textbox')).not.toBeInTheDocument()

    fireEvent.change(screen.getByLabelText('Course title'), { target: { value: 'Web Foundations' } })
    fireEvent.click(screen.getByRole('button', { name: 'Save details' }))

    expect(await screen.findByText('Saved')).toBeInTheDocument()
    expect(put).toHaveBeenCalledWith('/api/courses/c9', {
      title: 'Web Foundations',
      short_description: 'Build real pages.',
      description: 'A practical first course.',
    })
    expect(screen.getByRole('heading', { level: 1, name: 'Web Foundations' })).toBeInTheDocument()
  })

  it('shows the server’s refusal when saving fails', async () => {
    put.mockRejectedValue(refusal(403, { message: 'Only an administrator can change price.', code: 'ADMIN_ONLY_FIELDS' }))
    renderPage()

    fireEvent.click(await screen.findByRole('button', { name: 'Save details' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('Only an administrator can change price.')
  })

  it('lists materials in order with their type, size and visibility', async () => {
    materials = [material({}), material({ id: 'm2', title: 'MDN Grid guide', type: 'link', url: 'https://developer.mozilla.org/grid', published: false, file_name: null, file_extension: null, size_bytes: null })]
    renderPage()

    const list = await screen.findByRole('list', { name: /order students see them/i })
    const [first, second] = within(list).getAllByRole('listitem')
    expect(first).toHaveTextContent('Grid cheatsheet')
    expect(first).toHaveTextContent('grid-cheatsheet.pdf, PDF, 922 KB')
    expect(first).toHaveTextContent('Published')
    expect(second).toHaveTextContent('Link, developer.mozilla.org')
    expect(second).toHaveTextContent('Draft')
    expect(screen.getByText('1 of 2 visible to students')).toBeInTheDocument()
    expect(within(first).getByRole('button', { name: /move grid cheatsheet up/i })).toBeDisabled()
  })

  it('uploads a file as a draft unless published straight away', async () => {
    post.mockResolvedValue({ data: { data: material({ id: 'm3', title: 'Week 1 slides', published: false }) } })
    renderPage()

    fireEvent.click(await screen.findByRole('button', { name: '+ Add file or link' }))
    const form = screen.getByRole('form', { name: 'Add material' })
    fireEvent.change(within(form).getByLabelText('Title'), { target: { value: 'Week 1 slides' } })
    fireEvent.change(within(form).getByLabelText('File'), { target: { files: [file('slides.pdf')] } })
    fireEvent.click(within(form).getByRole('button', { name: 'Add material' }))

    expect(await screen.findByRole('listitem', { name: 'Week 1 slides' })).toHaveTextContent('Draft')
    const [url, body] = post.mock.calls[0] as [string, FormData]
    expect(url).toBe('/api/courses/c9/materials')
    expect(body.get('title')).toBe('Week 1 slides')
    expect(body.get('published')).toBe('0')
    expect((body.get('file') as File).name).toBe('slides.pdf')
  })

  it('stops a disallowed or oversized file before uploading it', async () => {
    renderPage()

    fireEvent.click(await screen.findByRole('button', { name: '+ Add file or link' }))
    const form = screen.getByRole('form', { name: 'Add material' })
    fireEvent.change(within(form).getByLabelText('Title'), { target: { value: 'Script' } })
    fireEvent.change(within(form).getByLabelText('File'), { target: { files: [file('run.php')] } })
    fireEvent.click(within(form).getByRole('button', { name: 'Add material' }))
    expect(within(form).getByRole('alert')).toHaveTextContent('This type of file is not accepted.')

    fireEvent.change(within(form).getByLabelText('File'), { target: { files: [file('huge.pdf', 11 * 1024 * 1024)] } })
    fireEvent.click(within(form).getByRole('button', { name: 'Add material' }))
    expect(within(form).getByRole('alert')).toHaveTextContent('The file may be at most 10 MB.')
    expect(post).not.toHaveBeenCalled()
  })

  it('adds a link', async () => {
    post.mockResolvedValue({ data: { data: material({ id: 'm4', title: 'MDN', type: 'link', url: 'https://developer.mozilla.org' }) } })
    renderPage()

    fireEvent.click(await screen.findByRole('button', { name: '+ Add file or link' }))
    const form = screen.getByRole('form', { name: 'Add material' })
    fireEvent.click(within(form).getByRole('radio', { name: 'Link' }))
    fireEvent.change(within(form).getByLabelText('Title'), { target: { value: 'MDN' } })
    fireEvent.change(within(form).getByLabelText('Web address'), { target: { value: 'https://developer.mozilla.org' } })
    fireEvent.click(within(form).getByLabelText('Visible to students now'))
    fireEvent.click(within(form).getByRole('button', { name: 'Add material' }))

    expect(await screen.findByRole('listitem', { name: 'MDN' })).toBeInTheDocument()
    const body = post.mock.calls[0][1] as FormData
    expect(body.get('url')).toBe('https://developer.mozilla.org')
    expect(body.get('published')).toBe('1')
  })

  it('publishes, reorders and removes materials', async () => {
    materials = [material({}), material({ id: 'm2', title: 'Starter files', published: false })]
    put.mockImplementation(async (url: string) => {
      if (url === '/api/courses/c9/materials/m2') return { data: { data: material({ id: 'm2', title: 'Starter files', published: true }) } }
      if (url === '/api/courses/c9/materials/order') {
        return { data: { data: [material({ id: 'm2', title: 'Starter files', published: true }), material({})] } }
      }
      throw new Error(url)
    })
    del.mockResolvedValue({ data: null })
    renderPage()

    const starter = await screen.findByRole('listitem', { name: 'Starter files' })
    fireEvent.click(within(starter).getByRole('button', { name: 'Publish' }))
    expect(await within(starter).findByText('Published')).toBeInTheDocument()
    expect(put).toHaveBeenCalledWith('/api/courses/c9/materials/m2', { published: true })

    fireEvent.click(within(starter).getByRole('button', { name: /move starter files up/i }))
    expect(put).toHaveBeenCalledWith('/api/courses/c9/materials/order', { ids: ['m2', 'm1'] })
    await screen.findByText('2 of 2 visible to students')
    expect(within(screen.getByRole('list', { name: /order students see them/i })).getAllByRole('listitem')[0]).toHaveAccessibleName('Starter files')

    const grid = screen.getByRole('listitem', { name: 'Grid cheatsheet' })
    fireEvent.click(within(grid).getByRole('button', { name: 'Remove' }))
    fireEvent.click(within(grid).getByRole('button', { name: 'Remove' }))
    expect(await screen.findByText('1 of 1 visible to students')).toBeInTheDocument()
    expect(del).toHaveBeenCalledWith('/api/courses/c9/materials/m1')
  })

  it('puts the order back if saving it fails', async () => {
    materials = [material({}), material({ id: 'm2', title: 'Starter files' })]
    put.mockRejectedValue(refusal(422, { message: 'List every material of this course exactly once.' }))
    renderPage()

    const starter = await screen.findByRole('listitem', { name: 'Starter files' })
    fireEvent.click(within(starter).getByRole('button', { name: /move starter files up/i }))

    expect(await screen.findByRole('alert')).toHaveTextContent('List every material of this course exactly once.')
    expect(within(screen.getByRole('list', { name: /order students see them/i })).getAllByRole('listitem')[0]).toHaveAccessibleName('Grid cheatsheet')
  })
})
