import { FormEvent, useState } from 'react'
import { format } from 'date-fns'
import { AdminDialog } from '@/components/admin/AdminDialog'
import { adminButton } from '@/components/admin/adminButtonStyles'
import { audienceLabel } from '@/components/admin/announcementDisplay'
import { useAdminQuery } from '@/hooks/useAdminQuery'
import { apiErrorMessages } from '@/lib/apiError'
import { createAnnouncement, listCohorts, updateAnnouncement, type AnnouncementInput } from '@/services/adminApi'
import type { AdminAnnouncement, AnnouncementAudience } from '@/types/adminApi'

interface AnnouncementFormDialogProps {
  /** The announcement being edited; left out to create one. */
  announcement?: AdminAnnouncement
  onClose: () => void
  onSaved: () => void
}

const inputStyles = 'h-11 w-full rounded-full border border-slate-300 bg-white px-4 text-sm text-text focus:outline-none focus:ring-2 focus:ring-primary'

/** The value a date-and-time field shows, in the viewer's own time. */
const toField = (value: string | null | undefined) => (value ? format(new Date(value), "yyyy-MM-dd'T'HH:mm") : '')
const fromField = (value: string) => (value ? new Date(value).toISOString() : null)

/** Create or edit an announcement. A new one starts as a draft and is published from the list. */
export const AnnouncementFormDialog = ({ announcement, onClose, onSaved }: AnnouncementFormDialogProps) => {
  // Once people have seen it, who it went to and when it began are fixed.
  const seen = announcement?.was_live ?? false

  const [title, setTitle] = useState(announcement?.title ?? '')
  const [content, setContent] = useState(announcement?.content ?? '')
  const [audience, setAudience] = useState<AnnouncementAudience>(announcement?.audience ?? 'platform')
  const [cohortId, setCohortId] = useState(announcement?.cohort?.id ?? '')
  const [publishAt, setPublishAt] = useState(toField(announcement?.publish_at))
  const [expiresAt, setExpiresAt] = useState(toField(announcement?.expires_at))
  const [busy, setBusy] = useState(false)
  const [errors, setErrors] = useState<string[]>([])

  const { state: cohorts, retry } = useAdminQuery(
    (signal) => listCohorts({ per_page: 100 }, signal),
    'announcement-cohorts',
    "We couldn't load the cohorts."
  )
  const options = cohorts.status === 'ready' ? cohorts.data.data : []
  // The chosen cohort stays selectable even when it is not in the list (archived, or beyond it).
  const missing = announcement?.cohort && !options.some((cohort) => cohort.id === announcement.cohort?.id) ? announcement.cohort : null

  const valid = title.trim().length >= 2 && content.trim() !== '' && (audience !== 'cohort' || cohortId !== '')

  const submit = async (event: FormEvent) => {
    event.preventDefault()
    if (!valid || busy) return

    const body: AnnouncementInput = { title: title.trim(), content: content.trim() }
    if (!seen) {
      if (!announcement || audience !== announcement.audience || (audience === 'cohort' && cohortId !== announcement.cohort?.id)) {
        body.audience = audience
        if (audience === 'cohort') body.cohort_id = cohortId
      }
      // Dates are sent only when changed: the field drops seconds.
      if (publishAt !== toField(announcement?.publish_at)) body.publish_at = fromField(publishAt)
    }
    if (expiresAt !== toField(announcement?.expires_at)) body.expires_at = fromField(expiresAt)

    setBusy(true)
    setErrors([])
    try {
      if (announcement) await updateAnnouncement(announcement.id, body)
      else await createAnnouncement(body)
      onSaved()
    } catch (error) {
      setErrors(apiErrorMessages(error, 'The announcement was not saved.'))
      setBusy(false)
    }
  }

  const description = !announcement
    ? 'It starts as a draft. Nobody sees it until you publish it.'
    : seen
      ? 'This was published. Saving changes what recipients see.'
      : undefined

  return (
    <AdminDialog title={announcement ? 'Edit announcement' : 'New announcement'} description={description} onClose={onClose} wide>
      <form onSubmit={submit} noValidate className="space-y-4">
        <div>
          <label htmlFor="announcement-title" className="block text-sm font-semibold text-text">
            Title
          </label>
          <input id="announcement-title" maxLength={191} value={title} onChange={(event) => setTitle(event.target.value)} className={`mt-1 ${inputStyles}`} />
        </div>
        <div>
          <label htmlFor="announcement-content" className="block text-sm font-semibold text-text">
            Message
          </label>
          <textarea id="announcement-content" rows={5} maxLength={5000} value={content} onChange={(event) => setContent(event.target.value)} className="mt-1 w-full rounded-2xl border border-slate-300 px-4 py-3 text-sm focus:outline-none focus:ring-2 focus:ring-primary" />
        </div>

        {seen && announcement ? (
          <p className="text-sm text-text">
            <span className="font-semibold">Audience:</span> {audienceLabel(announcement)}
          </p>
        ) : (
          <div className="grid gap-4 sm:grid-cols-2">
            <div>
              <label htmlFor="announcement-audience" className="block text-sm font-semibold text-text">
                Audience
              </label>
              <select id="announcement-audience" value={audience} onChange={(event) => setAudience(event.target.value as AnnouncementAudience)} className={`mt-1 ${inputStyles}`}>
                <option value="platform">Everyone on the platform</option>
                <option value="cohort">One cohort</option>
                {announcement && !['platform', 'cohort'].includes(announcement.audience) && (
                  <option value={announcement.audience}>{audienceLabel(announcement)}</option>
                )}
              </select>
            </div>
            {audience === 'cohort' && (
              <div>
                <label htmlFor="announcement-cohort" className="block text-sm font-semibold text-text">
                  Cohort
                </label>
                <select id="announcement-cohort" value={cohortId} onChange={(event) => setCohortId(event.target.value)} className={`mt-1 ${inputStyles}`}>
                  <option value="">{cohorts.status === 'loading' ? 'Loading cohorts…' : 'Choose a cohort'}</option>
                  {missing && <option value={missing.id}>{missing.name}</option>}
                  {options.map((cohort) => (
                    <option key={cohort.id} value={cohort.id}>
                      {cohort.name} ({cohort.code})
                    </option>
                  ))}
                </select>
                {cohorts.status === 'error' && (
                  <p role="alert" className="mt-1 text-xs text-red-700">
                    {cohorts.message}{' '}
                    <button type="button" onClick={retry} className="font-semibold underline">
                      Try again
                    </button>
                  </p>
                )}
              </div>
            )}
          </div>
        )}

        <div className="grid gap-4 sm:grid-cols-2">
          {!seen && (
            <div>
              <label htmlFor="announcement-publish-at" className="block text-sm font-semibold text-text">
                Show from <span className="font-normal text-text-soft">(optional)</span>
              </label>
              <input id="announcement-publish-at" type="datetime-local" value={publishAt} onChange={(event) => setPublishAt(event.target.value)} className={`mt-1 ${inputStyles}`} />
            </div>
          )}
          <div>
            <label htmlFor="announcement-expires-at" className="block text-sm font-semibold text-text">
              Hide after <span className="font-normal text-text-soft">(optional)</span>
            </label>
            <input id="announcement-expires-at" type="datetime-local" value={expiresAt} onChange={(event) => setExpiresAt(event.target.value)} className={`mt-1 ${inputStyles}`} />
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
            {busy ? 'Saving…' : announcement ? 'Save changes' : 'Save draft'}
          </button>
        </div>
      </form>
    </AdminDialog>
  )
}
