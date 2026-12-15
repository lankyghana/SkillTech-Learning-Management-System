import { useCallback, useEffect, useState } from 'react'
import axios from 'axios'
import { format } from 'date-fns'
import { CalendarPlus, Clock, Pencil, Video } from 'lucide-react'
import { Card } from '@/components/ui/Card'
import { Button } from '@/components/ui/Button'
import AdminPageHeader from '@/components/admin/AdminPageHeader'
import { AdminDialog } from '@/components/admin/AdminDialog'
import { AdminErrorNotice } from '@/components/admin/AdminErrorNotice'
import { FilterTabs } from '@/components/admin/FilterTabs'
import { StatusChip, type ChipTone } from '@/components/admin/StatusChip'
import { adminButton } from '@/components/admin/adminButtonStyles'
import CreateSessionModal from '@/components/sessions/CreateSessionModal'
import { apiErrorMessages } from '@/lib/apiError'
import { cancelSession, fetchSessions, type AdminSession, type SessionStatus, type SessionWhen } from '@/services/sessions'

const STATUS: Record<SessionStatus, { label: string; tone: ChipTone }> = {
  scheduled: { label: 'Scheduled', tone: 'blue' },
  live: { label: 'Live now', tone: 'green' },
  completed: { label: 'Completed', tone: 'grey' },
  cancelled: { label: 'Cancelled', tone: 'red' },
}

const TABS: Array<{ value: SessionWhen; label: string }> = [
  { value: 'upcoming', label: 'Upcoming' },
  { value: 'past', label: 'Past and cancelled' },
]

const whenLabel = (session: AdminSession) => `${format(new Date(session.scheduled_at), 'EEE d MMM yyyy, HH:mm')} · ${session.duration_minutes} min`

