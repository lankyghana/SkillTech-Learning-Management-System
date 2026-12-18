import { describe, it, expect, vi, beforeEach } from 'vitest'
import { AxiosError } from 'axios'
import { useAuthStore, NextStepError, RoleMismatchError } from '@/store/authStore'

const api = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))

vi.mock('@/lib/api', () => ({ api }))

const apiFailure = (status: number, data: unknown) =>
  Object.assign(new AxiosError('Request failed'), { response: { status, data } })

const credentials = { email: 'a@example.com', password: 'password1' }

beforeEach(() => {
  vi.clearAllMocks()
  vi.spyOn(console, 'error').mockImplementation(() => {})
  localStorage.clear()
  useAuthStore.setState({ user: null, appUser: null, token: null, enrollmentIntentId: null, loading: true, initialized: false })
})

describe('authStore.signIn', () => {
  it('stores the token and the user after a successful sign-in', async () => {
    const user = { id: 'u1', role: 'student' }
    api.post.mockResolvedValue({ data: { user, token: 'tok-1' } })

    await useAuthStore.getState().signIn({ ...credentials, login_as: 'student' })

    expect(api.post).toHaveBeenCalledWith('/login', { ...credentials, login_as: 'student' })
    expect(useAuthStore.getState().token).toBe('tok-1')
    expect(useAuthStore.getState().user).toEqual(user)
    expect(localStorage.getItem('auth_token')).toBe('tok-1')
  })

  it('clears a remembered enrollment once the user is signed in', async () => {
    useAuthStore.getState().setEnrollmentIntentId('intent-old')
    api.post.mockResolvedValue({ data: { user: { id: 'u1', role: 'student' }, token: 'tok-1' } })

    await useAuthStore.getState().signIn({ ...credentials, login_as: 'student' })

    expect(useAuthStore.getState().enrollmentIntentId).toBeNull()
    expect(localStorage.getItem('enrollment_intent_id')).toBeNull()
  })

  it('sends someone who has not paid to course selection and issues no token', async () => {
    api.post.mockResolvedValue({ data: { next_step: 'select-course', enrollment_intent_id: 'intent-1', message: 'Finish enrolling.' } })

    const attempt = useAuthStore.getState().signIn({ ...credentials, login_as: 'student' })

    await expect(attempt).rejects.toBeInstanceOf(NextStepError)
    await expect(attempt).rejects.toMatchObject({ next_step: 'select-course', enrollment_intent_id: 'intent-1' })
    expect(useAuthStore.getState().enrollmentIntentId).toBe('intent-1')
    expect(useAuthStore.getState().token).toBeNull()
  })

  it('treats a 403 with a next step the same way', async () => {
    api.post.mockRejectedValue(apiFailure(403, { next_step: 'select-course', enrollment_intent_id: 'intent-2', message: 'Payment required.' }))

    await expect(useAuthStore.getState().signIn({ ...credentials, login_as: 'student' })).rejects.toMatchObject({
      name: 'NextStepError',
      enrollment_intent_id: 'intent-2',
    })
    expect(useAuthStore.getState().enrollmentIntentId).toBe('intent-2')
  })

  it('drops a token left by a previous user when enrollment must continue', async () => {
    useAuthStore.getState().setToken('stale-token')
    useAuthStore.getState().setUser({ id: 'old', role: 'student' } as never)
    api.post.mockResolvedValue({ data: { next_step: 'select-course', enrollment_intent_id: 'intent-3' } })

    await useAuthStore.getState().signIn({ ...credentials, login_as: 'student' }).catch(() => undefined)

    expect(useAuthStore.getState().token).toBeNull()
    expect(useAuthStore.getState().user).toBeNull()
    expect(localStorage.getItem('auth_token')).toBeNull()
  })

  it('refuses a role mismatch without storing anything', async () => {
    api.post.mockRejectedValue(apiFailure(403, { code: 'ROLE_MISMATCH', actual_role: 'admin' }))

    const attempt = useAuthStore.getState().signIn({ ...credentials, login_as: 'student' })

    await expect(attempt).rejects.toBeInstanceOf(RoleMismatchError)
    await expect(attempt).rejects.toMatchObject({ code: 'ROLE_MISMATCH', login_as: 'student', actual_role: 'admin' })
    expect(useAuthStore.getState().token).toBeNull()
    expect(useAuthStore.getState().user).toBeNull()
    expect(localStorage.getItem('auth_token')).toBeNull()
  })

  it('reports the message the API sent for rejected credentials', async () => {
    api.post.mockRejectedValue(apiFailure(401, { message: 'Invalid credentials.' }))

    await expect(useAuthStore.getState().signIn({ ...credentials, login_as: 'student' })).rejects.toThrow('Invalid credentials.')
    expect(useAuthStore.getState().token).toBeNull()
  })

  it('reports the first validation error when the API sends several', async () => {
    api.post.mockRejectedValue(apiFailure(422, { errors: { email: ['The email field is required.'], password: ['Required.'] } }))

    await expect(useAuthStore.getState().signIn({ ...credentials, login_as: 'student' })).rejects.toThrow('The email field is required.')
  })

  it('falls back to a generic message for an unknown failure', async () => {
    api.post.mockRejectedValue('boom')

    await expect(useAuthStore.getState().signIn({ ...credentials, login_as: 'student' })).rejects.toThrow('An unexpected error occurred')
  })
})

