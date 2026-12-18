import { useState } from 'react'

/** The discount code a student is typing, the one the quote was worked out with, and why one was turned down. */
export const useDiscountCode = () => {
  const [input, setInput] = useState('')
  const [applied, setApplied] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)

  return {
    input,
    setInput,
    applied,
    error,
    apply: () => {
      const text = input.trim()
      if (!text) return
      setError(null)
      setApplied(text)
    },
    remove: () => {
      setError(null)
      setInput('')
      setApplied(null)
    },
    /** The server turned the code down: say why and go back to the price without it. */
    refuse: (message: string) => {
      setError(message)
      setApplied(null)
    },
    reset: () => {
      setInput('')
      setApplied(null)
      setError(null)
    },
  }
}
