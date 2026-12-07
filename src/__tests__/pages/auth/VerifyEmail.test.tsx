import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { VerifyEmail } from '@/pages/auth/VerifyEmail'
import { api } from '@/lib/api'
import { useAuthStore } from '@/store/authStore'

vi.mock('@/lib/api', () => ({ api: { get: vi.fn(), post: vi.fn() } }))

const post = vi.mocked(api.post)
const LINK = '/verify-email#token=abc123&email=ama%40example.com'
const student = { id: 7, role: 'student', name: 'Ama', email: 'ama@example.com', email_verified_at: null }

const renderAt = (path = '/verify-email') =>
  render(
    <MemoryRouter initialEntries={[path]} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <VerifyEmail />
    </MemoryRouter>
  )

const signIn = (user: Record<string, unknown> | null) =>
  useAuthStore.setState({ user: user as never, appUser: user as never, loading: false, initialized: true })

const refusal = (status: number, data: Record<string, unknown>) => ({ isAxiosError: true, response: { status, data } })

describe('Verify email page', () => {
  beforeEach(() => {
    post.mockReset()
    signIn(null)
  })

  it('uses the link only when the button is pressed', async () => {
    post.mockResolvedValue({ data: { code: 'EMAIL_VERIFIED', message: 'Your email address is verified.' } } as never)
    renderAt(LINK)

    expect(post).not.toHaveBeenCalled()
    await userEvent.click(screen.getByRole('button', { name: 'Verify email' }))

    expect(post).toHaveBeenCalledWith('/email/verify', { email: 'ama@example.com', token: 'abc123' })
    expect(await screen.findByRole('status')).toHaveTextContent('Your email address is verified.')
  })

  it('marks the signed-in account as verified, without changing its role', async () => {
    signIn(student)
    post.mockResolvedValue({ data: { code: 'EMAIL_VERIFIED', message: 'Your email address is verified.' } } as never)
    renderAt(LINK)

    await userEvent.click(screen.getByRole('button', { name: 'Verify email' }))
    await screen.findByRole('status')

    expect(useAuthStore.getState().user?.email_verified_at).toEqual(expect.any(String))
    expect(useAuthStore.getState().user?.role).toBe('student')
    expect(screen.getByRole('link', { name: 'Back to your portal' })).toHaveAttribute('href', '/dashboard')
  })

  it('explains a link that no longer works and offers a new one', async () => {
    post.mockRejectedValue(refusal(422, { code: 'INVALID_VERIFICATION_LINK', message: 'This verification link is invalid, has expired or was already used.' }))
    renderAt(LINK)

    await userEvent.click(screen.getByRole('button', { name: 'Verify email' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('has expired')

    await userEvent.click(screen.getByRole('link', { name: 'Request a new one' }))
    expect(await screen.findByRole('button', { name: 'Send verification link' })).toBeInTheDocument()
    expect(screen.queryByRole('alert')).not.toBeInTheDocument()
  })

  it('sends a signed-out visitor’s address', async () => {
    post.mockResolvedValue({ data: { message: 'If an unverified account exists for that address, a verification link has been sent to it.' } } as never)
    renderAt()

    await userEvent.type(screen.getByLabelText('Email'), 'ama@example.com')
    await userEvent.click(screen.getByRole('button', { name: 'Send verification link' }))

    expect(post).toHaveBeenCalledWith('/email/verification-notification', { email: 'ama@example.com' })
    expect(await screen.findByRole('status')).toHaveTextContent('If an unverified account exists')
  })

  it('asks a signed-in unverified user for nothing but a click', async () => {
    signIn(student)
    post.mockResolvedValue({ data: { code: 'VERIFICATION_SENT', message: 'A verification link has been sent to your email address.' } } as never)
    renderAt()

    expect(screen.queryByLabelText('Email')).not.toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: 'Send verification link' }))

    expect(post).toHaveBeenCalledWith('/email/verification-notification', {})
    expect(await screen.findByRole('status')).toHaveTextContent('has been sent')
  })

  it.each([
    [429, 'Too Many Attempts.'],
    [502, 'The verification email could not be sent. Please try again later.'],
    [503, 'Email verification is not available at the moment. Please try again later.'],
  ])('shows a %i answer and keeps the button', async (status, message) => {
    signIn(student)
    post.mockRejectedValue(refusal(status, { message }))
    renderAt()

    await userEvent.click(screen.getByRole('button', { name: 'Send verification link' }))

    expect(await screen.findByRole('alert')).toHaveTextContent(message)
    expect(screen.getByRole('button', { name: 'Send verification link' })).toBeEnabled()
  })

  it('does not prompt someone who is already verified', () => {
    signIn({ ...student, email_verified_at: '2026-01-01T00:00:00Z' })
    renderAt()

    expect(screen.getByRole('heading', { name: 'Already verified' })).toBeInTheDocument()
    expect(screen.queryByRole('button')).not.toBeInTheDocument()
  })
})