describe('authStore.initialize', () => {
  it('has no user when there is no stored token', async () => {
    await useAuthStore.getState().initialize()

    expect(api.get).not.toHaveBeenCalled()
    expect(useAuthStore.getState()).toMatchObject({ user: null, loading: false, initialized: true })
  })

  it('loads the current user when a token is stored', async () => {
    localStorage.setItem('auth_token', 'tok-1')
    api.get.mockResolvedValue({ data: { id: 'u1', role: 'instructor' } })

    await useAuthStore.getState().initialize()

    expect(api.get).toHaveBeenCalledWith('/user')
    expect(useAuthStore.getState().user).toEqual({ id: 'u1', role: 'instructor' })
    expect(useAuthStore.getState().getUserRole()).toBe('instructor')
    expect(useAuthStore.getState().initialized).toBe(true)
  })

  it('discards a token the server no longer accepts', async () => {
    localStorage.setItem('auth_token', 'expired')
    api.get.mockRejectedValue(apiFailure(401, { message: 'Unauthenticated.' }))

    await useAuthStore.getState().initialize()

    expect(localStorage.getItem('auth_token')).toBeNull()
    expect(useAuthStore.getState()).toMatchObject({ user: null, token: null, loading: false, initialized: true })
  })
})

describe('authStore.signUp', () => {
  const details = ['Ama Mensah', 'ama@example.com', '+233241234567', 'password1'] as const

  it('does not sign the new user in and remembers the enrollment', async () => {
    api.post.mockResolvedValue({ data: { enrollment_intent_id: 'intent-9', next_step: 'select-course' } })

    const result = await useAuthStore.getState().signUp(...details)

    expect(api.post).toHaveBeenCalledWith('/register', {
      full_name: 'Ama Mensah',
      email: 'ama@example.com',
      phone: '+233241234567',
      password: 'password1',
      role: 'student',
    })
    expect(result).toEqual({ enrollment_intent_id: 'intent-9', next_step: 'select-course' })
    expect(useAuthStore.getState().enrollmentIntentId).toBe('intent-9')
    expect(useAuthStore.getState().token).toBeNull()
    expect(useAuthStore.getState().user).toBeNull()
  })

  it('does not keep an enrollment for accounts that go straight to login', async () => {
    useAuthStore.getState().setEnrollmentIntentId('old')
    api.post.mockResolvedValue({ data: { enrollment_intent_id: 'intent-9', next_step: 'login' } })

    await useAuthStore.getState().signUp(...details, 'instructor')

    expect(useAuthStore.getState().enrollmentIntentId).toBeNull()
  })

  it('reports a registration error from the API', async () => {
    api.post.mockRejectedValue(apiFailure(422, { errors: { email: ['The email has already been taken.'] } }))

    await expect(useAuthStore.getState().signUp(...details)).rejects.toThrow('The email has already been taken.')
  })
})

describe('authStore.signOut', () => {
  it('clears the session', async () => {
    api.post.mockResolvedValue({ data: {} })
    useAuthStore.getState().setToken('tok-1')
    useAuthStore.getState().setUser({ id: 'u1', role: 'student' } as never)

    await useAuthStore.getState().signOut()

    expect(api.post).toHaveBeenCalledWith('/logout')
    expect(useAuthStore.getState()).toMatchObject({ user: null, appUser: null, token: null })
    expect(localStorage.getItem('auth_token')).toBeNull()
  })

  it('clears the session even when the server cannot be reached', async () => {
    api.post.mockRejectedValue(new Error('offline'))
    useAuthStore.getState().setToken('tok-1')
    useAuthStore.getState().setUser({ id: 'u1', role: 'student' } as never)

    await useAuthStore.getState().signOut()

    expect(useAuthStore.getState().user).toBeNull()
    expect(localStorage.getItem('auth_token')).toBeNull()
  })
})

describe('authStore.initialize sharing', () => {
  it('asks the server for the user once when several guards ask at the same time', async () => {
    localStorage.setItem('auth_token', 'tok')
    let answer: (value: { data: unknown }) => void = () => {}
    api.get.mockReturnValue(new Promise((resolve) => (answer = resolve)))

    const first = useAuthStore.getState().initialize()
    const second = useAuthStore.getState().initialize()
    answer({ data: { id: 'u1', role: 'student' } })
    await Promise.all([first, second])

    expect(api.get).toHaveBeenCalledTimes(1)
    expect(useAuthStore.getState().user).toEqual({ id: 'u1', role: 'student' })
  })

  it('asks again later, once the first answer is in', async () => {
    localStorage.setItem('auth_token', 'tok')
    api.get.mockResolvedValue({ data: { id: 'u1', role: 'student' } })

    await useAuthStore.getState().initialize()
    await useAuthStore.getState().initialize()

    expect(api.get).toHaveBeenCalledTimes(2)
  })
})
