import { fireEvent, render, screen } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { describe, it, expect, vi } from 'vitest'
import { LandingPage } from '@/pages/public/LandingPage'

vi.mock('@/hooks/useAuth', () => ({ useAuth: () => ({ user: null }) }))

const renderPage = () =>
  render(
    <MemoryRouter>
      <LandingPage />
    </MemoryRouter>
  )

describe('LandingPage', () => {
  it('renders the hero headline and the join call to action', () => {
    renderPage()

    expect(screen.getByRole('heading', { level: 1, name: /Build real tech/i })).toBeInTheDocument()
    const joins = screen.getAllByRole('link', { name: /Join a cohort/i })
    expect(joins.length).toBeGreaterThan(0)
    joins.forEach((link) => expect(link).toHaveAttribute('href', '/register'))
  })

  it('opens another audience panel when its label is clicked', () => {
    renderPage()

    const instructors = screen.getByRole('button', { name: /Instructors/i })
    expect(instructors).toHaveAttribute('aria-expanded', 'false')
    fireEvent.click(instructors)
    expect(instructors).toHaveAttribute('aria-expanded', 'true')
    expect(screen.getByRole('button', { name: /Learners/i })).toHaveAttribute('aria-expanded', 'false')
  })

  it('links every programme card to its catalog search', () => {
    renderPage()

    expect(screen.getByRole('link', { name: /^Web Development, GHS 600/i })).toHaveAttribute('href', '/courses?search=Web%20Development')
    expect(screen.getByRole('link', { name: /All programs/i })).toHaveAttribute('href', '/courses')
  })

  it('moves the active module and toggles FAQ answers', () => {
    renderPage()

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

  it('turns a programme card over on the first tap when there is no hover', () => {
    render(
      <MemoryRouter initialEntries={['/']}>
        <Routes>
          <Route path="/" element={<LandingPage />} />
          <Route path="/courses" element={<p>Catalog page</p>} />
        </Routes>
      </MemoryRouter>
    )

    const card = screen.getByRole('link', { name: /^Web Development, GHS 600/i })
    const flip = card.closest('.site-flip') as HTMLElement
    expect(flip.className).not.toContain('is-flipped')

    fireEvent.click(card)
    expect(flip.className).toContain('is-flipped')
    expect(screen.queryByText('Catalog page')).not.toBeInTheDocument()

    fireEvent.click(card)
    expect(screen.getByText('Catalog page')).toBeInTheDocument()
  })
})
