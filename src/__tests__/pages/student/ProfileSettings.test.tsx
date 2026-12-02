import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { AxiosError, AxiosHeaders } from 'axios'
import apiClient from '@/services/apiClient'
import { useAuthStore } from '@/store/authStore'
import type { User } from '@/types'
import { ProfileSettings } from '@/pages/student/ProfileSettings'

// Issue #64: students edit only permitted fields, and a password change needs the current password.

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn(), post: vi.fn() } }))

const get = vi.mocked(apiClient.get)
const post = vi.mocked(apiClient.post)

const student = {
  id: '2',
  name: 'Ama Owusu',
  full_name: 'Ama Owusu',
  email: 'ama@example.com',
  phone: '+233 24 000 0000',
  bio: '',
  avatar_url: null,
  role: 'student',
  status: 'active',
  created_at: '2026-09-12T10:00:00Z',
  updated_at: '2026-09-12T10:00:00Z',
} as User

const apiError = (status: number, data: unknown) =>
  new AxiosError(`Request failed with status code ${status}`, 'ERR_BAD_REQUEST', undefined, undefined, {
    status,
    statusText: '',
    headers: {},
    config: { headers: new AxiosHeaders() },
    data,
  })

const type = (label: RegExp, value: string) => fireEvent.change(screen.getByLabelText(label), { target: { value } })

beforeEach(() => {
  get.mockReset().mockResolvedValue({ data: [{ title: 'Frontend Foundations' }] })
  post.mockReset()
  useAuthStore.getState().setUser(student)
})

afterEach(() => {
  useAuthStore.getState().setUser(null)
})

describe('Student profile (#64)', () => {
  it('shows the student’s details, with email locked', async () => {
    render(<ProfileSettings />)

    expect(screen.getByLabelText(/full name/i)).toHaveValue('Ama Owusu')
    expect(screen.getByLabelText(/^email$/i)).toBeDisabled()
    expect(screen.getByText('12 Sep 2026')).toBeInTheDocument()
    expect(screen.getByText('Active')).toBeInTheDocument()
    expect(await screen.findByText('Frontend Foundations')).toBeInTheDocument()
  })

  it('saves only the fields a student may change', async () => {
    post.mockResolvedValueOnce({ data: { ...student, full_name: 'Ama K. Owusu' } })
    render(<ProfileSettings />)

    type(/full name/i, 'Ama K. Owusu')
    fireEvent.click(screen.getByRole('button', { name: /save changes/i }))

    expect(await screen.findByRole('status')).toHaveTextContent(/profile has been saved/i)
    const [url, body] = post.mock.calls[0]
    expect(url).toBe('/api/user/profile')
    const sent = Object.fromEntries((body as FormData).entries())
    expect(sent).toEqual({ full_name: 'Ama K. Owusu', phone: '+233 24 000 0000', bio: '' })
    expect(useAuthStore.getState().user?.full_name).toBe('Ama K. Owusu')
  })

  it('shows the server’s reason when saving fails', async () => {
    post.mockRejectedValueOnce(apiError(422, { message: 'The phone field must not be greater than 30 characters.' }))
    render(<ProfileSettings />)

    fireEvent.click(screen.getByRole('button', { name: /save changes/i }))

    expect(await screen.findByRole('alert')).toHaveTextContent(/must not be greater than 30/i)
  })

  it('will not change the password without the current password', async () => {
    render(<ProfileSettings />)

    type(/^new password$/i, 'newpass123')
    type(/confirm new password/i, 'newpass123')
    fireEvent.click(screen.getByRole('button', { name: /change password/i }))

    expect(await screen.findByRole('alert')).toHaveTextContent(/enter your current password/i)
    expect(post).not.toHaveBeenCalled()
  })

  it('checks that the new passwords match', async () => {
    render(<ProfileSettings />)

    type(/current password/i, 'oldpass123')
    type(/^new password$/i, 'newpass123')
    type(/confirm new password/i, 'newpass124')
    fireEvent.click(screen.getByRole('button', { name: /change password/i }))

    expect(await screen.findByRole('alert')).toHaveTextContent(/do not match/i)
    expect(post).not.toHaveBeenCalled()
  })

  it('sends the current and new password and clears the form on success', async () => {
    post.mockResolvedValueOnce({ data: { message: 'ok' } })
    render(<ProfileSettings />)

    type(/current password/i, 'oldpass123')
    type(/^new password$/i, 'newpass123')
    type(/confirm new password/i, 'newpass123')
    fireEvent.click(screen.getByRole('button', { name: /change password/i }))

    expect(await screen.findByRole('status')).toHaveTextContent(/password has been changed/i)
    expect(post).toHaveBeenCalledWith('/api/user/password', {
      current_password: 'oldpass123',
      password: 'newpass123',
      password_confirmation: 'newpass123',
    })
    await waitFor(() => expect(screen.getByLabelText(/current password/i)).toHaveValue(''))
  })

  it('shows the server’s reason when the current password is wrong', async () => {
    post.mockRejectedValueOnce(apiError(422, { errors: { current_password: ['The password is incorrect.'] } }))
    render(<ProfileSettings />)

    type(/current password/i, 'wrongpass1')
    type(/^new password$/i, 'newpass123')
    type(/confirm new password/i, 'newpass123')
    fireEvent.click(screen.getByRole('button', { name: /change password/i }))

    expect(await screen.findByRole('alert')).toHaveTextContent('The password is incorrect.')
  })

  it('says password changes are not available while the endpoint is missing', async () => {
    post.mockRejectedValueOnce(apiError(404, { message: 'Not Found' }))
    render(<ProfileSettings />)

    type(/current password/i, 'oldpass123')
    type(/^new password$/i, 'newpass123')
    type(/confirm new password/i, 'newpass123')
    fireEvent.click(screen.getByRole('button', { name: /change password/i }))

    expect(await screen.findByRole('alert')).toHaveTextContent(/aren.t available yet/i)
  })
})
