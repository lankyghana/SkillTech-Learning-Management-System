import { render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { describe, it, expect, vi } from 'vitest';
import { LandingPage } from '@/pages/public/LandingPage';

describe('LandingPage', () => {
  it('renders the hero section with a call to action', () => {
    vi.stubGlobal('matchMedia', vi.fn().mockImplementation((query: string) => ({
      matches: false,
      media: query,
      onchange: null,
      addListener: vi.fn(),
      removeListener: vi.fn(),
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
      dispatchEvent: vi.fn(),
    })));

    render(
      <MemoryRouter>
        <LandingPage />
      </MemoryRouter>
    );

    expect(screen.getAllByText(/think Digital/i).length).toBeGreaterThan(0);
    expect(screen.getAllByRole('link', { name: /Browse Tech Programs/i }).length).toBeGreaterThan(0);
  });
});
