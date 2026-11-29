import { render, screen, fireEvent, cleanup, waitFor } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { vi, beforeEach, afterEach } from 'vitest'
import { EnrollmentSuccess } from '../pages/onboarding/EnrollmentSuccess'
import { useAuthStore } from '@/store/authStore'
import { api } from '@/lib/api'
import type { User } from '@/types'

vi.mock('@/lib/api', () => ({ api: { post: vi.fn(), get: vi.fn() } }))

const post = vi.mocked(api.post)

const previousUser = { id: 1, email: 'previous@example.com', role: 'student' } as unknown as User

const signedInAsSomeoneElse = () => {
  useAuthStore.getState().setToken('previous-token')
  useAuthStore.getState().setUser(previousUser)
}

const session = () => ({
  stored: localStorage.getItem('auth_token'),
  token: useAuthStore.getState().token,
  user: useAuthStore.getState().user,
})

const SIGNED_OUT = { stored: null, token: null, user: null }

const refusal = (status: number, data: object) => ({ isAxiosError: true, response: { status, data }, message: 'Request failed' })

describe('a sign-in left in the browser', () => {
  // A block body: a function returned from beforeEach would be run again as cleanup.
  beforeEach(() => {
    post.mockReset()
    localStorage.clear()
    signedInAsSomeoneElse()
  })
  afterEach(cleanup)

  it('ends when a new student registers', async () => {
    post.mockResolvedValue({ data: { enrollment_intent_id: 'intent-1', next_step: 'select-course' } })

    await useAuthStore.getState().signUp('New Student', 'new@example.com', '0240000000', 'Password-1x')

    expect(session()).toEqual(SIGNED_OUT)
    expect(useAuthStore.getState().enrollmentIntentId).toBe('intent-1')
  })

  it('is kept when registration is refused', async () => {
    post.mockRejectedValue(refusal(422, { message: 'The email has already been taken.' }))

    await expect(useAuthStore.getState().signUp('A', 'taken@example.com', '0240000000', 'Password-1x')).rejects.toThrow()

    expect(session().token).toBe('previous-token')
  })

  it.each([
    ['an answer', () => post.mockResolvedValue({ data: { next_step: 'select-course', enrollment_intent_id: 'intent-2' } })],
    ['a refusal', () => post.mockRejectedValue(refusal(403, { next_step: 'select-course', enrollment_intent_id: 'intent-2' }))],
  ])('ends when sign-in sends a pending student back to enrollment by %s', async (_, respond) => {
    respond()

    await expect(
      useAuthStore.getState().signIn({ email: 'new@example.com', password: 'Password-1x', login_as: 'student' })
    ).rejects.toMatchObject({ next_step: 'select-course' })

    expect(session()).toEqual(SIGNED_OUT)
    expect(useAuthStore.getState().enrollmentIntentId).toBe('intent-2')
  })

  it('is kept when the password is wrong', async () => {
    post.mockRejectedValue(refusal(401, { message: 'Invalid credentials' }))

    await expect(
      useAuthStore.getState().signIn({ email: 'new@example.com', password: 'wrong', login_as: 'student' })
    ).rejects.toThrow('Invalid credentials')

    expect(session().token).toBe('previous-token')
  })

  it('can be ended from the payment confirmation page, keeping the enrollment', async () => {
    const reload = vi.fn()
    const original = window.location
    Object.defineProperty(window, 'location', { configurable: true, value: { ...original, reload } })
    useAuthStore.getState().setEnrollmentIntentId('intent-3')
    post.mockImplementation((url: string) =>
      url === '/logout'
        ? Promise.resolve({ data: {} })
        : Promise.reject(refusal(403, { code: 'ACCOUNT_MISMATCH', message: 'You are signed in to a different account.' }))
    )

    render(
      <MemoryRouter initialEntries={['/enrollment-success?reference=ref-1&state=state-1']}>
        <EnrollmentSuccess />
      </MemoryRouter>
    )

    expect(await screen.findByText(/belongs to a different account/i)).toBeInTheDocument()
    expect(session().token).toBe('previous-token')
    expect(screen.queryByRole('button', { name: /retry/i })).not.toBeInTheDocument()

    fireEvent.click(screen.getByRole('button', { name: /sign out and confirm payment/i }))

    await waitFor(() => expect(reload).toHaveBeenCalled())
    expect(post).toHaveBeenCalledWith('/logout')
    expect(session()).toEqual(SIGNED_OUT)
    expect(localStorage.getItem('enrollment_intent_id')).toBe('intent-3')
    Object.defineProperty(window, 'location', { configurable: true, value: original })
  })
})
