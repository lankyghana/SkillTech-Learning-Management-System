import { FormEvent, useState } from 'react'
import { AdminDialog } from '@/components/admin/AdminDialog'
import { adminButton } from '@/components/admin/adminButtonStyles'
import { apiErrorMessages } from '@/lib/apiError'

interface ReasonDialogProps {
  title: string
  description?: string
  confirmLabel: string
  /** `danger` styles the confirm button as a destructive action. */
  tone?: 'primary' | 'danger'
  onClose: () => void
  /** Rejecting keeps the dialog open and shows the API's explanation. */
  onConfirm: (reason: string) => Promise<void>
}

export const REASON_MIN = 3
export const REASON_MAX = 500

/** Asks for the reason the API requires (3 to 500 characters) before a change that is audited. */
export const ReasonDialog = ({ title, description, confirmLabel, tone = 'primary', onClose, onConfirm }: ReasonDialogProps) => {
  const [reason, setReason] = useState('')
  const [busy, setBusy] = useState(false)
  const [errors, setErrors] = useState<string[]>([])
  const trimmed = reason.trim()
  const valid = trimmed.length >= REASON_MIN && trimmed.length <= REASON_MAX

  const submit = async (event: FormEvent) => {
    event.preventDefault()
    if (!valid || busy) return

    setBusy(true)
    setErrors([])
    try {
      await onConfirm(trimmed)
    } catch (error) {
      setErrors(apiErrorMessages(error, 'The change was not saved.'))
      setBusy(false)
    }
  }

  return (
    <AdminDialog title={title} description={description} onClose={onClose}>
      <form onSubmit={submit} noValidate>
        <label htmlFor="admin-reason" className="block text-sm font-semibold text-text">
          Reason
        </label>
        <p id="admin-reason-help" className="mt-0.5 text-xs text-text-soft">
          Recorded in the audit log with your name. {REASON_MIN} to {REASON_MAX} characters.
        </p>
        <textarea
          id="admin-reason"
          rows={3}
          maxLength={REASON_MAX}
          value={reason}
          onChange={(event) => setReason(event.target.value)}
          aria-describedby="admin-reason-help"
          className="mt-2 w-full rounded-2xl border border-slate-300 px-4 py-3 text-sm focus:outline-none focus:ring-2 focus:ring-primary"
        />

        {errors.length > 0 && (
          <div role="alert" className="mt-3 rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
            {errors.map((message) => (
              <p key={message}>{message}</p>
            ))}
          </div>
        )}

        <div className="mt-6 flex flex-wrap justify-end gap-3">
          <button type="button" data-dismiss onClick={onClose} className={adminButton('outline')}>
            Cancel
          </button>
          <button type="submit" disabled={!valid || busy} className={adminButton(tone === 'danger' ? 'danger' : 'primary')}>
            {busy ? 'Saving…' : confirmLabel}
          </button>
        </div>
      </form>
    </AdminDialog>
  )
}
