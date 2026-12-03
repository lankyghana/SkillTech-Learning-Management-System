import { useEffect, useRef, useState, type KeyboardEvent } from 'react'
import { useNavigate } from 'react-router-dom'
import clsx from 'clsx'
import { Search } from 'lucide-react'
import { MIN_SEARCH_LENGTH, useUserSearch } from '@/hooks/useUserSearch'

const MAX_RESULTS = 6

const isApplePlatform = () => /Mac|iPhone|iPad/.test(window.navigator.platform)

/** Search box in the admin top bar. It finds users; there is no payment search yet. */
export const AdminSearch = () => {
  const navigate = useNavigate()
  const inputRef = useRef<HTMLInputElement>(null)
  const [term, setTerm] = useState('')
  const [open, setOpen] = useState(false)
  const [activeIndex, setActiveIndex] = useState(-1)
  const search = useUserSearch(term)

  const results = search.status === 'ready' ? search.users.slice(0, MAX_RESULTS) : []
  const hidden = search.status === 'ready' ? search.users.length - results.length : 0
  const showPanel = open && term.trim().length >= MIN_SEARCH_LENGTH

  useEffect(() => {
    const focusOnShortcut = (event: globalThis.KeyboardEvent) => {
      if (!(event.ctrlKey || event.metaKey) || event.altKey || event.shiftKey) return
      if (event.key.toLowerCase() !== 'k' || event.defaultPrevented) return
      // Rich text editors use the same shortcut for links.
      if (event.target instanceof HTMLElement && event.target.isContentEditable) return

      event.preventDefault()
      inputRef.current?.focus()
      inputRef.current?.select()
    }

    window.addEventListener('keydown', focusOnShortcut)
    return () => window.removeEventListener('keydown', focusOnShortcut)
  }, [])

  const openInUsers = (query: string) => {
    setOpen(false)
    setTerm('')
    setActiveIndex(-1)
    inputRef.current?.blur()
    navigate(`/admin/users?search=${encodeURIComponent(query)}`)
  }

  const handleKeyDown = (event: KeyboardEvent<HTMLInputElement>) => {
    if (event.key === 'Escape') {
      event.preventDefault()
      if (showPanel) setOpen(false)
      else setTerm('')
      return
    }

    if (event.key === 'Enter') {
      const selected = results[activeIndex]
      const query = selected ? selected.email : term.trim()
      if (query.length >= MIN_SEARCH_LENGTH) openInUsers(query)
      return
    }

    if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') return

    event.preventDefault()
    setOpen(true)
    if (results.length === 0) return

    const step = event.key === 'ArrowDown' ? 1 : -1
    setActiveIndex((current) => {
      if (current === -1) return step === 1 ? 0 : results.length - 1
      return (current + step + results.length) % results.length
    })
  }

  return (
    <div
      className="relative min-w-0 flex-1 sm:max-w-[340px]"
      onBlur={(event) => {
        if (!event.currentTarget.contains(event.relatedTarget)) setOpen(false)
      }}
    >
      <div className="flex h-10 items-center gap-3 rounded-full bg-white px-4 focus-within:ring-2 focus-within:ring-primary">
        <Search className="h-4 w-4 shrink-0 text-text" aria-hidden="true" />
        <input
          ref={inputRef}
          type="text"
          role="combobox"
          aria-label="Search users"
          aria-expanded={showPanel}
          aria-controls="admin-search-results"
          aria-autocomplete="list"
          aria-activedescendant={showPanel && results[activeIndex] ? `admin-search-${results[activeIndex].id}` : undefined}
          autoComplete="off"
          placeholder="Search users"
          value={term}
          onChange={(event) => {
            setTerm(event.target.value)
            setActiveIndex(-1)
            setOpen(true)
          }}
          onFocus={() => setOpen(true)}
          onKeyDown={handleKeyDown}
          className="w-full min-w-0 bg-transparent text-sm text-text placeholder:text-text-soft focus:outline-none"
        />
        <kbd className="hidden shrink-0 rounded-md bg-admin-panel px-2 py-0.5 font-admin-mono text-[11px] text-text-soft sm:block">
          {isApplePlatform() ? '⌘ K' : 'Ctrl K'}
        </kbd>
      </div>

      {showPanel && (
        <div className="absolute left-0 top-full z-40 mt-2 w-[min(340px,85vw)] rounded-2xl border border-slate-200 bg-white p-2 text-sm">
          <ul id="admin-search-results" role="listbox" aria-label="Matching users">
            {results.map((user, index) => (
              <li
                key={user.id}
                id={`admin-search-${user.id}`}
                role="option"
                aria-selected={index === activeIndex}
                // Keeps focus in the box, so the list is still there when the click lands.
                onMouseDown={(event) => event.preventDefault()}
                onClick={() => openInUsers(user.email)}
                onMouseEnter={() => setActiveIndex(index)}
                className={clsx('cursor-pointer rounded-xl px-3 py-2', index === activeIndex && 'bg-admin-panel')}
              >
                <span className="flex items-center justify-between gap-3">
                  <span className="truncate font-semibold text-text">{user.full_name || user.name}</span>
                  <span className="text-xs capitalize text-text-soft">{user.role}</span>
                </span>
                <span className="block truncate text-xs text-text-soft">{user.email}</span>
              </li>
            ))}
          </ul>

          <div role="status" className="px-3 text-text-soft">
            {search.status === 'loading' && <p className="py-2">Searching…</p>}
            {search.status === 'error' && <p className="py-2 text-red-600">{search.message}</p>}
            {search.status === 'ready' && results.length === 0 && <p className="py-2">No users match.</p>}
            {hidden > 0 && <p className="py-2 text-xs">{hidden} more. Press Enter to see all in Users.</p>}
          </div>
        </div>
      )}
    </div>
  )
}
