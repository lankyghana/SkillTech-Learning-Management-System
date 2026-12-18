import { beforeEach, describe, expect, it, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { CourseDetails } from '@/pages/public/CourseDetails'
import apiClient from '@/services/apiClient'

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn() } }))
const get = vi.mocked(apiClient.get)

const course = (over: Record<string, unknown>) => ({
  id: 'c1', title: 'Web Development', slug: 'web-development', short_description: null, description: '',
  price: 100, currency: 'GHS', status: 'published', start_date: '2030-01-01T09:00:00Z', ...over,
})

const renderPage = (data: Record<string, unknown>) => {
  get.mockImplementation(async (url: string) => ({ data: url.includes('/curriculum') ? { modules: [] } : course(data) }) as never)
  return render(
    <MemoryRouter initialEntries={['/courses/web-development']} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Routes>
        <Route path="/courses/:slug" element={<CourseDetails />} />
      </Routes>
    </MemoryRouter>
  )
}

describe('published course page: description', () => {
  beforeEach(() => {
    get.mockReset()
    delete (window as unknown as { __pwned?: number }).__pwned
  })

  it('shows the formatting an administrator wrote', async () => {
    const { container } = renderPage({
      description: '<h2>What you will build</h2><p>Real <strong>projects</strong> with <em>mentors</em>.</p><ul><li>An API</li><li>A site</li></ul><ol><li>Plan</li><li>Ship</li></ol>',
    })

    const about = await screen.findByRole('heading', { name: 'About this course' })
    const body = (about.parentElement as HTMLElement).querySelector('.rich-text') as HTMLElement
    expect(body.querySelector('h2')).toHaveTextContent('What you will build')
    expect(body.querySelector('strong')).toHaveTextContent('projects')
    expect(body.querySelector('em')).toHaveTextContent('mentors')
    expect(body.querySelectorAll('ul > li')).toHaveLength(2)
    expect(body.querySelectorAll('ol > li')).toHaveLength(2)
    // The top of the page shows a short plain line, never raw tags.
    expect(container.innerHTML).not.toContain('&lt;strong&gt;')
  })

  it('never runs script or handlers stored in a description', async () => {
    const { container } = renderPage({
      description: '<p>Safe words</p><script>window.__pwned = 1</script><img src=x onerror="window.__pwned = 1"><a href="javascript:window.__pwned=1">link</a>',
    })

    await screen.findByRole('heading', { name: 'About this course' })
    expect(container.querySelector('.rich-text script, .rich-text img, .rich-text a, .rich-text iframe')).toBeNull()
    expect(container.querySelector('[onerror], [onclick], [href^="javascript"]')).toBeNull()
    expect((window as unknown as { __pwned?: number }).__pwned).toBeUndefined()
  })

  it('still shows a description written before the editor existed', async () => {
    renderPage({ description: 'First paragraph.\n\nSecond <one> & last.' })

    const about = await screen.findByRole('heading', { name: 'About this course' })
    const paragraphs = (about.parentElement as HTMLElement).querySelectorAll('.rich-text p')
    expect(paragraphs).toHaveLength(2)
    expect(paragraphs[1]).toHaveTextContent('Second <one> & last.')
  })

  it('leaves the section out when there is no description', async () => {
    renderPage({ description: '<p></p>' })

    await screen.findByRole('heading', { name: /web development|web/i, level: 1 })
    expect(screen.queryByRole('heading', { name: 'About this course' })).toBeNull()
  })

  it('uses the short description for the summary line when there is one', async () => {
    renderPage({ short_description: 'Ten weeks, live.', description: '<p>Long text</p>' })

    expect((await screen.findAllByText('Ten weeks, live.')).length).toBeGreaterThan(0)
    expect(screen.queryByText('Long text', { selector: 'p.text-slate-600' })).toBeNull()
  })
})
