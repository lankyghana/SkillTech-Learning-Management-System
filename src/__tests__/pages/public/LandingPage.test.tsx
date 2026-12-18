import { fireEvent, render, screen } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { beforeEach, describe, it, expect, vi } from 'vitest'
import { LandingPage } from '@/pages/public/LandingPage'

vi.mock('@/hooks/useAuth', () => ({ useAuth: () => ({ user: null }) }))

const { get } = vi.hoisted(() => ({ get: vi.fn() }))
vi.mock('@/services/apiClient', () => ({ default: { get } }))

const course = (over: Record<string, unknown>) => ({
  id: 'c1',
  title: 'Web Development',
  slug: 'web-development',
  status: 'published',
  price: 600,
  currency: 'GHS',
  duration_value: 2,
  duration_unit: 'months',
  thumbnail_url: null,
  ...over,
})

beforeEach(() => {
  // Unreachable server: the home page falls back to its five original tracks.
  get.mockReset()
  get.mockRejectedValue(new Error('offline'))
})

// The programme cards load after the first paint; wait for them so no update lands outside the test.
const renderPage = async () => {
  render(
    <MemoryRouter>
      <LandingPage />
    </MemoryRouter>
  )
  await screen.findByRole('link', { name: /All programs/i })
  await screen.findAllByRole('link', { name: /^[A-Za-z/ ]+, .*(GHS|\d)/ })
}

describe('LandingPage', () => {
  it('renders the hero headline and the join call to action', async () => {
    await renderPage()

    expect(screen.getByRole('heading', { level: 1, name: /Build real tech/i })).toBeInTheDocument()
    const joins = screen.getAllByRole('link', { name: /Join a cohort/i })
    expect(joins.length).toBeGreaterThan(0)
    joins.forEach((link) => expect(link).toHaveAttribute('href', '/register'))
  })

  it('opens another audience panel when its label is clicked', async () => {
    await renderPage()

    const instructors = screen.getByRole('button', { name: /Instructors/i })
    expect(instructors).toHaveAttribute('aria-expanded', 'false')
    fireEvent.click(instructors)
    expect(instructors).toHaveAttribute('aria-expanded', 'true')
    expect(screen.getByRole('button', { name: /Learners/i })).toHaveAttribute('aria-expanded', 'false')
  })

  it('links every fallback programme card to its catalog search when courses cannot load', async () => {
    await renderPage()

    expect(await screen.findByRole('link', { name: /^Web Development, GHS 600/i })).toHaveAttribute('href', '/courses?search=Web%20Development')
    expect(screen.getByRole('link', { name: /All programs/i })).toHaveAttribute('href', '/courses')
  })

  it('shows the published courses from the server, including ones added later', async () => {
    get.mockResolvedValue({
      data: {
        data: [
          course({ id: 'c9', title: 'Cyber Security', slug: 'cyber-security', price: 750 }),
          course({ id: 'c1' }),
          course({ id: 'c3', title: 'Hidden draft', slug: 'hidden-draft', status: 'draft' }),
        ],
      },
    })
    await renderPage()

    const fresh = await screen.findByRole('link', { name: /^Cyber Security, .*750/i })
    expect(fresh).toHaveAttribute('href', '/courses/cyber-security')
    expect(screen.getByRole('link', { name: /^Web Development, /i })).toHaveAttribute('href', '/courses/web-development')
    expect(screen.queryByRole('link', { name: /Hidden draft/i })).not.toBeInTheDocument()
    expect(screen.getByRole('heading', { name: /Two tracks, one weekly rhythm/i })).toBeInTheDocument()
    expect(get).toHaveBeenCalledWith('/api/courses', expect.objectContaining({ params: expect.objectContaining({ enrollable: true }) }))
  })

  it('moves the active module and toggles FAQ answers', async () => {
    await renderPage()

    const module3 = screen.getByRole('button', { name: /Technical interviews/i })
    fireEvent.click(module3)
    expect(module3).toHaveAttribute('aria-pressed', 'true')

    const first = screen.getByRole('button', { name: /When does the next cohort start/i })
    expect(first).toHaveAttribute('aria-expanded', 'true')
    const missed = screen.getByRole('button', { name: /What if I miss a class/i })
    fireEvent.click(missed)
    expect(missed).toHaveAttribute('aria-expanded', 'true')
    expect(first).toHaveAttribute('aria-expanded', 'false')
  })

  it('turns a programme card over on the first tap when there is no hover', async () => {
    render(
      <MemoryRouter initialEntries={['/']}>
        <Routes>
          <Route path="/" element={<LandingPage />} />
          <Route path="/courses" element={<p>Catalog page</p>} />
        </Routes>
      </MemoryRouter>
    )

    const card = await screen.findByRole('link', { name: /^Web Development, GHS 600/i })
    const flip = card.closest('.site-flip') as HTMLElement
    expect(flip.className).not.toContain('is-flipped')

    fireEvent.click(card)
    expect(flip.className).toContain('is-flipped')
    expect(screen.queryByText('Catalog page')).not.toBeInTheDocument()

    fireEvent.click(card)
    expect(screen.getByText('Catalog page')).toBeInTheDocument()
  })
})
