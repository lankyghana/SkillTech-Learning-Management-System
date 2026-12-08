import { useEffect, useRef, useState, type ReactNode } from 'react'
import { Link } from 'react-router-dom'
import { formatDistanceToNow } from 'date-fns'
import { X } from 'lucide-react'
import { useNotifications } from '@/hooks/useNotifications'
import type { PortalNotification } from '@/services/notifications'

// The notification indicator and list used by every portal's top bar (#7).

interface Props {
  /** Id of the panel, unique on the page. */
  id: string
  buttonClassName: string
  icon: ReactNode
  /** What will appear here, shown while there is nothing. */
  emptyHint: string
  onOpen?: () => void
  /** A portal's own section above the list. Call `close` when one of its links is followed. */
  extra?: (close: () => void) => ReactNode
  /** Added to the number on the bell, and described by `extraLabel`. */
  extraCount?: number
  extraLabel?: string
}

const focusRing = 'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary'

/** Only a path inside the application is followed. */
const internalPath = (link: string | null) => (link && /^\/(?![/\\])/.test(link) ? link : null)

const age = (value: string) => {
  const date = new Date(value)
  return Number.isNaN(date.getTime()) ? '' : formatDistanceToNow(date, { addSuffix: true })
}

export const NotificationBell = ({ id, buttonClassName, icon, emptyHint, onOpen, extra, extraCount = 0, extraLabel }: Props) => {
  const { unread, items, status, actionFailed, hasMore, refresh, loadMore, markRead, markAllRead, dismiss } = useNotifications()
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

  const toggle = () => {
    // Read again each time the list is opened, so it is never an old answer.
    if (!open) {
      refresh()
      onOpen?.()
    }
    setOpen((value) => !value)
  }

  const close = () => setOpen(false)
  const total = unread + extraCount
  const label = ['Notifications', unread > 0 ? `${unread} unread` : null, extraCount > 0 ? extraLabel : null]
    .filter(Boolean)
    .join(', ')

  const renderItem = (item: PortalNotification) => {
    const to = internalPath(item.link)
    const content = (
      <>
        <span className="flex items-start gap-2">
          {!item.read_at && <span aria-hidden="true" className="mt-1.5 h-2 w-2 shrink-0 rounded-full bg-primary" />}
          <span className={`min-w-0 break-words text-slate-900 ${item.read_at ? 'font-medium' : 'font-semibold'}`}>
            {!item.read_at && <span className="sr-only">Unread: </span>}
            {item.title}
          </span>
        </span>
        {item.body && <span className="mt-0.5 block whitespace-pre-line break-words text-xs text-slate-600">{item.body}</span>}
        <span className="mt-1 block text-[11px] text-slate-500">{age(item.created_at)}</span>
      </>
    )
    const rowClass = `block min-w-0 flex-1 rounded-xl px-3 py-2.5 text-left hover:bg-slate-50 ${focusRing}`

    return (
      <li key={item.id} className="flex items-start gap-1">
        {to ? (
          <Link
            to={to}
            onClick={() => {
              markRead(item)
              close()
            }}
            className={rowClass}
          >
            {content}
          </Link>
        ) : (
          <button type="button" onClick={() => markRead(item)} className={rowClass}>
            {content}
          </button>
        )}
        <button
          type="button"
          onClick={() => dismiss(item)}
          aria-label={`Dismiss: ${item.title}`}
          className={`mt-1.5 shrink-0 rounded-full p-1.5 text-slate-500 hover:bg-slate-100 hover:text-slate-900 ${focusRing}`}
        >
          <X className="h-4 w-4" aria-hidden="true" />
        </button>
      </li>
    )
  }

  return (
    <div ref={containerRef} className="relative shrink-0">
      <button
        ref={buttonRef}
        type="button"
        onClick={toggle}
        aria-label={label}
        aria-expanded={open}
        aria-controls={id}
        className={buttonClassName}
      >
        {icon}
        {total > 0 && (
          <span
            aria-hidden="true"
            className="absolute right-1.5 top-1.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-red-600 px-1 text-[10px] font-bold leading-none text-white"
          >
            {total > 99 ? '99+' : total}
          </span>
        )}
      </button>

      {open && (
        <div
          id={id}
          role="region"
          aria-label="Notifications"
          className="fixed inset-x-4 top-[84px] z-50 max-h-[70vh] overflow-y-auto rounded-2xl border border-slate-200 bg-white p-2 text-sm shadow-xl sm:absolute sm:inset-x-auto sm:right-0 sm:top-full sm:mt-2 sm:w-80"
        >
          {extra?.(close)}

          <div className="flex items-center justify-between gap-2 px-3 pb-1 pt-2">
            <p className="text-[11px] font-semibold uppercase tracking-[0.08em] text-slate-600">Notifications</p>
            {unread > 0 && (
              <button type="button" onClick={markAllRead} className={`text-xs font-semibold text-slate-900 underline ${focusRing}`}>
                Mark all as read
              </button>
            )}
          </div>

          {actionFailed && (
            <p role="alert" className="mx-1 mb-1 rounded-xl bg-red-50 px-3 py-2 text-xs text-red-700">
              That didn’t work. Please try again.
            </p>
          )}

          {(status === 'idle' || status === 'loading') && <p className="px-3 py-3 text-slate-600">Loading…</p>}

          {status === 'error' && (
            <div role="alert" className="mx-1 rounded-xl bg-red-50 px-3 py-2.5 text-xs text-red-700">
              Your notifications couldn’t be loaded.{' '}
              <button type="button" onClick={refresh} className={`font-semibold underline ${focusRing}`}>
                Reload
              </button>
            </div>
          )}

          {status === 'ready' && items.length === 0 && !hasMore && (
            <div className="px-3 py-3">
              <p className="font-semibold text-slate-900">No notifications yet</p>
              <p className="mt-1 text-xs text-slate-600">{emptyHint}</p>
            </div>
          )}

          {status === 'ready' && items.length > 0 && <ul>{items.map(renderItem)}</ul>}

          {status === 'ready' && hasMore && (
            <button type="button" onClick={loadMore} className={`w-full rounded-xl px-3 py-2 text-xs font-semibold text-slate-900 hover:bg-slate-50 ${focusRing}`}>
              Show older
            </button>
          )}
        </div>
      )}
    </div>
  )
}
