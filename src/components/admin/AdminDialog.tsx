import { ReactNode, useEffect, useId, useRef } from 'react'
import { createPortal } from 'react-dom'

interface AdminDialogProps {
  title: string
  description?: string
  onClose: () => void
  children: ReactNode
  /** Wider panel, for forms with several fields. */
  wide?: boolean
}

const FOCUSABLE = 'a[href], button, input, select, textarea, [tabindex]:not([tabindex="-1"])'

/**
 * A modal dialog for admin forms. Escape closes it; clicking outside does not, so typed text is not
 * lost by accident. Focus moves into the dialog and returns to the button that opened it.
 */
export const AdminDialog = ({ title, description, onClose, children, wide }: AdminDialogProps) => {
  const titleId = useId()
  const descriptionId = useId()
  const panel = useRef<HTMLDivElement>(null)
  // The latest handler, so the listener below can be added once.
  const close = useRef(onClose)
  close.current = onClose

  useEffect(() => {
    const opener = document.activeElement as HTMLElement | null
    panel.current?.querySelector<HTMLElement>('input, select, textarea, button:not([data-dismiss])')?.focus()

    const onKey = (event: KeyboardEvent) => {
      if (event.key === 'Escape') {
        event.stopPropagation()
        close.current()
        return
      }
      if (event.key !== 'Tab' || !panel.current) return

      // Keep Tab inside the dialog.
      const focusable = [...panel.current.querySelectorAll<HTMLElement>(FOCUSABLE)].filter((element) => !element.hasAttribute('disabled'))
      if (focusable.length === 0) return
      const firstElement = focusable[0]
      const lastElement = focusable[focusable.length - 1]
      if (event.shiftKey && document.activeElement === firstElement) {
        event.preventDefault()
        lastElement.focus()
      } else if (!event.shiftKey && document.activeElement === lastElement) {
        event.preventDefault()
        firstElement.focus()
      }
    }

    document.addEventListener('keydown', onKey)
    return () => {
      document.removeEventListener('keydown', onKey)
      opener?.focus?.()
    }
  }, [])

  return createPortal(
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 p-4 font-admin">
      <div
        ref={panel}
        role="dialog"
        aria-modal="true"
        aria-labelledby={titleId}
        aria-describedby={description ? descriptionId : undefined}
        className={`max-h-[90vh] w-full overflow-y-auto rounded-[28px] bg-white p-6 shadow-xl sm:p-8 ${wide ? 'max-w-2xl' : 'max-w-lg'}`}
      >
        <h2 id={titleId} className="text-2xl font-bold text-text">
          {title}
        </h2>
        {description && (
          <p id={descriptionId} className="mt-1 text-sm text-text-soft">
            {description}
          </p>
        )}
        <div className="mt-5">{children}</div>
      </div>
    </div>,
    document.body
  )
}
