import { AdminErrorNotice } from '@/components/admin/AdminErrorNotice'
import { StatusChip, type ChipTone } from '@/components/admin/StatusChip'
import { useAdminQuery } from '@/hooks/useAdminQuery'
import { listAuditLogs } from '@/services/adminApi'
import type { AuditEntry } from '@/types/adminApi'

const TONES: Record<string, ChipTone> = {
  payment: 'green',
  notice: 'blue',
  announcement: 'blue',
  user: 'amber',
  admin: 'amber',
  auth: 'amber',
}

/** "payment.reviewed" becomes "Payment reviewed". */
export const describeEvent = (event: string) => {
  const text = event.replace(/[._]+/g, ' ').trim()
  return text.charAt(0).toUpperCase() + text.slice(1)
}

const initials = (email: string | undefined) => (email ? email.slice(0, 2).toUpperCase() : 'SY')

const when = (value: string) => {
  const date = new Date(value)
  return Number.isNaN(date.getTime())
    ? '—'
    : date.toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })
}

const Row = ({ entry }: { entry: AuditEntry }) => (
  <li className="flex items-center gap-3 border-b border-slate-100 py-3 last:border-0">
    <span aria-hidden="true" className="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-admin-panel text-xs font-semibold text-text-soft">
      {initials(entry.actor?.email)}
    </span>
    <div className="min-w-0 flex-1">
      <p className="truncate text-[15px] font-semibold text-text">
        {/* A refused attempt with no actor came from someone who was not signed in, not from the system. */}
        {entry.actor?.email ?? (entry.event === 'admin.access_refused' ? 'Not signed in' : 'System')}
      </p>
      <p className="truncate text-xs text-text-soft">
        {describeEvent(entry.event)}
        {entry.reason ? `: ${entry.reason}` : ''}
      </p>
    </div>
    <div className="flex shrink-0 flex-col items-end gap-1">
      <StatusChip tone={TONES[entry.category] ?? 'grey'}>{describeEvent(entry.category)}</StatusChip>
      <time dateTime={entry.created_at} className="font-admin-mono text-[11px] text-text-soft">
        {when(entry.created_at)}
      </time>
    </div>
  </li>
)

/** The four newest entries of the audit trail. */
export const RecentActivityPanel = () => {
  const { state, retry } = useAdminQuery(
    (signal) => listAuditLogs({ per_page: 4 }, signal),
    'recent',
    "We couldn't load recent activity. Check your connection and try again."
  )

  return (
    <section aria-label="Recent activity" aria-busy={state.status === 'loading'} className="h-full rounded-[24px] bg-white p-5 sm:p-[22px]">
      <h2 className="text-lg font-semibold text-text">Recent activity</h2>

      {state.status === 'loading' && (
        <div className="mt-4 space-y-3">
          <span className="sr-only">Loading</span>
          {[0, 1, 2].map((row) => (
            <div key={row} className="h-11 animate-pulse rounded-2xl bg-slate-200" />
          ))}
        </div>
      )}

      {state.status === 'error' && (
        <div className="mt-4">
          <AdminErrorNotice message={state.message} onRetry={retry} />
        </div>
      )}

      {state.status === 'ready' &&
        (state.data.data.length === 0 ? (
          <p className="mt-4 rounded-2xl bg-admin-panel px-4 py-4 text-sm text-text-soft">No activity has been recorded yet.</p>
        ) : (
          <ul className="mt-2">
            {state.data.data.map((entry) => (
              <Row key={entry.id} entry={entry} />
            ))}
          </ul>
        ))}
    </section>
  )
}
