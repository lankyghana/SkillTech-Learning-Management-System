import { useCallback, useState } from 'react'
import { AdminDialog } from '@/components/admin/AdminDialog'
import { AdminErrorNotice } from '@/components/admin/AdminErrorNotice'
import AdminPageHeader from '@/components/admin/AdminPageHeader'
import { adminButton } from '@/components/admin/adminButtonStyles'
import { actorName, describeEvent, EVENT_TONES } from '@/components/admin/auditDisplay'
import { DebouncedSearch } from '@/components/admin/DebouncedSearch'
import { Pagination } from '@/components/admin/Pagination'
import { StatusChip } from '@/components/admin/StatusChip'
import { TableSkeleton } from '@/components/admin/TableSkeleton'
import { useAdminQuery } from '@/hooks/useAdminQuery'
import { useListParams } from '@/hooks/useListParams'
import { listAuditEvents, listAuditLogs } from '@/services/adminApi'
import type { AuditEntry } from '@/types/adminApi'

// The audit trail (#9): read only. There is nothing here that changes or removes an entry.

const PER_PAGE = 25

const fieldClass =
  'h-10 rounded-full border border-slate-200 bg-white px-4 text-sm text-text focus:outline-none focus:ring-2 focus:ring-primary'

const when = (value: string) => {
  const date = new Date(value)
  return Number.isNaN(date.getTime())
    ? '—'
    : date.toLocaleString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' })
}

const affected = (entry: AuditEntry) =>
  entry.subject?.email ?? (entry.target ? `${describeEvent(entry.target.type)} ${entry.target.id ?? ''}`.trim() : '—')

const show = (value: unknown): string => {
  if (value === null || value === undefined || value === '') return '—'
  if (typeof value === 'boolean') return value ? 'Yes' : 'No'
  return typeof value === 'object' ? JSON.stringify(value) : String(value)
}

const asRecord = (value: unknown): Record<string, unknown> =>
  value && typeof value === 'object' && !Array.isArray(value) ? (value as Record<string, unknown>) : {}