export const ScheduleManagement = () => {
  const [when, setWhen] = useState<SessionWhen>('upcoming')
  const [sessions, setSessions] = useState<AdminSession[]>([])
  const [total, setTotal] = useState(0)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)
  // Closed, scheduling a new session, or changing this one.
  const [editor, setEditor] = useState<{ session: AdminSession | null } | null>(null)
  const [cancelling, setCancelling] = useState<AdminSession | null>(null)
  const [cancelError, setCancelError] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

  const load = useCallback(
    async (signal?: AbortSignal) => {
      setLoading(true)
      setError(null)
      try {
        const page = await fetchSessions(when, signal)
        setSessions(page.data)
        setTotal(page.total)
      } catch (err) {
        if (axios.isCancel(err)) return
        setError(apiErrorMessages(err, 'We couldn’t load the sessions. Check your connection and try again.')[0])
      } finally {
        if (!signal?.aborted) setLoading(false)
      }
    },
    [when]
  )

  useEffect(() => {
    const controller = new AbortController()
    load(controller.signal)
    return () => controller.abort()
  }, [load])

  const confirmCancel = async () => {
    if (!cancelling || busy) return
    setBusy(true)
    setCancelError(null)
    try {
      await cancelSession(cancelling.id)
      setCancelling(null)
      await load()
    } catch (err) {
      setCancelError(apiErrorMessages(err, 'We couldn’t cancel the session.')[0])
    } finally {
      setBusy(false)
    }
  }

  return (
    <div>
      <AdminPageHeader
        title="Schedule Management"
        subtitle="Plan live sessions, monitor availability, and let enrolled students know."
        actions={
          <Button className="gap-2" onClick={() => setEditor({ session: null })}>
            <CalendarPlus size={16} /> Create session
          </Button>
        }
      />

      <div className="grid gap-4 lg:grid-cols-3">
        <Card className="lg:col-span-2 p-6">
          <div className="flex flex-wrap items-center justify-between gap-3">
            <h2 className="text-lg font-semibold text-slate-900">Live sessions</h2>
            <div className="flex items-center gap-2">
              <FilterTabs label="Show" options={TABS} value={when} onChange={(value) => setWhen(value as SessionWhen)} />
              <Button variant="ghost" size="sm" onClick={() => load()}>
                Refresh
              </Button>
            </div>
          </div>

          <div className="mt-4 space-y-4" aria-busy={loading}>
            {loading && <p className="text-sm text-text-light">Loading sessions…</p>}
            {error && <AdminErrorNotice message={error} onRetry={() => load()} />}
            {!loading && !error && sessions.length === 0 && (
              <p className="text-sm text-text-light">
                {when === 'upcoming' ? 'No upcoming sessions yet. Create one to notify students.' : 'No past or cancelled sessions.'}
              </p>
            )}
            {!loading &&
              !error &&
              sessions.map((session) => (
                <div key={session.id} className="flex flex-col gap-3 rounded-2xl border border-slate-100 p-4 md:flex-row md:items-center md:justify-between">
                  <div className="min-w-0">
                    <div className="flex flex-wrap items-center gap-2">
                      <p className="text-sm uppercase tracking-[0.3em] text-text-light">Live session</p>
                      <StatusChip tone={STATUS[session.status].tone}>{STATUS[session.status].label}</StatusChip>
                    </div>
                    <h3 className="mt-1 text-lg font-semibold text-slate-900">{session.title}</h3>
                    <p className="text-sm text-text-light">{session.course?.title ?? 'Course no longer available'}</p>
                    <p className="mt-2 flex items-center gap-2 text-sm text-text-light">
                      <Clock size={16} aria-hidden="true" /> {whenLabel(session)}
                    </p>
                  </div>
                  <div className="flex flex-wrap items-center gap-2">
                    {session.meeting_link && session.status !== 'cancelled' ? (
                      <Button asChild size="sm" variant="outline" className="gap-2">
                        <a href={session.meeting_link} target="_blank" rel="noopener noreferrer">
                          <Video size={14} /> Join link
                        </a>
                      </Button>
                    ) : null}
                    <Button size="sm" variant="outline" className="gap-2" onClick={() => setEditor({ session })} aria-label={`Edit ${session.title}`}>
                      <Pencil size={14} /> Edit
                    </Button>
                    {session.status === 'scheduled' || session.status === 'live' ? (
                      <Button
                        size="sm"
                        variant="danger"
                        onClick={() => {
                          setCancelError(null)
                          setCancelling(session)
                        }}
                        aria-label={`Cancel ${session.title}`}
                      >
                        Cancel session
                      </Button>
                    ) : null}
                  </div>
                </div>
              ))}
            {!loading && !error && total > sessions.length && (
              <p className="text-sm text-text-light">
                Showing the first {sessions.length} of {total}.
              </p>
            )}
          </div>
        </Card>

        <Card className="p-6">
          <h2 className="text-lg font-semibold text-slate-900">Operating hours</h2>
          <p className="mt-2 text-sm text-text-light">Keep sessions within standard cohort windows.</p>
          <div className="mt-4 space-y-3 text-sm">
            <div className="flex justify-between border-b border-slate-100 pb-2">
              <span>Weekdays</span>
              <span className="text-text-light">09:00 - 19:00 WAT</span>
            </div>
            <div className="flex justify-between border-b border-slate-100 pb-2">
              <span>Saturday</span>
              <span className="text-text-light">10:00 - 14:00 WAT</span>
            </div>
            <div className="flex justify-between">
              <span>Sunday</span>
              <span className="text-text-light">Closed (on-demand)</span>
            </div>
          </div>
        </Card>
      </div>

      <CreateSessionModal
        isOpen={editor !== null}
        session={editor?.session ?? null}
        onClose={() => setEditor(null)}
        onSaved={() => {
          setEditor(null)
          load()
        }}
      />

      {cancelling && (
        <AdminDialog
          title="Cancel this session?"
          description={`“${cancelling.title}” stays in the list as cancelled, and students enrolled in ${cancelling.course?.title ?? 'the course'} are told.`}
          onClose={() => !busy && setCancelling(null)}
        >
          {cancelError && (
            <p role="alert" className="mb-4 rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
              {cancelError}
            </p>
          )}
          <div className="flex flex-wrap justify-end gap-3">
            <button type="button" data-dismiss onClick={() => setCancelling(null)} disabled={busy} className={adminButton('outline')}>
              Keep session
            </button>
            <button type="button" onClick={confirmCancel} disabled={busy} className={adminButton('danger')}>
              {busy ? 'Cancelling…' : 'Cancel session'}
            </button>
          </div>
        </AdminDialog>
      )}
    </div>
  )
}

export default ScheduleManagement
