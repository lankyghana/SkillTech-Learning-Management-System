import { useEffect, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { format } from 'date-fns'
import { Card } from '@/components/ui/Card'
import { Button } from '@/components/ui/Button'
import apiClient from '@/services/apiClient'
import { apiErrorMessage } from '@/lib/apiError'

// Live sessions of a course the student is enrolled in.
//   /dashboard/courses/:id/sessions               GET /api/courses/{id}/sessions
//   /dashboard/courses/:id/session/:sessionId     GET /api/sessions/{sessionId}
// Administrators schedule them (Schedule Management); the server decides who may read them.

type SessionStatus = 'scheduled' | 'live' | 'completed' | 'cancelled'

type Session = {
  id: string
  title: string
  description?: string | null
  meeting_link?: string | null
  scheduled_at: string
  duration_minutes: number
  status?: SessionStatus
}

const STATUS_LABEL: Record<SessionStatus, string> = {
  scheduled: 'Scheduled',
  live: 'Live now',
  completed: 'Completed',
  cancelled: 'Cancelled',
}

const STATUS_STYLE: Record<SessionStatus, string> = {
  scheduled: 'bg-blue-50 text-blue-700',
  live: 'bg-green-50 text-green-700',
  completed: 'bg-slate-100 text-slate-600',
  cancelled: 'bg-red-50 text-red-700',
}

const whenLabel = (session: Session) => {
  const start = new Date(session.scheduled_at)
  if (Number.isNaN(start.getTime())) return ''
  return `${format(start, 'EEE d MMM yyyy, HH:mm')} · ${session.duration_minutes} min`
}

const StatusBadge = ({ status = 'scheduled' }: { status?: SessionStatus }) => (
  <span className={`inline-flex items-center rounded-full px-3 py-1 text-xs font-semibold ${STATUS_STYLE[status] ?? STATUS_STYLE.scheduled}`}>
    {STATUS_LABEL[status] ?? STATUS_LABEL.scheduled}
  </span>
)

export const LiveSession = () => {
  const { id, sessionId } = useParams<{ id: string; sessionId?: string }>()
  const [sessions, setSessions] = useState<Session[]>([])
  const [session, setSession] = useState<Session | null>(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    if (!id) return

    let current = true
    const fetchSessions = async () => {
      setLoading(true)
      setError(null)
      try {
        if (sessionId) {
          const response = await apiClient.get<Session>(`/api/sessions/${sessionId}`)
          if (current) setSession(response.data)
        } else {
          const response = await apiClient.get<Session[]>(`/api/courses/${id}/sessions`)
          if (current) setSessions(Array.isArray(response.data) ? response.data : [])
        }
      } catch (err) {
        if (current) setError(apiErrorMessage(err, 'We couldn’t load this live session. Please try again.'))
      } finally {
        if (current) setLoading(false)
      }
    }

    fetchSessions()
    return () => {
      current = false
    }
  }, [id, sessionId])

  if (loading) {
    return <div>Loading session...</div>
  }

  if (error) {
    return (
      <div role="alert" className="text-red-500">
        Error: {error}
      </div>
    )
  }

  if (sessionId) {
    if (!session) return <div>Session not found.</div>

    const status = session.status ?? 'scheduled'
    const joinable = Boolean(session.meeting_link) && (status === 'scheduled' || status === 'live')

    return (
      <div>
        <Link to={`/dashboard/courses/${id}/sessions`} className="mb-4 inline-block text-sm font-semibold text-primary hover:underline">
          ← All live sessions
        </Link>
        <h1 className="text-3xl font-heading font-bold mb-2">{session.title}</h1>
        <div className="mb-6 flex flex-wrap items-center gap-3 text-sm text-gray-600">
          <StatusBadge status={status} />
          <span>{whenLabel(session)}</span>
        </div>
        <Card>
          <div className="p-6">
            {status === 'cancelled' && <p className="mb-4 font-semibold text-red-700">This session has been cancelled.</p>}
            {session.description ? <p className="mb-4 whitespace-pre-line">{session.description}</p> : null}
            {joinable ? (
              <a href={session.meeting_link ?? '#'} target="_blank" rel="noopener noreferrer">
                <Button>Join Session</Button>
              </a>
            ) : (
              <Button disabled>{status === 'completed' ? 'Session ended' : status === 'cancelled' ? 'Session cancelled' : 'No link yet'}</Button>
            )}
          </div>
        </Card>
      </div>
    )
  }

  return (
    <div>
      <h1 className="text-3xl font-heading font-bold mb-6">Live Sessions</h1>
      {sessions.length === 0 ? (
        <Card>
          <p className="p-4 text-center">No live sessions scheduled for this course.</p>
        </Card>
      ) : (
        <div className="grid grid-cols-1 gap-4">
          {sessions.map((s) => (
            <Card key={s.id}>
              <div className="p-4 flex flex-wrap justify-between items-center gap-3">
                <div>
                  <div className="flex flex-wrap items-center gap-2">
                    <h2 className="font-bold">{s.title}</h2>
                    <StatusBadge status={s.status} />
                  </div>
                  <p className="text-sm text-gray-600">{whenLabel(s)}</p>
                </div>
                <Link to={`/dashboard/courses/${id}/session/${s.id}`}>
                  <Button>View Details</Button>
                </Link>
              </div>
            </Card>
          ))}
        </div>
      )}
    </div>
  )
}
