import axios from 'axios'

/** The explanation the API sent with an error, or the fallback when there is none. */
export const apiErrorMessage = (error: unknown, fallback = 'Something went wrong. Please try again.'): string => {
  if (axios.isAxiosError(error)) {
    const data = error.response?.data as { message?: unknown; errors?: Record<string, unknown> } | undefined
    const first = data?.errors ? Object.values(data.errors)[0] : undefined

    if (Array.isArray(first) && typeof first[0] === 'string') return first[0]
    if (typeof data?.message === 'string' && data.message.trim()) return data.message
  }

  return fallback
}
