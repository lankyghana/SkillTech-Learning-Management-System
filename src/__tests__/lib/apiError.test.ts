import { describe, it, expect } from 'vitest'
import { AxiosError } from 'axios'
import { apiErrorMessage } from '@/lib/apiError'

const failure = (data: unknown) => Object.assign(new AxiosError('Request failed'), { response: { status: 422, data } })

describe('apiErrorMessage', () => {
  it('prefers the first validation error', () => {
    expect(apiErrorMessage(failure({ message: 'Invalid.', errors: { email: ['Email is taken.'] } }))).toBe('Email is taken.')
  })

  it('uses the message when there are no validation errors', () => {
    expect(apiErrorMessage(failure({ message: 'Payment failed.' }))).toBe('Payment failed.')
  })

  it('uses the fallback for a blank message', () => {
    expect(apiErrorMessage(failure({ message: '   ' }), 'Fallback.')).toBe('Fallback.')
  })

  it('uses the fallback for an error that did not come from the API', () => {
    expect(apiErrorMessage(new Error('boom'), 'Fallback.')).toBe('Fallback.')
    expect(apiErrorMessage(undefined)).toBe('Something went wrong. Please try again.')
  })
})
