import { FormEvent, useState } from 'react'
import { AdminDialog } from '@/components/admin/AdminDialog'
import { adminButton } from '@/components/admin/adminButtonStyles'
import { apiErrorMessages } from '@/lib/apiError'
import { sendNotification } from '@/services/adminApi'

interface SendNotificationDialogProps {
  recipient: { id: number; name: string }
  onClose: () => void
  onSent: () => void
}

const inputStyles = 'h-11 w-full rounded-full border border-slate-300 bg-white px-4 text-sm text-text focus:outline-none focus:ring-2 focus:ring-primary'

/**
 * Write to one account (#7). It lands in their notification bell straight away, so unlike a notice
 * there is no draft step: the dialog says so before it sends. A link, if given, must be a path inside
 * the application; the server checks it again.
 */
export const SendNotificationDialog = ({ recipient, onClose, onSent }: SendNotificationDialogProps) => {
  const [title, setTitle] = useState('')
  const [body, setBody] = useState('')
  const [link, setLink] = useState('')
  const [busy, setBusy] = useState(false)
  const [errors, setErrors] = useState<string[]>([])
  const valid = title.trim() !== ''

  const submit = async (event: FormEvent) => {
    event.preventDefault()
    if (!valid || busy) return

    setBusy(true)
    setErrors([])
    try {
      await sendNotification({ user_id: recipient.id, title: title.trim(), ...(body.trim() ? { body: body.trim() } : {}), ...(link.trim() ? { link: link.trim() } : {}) })
      onSent()
    } catch (error) {
      setErrors(apiErrorMessages(error, 'The notification was not sent.'))
      setBusy(false)
    }
  }

  return (
    <AdminDialog title={`Send a notification to ${recipient.name}`} description="It appears in their notification bell straight away and is recorded in the audit log. Use a notice for something that must stay on their account." onClose={onClose} wide>
      <form onSubmit={submit} noValidate className="space-y-4">
        <div>
          <label htmlFor="notification-title" className="block text-sm font-semibold text-text">
            Title
          </label>
          <input id="notification-title" maxLength={150} value={title} onChange={(event) => setTitle(event.target.value)} className={`mt-1 ${inputStyles}`} />
        </div>
        <div>
          <label htmlFor="notification-body" className="block text-sm font-semibold text-text">
            Message <span className="font-normal text-text-soft">(optional)</span>
          </label>
          <textarea id="notification-body" rows={4} maxLength={2000} value={body} onChange={(event) => setBody(event.target.value)} className="mt-1 w-full rounded-2xl border border-slate-300 px-4 py-3 text-sm focus:outline-none focus:ring-2 focus:ring-primary" />
        </div>
        <div>
          <label htmlFor="notification-link" className="block text-sm font-semibold text-text">
            Link <span className="font-normal text-text-soft">(optional, a page in the app such as /dashboard/payments)</span>
          </label>
          <input id="notification-link" maxLength={500} value={link} onChange={(event) => setLink(event.target.value)} className={`mt-1 ${inputStyles}`} />
        </div>

        {errors.length > 0 && (
          <div role="alert" className="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
            {errors.map((message) => (
              <p key={message}>{message}</p>
            ))}
          </div>
        )}

        <div className="flex flex-wrap justify-end gap-3 pt-2">
          <button type="button" data-dismiss onClick={onClose} className={adminButton('outline')}>
            Cancel
          </button>
          <button type="submit" disabled={!valid || busy} className={adminButton('primary')}>
            {busy ? 'Sending…' : 'Send notification'}
          </button>
        </div>
      </form>
    </AdminDialog>
  )
}
