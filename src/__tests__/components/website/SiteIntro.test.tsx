import { act, fireEvent, render, screen } from '@testing-library/react'
import { afterEach, beforeEach, describe, it, expect, vi } from 'vitest'
import { INTRO_SEEN_KEY, SiteIntro } from '@/components/website/SiteIntro'

describe('SiteIntro welcome screen', () => {
  beforeEach(() => {
    window.sessionStorage.clear()
    vi.useFakeTimers()
  })
  afterEach(() => {
    vi.useRealTimers()
    document.body.style.overflow = ''
  })

  it('plays on the first visit, holds the page still, then opens and remembers it played', () => {
    const { unmount } = render(<SiteIntro />)

    expect(screen.getByRole('status', { name: /Welcome to SkillTech Cohort/i })).toBeInTheDocument()
    expect(screen.getByText(/Mentors who know your name/i)).toBeInTheDocument()
    expect(document.body.style.overflow).toBe('hidden')

    act(() => vi.advanceTimersByTime(8000))
    expect(window.sessionStorage.getItem(INTRO_SEEN_KEY)).toBe('1')
    expect(document.body.style.overflow).toBe('')

    act(() => vi.advanceTimersByTime(1500))
    expect(screen.queryByRole('status', { name: /Welcome/i })).not.toBeInTheDocument()
    unmount()

    render(<SiteIntro />)
    expect(screen.queryByRole('status', { name: /Welcome/i })).not.toBeInTheDocument()
  })

  it('can be skipped with Escape', () => {
    render(<SiteIntro />)
    fireEvent.keyDown(window, { key: 'Escape' })
    act(() => vi.advanceTimersByTime(1500))
    expect(screen.queryByRole('status', { name: /Welcome/i })).not.toBeInTheDocument()
  })

  it('plays in full even when the device asks for reduced motion', () => {
    vi.stubGlobal('matchMedia', (query: string) => ({ matches: query.includes('reduce'), media: query, addEventListener: () => {}, removeEventListener: () => {} }))
    render(<SiteIntro />)

    act(() => vi.advanceTimersByTime(4000))
    expect(screen.getByRole('status', { name: /Welcome/i })).toBeInTheDocument()
    expect(window.sessionStorage.getItem(INTRO_SEEN_KEY)).toBeNull()
    vi.unstubAllGlobals()
  })
})
