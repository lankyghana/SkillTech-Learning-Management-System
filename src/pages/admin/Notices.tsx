import { useCallback, useState } from 'react'
import { format } from 'date-fns'
import { Link } from 'react-router-dom'
import { AdminDialog } from '@/components/admin/AdminDialog'
import { AdminErrorNotice } from '@/components/admin/AdminErrorNotice'
import AdminPageHeader from '@/components/admin/AdminPageHeader'
import { adminButton } from '@/components/admin/adminButtonStyles'
import { DebouncedSearch } from '@/components/admin/DebouncedSearch'
import { FilterTabs } from '@/components/admin/FilterTabs'
import { NoticeFormDialog } from '@/components/admin/NoticeFormDialog'
import { actionsFor, categoryLabel, NOTICE_ACTIONS, noticePhase, recipientLabel, type NoticeAction } from '@/components/admin/noticeDisplay'
import { Pagination } from '@/components/admin/Pagination'
import { StatusChip } from '@/components/admin/StatusChip'
import { TableSkeleton } from '@/components/admin/TableSkeleton'
import { useAdminQuery } from '@/hooks/useAdminQuery'
import { useListParams } from '@/hooks/useListParams'
import { apiErrorMessage } from '@/lib/apiError'
import { changeNotice, deleteNotice, listNotices } from '@/services/adminApi'
import type { AdminNotice } from '@/types/adminApi'

// Account notices (#32): place one on a student's account, then see it through to resolution and
// archive. Everything is kept: archived notices stay here and can be listed again.

const PER_PAGE = 25

const PHASE_OPTIONS = [
  { value: '', label: 'All' },
  { value: 'live', label: 'Active' },
  { value: 'resolved', label: 'Resolved' },
  { value: 'scheduled', label: 'Scheduled' },
  { value: 'draft', label: 'Draft' },
  { value: 'unpublished', label: 'Withdrawn' },
  { value: 'expired', label: 'Expired' },
  { value: 'archived', label: 'Archived' },
]

const when = (value: string | null) => (value ? format(new Date(value), 'd MMM yyyy, HH:mm') : '—')

