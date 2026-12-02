import { useEffect, useRef, useState } from 'react'
import { Link } from 'react-router-dom'
import { ChevronDown, HelpCircle, LogOut } from 'lucide-react'
import { Avatar } from '@/components/admin/Avatar'
import type { User } from '@/types'

interface AdminProfileMenuProps {
  user: User | null
  onSignOut: () => void
}

/** The signed-in administrator in the top bar, with sign-out. */
export const AdminProfileMenu = ({ user, onSignOut }: AdminProfileMenuProps) => {
  const [open, setOpen] = useState(false)
  const containerRef = useRef<HTMLDivElement>(null)
  const buttonRef = useRef<HTMLButtonElement>(null)

  const name = user?.full_name || user?.name || user?.email || 'Administrator'
  const email = user?.email ?? ''

  useEffect(() => {
    if (!open) return

    const closeOnOutsideClick = (event: MouseEvent) => {
      if (!containerRef.current?.contains(event.target as Node)) setOpen(false)
    }
    const closeOnEscape = (event: KeyboardEvent) => {
      if (event.key !== 'Escape') return
      setOpen(false)
      buttonRef.current?.focus()
    }

    document.addEventListener('mousedown', closeOnOutsideClick)
    document.addEventListener('keydown', closeOnEscape)
    return () => {
      document.removeEventListener('mousedown', closeOnOutsideClick)
      document.removeEventListener('keydown', closeOnEscape)
    }
  }, [open])

  return (
    <div ref={containerRef} className="relative shrink-0">
      <button
        ref={buttonRef}
        type="button"
        onClick={() => setOpen((value) => !value)}
        aria-expanded={open}
        aria-controls="admin-profile-menu"
        aria-label={`Account menu for ${name}`}
        className="flex items-center gap-3 rounded-full text-left focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
      >
        <Avatar name={name} src={user?.avatar_url} />
        <span className="hidden min-w-0 md:block">
          <span className="block max-w-[190px] truncate text-[15px] font-semibold leading-tight text-text">{name}</span>
          <span className="block max-w-[190px] truncate text-xs text-text-soft">{email}</span>
        </span>
        <ChevronDown className="hidden h-4 w-4 text-text-soft md:block" aria-hidden="true" />
      </button>

      {open && (
        <div
          id="admin-profile-menu"
          className="absolute right-0 top-full z-40 mt-2 w-64 rounded-2xl border border-slate-200 bg-white p-2 text-sm"
        >
          <div className="border-b border-slate-200 px-3 pb-3 pt-1">
            <p className="truncate font-semibold text-text">{name}</p>
            <p className="truncate text-xs text-text-soft">{email}</p>
            <p className="mt-1 text-xs font-semibold text-primary">Administrator</p>
          </div>
          <Link
            to="/help-center"
            onClick={() => setOpen(false)}
            className="mt-1 flex items-center gap-3 rounded-xl px-3 py-2.5 text-text hover:bg-admin-panel focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
          >
            <HelpCircle className="h-4 w-4" aria-hidden="true" />
            Help center
          </Link>
          <button
            type="button"
            onClick={onSignOut}
            className="flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-red-600 hover:bg-red-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
          >
            <LogOut className="h-4 w-4" aria-hidden="true" />
            Log out
          </button>
        </div>
      )}
    </div>
  )
}
