import { useCallback, useState } from 'react'
import { format } from 'date-fns'
import { AdminDialog } from '@/components/admin/AdminDialog'
import { AdminErrorNotice } from '@/components/admin/AdminErrorNotice'
import AdminPageHeader from '@/components/admin/AdminPageHeader'
import { adminButton } from '@/components/admin/adminButtonStyles'
import { AnnouncementFormDialog } from '@/components/admin/AnnouncementFormDialog'
import { announcementPhase, audienceLabel } from '@/components/admin/announcementDisplay'
import { DebouncedSearch } from '@/components/admin/DebouncedSearch'
import { FilterTabs } from '@/components/admin/FilterTabs'
import { Pagination } from '@/components/admin/Pagination'
import { StatusChip } from '@/components/admin/StatusChip'
import { TableSkeleton } from '@/components/admin/TableSkeleton'
import { useAdminQuery } from '@/hooks/useAdminQuery'
import { useListParams } from '@/hooks/useListParams'
import { apiErrorMessage } from '@/lib/apiError'
import { changeAnnouncement, listAnnouncements } from '@/services/adminApi'
import type { AdminAnnouncement } from '@/types/adminApi'

const PER_PAGE = 25

const PHASE_OPTIONS = [
  { value: '', label: 'All' },
  { value: 'live', label: 'Live' },
  { value: 'scheduled', label: 'Scheduled' },
  { value: 'draft', label: 'Draft' },
  { value: 'unpublished', label: 'Withdrawn' },
  { value: 'expired', label: 'Expired' },
  { value: 'archived', label: 'Archived' },
]

type Action = 'publish' | 'unpublish' | 'archive'

const ACTIONS: Record<Action, { label: string; explains: string }> = {
  publish: { label: 'Publish', explains: 'The audience is notified and students see it on their dashboard. With a future “show from” date, that happens then.' },
  unpublish: { label: 'Withdraw', explains: 'It is removed from dashboards and notifications. You can publish it again.' },
  archive: { label: 'Archive', explains: 'It is removed from dashboards and notifications, and cannot be edited or published again.' },
}

/** Asks before an action that changes what other people see. */
const ConfirmAction = ({ action, announcement, onClose, onDone }: { action: Action; announcement: AdminAnnouncement; onClose: () => void; onDone: () => void }) => {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const { label, explains } = ACTIONS[action]

  const confirm = async () => {
    setBusy(true)
    setError(null)
    try {
      await changeAnnouncement(announcement.id, action)
      onDone()
    } catch (failure) {
      setError(apiErrorMessage(failure, 'That did not work. Please try again.'))
      setBusy(false)
    }
  }

  return (
    <AdminDialog title={`${label} “${announcement.title}”?`} description={`${explains} Audience: ${audienceLabel(announcement)}.`} onClose={onClose}>
      {error && (
        <p role="alert" className="mb-3 rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
          {error}
        </p>
      )}
      <div className="flex flex-wrap justify-end gap-3">
        <button type="button" data-dismiss onClick={onClose} className={adminButton('outline')}>
          Cancel
        </button>
        <button type="button" disabled={busy} onClick={confirm} className={adminButton('primary')}>
          {busy ? 'Working…' : label}
        </button>
      </div>
    </AdminDialog>
  )
}

const when = (value: string | null) => (value ? format(new Date(value), 'd MMM yyyy, HH:mm') : '—')

const actionsFor = (announcement: AdminAnnouncement): Action[] =>
  announcement.status === 'archived' ? [] : [announcement.status === 'published' ? 'unpublish' : 'publish', 'archive']

