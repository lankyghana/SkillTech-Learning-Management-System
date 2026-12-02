import { useEffect, useState } from 'react'
import { Search } from 'lucide-react'

interface DebouncedSearchProps {
  label: string
  placeholder: string
  value: string
  /** Called 300 ms after typing stops, with the trimmed text. */
  onChange: (value: string) => void
}

/** A search box that tells its page what was typed only once typing pauses (the API limit is 100 characters). */
export const DebouncedSearch = ({ label, placeholder, value, onChange }: DebouncedSearchProps) => {
  const [text, setText] = useState(value)

  // A change from outside (the address, a reset) replaces what is typed.
  useEffect(() => setText(value), [value])

  useEffect(() => {
    const trimmed = text.trim()
    if (trimmed === value) return

    const timer = window.setTimeout(() => onChange(trimmed), 300)
    return () => window.clearTimeout(timer)
  }, [text, value, onChange])

  return (
    <div className="relative min-w-[200px] max-w-[360px] flex-1">
      <Search className="pointer-events-none absolute left-3.5 top-1/2 h-4 w-4 -translate-y-1/2 text-text-soft" aria-hidden="true" />
      <input
        type="text"
        aria-label={label}
        placeholder={placeholder}
        maxLength={100}
        value={text}
        onChange={(event) => setText(event.target.value)}
        className="h-10 w-full rounded-full border border-slate-200 bg-white pl-10 pr-4 text-sm text-text placeholder:text-text-soft focus:outline-none focus:ring-2 focus:ring-primary"
      />
    </div>
  )
}
