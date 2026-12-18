import { beforeEach, describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom'
import { SelectCourse } from '@/pages/onboarding/SelectCourse'
import { useAuthStore } from '@/store/authStore'
import { api } from '@/lib/api'

vi.mock('@/lib/api', () => ({ api: { get: vi.fn(), post: vi.fn() } }))

const get = vi.mocked(api.get)
const post = vi.mocked(api.post)

const course = (over: Record<string, unknown>) => ({
  id: 'c1', title: 'Intro to Computers', short_description: 'Basics', description: null,
  duration_weeks: 2, thumbnail_url: null, currency: 'GHS', ...over,
})

const LoginProbe = () => {
  const location = useLocation()
  return <div>login page: {(location.state as { notice?: string } | null)?.notice}</div>
}

const renderPage = () =>
  render(
    <MemoryRouter initialEntries={['/select-course']} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Routes>
        <Route path="/select-course" element={<SelectCourse />} />
        <Route path="/login" element={<LoginProbe />} />
      </Routes>
    </MemoryRouter>
  )

const quote = (over: Record<string, unknown>) => ({
  data: { course_id: 'c1', currency: 'GHS', total_price: 0, enrollment_fee: 0, balance_due: 0, is_free: false, ...over },
})

describe('Choosing a course', () => {
  beforeEach(() => {
    // jsdom has no layout, so no scrollIntoView.
    Element.prototype.scrollIntoView = vi.fn()
    get.mockReset()
    post.mockReset()
    useAuthStore.setState({ token: null, user: null, enrollmentIntentId: 'intent-1' })
  })

  it('shows Free on a free course and enrols without a payment page', async () => {
    get.mockResolvedValue({ data: [course({ price: 0, is_free: true })] } as never)
    post.mockImplementation(async (url) => (url === '/enrollment/quote' ? quote({ is_free: true }) : { data: { enrollment_id: 'e1' } }) as never)
    const user = userEvent.setup()
    renderPage()

    expect(await screen.findByText('Free')).toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Select' }))

    const enrol = await screen.findByRole('button', { name: 'Enrol for free' })
    expect(screen.queryByRole('button', { name: /pay/i })).not.toBeInTheDocument()

    await user.click(enrol)

    await waitFor(() => expect(post).toHaveBeenCalledWith('/enrollment/free', { course_id: 'c1', enrollment_intent_id: 'intent-1' }))
    expect(post).not.toHaveBeenCalledWith('/payments/initiate', expect.anything())
    expect(await screen.findByText(/You are enrolled. Sign in to start learning./)).toBeInTheDocument()
    expect(useAuthStore.getState().enrollmentIntentId).toBeNull()
  })

  it('keeps the payment buttons for a course that is not free', async () => {
    get.mockResolvedValue({ data: [course({ price: 300, is_free: false })] } as never)
    post.mockResolvedValue(quote({ total_price: 300, enrollment_fee: 20, balance_due: 280 }) as never)
    const user = userEvent.setup()
    renderPage()

    await user.click(await screen.findByRole('button', { name: 'Select' }))

    expect(await screen.findByRole('button', { name: 'Pay enrollment fee' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Pay full amount' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Enrol for free' })).not.toBeInTheDocument()
  })

  it('shows the server message when enrolling is refused, and stays on the page', async () => {
    get.mockResolvedValue({ data: [course({ price: 0, is_free: true })] } as never)
    post.mockImplementation(async (url) => {
      if (url === '/enrollment/quote') return quote({ is_free: true }) as never
      throw Object.assign(new Error('Request failed'), {
        isAxiosError: true,
        response: { status: 422, data: { message: 'Course is not available for enrollment.' } },
      })
    })
    const user = userEvent.setup()
    renderPage()

    await user.click(await screen.findByRole('button', { name: 'Select' }))
    await user.click(await screen.findByRole('button', { name: 'Enrol for free' }))

    expect(await screen.findByText('Course is not available for enrollment.')).toBeInTheDocument()
    expect(screen.queryByText(/login page/)).not.toBeInTheDocument()
  })

  describe('with a discount code', () => {
    const discounted = (over: Record<string, unknown> = {}) =>
      quote({
        original_total: 300, total_price: 270, payable_now: 270, enrollment_fee: 20, balance_due: 250,
        discount: { code: 'SAVE10', amount: 30, covers_total: false }, ...over,
      })

    const refused = (code: string, message: string) =>
      Object.assign(new Error('Request failed'), { isAxiosError: true, response: { status: 422, data: { code, message } } })

    const pickCourse = async () => {
      get.mockResolvedValue({ data: [course({ price: 300, is_free: false })] } as never)
      const user = userEvent.setup()
      renderPage()
      await user.click(await screen.findByRole('button', { name: 'Select' }))
      return user
    }

    it('shows the original price, the discount and what the student pays, as the server worked them out', async () => {
      post.mockImplementation(async (url, body) => ((url === '/enrollment/quote' && (body as { discount_code?: string }).discount_code ? discounted() : quote({ total_price: 300, enrollment_fee: 20, balance_due: 280 })) as never))
      const user = await pickCourse()

      await user.type(await screen.findByLabelText('Discount code'), 'save10')
      await user.click(screen.getByRole('button', { name: 'Apply' }))

      expect(await screen.findByText('Original price')).toBeInTheDocument()
      expect(screen.getByText(/Discount \(SAVE10\)/)).toBeInTheDocument()
      expect(screen.getByText('You pay')).toBeInTheDocument()
      expect(post).toHaveBeenCalledWith('/enrollment/quote', expect.objectContaining({ discount_code: 'save10' }))
      // A code works on a full payment only.
      expect(screen.queryByRole('button', { name: 'Pay enrollment fee' })).not.toBeInTheDocument()
    })

    it('sends the code with a full payment and nothing else about the price', async () => {
      post.mockImplementation(async (url, body) => {
        if (url === '/payments/initiate') return { data: { payment_url: 'https://checkout.example/pay' } } as never
        return ((body as { discount_code?: string }).discount_code ? discounted() : quote({ total_price: 300, enrollment_fee: 20, balance_due: 280 })) as never
      })
      const user = await pickCourse()
      await user.type(await screen.findByLabelText('Discount code'), 'SAVE10')
      await user.click(screen.getByRole('button', { name: 'Apply' }))
      await user.click(await screen.findByRole('button', { name: 'Pay full amount' }))

      await waitFor(() => expect(post).toHaveBeenCalledWith('/payments/initiate', { course_id: 'c1', enrollment_intent_id: 'intent-1', payment_type: 'full', discount_code: 'SAVE10' }))
    })

    it('removes a code and goes back to the normal price and buttons', async () => {
      post.mockImplementation(async (_url, body) => ((body as { discount_code?: string }).discount_code ? discounted() : quote({ total_price: 300, enrollment_fee: 20, balance_due: 280 })) as never)
      const user = await pickCourse()
      await user.type(await screen.findByLabelText('Discount code'), 'SAVE10')
      await user.click(screen.getByRole('button', { name: 'Apply' }))
      await user.click(await screen.findByRole('button', { name: 'Remove' }))

      expect(await screen.findByRole('button', { name: 'Pay enrollment fee' })).toBeInTheDocument()
      expect(screen.queryByText('Original price')).not.toBeInTheDocument()
    })

    it('shows why a code was turned down and keeps the normal price', async () => {
      post.mockImplementation(async (_url, body) => {
        if ((body as { discount_code?: string }).discount_code) throw refused('DISCOUNT_EXPIRED', 'This discount code has expired.')
        return quote({ total_price: 300, enrollment_fee: 20, balance_due: 280 }) as never
      })
      const user = await pickCourse()
      await user.type(await screen.findByLabelText('Discount code'), 'OLD')
      await user.click(screen.getByRole('button', { name: 'Apply' }))

      expect(await screen.findByRole('alert')).toHaveTextContent('This discount code has expired.')
      expect(screen.getByRole('button', { name: 'Pay enrollment fee' })).toBeInTheDocument()
    })

    it('enrols without a payment when the code covers the whole price', async () => {
      post.mockImplementation(async (url, body) => {
        if (url === '/enrollment/free') return { data: { enrollment_id: 'e1' } } as never
        return ((body as { discount_code?: string }).discount_code
          ? discounted({ total_price: 0, payable_now: 0, discount: { code: 'ALLFREE', amount: 300, covers_total: true } })
          : quote({ total_price: 300, enrollment_fee: 20, balance_due: 280 })) as never
      })
      const user = await pickCourse()
      await user.type(await screen.findByLabelText('Discount code'), 'ALLFREE')
      await user.click(screen.getByRole('button', { name: 'Apply' }))
      await user.click(await screen.findByRole('button', { name: 'Enrol now, nothing to pay' }))

      await waitFor(() => expect(post).toHaveBeenCalledWith('/enrollment/free', { course_id: 'c1', enrollment_intent_id: 'intent-1', discount_code: 'ALLFREE' }))
      expect(post).not.toHaveBeenCalledWith('/payments/initiate', expect.anything())
    })
  })
})
