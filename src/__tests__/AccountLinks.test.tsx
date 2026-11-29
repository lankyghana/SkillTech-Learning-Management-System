import { render, screen, fireEvent, cleanup } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { vi, beforeEach, afterEach } from 'vitest'
import { ResetPassword } from '../pages/auth/ResetPassword'
import { ActivateAdmin } from '../pages/auth/ActivateAdmin'
import { api } from '@/lib/api'

vi.mock('@/lib/api', () => ({ api: { post: vi.fn() } }))

const post = vi.mocked(api.post)

const open = (page: JSX.Element, address: string) =>
  render(<MemoryRouter initialEntries={[address]}>{page}</MemoryRouter>)

const type = (label: RegExp, value: string) =>
  fireEvent.change(screen.getByLabelText(label), { target: { value } })

const choosePassword = (password: string, button: RegExp, confirmation = password) => {
  type(/new password/i, password)
  type(/confirm password/i, confirmation)
  fireEvent.click(screen.getByRole('button', { name: button }))
}

const refusal = (data: object) => ({ isAxiosError: true, response: { data } })

describe('emailed account links', () => {
  // A block body: a function returned from beforeEach would be run again as cleanup.
  beforeEach(() => {
    post.mockReset()
  })
  afterEach(cleanup)

  it('asks for a reset link and shows the answer without claiming an email was sent', async () => {
    post.mockResolvedValue({ data: { message: 'If an account exists for that address, a link has been sent.' } })
    open(<ResetPassword />, '/reset-password')

    type(/email/i, 'learner@example.com')
    fireEvent.click(screen.getByRole('button', { name: /send reset link/i }))

    expect(await screen.findByRole('status')).toHaveTextContent('If an account exists')
    expect(post).toHaveBeenCalledWith('/password/reset-request', { email: 'learner@example.com' })
  })

  it('shows why a reset link could not be requested', async () => {
    post.mockRejectedValue(refusal({ message: 'Password reset is not available at the moment.' }))
    open(<ResetPassword />, '/reset-password')

    type(/email/i, 'learner@example.com')
    fireEvent.click(screen.getByRole('button', { name: /send reset link/i }))

    expect(await screen.findByRole('alert')).toHaveTextContent('not available')
    expect(screen.queryByRole('status')).not.toBeInTheDocument()
  })

  it('sets a new password with the values from the link', async () => {
    post.mockResolvedValue({ data: { message: 'Your password has been changed.' } })
    open(<ResetPassword />, '/reset-password#token=abc123&email=learner%2Btest%40example.com')

    choosePassword('Brand-New-Secret-8', /change password/i)

    expect(await screen.findByRole('status')).toHaveTextContent('has been changed')
    expect(post).toHaveBeenCalledWith('/password/reset', {
      email: 'learner+test@example.com',
      token: 'abc123',
      password: 'Brand-New-Secret-8',
      password_confirmation: 'Brand-New-Secret-8',
    })
  })

  it('does not send passwords that differ', async () => {
    open(<ResetPassword />, '/reset-password#token=abc123&email=learner%40example.com')

    choosePassword('Brand-New-Secret-8', /change password/i, 'Something-Else-9')

    expect(await screen.findByText('The passwords do not match')).toBeInTheDocument()
    expect(post).not.toHaveBeenCalled()
  })

  it('activates an invited administrator', async () => {
    post.mockResolvedValue({ data: { message: 'Your administrator account is ready.' } })
    open(<ActivateAdmin />, '/activate-admin#token=invite-1')

    choosePassword('Fresh-Admin-Pass-1', /activate account/i)

    expect(await screen.findByRole('status')).toHaveTextContent('is ready')
    expect(post).toHaveBeenCalledWith('/admin-invitations/accept', {
      token: 'invite-1',
      password: 'Fresh-Admin-Pass-1',
      password_confirmation: 'Fresh-Admin-Pass-1',
    })
  })

  it('shows the reason when activation is refused', async () => {
    post.mockRejectedValue(refusal({ message: 'Invalid.', errors: { password: ['Choose a stronger password.'] } }))
    open(<ActivateAdmin />, '/activate-admin#token=invite-1')

    choosePassword('Fresh-Admin-Pass-1', /activate account/i)

    expect(await screen.findByRole('alert')).toHaveTextContent('Choose a stronger password.')
  })

  it('offers no form when the activation link has no token', () => {
    open(<ActivateAdmin />, '/activate-admin')

    expect(screen.getByRole('alert')).toHaveTextContent('incomplete')
    expect(screen.queryByLabelText(/new password/i)).not.toBeInTheDocument()
  })
})
