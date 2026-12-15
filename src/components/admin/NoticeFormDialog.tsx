import { FormEvent, useState } from 'react'
import { format } from 'date-fns'
import { AdminDialog } from '@/components/admin/AdminDialog'
import { adminButton } from '@/components/admin/adminButtonStyles'
import { categoryLabel, wasSeen } from '@/components/admin/noticeDisplay'
import { DebouncedSearch } from '@/components/admin/DebouncedSearch'
import { useAdminQuery } from '@/hooks/useAdminQuery'
import { apiErrorMessages } from '@/lib/apiError'
import { createNotice, listUsers, updateNotice, type NoticeInput } from '@/services/adminApi'
import type { AdminNotice, NoticeCategory } from '@/types/adminApi'

interface NoticeFormDialogProps {
  /** The notice being edited; left out to place a new one. */
  notice?: AdminNotice
  /** A student chosen before the dialog opened (from their account page). */
  student?: { id: number; name: string }
  onClose: () => void
  onSaved: () => void
}

const inputStyles = 'h-11 w-full rounded-full border border-slate-300 bg-white px-4 text-sm text-text focus:outline-none focus:ring-2 focus:ring-primary'

const toField = (value: string | null | undefined) => (value ? format(new Date(value), "yyyy-MM-dd'T'HH:mm") : '')
const fromField = (value: string) => (value ? new Date(value).toISOString() : null)

/**
 * Place a notice on one student's account, or edit one. A new notice starts as a draft. Once a
 * notice has been seen only its expiry can change (the server enforces this too).
 */
