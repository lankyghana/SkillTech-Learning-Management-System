import { useEffect, useRef, type KeyboardEvent, type ReactNode } from 'react'
import { X } from 'lucide-react'

interface AdminMobileDrawerProps {
  onClose: () => void
  children: ReactNode
}

const FOCUSABLE = 'a[href], button:not([disabled])'

/** Slide-over navigation for narrow screens. Mounted only while open. */
export const AdminMobileDrawer = ({ onClose, children }: AdminMobileDrawerProps) => {
  const panelRef = useRef<HTMLDivElement>(null)

  useEffect(() => {
    const opener = document.activeElement as HTMLElement | null
    const previousOverflow = document.body.style.overflow

    document.body.style.overflow = 'hidden'
    panelRef.current?.querySelector<HTMLElement>(FOCUSABLE)?.focus()

    return () => {
      document.body.style.overflow = previousOverflow
      opener?.focus()
    }
  }, [])

  // The drawer is hidden from the `lg` breakpoint, so widening the window has to close it.
  useEffect(() => {
    const desktop = window.matchMedia?.('(min-width: 1024px)')
    if (!desktop) return

    const closeOnDesktop = () => {
      if (desktop.matches) onClose()
    }

    desktop.addEventListener('change', closeOnDesktop)
    return () => desktop.removeEventListener('change', closeOnDesktop)
  }, [onClose])

  const handleKeyDown = (event: KeyboardEvent) => {
    if (event.key === 'Escape') {
      onClose()
      return
    }

    if (event.key !== 'Tab') return

    // Keep keyboard focus inside the drawer.
    const focusable = Array.from(panelRef.current?.querySelectorAll<HTMLElement>(FOCUSABLE) ?? [])
    const first = focusable[0]
    const last = focusable[focusable.length - 1]

    if (event.shiftKey && document.activeElement === first) {
      event.preventDefault()
      last?.focus()
    } else if (!event.shiftKey && document.activeElement === last) {
      event.preventDefault()
      first?.focus()
    }
  }

  return (
    <div className="fixed inset-0 z-50 lg:hidden">
      <div className="absolute inset-0 bg-slate-900/50" onClick={onClose} aria-hidden="true" />
      <div
        ref={panelRef}
        id="admin-mobile-navigation"
        role="dialog"
        aria-modal="true"
        aria-label="Admin menu"
        onKeyDown={handleKeyDown}
        className="absolute inset-y-0 left-0 w-[280px] max-w-[85vw] overflow-y-auto bg-white p-3"
      >
        <button
          type="button"
          onClick={onClose}
          aria-label="Close menu"
          className="absolute right-5 top-5 z-10 flex h-11 w-11 items-center justify-center rounded-full bg-white text-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
        >
          <X className="h-5 w-5" aria-hidden="true" />
        </button>
        {children}
      </div>
    </div>
  )
}
