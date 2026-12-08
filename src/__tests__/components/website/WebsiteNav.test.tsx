import { fireEvent, render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { describe, it, expect, vi } from 'vitest'
import { WebsiteNav } from '@/components/website/WebsiteNav'

vi.mock('@/hooks/useAuth', () => ({ useAuth: () => ({ user: null }) }))

describe('WebsiteNav phone menu', () => {
  it('opens a full-screen menu, locks page scroll, and closes with Escape', () => {
    render(
      <MemoryRouter>
        <WebsiteNav />
      </MemoryRouter>
    )

    const menu = document.getElementById('site-menu') as HTMLElement
    expect(menu).toHaveAttribute('aria-hidden', 'true')
    expect(menu.className).toContain('fixed inset-0')

    fireEvent.click(screen.getByRole('button', { name: 'Open menu' }))
    expect(menu).toHaveAttribute('aria-hidden', 'false')
    expect(document.body.style.overflow).toBe('hidden')
    expect(screen.getByRole('dialog', { name: 'Menu' })).toBeInTheDocument()

    fireEvent.keyDown(document, { key: 'Escape' })
    expect(menu).toHaveAttribute('aria-hidden', 'true')
    expect(document.body.style.overflow).toBe('')
  })
})
