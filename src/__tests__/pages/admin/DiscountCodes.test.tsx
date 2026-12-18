import { beforeEach, describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { DiscountCodes } from '@/pages/admin/DiscountCodes'
import * as api from '@/services/discountCodes'
import type { DiscountCode } from '@/services/discountCodes'

vi.mock('@/services/discountCodes', () => ({ listDiscountCodes: vi.fn(), setDiscountCodeActive: vi.fn() }))

const list = vi.mocked(api.listDiscountCodes)
const toggle = vi.mocked(api.setDiscountCodeActive)

const code = (over: Partial<DiscountCode> = {}): DiscountCode => ({
  id: 'd1', code: 'SAVE10', description: 'Spring', type: 'percent', percent: 10, amount_minor: null, currency: null, all_courses: true, courses: [],
  starts_at: null, expires_at: null, expired: false, max_uses: 5, active: true, redeemed_count: 2, reserved_count: 1, remaining: 2, created_at: null, ...over,
})

const page = (data: DiscountCode[]) => ({ data, current_page: 1, per_page: 25, total: data.length, last_page: 1, from: 1, to: data.length })

const renderPage = () =>
  render(
    <MemoryRouter initialEntries={['/admin/discount-codes']} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Routes>
        <Route path="/admin/discount-codes" element={<DiscountCodes />} />
      </Routes>
    </MemoryRouter>
  )

describe('Discount codes list', () => {
  beforeEach(() => {
    list.mockReset().mockResolvedValue(page([code()]) as never)
    toggle.mockReset()
  })

  it('shows the code, what it takes off, usage against the limit and its status', async () => {
    renderPage()

    const row = await waitFor(() => {
      const found = within(screen.getByRole('table')).getAllByRole('row').slice(1)
      expect(found).toHaveLength(1)
      return found[0]
    })
    expect(row).toHaveTextContent('SAVE10')
    expect(row).toHaveTextContent('10% off')
    expect(row).toHaveTextContent('All courses')
    expect(row).toHaveTextContent('2 of 5')
    expect(row).toHaveTextContent('+1 in progress')
    expect(row).toHaveTextContent('Active')
  })

  it('shows a fixed discount in its own currency, and an expired code as expired', async () => {
    list.mockResolvedValue(page([code({ type: 'fixed', percent: null, amount_minor: 5000, currency: 'GHS', expired: true, expires_at: '2026-01-01T00:00:00Z' })]) as never)
    renderPage()

    const table = await screen.findByRole('table')
    expect(table).toHaveTextContent('GHS 50 off')
    expect(within(table).getByText('Expired')).toBeInTheDocument()
  })

  it('deactivates a code and reloads, and offers no way to delete one', async () => {
    toggle.mockResolvedValue(code({ active: false }) as never)
    const user = userEvent.setup()
    renderPage()

    await user.click(await screen.findByRole('button', { name: 'Deactivate SAVE10' }))

    await waitFor(() => expect(toggle).toHaveBeenCalledWith('d1', false))
    await waitFor(() => expect(list).toHaveBeenCalledTimes(2))
    expect(screen.queryByRole('button', { name: /delete/i })).not.toBeInTheDocument()
  })

  it('says so when there are no codes', async () => {
    list.mockResolvedValue(page([]) as never)
    renderPage()

    expect(await screen.findByText('There are no discount codes yet.')).toBeInTheDocument()
  })
})
