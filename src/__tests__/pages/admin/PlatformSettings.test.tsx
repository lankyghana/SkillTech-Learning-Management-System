import { beforeEach, describe, expect, it, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { PlatformSettings } from '@/pages/admin/PlatformSettings'
import * as api from '@/services/adminApi'
import type { PlatformSettings as Settings } from '@/types/adminApi'

// Issue #185: the platform settings the server allows an administrator to change, and where the
// others are changed.

vi.mock('@/services/adminApi', () => ({ getPlatformSettings: vi.fn(), updatePlatformSettings: vi.fn() }))

const settings = (overrides: Partial<Settings['general']> = {}, grace = 0): Settings => ({
  general: { platform_name: 'SkillTech', support_email: null, support_phone: null, ...overrides },
  payment: { default_installment_grace_days: grace },
  read_only: {
    payment: { platform_currency: 'GHS', active_gateway: 'paystack', paystack_public_key_set: true, paystack_secret_key_set: true },
    enrollment: { enrollment_fee: 20 },
  },
})

const renderPage = () =>
  render(
    <MemoryRouter future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <PlatformSettings />
    </MemoryRouter>
  )

describe('Platform settings', () => {
  beforeEach(() => {
    vi.mocked(api.getPlatformSettings).mockReset().mockResolvedValue(settings())
    vi.mocked(api.updatePlatformSettings).mockReset().mockResolvedValue(settings())
  })

  it('shows the current values, and where the payment settings are changed, without any secret', async () => {
    renderPage()

    expect(await screen.findByLabelText('Platform name')).toHaveValue('SkillTech')
    expect(screen.getByLabelText('Default installment grace days')).toHaveValue(0)
    expect(screen.getByText('GHS')).toBeInTheDocument()
    expect(screen.getByText('paystack')).toBeInTheDocument()
    expect(screen.getByText('Set')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Open payment gateway settings' })).toHaveAttribute('href', '/admin/payment-gateway')
    expect(document.body.textContent).not.toMatch(/sk_(live|test)/)
  })

  it('sends only what changed, clears an emptied field with null, and says it saved', async () => {
    vi.mocked(api.getPlatformSettings).mockResolvedValue(settings({ support_email: 'old@example.com' }, 3))
    renderPage()

    await userEvent.clear(await screen.findByLabelText('Support email'))
    await userEvent.clear(screen.getByLabelText('Default installment grace days'))
    await userEvent.type(screen.getByLabelText('Default installment grace days'), '7')
    await userEvent.type(screen.getByLabelText('Support phone'), '+233 24 000 0000')
    await userEvent.click(screen.getByRole('button', { name: 'Save settings' }))

    expect(api.updatePlatformSettings).toHaveBeenCalledWith({ support_email: null, support_phone: '+233 24 000 0000', default_installment_grace_days: 7 })
    expect(await screen.findByRole('status')).toHaveTextContent('Settings saved.')
  })

  it('sends nothing when nothing changed', async () => {
    renderPage()

    await userEvent.click(await screen.findByRole('button', { name: 'Save settings' }))

    expect(api.updatePlatformSettings).not.toHaveBeenCalled()
    expect(screen.getByRole('alert')).toHaveTextContent('Nothing has changed.')
  })

  it('shows what the server refused and keeps what was typed', async () => {
    vi.mocked(api.updatePlatformSettings).mockRejectedValue({ isAxiosError: true, response: { status: 422, data: { message: 'invalid', errors: { support_email: ['The support email field must be a valid email address.'] } } } })
    renderPage()

    await userEvent.type(await screen.findByLabelText('Support email'), 'not-an-email')
    await userEvent.click(screen.getByRole('button', { name: 'Save settings' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('must be a valid email address')
    expect(screen.getByLabelText('Support email')).toHaveValue('not-an-email')
  })

  it('reports a failed load and can try again', async () => {
    vi.mocked(api.getPlatformSettings).mockRejectedValueOnce(new Error('offline'))
    renderPage()

    await userEvent.click(await screen.findByRole('button', { name: /try again/i }))

    expect(await screen.findByLabelText('Platform name')).toBeInTheDocument()
  })
})