export const Announcements = () => {
  const { get, set, page } = useListParams()
  const search = get('search')
  const phase = get('phase')
  const setSearch = useCallback((value: string) => set('search', value), [set])
  // 'new' while writing one, or the announcement being edited.
  const [editing, setEditing] = useState<AdminAnnouncement | 'new' | null>(null)
  const [pending, setPending] = useState<{ action: Action; announcement: AdminAnnouncement } | null>(null)

  const { state, retry, reload } = useAdminQuery(
    (signal) => listAnnouncements({ search, phase, page, per_page: PER_PAGE }, signal),
    JSON.stringify([search, phase, page]),
    "We couldn't load the announcements. Check your connection and try again."
  )
  const result = state.status === 'ready' ? state.data : null

  return (
    <div className="font-admin">
      <AdminPageHeader
        title="Announcements"
        subtitle="Messages to everyone on the platform or to one cohort. Withdrawn and archived ones are kept."
        actions={
          <button type="button" onClick={() => setEditing('new')} className={adminButton('primary')}>
            New announcement
          </button>
        }
      />

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <DebouncedSearch label="Search announcements" placeholder="Title or message" value={search} onChange={setSearch} />
        <FilterTabs label="Announcement state" options={PHASE_OPTIONS} value={phase} onChange={(value) => set('phase', value)} />
      </div>

      {state.status === 'error' ? (
        <AdminErrorNotice message={state.message} onRetry={retry} />
      ) : (
        <section aria-label="Announcements" aria-busy={state.status === 'loading' || (state.status === 'ready' && state.refreshing)} className="rounded-[28px] bg-white p-4 sm:p-6">
          {!result ? (
            <TableSkeleton label="Loading announcements" />
          ) : result.data.length === 0 ? (
            <p className="py-10 text-center text-sm text-text-soft">
              {search || phase ? 'No announcement matches these filters.' : 'There are no announcements yet.'}
            </p>
          ) : (
            <>
              <div className="overflow-x-auto">
                <table className="w-full min-w-[760px] text-left text-sm">
                  <thead>
                    <tr className="border-b border-slate-100 text-text-soft">
                      <th scope="col" className="py-3 pr-4 font-normal">Announcement</th>
                      <th scope="col" className="py-3 pr-4 font-normal">Audience</th>
                      <th scope="col" className="py-3 pr-4 font-normal">Shows from</th>
                      <th scope="col" className="py-3 pr-4 font-normal">State</th>
                      <th scope="col" className="py-3 font-normal">Actions</th>
                    </tr>
                  </thead>
                  <tbody>
                    {result.data.map((announcement) => {
                      const chip = announcementPhase[announcement.phase]
                      return (
                        <tr key={announcement.id} className="border-b border-slate-100 last:border-0">
                          <td className="max-w-[280px] py-4 pr-4">
                            <p className="truncate text-[15px] font-semibold text-text">{announcement.title}</p>
                            <p className="truncate text-xs text-text-soft">{announcement.content}</p>
                          </td>
                          <td className="py-4 pr-4 text-text">{audienceLabel(announcement)}</td>
                          <td className="whitespace-nowrap py-4 pr-4 text-text">{when(announcement.publish_at)}</td>
                          <td className="py-4 pr-4">
                            <StatusChip tone={chip.tone}>{chip.label}</StatusChip>
                          </td>
                          <td className="py-4">
                            <div className="flex flex-wrap gap-2">
                              {announcement.status !== 'archived' && (
                                <button type="button" onClick={() => setEditing(announcement)} aria-label={`Edit ${announcement.title}`} className={adminButton('outline')}>
                                  Edit
                                </button>
                              )}
                              {actionsFor(announcement).map((action) => (
                                <button key={action} type="button" onClick={() => setPending({ action, announcement })} aria-label={`${ACTIONS[action].label} ${announcement.title}`} className={adminButton('outline')}>
                                  {ACTIONS[action].label}
                                </button>
                              ))}
                            </div>
                          </td>
                        </tr>
                      )
                    })}
                  </tbody>
                </table>
              </div>
              <Pagination page={result.current_page} pageSize={result.per_page} total={result.total} onPageChange={(next) => set('page', next === 1 ? '' : String(next))} />
            </>
          )}
        </section>
      )}

      {editing && (
        <AnnouncementFormDialog
          announcement={editing === 'new' ? undefined : editing}
          onClose={() => setEditing(null)}
          onSaved={() => {
            setEditing(null)
            reload()
          }}
        />
      )}
      {pending && (
        <ConfirmAction
          {...pending}
          onClose={() => setPending(null)}
          onDone={() => {
            setPending(null)
            reload()
          }}
        />
      )}
    </div>
  )
}