export const NoticeFormDialog = ({ notice, student, onClose, onSaved }: NoticeFormDialogProps) => {
  const seen = notice ? wasSeen(notice) : false

  const [title, setTitle] = useState(notice?.title ?? '')
  const [body, setBody] = useState(notice?.body ?? '')
  const [category, setCategory] = useState<NoticeCategory>(notice?.category ?? 'informational')
  const [recipient, setRecipient] = useState<{ id: number; name: string } | null>(notice?.student ?? student ?? null)
  const [search, setSearch] = useState('')
  const [publishAt, setPublishAt] = useState(toField(notice?.publish_at))
  const [expiresAt, setExpiresAt] = useState(toField(notice?.expires_at))
  const [busy, setBusy] = useState(false)
  const [errors, setErrors] = useState<string[]>([])

  const lookingUp = !notice && recipient === null && search.trim().length >= 2
  const { state: found } = useAdminQuery(
    (signal) => (lookingUp ? listUsers({ role: 'student', search: search.trim(), per_page: 8 }, signal) : Promise.resolve(null)),
    `notice-student:${lookingUp ? search.trim() : ''}`,
    "We couldn't search the students."
  )
  const matches = found.status === 'ready' && found.data ? found.data.data : []

  const valid = title.trim().length >= 2 && body.trim() !== '' && recipient !== null

  const submit = async (event: FormEvent) => {
    event.preventDefault()
    if (!valid || busy || !recipient) return

    setBusy(true)
    setErrors([])
    try {
      if (notice) {
        const changes: NoticeInput = {}
        if (!seen) {
          changes.title = title.trim()
          changes.body = body.trim()
          changes.category = category
          if (publishAt !== toField(notice.publish_at)) changes.publish_at = fromField(publishAt)
        }
        if (expiresAt !== toField(notice.expires_at)) changes.expires_at = fromField(expiresAt)
        await updateNotice(notice.id, changes)
      } else {
        const created: NoticeInput = { title: title.trim(), body: body.trim(), category, audience: 'student', user_id: recipient.id }
        if (publishAt) created.publish_at = fromField(publishAt)
        if (expiresAt) created.expires_at = fromField(expiresAt)
        await createNotice(created)
      }
      onSaved()
    } catch (error) {
      setErrors(apiErrorMessages(error, 'The notice was not saved.'))
      setBusy(false)
    }
  }

  return (
    <AdminDialog
      title={notice ? 'Edit notice' : 'Place a notice'}
      description={!notice ? 'It starts as a draft. The student sees nothing until you publish it.' : seen ? 'The student has seen this notice, so only its expiry can change. To change the wording, archive it and place a new one.' : undefined}
      onClose={onClose}
      wide
    >
      <form onSubmit={submit} noValidate className="space-y-4">
        <div>
          <p className="text-sm font-semibold text-text">Student</p>
          {recipient ? (
            <p className="mt-1 flex items-center gap-3 text-sm text-text">
              <span>{recipient.name}</span>
              {!notice && (
                <button type="button" onClick={() => setRecipient(null)} className="font-semibold text-primary underline">
                  Change
                </button>
              )}
            </p>
          ) : (
            <div className="mt-1 space-y-2">
              <DebouncedSearch label="Find a student" placeholder="Name or email" value={search} onChange={setSearch} />
              {lookingUp && found.status === 'ready' && matches.length === 0 && <p className="text-sm text-text-soft">No student matches that search.</p>}
              {matches.length > 0 && (
                <ul aria-label="Matching students" className="divide-y divide-slate-100 rounded-2xl border border-slate-200">
                  {matches.map((candidate) => (
                    <li key={candidate.id}>
                      <button type="button" onClick={() => setRecipient({ id: candidate.id, name: candidate.full_name || candidate.name })} className="flex w-full flex-col px-4 py-2 text-left hover:bg-slate-50">
                        <span className="text-sm font-semibold text-text">{candidate.full_name || candidate.name}</span>
                        <span className="text-xs text-text-soft">{candidate.email}</span>
                      </button>
                    </li>
                  ))}
                </ul>
              )}
            </div>
          )}
        </div>

        <div className="grid gap-4 sm:grid-cols-[1fr_12rem]">
          <div>
            <label htmlFor="notice-title" className="block text-sm font-semibold text-text">
              Subject
            </label>
            <input id="notice-title" maxLength={191} value={title} disabled={seen} onChange={(event) => setTitle(event.target.value)} className={`mt-1 ${inputStyles}`} />
          </div>
          <div>
            <label htmlFor="notice-category" className="block text-sm font-semibold text-text">
              Category
            </label>
            <select id="notice-category" value={category} disabled={seen} onChange={(event) => setCategory(event.target.value as NoticeCategory)} className={`mt-1 ${inputStyles}`}>
              {(Object.keys(categoryLabel) as NoticeCategory[]).map((value) => (
                <option key={value} value={value}>
                  {categoryLabel[value]}
                </option>
              ))}
            </select>
          </div>
        </div>
        <div>
          <label htmlFor="notice-body" className="block text-sm font-semibold text-text">
            Message
          </label>
          <textarea id="notice-body" rows={5} maxLength={5000} value={body} disabled={seen} onChange={(event) => setBody(event.target.value)} className="mt-1 w-full rounded-2xl border border-slate-300 px-4 py-3 text-sm focus:outline-none focus:ring-2 focus:ring-primary" />
        </div>

        <div className="grid gap-4 sm:grid-cols-2">
          {!seen && (
            <div>
              <label htmlFor="notice-publish-at" className="block text-sm font-semibold text-text">
                Show from <span className="font-normal text-text-soft">(optional)</span>
              </label>
              <input id="notice-publish-at" type="datetime-local" value={publishAt} onChange={(event) => setPublishAt(event.target.value)} className={`mt-1 ${inputStyles}`} />
            </div>
          )}
          <div>
            <label htmlFor="notice-expires-at" className="block text-sm font-semibold text-text">
              Hide after <span className="font-normal text-text-soft">(optional)</span>
            </label>
            <input id="notice-expires-at" type="datetime-local" value={expiresAt} onChange={(event) => setExpiresAt(event.target.value)} className={`mt-1 ${inputStyles}`} />
          </div>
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
            {busy ? 'Saving…' : notice ? 'Save changes' : 'Save draft'}
          </button>
        </div>
      </form>
    </AdminDialog>
  )
}
