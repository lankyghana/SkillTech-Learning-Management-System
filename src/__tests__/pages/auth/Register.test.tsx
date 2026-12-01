import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Routes, Route } from 'react-router-dom'
import { Register } from '@/pages/auth/Register'
import { useAuthStore } from '@/store/authStore'

vi.mock('@/lib/api', () => ({ api: { get: vi.fn(), post: vi.fn() } }))

const original = useAuthStore.getState()
const signUp = vi.fn()

const renderRegister = () =>
  render(
    <MemoryRouter initialEntries={['/register']} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <Routes>
        <Route path="/register" element={<Register />} />
        <Route path="/select-course" element={<div>select course page</div>} />
        <Route path="/login" element={<div>login page</div>} />
      </Routes>
    </MemoryRouter>
  )

const fill = async (overrides: Partial<Record<'name' | 'email' | 'phone' | 'password', string>> = {}) => {
  const user = userEvent.setup()
  const values = { name: 'Ama Mensah', email: 'ama@example.com', phone: '+233 24 123 4567', password: 'password1', ...overrides }
  await user.type(screen.getByLabelText('Full Name'), values.name)
  await user.type(screen.getByLabelText('Email'), values.email)
  await user.type(screen.getByLabelText('Phone number'), values.phone)
  await user.type(screen.getByLabelText('Password'), values.password)
  await user.click(screen.getByRole('button', { name: /sign up/i }))
}

beforeEach(() => {
  vi.clearAllMocks()
  signUp.mockResolvedValue({ enrollment_intent_id: 'intent-1', next_step: 'select-course' })
  useAuthStore.setState({ signUp })
})

afterEach(() => {
  useAuthStore.setState({ signUp: original.signUp })
})

describe('Register page', () => {
  it('registers and continues to course selection', async () => {
    renderRegister()

    await fill()

    await waitFor(() => expect(screen.getByText('select course page')).toBeInTheDocument())
    expect(signUp).toHaveBeenCalledWith('Ama Mensah', 'ama@example.com', '+233 24 123 4567', 'password1')
  })

  it('requires every field', async () => {
    renderRegister()

    await userEvent.setup().click(screen.getByRole('button', { name: /sign up/i }))

    expect(await screen.findByText('Full name is required')).toBeInTheDocument()
    expect(screen.getByText('Email is required')).toBeInTheDocument()
    expect(screen.getByText('Phone number is required')).toBeInTheDocument()
    expect(screen.getByText('Password is required')).toBeInTheDocument()
    expect(signUp).not.toHaveBeenCalled()
  })

  it.each([
    ['a password shorter than 8 characters', { password: 'abc1' }, 'Password must be at least 8 characters'],
    ['a password with no number', { password: 'onlyletters' }, 'Password must include a number'],
    ['a password with no letter', { password: '12345678' }, 'Password must include a letter'],
    ['a malformed phone number', { phone: 'abc' }, 'Enter a valid phone number'],
  ])('refuses %s', async (_label, overrides, message) => {
    renderRegister()

    await fill(overrides)

    expect(await screen.findByText(message)).toBeInTheDocument()
    expect(signUp).not.toHaveBeenCalled()
  })

  it('does not register a malformed email', async () => {
    renderRegister()

    await fill({ email: 'not-an-email' })

    expect(signUp).not.toHaveBeenCalled()
    expect(screen.queryByText('select course page')).not.toBeInTheDocument()
  })

  it('shows the reason when registration fails and stays on the page', async () => {
    signUp.mockRejectedValue(new Error('The email has already been taken.'))
    renderRegister()

    await fill()

    expect(await screen.findByText('The email has already been taken.')).toBeInTheDocument()
    expect(screen.queryByText('select course page')).not.toBeInTheDocument()
  })

  it('links to the login page', () => {
    renderRegister()

    expect(screen.getByRole('link', { name: /login/i })).toHaveAttribute('href', '/login')
  })
})