const EntryDialog = ({ entry, onClose }: { entry: AuditEntry; onClose: () => void }) => {
  const { before, after, ...other } = entry.context ?? {}
  const was = asRecord(before)
  const is = asRecord(after)
  const changed = [...new Set([...Object.keys(was), ...Object.keys(is)])]
  const facts: [string, string][] = [
    ['When', when(entry.created_at)],
    ['Done by', actorName(entry)],
    ['Person affected', entry.subject?.email ?? '—'],
    ['Record', entry.target ? `${describeEvent(entry.target.type)} ${entry.target.id ?? ''}`.trim() : '—'],
    ['Reason', entry.reason ?? '—'],
    ['Source', entry.ip_address ? `${entry.source} (${entry.ip_address})` : entry.source],
  ]

  return (
    <AdminDialog title={describeEvent(entry.event)} description={entry.event} onClose={onClose} wide>
      <dl className="grid gap-x-4 gap-y-2 text-sm sm:grid-cols-[140px_1fr]">
        {facts.map(([label, value]) => (
          <div key={label} className="contents">
            <dt className="text-text-soft">{label}</dt>
            <dd className="min-w-0 break-words text-text">{value}</dd>
          </div>
        ))}
      </dl>

      {changed.length > 0 && (
        <div className="mt-5 overflow-x-auto">
          <table className="w-full text-left text-sm">
            <caption className="sr-only">Values before and after</caption>
            <thead>
              <tr className="border-b border-slate-100 text-text-soft">
                <th scope="col" className="py-2 pr-3 font-normal">Field</th>
                <th scope="col" className="py-2 pr-3 font-normal">Before</th>
                <th scope="col" className="py-2 font-normal">After</th>
              </tr>
            </thead>
            <tbody>
              {changed.map((field) => (
                <tr key={field} className="border-b border-slate-100 align-top last:border-0">
                  <th scope="row" className="py-2 pr-3 font-semibold text-text">{field}</th>
                  <td className="max-w-[200px] break-words py-2 pr-3 text-text">{show(was[field])}</td>
                  <td className="max-w-[200px] break-words py-2 text-text">{show(is[field])}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}

      {Object.keys(other).length > 0 && (
        <div className="mt-5">
          <h3 className="text-sm font-semibold text-text">Other details</h3>
          <dl className="mt-1 space-y-1 text-xs">
            {Object.entries(other).map(([key, value]) => (
              <div key={key} className="flex gap-2">
                <dt className="shrink-0 text-text-soft">{key}</dt>
                <dd className="min-w-0 break-all font-admin-mono text-text">{show(value)}</dd>
              </div>
            ))}
          </dl>
        </div>
      )}

      <div className="mt-6 flex justify-end">
        <button type="button" onClick={onClose} className={adminButton('outline')}>
          Close
        </button>
      </div>
    </AdminDialog>
  )
}

export const AuditLog = () => {
  const { get, set, reset, page } = useListParams()
  const search = get('q')
  const category = get('category')
  const event = get('event')
  const from = get('from')
  const to = get('to')
  const setSearch = useCallback((value: string) => set('q', value), [set])
  const [selected, setSelected] = useState<AuditEntry | null>(null)

  const { state, retry } = useAdminQuery(
    (signal) => listAuditLogs({ q: search, category, event, from, to, page, per_page: PER_PAGE }, signal),
    JSON.stringify([search, category, event, from, to, page]),
    "We couldn't load the audit log. Check your connection and try again."
  )
  // Fills the two filters. If it cannot be read, the list still works without them.
  const events = useAdminQuery(listAuditEvents, 'events', "We couldn't load the list of actions.")
  const names = events.state.status === 'ready' ? events.state.data : []
  const categories = [...new Set(names.map((name) => name.split('.')[0]))]
  const actions = category ? names.filter((name) => name.startsWith(`${category}.`)) : names

  const result = state.status === 'ready' ? state.data : null
  const filtered = Boolean(search || category || event || from || to)

  /** An action chosen under another area would match nothing, so it is dropped. */
  const chooseCategory = (value: string) => {
    const kept = { q: search, category: value, event: value && !event.startsWith(`${value}.`) ? '' : event, from, to }
    reset(Object.fromEntries(Object.entries(kept).filter(([, entry]) => entry)))
  }

  return (
    <div className="font-admin">
      <AdminPageHeader title="Audit log" subtitle="Who did what, and when. Entries cannot be changed or deleted." />

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <DebouncedSearch label="Search the audit log" placeholder="Email, reason or record id" value={search} onChange={setSearch} />
        <select aria-label="Area" value={category} onChange={(change) => chooseCategory(change.target.value)} className={fieldClass}>
          <option value="">All areas</option>
          {categories.map((name) => (
            <option key={name} value={name}>
              {describeEvent(name)}
            </option>
          ))}
        </select>
        <select aria-label="Action" value={event} onChange={(change) => set('event', change.target.value)} className={fieldClass}>
          <option value="">All actions</option>
          {actions.map((name) => (
            <option key={name} value={name}>
              {describeEvent(name)}
            </option>
          ))}
        </select>
        <label className="flex items-center gap-2 text-sm text-text-soft">
          From
          <input type="date" value={from} max={to || undefined} onChange={(change) => set('from', change.target.value)} className={fieldClass} />
        </label>
        <label className="flex items-center gap-2 text-sm text-text-soft">
          To
          <input type="date" value={to} min={from || undefined} onChange={(change) => set('to', change.target.value)} className={fieldClass} />
        </label>
        {filtered && (
          <button type="button" onClick={() => reset({})} className={adminButton('outline')}>
            Clear filters
          </button>
        )}
      </div>

      {state.status === 'error' ? (
        <AdminErrorNotice message={state.message} onRetry={retry} />
      ) : (
        <section
          aria-label="Audit entries"
          aria-busy={state.status === 'loading' || (state.status === 'ready' && state.refreshing)}
          className="rounded-[28px] bg-white p-4 sm:p-6"
        >
          {!result ? (
            <TableSkeleton label="Loading the audit log" />
          ) : result.data.length === 0 ? (
            <p className="py-10 text-center text-sm text-text-soft">
              {filtered ? 'No entry matches these filters.' : 'Nothing has been recorded yet.'}
            </p>
          ) : (
            <>
              <div className="overflow-x-auto">
                <table className="w-full min-w-[760px] text-left text-sm">
                  <thead>
                    <tr className="border-b border-slate-100 text-text-soft">
                      <th scope="col" className="py-3 pr-4 font-normal">When</th>
                      <th scope="col" className="py-3 pr-4 font-normal">Done by</th>
                      <th scope="col" className="py-3 pr-4 font-normal">Action</th>
                      <th scope="col" className="py-3 pr-4 font-normal">Affected</th>
                      <th scope="col" className="py-3 font-normal">
                        <span className="sr-only">Details</span>
                      </th>
                    </tr>
                  </thead>
                  <tbody>
                    {result.data.map((entry) => (
                      <tr key={entry.id} className="border-b border-slate-100 last:border-0">
                        <td className="whitespace-nowrap py-3 pr-4 font-admin-mono text-xs text-text-soft">
                          <time dateTime={entry.created_at}>{when(entry.created_at)}</time>
                        </td>
                        <td className="max-w-[220px] truncate py-3 pr-4 text-text">{actorName(entry)}</td>
                        <td className="max-w-[280px] py-3 pr-4">
                          <StatusChip tone={EVENT_TONES[entry.category] ?? 'grey'}>{describeEvent(entry.event)}</StatusChip>
                          {entry.reason && <p className="mt-1 truncate text-xs text-text-soft">{entry.reason}</p>}
                        </td>
                        <td className="max-w-[240px] truncate py-3 pr-4 text-text">{affected(entry)}</td>
                        <td className="py-3 text-right">
                          <button
                            type="button"
                            onClick={() => setSelected(entry)}
                            aria-label={`Details of ${describeEvent(entry.event)}, ${when(entry.created_at)}`}
                            className={adminButton('outline')}
                          >
                            Details
                          </button>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              <Pagination
                page={result.current_page}
                pageSize={result.per_page}
                total={result.total}
                onPageChange={(next) => set('page', next === 1 ? '' : String(next))}
              />
            </>
          )}
        </section>
      )}

      {selected && <EntryDialog entry={selected} onClose={() => setSelected(null)} />}
    </div>
  )
}