const ConfirmAction = ({ action, notice, onClose, onDone }: { action: NoticeAction; notice: AdminNotice; onClose: () => void; onDone: () => void }) => {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [reason, setReason] = useState('')
  // Reopening a resolved notice is publishing it again.
  const label = action === 'publish' && notice.status === 'resolved' ? 'Reopen' : NOTICE_ACTIONS[action].label
  const explains = action === 'publish' && notice.status === 'resolved' ? 'The notice becomes active again and the student sees it as a current notice.' : NOTICE_ACTIONS[action].explains

  const confirm = async () => {
    setBusy(true)
    setError(null)
    try {
      await changeNotice(notice.id, action, reason.trim() || undefined)
      onDone()
    } catch (failure) {
      setError(apiErrorMessage(failure, 'That did not work. Please try again.'))
      setBusy(false)
    }
  }

  return (
    <AdminDialog title={`${label} “${notice.title}”?`} description={`${explains} Student: ${recipientLabel(notice)}.`} onClose={onClose}>
      <div className="mb-4">
        <label htmlFor="notice-reason" className="block text-sm font-semibold text-text">
          Reason <span className="font-normal text-text-soft">(optional, kept in the audit log)</span>
        </label>
        <input id="notice-reason" maxLength={500} value={reason} onChange={(event) => setReason(event.target.value)} className="mt-1 h-11 w-full rounded-full border border-slate-300 bg-white px-4 text-sm focus:outline-none focus:ring-2 focus:ring-primary" />
      </div>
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

// Deleting is only offered for a notice the server will let go: never published and not about payment
// or the account. Anything else is archived instead, so the record stays.
const ConfirmDelete = ({ notice, onClose, onDone }: { notice: AdminNotice; onClose: () => void; onDone: () => void }) => {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)

  const confirm = async () => {
    setBusy(true)
    setError(null)
    try {
      await deleteNotice(notice.id)
      onDone()
    } catch (failure) {
      setError(apiErrorMessage(failure, 'That did not work. Please try again.'))
      setBusy(false)
    }
  }

  return (
    <AdminDialog title={`Delete “${notice.title}”?`} description={`This removes the notice for good. It was never shown to a student. Student: ${recipientLabel(notice)}.`} onClose={onClose}>
      {error && (
        <p role="alert" className="mb-3 rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
          {error}
        </p>
      )}
      <div className="flex flex-wrap justify-end gap-3">
        <button type="button" data-dismiss onClick={onClose} className={adminButton('outline')}>
          Cancel
        </button>
        <button type="button" disabled={busy} onClick={confirm} className={adminButton('danger')}>
          {busy ? 'Deleting…' : 'Delete'}
        </button>
      </div>
    </AdminDialog>
  )
}

export const Notices = () => {
  const { get, set, page, reset } = useListParams()
  const search = get('search')
  const phase = get('phase')
  const studentId = get('student_id')
  const studentName = get('student_name')
  const setSearch = useCallback((value: string) => set('search', value), [set])
  // 'new' while placing one, or the notice being edited. `?new=1` opens it straight away (from a user's page).
  const [editing, setEditing] = useState<AdminNotice | 'new' | null>(get('new') ? 'new' : null)
  const [pending, setPending] = useState<{ action: NoticeAction; notice: AdminNotice } | null>(null)
  const [deleting, setDeleting] = useState<AdminNotice | null>(null)
  const forStudent = studentId && /^\d+$/.test(studentId) ? { id: Number(studentId), name: studentName || 'This student' } : undefined

  const { state, retry, reload } = useAdminQuery(
    (signal) => listNotices({ search, phase, student_id: studentId, page, per_page: PER_PAGE }, signal),
    JSON.stringify([search, phase, studentId, page]),
    "We couldn't load the notices. Check your connection and try again."
  )
  const result = state.status === 'ready' ? state.data : null

  return (
    <div className="font-admin">
      <AdminPageHeader
        title="Notices"
        subtitle="Messages to a student about their account. Resolved ones stay in the student’s history, and archived ones are kept on record."
        actions={
          <button type="button" onClick={() => setEditing('new')} className={adminButton('primary')}>
            Place a notice
          </button>
        }
      />

      {studentId && (
        <p className="mb-3 flex flex-wrap items-center gap-3 text-sm text-text">
          Showing notices for <span className="font-semibold">{forStudent?.name ?? 'one student'}</span>
          <button type="button" onClick={() => reset({ ...(phase ? { phase } : {}) })} className="font-semibold text-primary underline">
            Show everyone
          </button>
        </p>
      )}

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <DebouncedSearch label="Search notices" placeholder="Subject or message" value={search} onChange={setSearch} />
        <FilterTabs label="Notice state" options={PHASE_OPTIONS} value={phase} onChange={(value) => set('phase', value)} />
      </div>

      {state.status === 'error' ? (
        <AdminErrorNotice message={state.message} onRetry={retry} />
      ) : (
        <section aria-label="Notices" aria-busy={state.status === 'loading' || (state.status === 'ready' && state.refreshing)} className="rounded-[28px] bg-white p-4 sm:p-6">
          {!result ? (
            <TableSkeleton label="Loading notices" />
          ) : result.data.length === 0 ? (
            <p className="py-10 text-center text-sm text-text-soft">{search || phase || studentId ? 'No notice matches these filters.' : 'No notices have been placed yet.'}</p>
          ) : (
            <>
              <div className="overflow-x-auto">
                <table className="w-full min-w-[820px] text-left text-sm">
                  <thead>
                    <tr className="border-b border-slate-100 text-text-soft">
                      <th scope="col" className="py-3 pr-4 font-normal">Notice</th>
                      <th scope="col" className="py-3 pr-4 font-normal">Student</th>
                      <th scope="col" className="py-3 pr-4 font-normal">Category</th>
                      <th scope="col" className="py-3 pr-4 font-normal">State</th>
                      <th scope="col" className="py-3 font-normal">Actions</th>
                    </tr>
                  </thead>
                  <tbody>
                    {result.data.map((notice) => {
                      const chip = noticePhase[notice.phase]
                      return (
                        <tr key={notice.id} className="border-b border-slate-100 last:border-0">
                          <td className="max-w-[280px] py-4 pr-4">
                            <p className="truncate text-[15px] font-semibold text-text">{notice.title}</p>
                            <p className="truncate text-xs text-text-soft">{notice.body}</p>
                            {notice.resolved_at && <p className="text-xs text-text-soft">Resolved {when(notice.resolved_at)}</p>}
                          </td>
                          <td className="py-4 pr-4 text-text">
                            {notice.student ? (
                              <Link to={`/admin/users/${notice.student.id}`} className="font-semibold text-primary hover:underline">
                                {recipientLabel(notice)}
                              </Link>
                            ) : (
                              recipientLabel(notice)
                            )}
                          </td>
                          <td className="py-4 pr-4 text-text">{categoryLabel[notice.category] ?? notice.category}</td>
                          <td className="py-4 pr-4">
                            <StatusChip tone={chip.tone}>{chip.label}</StatusChip>
                          </td>
                          <td className="py-4">
                            <div className="flex flex-wrap gap-2">
                              {notice.status !== 'archived' && notice.status !== 'resolved' && (
                                <button type="button" onClick={() => setEditing(notice)} aria-label={`Edit ${notice.title}`} className={adminButton('outline')}>
                                  Edit
                                </button>
                              )}
                              {actionsFor(notice).map((action) => (
                                <button key={action} type="button" onClick={() => setPending({ action, notice })} aria-label={`${action === 'publish' && notice.status === 'resolved' ? 'Reopen' : NOTICE_ACTIONS[action].label} ${notice.title}`} className={adminButton('outline')}>
                                  {action === 'publish' && notice.status === 'resolved' ? 'Reopen' : NOTICE_ACTIONS[action].label}
                                </button>
                              ))}
                              {!notice.protected && (
                                <button type="button" onClick={() => setDeleting(notice)} aria-label={`Delete ${notice.title}`} className={adminButton('outline')}>
                                  Delete
                                </button>
                              )}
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
        <NoticeFormDialog
          notice={editing === 'new' ? undefined : editing}
          student={editing === 'new' ? forStudent : undefined}
          onClose={() => {
            setEditing(null)
            set('new', '')
          }}
          onSaved={() => {
            setEditing(null)
            set('new', '')
            reload()
          }}
        />
      )}
      {deleting && (
        <ConfirmDelete
          notice={deleting}
          onClose={() => setDeleting(null)}
          onDone={() => {
            setDeleting(null)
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

export default Notices
