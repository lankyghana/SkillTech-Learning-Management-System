import { useEffect, useRef, useState } from 'react'
import { Link } from 'react-router-dom'
import { Bell } from 'lucide-react'
import { useAdminAlerts } from '@/hooks/useAdminAlerts'

/**
 * The bell in the admin top bar. It lists what needs attention right now (overdue installments and
 * payment records that disagree), each linking to the page where it can be dealt with.
 */
export const AdminNotifications = () => {
  const { state, refresh } = useAdminAlerts()
  const [open, setOpen] = useState(false)
  const containerRef = useRef<HTMLDivElement>(null)
  const buttonRef = useRef<HTMLButtonElement>(null)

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

  const alerts = state.status === 'ready' ? state.alerts : []
  const failed = state.status === 'ready' ? state.failed : 0
  const total = alerts.length
  const label = total > 0 ? `Notifications, ${total} ${total === 1 ? 'item needs' : 'items need'} attention` : 'Notifications'

  const toggle = () => {
    // Read again each time the list is opened, so it is never an old answer.
    if (!open) refresh()
    setOpen((value) => !value)
  }

  return (
    <div ref={containerRef} className="relative shrink-0">
      <button
        ref={buttonRef}
        type="button"
        onClick={toggle}
        aria-label={label}
        aria-expanded={open}
        aria-controls="admin-notifications"
        className="relative flex h-11 w-11 items-center justify-center rounded-full bg-white text-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
      >
        <Bell className="h-5 w-5" aria-hidden="true" />
        {total > 0 && (
          <span
            aria-hidden="true"
            className="absolute right-1.5 top-1.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-red-600 px-1 text-[10px] font-bold leading-none text-white"
          >
            {total}
          </span>
        )}
      </button>

      {open && (
        <div
          id="admin-notifications"
          role="region"
          aria-label="Notifications"
          aria-busy={state.status === 'loading'}
          className="fixed inset-x-4 top-[84px] z-40 rounded-2xl border border-slate-200 bg-white p-2 text-sm sm:absolute sm:inset-x-auto sm:right-0 sm:top-full sm:mt-2 sm:w-80"
        >
          <p className="px-3 pb-1 pt-2 text-[11px] font-semibold uppercase tracking-[0.08em] text-text-soft">Needs attention</p>

          {state.status === 'loading' && <p className="px-3 py-3 text-text-soft">Checking…</p>}

          {state.status === 'ready' && alerts.length === 0 && failed === 0 && (
            <div className="px-3 py-3">
              <p className="font-semibold text-text">Nothing needs attention</p>
              <p className="mt-1 text-xs text-text-soft">Overdue installments and payment records are all clear.</p>
            </div>
          )}

          {alerts.length > 0 && (
            <ul>
              {alerts.map((alert) => (
                <li key={alert.id}>
                  <Link
                    to={alert.to}
                    onClick={() => setOpen(false)}
                    className="block rounded-xl px-3 py-2.5 hover:bg-admin-panel focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                  >
                    <span className="block font-semibold text-text">
                      {alert.atLeast ? `At least ${alert.title}` : alert.title}
                    </span>
                    <span className="mt-0.5 block text-xs text-text-soft">{alert.detail}</span>
                  </Link>
                </li>
              ))}
            </ul>
          )}

          {state.status === 'ready' && failed > 0 && (
            <div role="alert" className="mx-1 mt-1 rounded-xl bg-red-50 px-3 py-2.5 text-xs text-red-700">
              {failed === 1 ? "One check couldn't be loaded." : "The checks couldn't be loaded."}{' '}
              <button type="button" onClick={refresh} className="font-semibold underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
                Try again
              </button>
            </div>
          )}
        </div>
      )}
    </div>
  )
}
