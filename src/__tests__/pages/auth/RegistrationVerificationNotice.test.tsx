import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { Register } from '@/pages/auth/Register'
import { SelectCourse } from '@/pages/onboarding/SelectCourse'
import { api } from '@/lib/api'
import { useAuthStore } from '@/store/authStore'

// What a new student is told about verification, from the register form to course selection.
// The real store runs; only the API is faked.

vi.mock('@/lib/api', () => ({ api: { get: vi.fn(), post: vi.fn() } }))

const get = vi.mocked(api.get)
const post = vi.mocked(api.post)

const registerWith = async (email_verification: string) => {
  post.mockResolvedValue({ data: { enrollment_intent_id: 'intent-1', next_step: 'select-course', email_verification } } as never)
  render(
    <MemoryRouter initialEntries={['/register']} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Routes>
        <Route path="/register" element={<Register />} />
        <Route path="/select-course" element={<SelectCourse />} />
      </Routes>
    </MemoryRouter>
  )

  const user = userEvent.setup()
  await user.type(screen.getByLabelText('Full Name'), 'Ama Mensah')
  await user.type(screen.getByLabelText('Email'), 'ama@example.com')
  await user.type(screen.getByLabelText('Phone number'), '+233 24 123 4567')
  await user.type(screen.getByLabelText('Password'), 'password1')
  await user.click(screen.getByRole('button', { name: /sign up/i }))
  await screen.findByRole('heading', { name: 'Choose your course' })
}

describe('Verification notice after registration (#3)', () => {
  beforeEach(() => {
    get.mockReset().mockResolvedValue({ data: [] } as never)
    post.mockReset()
    useAuthStore.setState({ token: null, user: null, appUser: null, enrollmentIntentId: null })
  })

  afterEach(() => {
    useAuthStore.getState().setEnrollmentIntentId(null)
  })

  it('tells a new student to look for the email, without holding up enrolment', async () => {
    await registerWith('requested')

    expect(screen.getByText(/verify your address/)).toHaveTextContent('You can pay first and verify later.')
    expect(screen.getByRole('link', { name: 'Send it again' })).toHaveAttribute('href', '/verify-email')
    expect(await screen.findByText('No enrollable courses available right now.')).toBeInTheDocument()
    expect(useAuthStore.getState().token).toBeNull()
  })

  it('promises no email when the server cannot send one', async () => {
    await registerWith('unavailable')

    expect(screen.queryByText(/verify your address/)).not.toBeInTheDocument()
    expect(screen.queryByRole('link', { name: 'Send it again' })).not.toBeInTheDocument()
  })
})
