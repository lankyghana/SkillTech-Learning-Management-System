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

/** What the API said about a failed request: its status, its stable `code`, and the rest of the body. */
export const apiErrorDetails = (error: unknown): { status: number | null; code: string | null; body: Record<string, unknown> } => {
  if (!axios.isAxiosError(error)) return { status: null, code: null, body: {} }

  const body = (error.response?.data && typeof error.response.data === 'object' ? error.response.data : {}) as Record<string, unknown>

  return { status: error.response?.status ?? null, code: typeof body.code === 'string' ? body.code : null, body }
}

/** Every validation message of a 422, one per line, so a form can show all of them. */
export const apiErrorMessages = (error: unknown, fallback = 'Something went wrong. Please try again.'): string[] => {
  if (axios.isAxiosError(error)) {
    const errors = (error.response?.data as { errors?: Record<string, unknown> } | undefined)?.errors
    const messages = errors ? Object.values(errors).flatMap((value) => (Array.isArray(value) ? value : [value])).filter((value): value is string => typeof value === 'string') : []

    if (messages.length > 0) return [...new Set(messages)]
  }

  return [apiErrorMessage(error, fallback)]
}
