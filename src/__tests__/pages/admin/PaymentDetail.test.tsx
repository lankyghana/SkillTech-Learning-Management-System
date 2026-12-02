import { beforeEach, describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { PaymentDetail } from '@/pages/admin/PaymentDetail'
import * as api from '@/services/adminApi'
import { apiFailure, enrollment, paymentDetail } from '../../helpers/adminFixtures'

vi.mock('@/services/adminApi', () => ({ getPayment: vi.fn(), reviewPayment: vi.fn(), reverifyPayment: vi.fn() }))

const getOne = vi.mocked(api.getPayment)
const review = vi.mocked(api.reviewPayment)
const reverify = vi.mocked(api.reverifyPayment)

const renderPage = (id = 'p1') =>
  render(
    <MemoryRouter initialEntries={[`/admin/payments/${id}`]} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Routes>
        <Route path="/admin/payments/:id" element={<PaymentDetail />} />
      </Routes>
    </MemoryRouter>
  )

describe('Payment detail', () => {
  beforeEach(() => {
    getOne.mockReset().mockResolvedValue(paymentDetail())
    review.mockReset().mockResolvedValue({} as never)
    reverify.mockReset().mockResolvedValue({ outcome: 'successful', message: 'Payment confirmed.' })
  })

  it('shows the amount in its currency, the reference, who paid for what, and its effect on the enrolment', async () => {
    renderPage()

    expect(await screen.findByRole('heading', { name: /400/ })).toBeInTheDocument()
    expect(screen.getAllByText('ref-0001').length).toBeGreaterThan(0)
    const details = screen.getByRole('region', { name: 'Payment details' })
    expect(details).toHaveTextContent('Ama Mensah')
    expect(details).toHaveTextContent('Data Analysis')
    expect(details).toHaveTextContent('GHS')
    const effect = screen.getByRole('region', { name: 'Enrolment' })
    expect(effect).toHaveTextContent(/600/)
    expect(within(effect).getByRole('link', { name: 'Open enrolment' })).toHaveAttribute('href', '/admin/enrollments/e1')
  })

  it('has no way to change the amount, status or reference, or to mark a confirmed payment paid', async () => {
    renderPage()
    await screen.findByRole('heading', { name: /400/ })

    expect(screen.queryByRole('button', { name: /mark|paid|edit|delete|refund|amount|status/i })).not.toBeInTheDocument()
    expect(screen.queryByRole('textbox', { name: /amount|status|reference/i })).not.toBeInTheDocument()
    // A confirmed payment is never run again.
    expect(screen.queryByRole('button', { name: 'Check with provider' })).not.toBeInTheDocument()
  })

  it.each(['pending', 'failed'] as const)('offers to check a %s payment with the provider', async (status) => {
    getOne.mockResolvedValue(paymentDetail({ status, enrollment: null }))
    renderPage()

    expect(await screen.findByRole('button', { name: 'Check with provider' })).toBeInTheDocument()
  })

  it('asks the provider with a reason, shows what the provider said, and reads the payment again', async () => {
    getOne.mockResolvedValue(paymentDetail({ status: 'pending' }))
    renderPage()
    await userEvent.click(await screen.findByRole('button', { name: 'Check with provider' }))

    const dialog = screen.getByRole('dialog', { name: 'Check with the provider' })
    const confirm = within(dialog).getByRole('button', { name: 'Check now' })
    expect(confirm).toBeDisabled()
    await userEvent.type(within(dialog).getByLabelText('Reason'), 'Student sent a receipt')
    await userEvent.click(confirm)

    await waitFor(() => expect(reverify).toHaveBeenCalledWith('p1', 'Student sent a receipt'))
    expect(await screen.findByRole('status')).toHaveTextContent('The provider confirmed this payment')
    expect(getOne).toHaveBeenCalledTimes(2)
  })

  it.each([
    ['pending', 'has not completed this payment yet. Nothing was changed'],
    ['amount_mismatch', 'amount does not match'],
    ['currency_mismatch', 'currency does not match'],
    ['failed', 'reports that this payment failed'],
  ] as const)('explains the %s outcome in plain words', async (outcome, words) => {
    getOne.mockResolvedValue(paymentDetail({ status: 'pending' }))
    reverify.mockResolvedValue({ outcome, message: '' })
    renderPage()
    await userEvent.click(await screen.findByRole('button', { name: 'Check with provider' }))
    await userEvent.type(screen.getByLabelText('Reason'), 'Checking')
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Check now' }))

    expect(await screen.findByRole('status')).toHaveTextContent(words)
  })

  it('shows the API’s explanation when the provider cannot be reached, and stays open', async () => {
    getOne.mockResolvedValue(paymentDetail({ status: 'pending' }))
    reverify.mockRejectedValue(apiFailure(502, { code: 'GATEWAY_UNAVAILABLE', message: 'The payment provider could not be reached.' }))
    renderPage()
    await userEvent.click(await screen.findByRole('button', { name: 'Check with provider' }))
    await userEvent.type(screen.getByLabelText('Reason'), 'Retrying')
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Check now' }))

    expect(await within(screen.getByRole('dialog')).findByRole('alert')).toHaveTextContent('could not be reached')
  })

  describe('notes', () => {
    it('lists earlier notes with who wrote them', async () => {
      getOne.mockResolvedValue(paymentDetail({ reviews: [{ id: 'r1', decision: 'flagged', note: 'Amount looks odd', reviewer: { id: 1, name: 'Efua Admin' }, created_at: '2026-11-05T10:00:00Z' }] }))
      renderPage()

      const notes = await screen.findByRole('region', { name: 'Notes' })
      expect(notes).toHaveTextContent('Flagged')
      expect(notes).toHaveTextContent('Efua Admin')
      expect(notes).toHaveTextContent('Amount looks odd')
    })

    it('saves a plain review without a note', async () => {
      renderPage()
      await screen.findByRole('region', { name: 'Notes' })

      await userEvent.click(screen.getByRole('button', { name: 'Save note' }))

      await waitFor(() => expect(review).toHaveBeenCalledWith('p1', 'reviewed', ''))
    })

    it('needs a note of at least 3 characters to flag a payment', async () => {
      renderPage()
      await screen.findByRole('region', { name: 'Notes' })
      await userEvent.click(screen.getByLabelText('Flag for follow-up'))

      const save = screen.getByRole('button', { name: 'Save note' })
      expect(save).toBeDisabled()
      await userEvent.type(screen.getByLabelText(/^Note \(/), 'ab')
      expect(save).toBeDisabled()
      await userEvent.type(screen.getByLabelText(/^Note \(/), 'c')
      expect(save).toBeEnabled()
      await userEvent.click(save)

      await waitFor(() => expect(review).toHaveBeenCalledWith('p1', 'flagged', 'abc'))
    })

    it('says that notes are permanent and are not for secrets', async () => {
      renderPage()

      expect(await screen.findByText(/cannot be edited or deleted afterwards/)).toBeInTheDocument()
    })
  })

  it('says when the payment does not exist', async () => {
    getOne.mockRejectedValue(apiFailure(404, { message: 'Not found' }))
    renderPage('nope')

    expect(await screen.findByRole('heading', { name: 'Payment not found' })).toBeInTheDocument()
  })

  it('does not show an enrolment section for a payment with none', async () => {
    getOne.mockResolvedValue(paymentDetail({ enrollment: null }))
    renderPage()
    await screen.findByRole('heading', { name: /400/ })

    expect(screen.queryByRole('region', { name: 'Enrolment' })).not.toBeInTheDocument()
  })

  it('shows the enrolment’s currency, not the payment’s, for the balance', async () => {
    getOne.mockResolvedValue(paymentDetail({ currency: 'USD', amount_minor: 1000, enrollment: enrollment({ currency: 'GHS', balance_minor: 60000 }) }))
    renderPage()

    const effect = await screen.findByRole('region', { name: 'Enrolment' })
    expect(effect).toHaveTextContent(/GH₵|GHS/)
    expect(effect).not.toHaveTextContent(/US\$/)
  })
})
