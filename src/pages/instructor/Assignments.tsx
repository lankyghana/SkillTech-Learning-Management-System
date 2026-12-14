import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { assignmentsService } from '@/services/assignments'
import { Card } from '@/components/ui/Card'
import { Button } from '@/components/ui/Button'
import { apiErrorMessage } from '@/lib/apiError'
import type { Assignment } from '@/types'

// The instructor's assignments (#69): each is a draft, published, closed or archived, and moves
// between them here, and can be edited or deleted (#185). The server decides what each move does,
// and refuses to delete one students have handed work in for; this page shows why and only asks.

const LABEL: Record<Assignment['status'], string> = { draft: 'Draft', published: 'Published', closed: 'Closed', archived: 'Archived' }

const dateFormatter = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' })

export default function InstructorAssignments() {
  const [assignments, setAssignments] = useState<Assignment[]>([])
  const [showArchived, setShowArchived] = useState(false)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)
  const [busy, setBusy] = useState<string | null>(null)

  const load = useCallback(async () => {
    try {
      setLoading(true)
      const data = showArchived ? await assignmentsService.listArchived() : await assignmentsService.listAssignments({ mineOnly: false })
      setAssignments(data || [])
      setError(null)
    } catch (e) {
      setError(apiErrorMessage(e, 'Unable to load assignments'))
    } finally {
      setLoading(false)
    }
  }, [showArchived])

  useEffect(() => {
    void load()
  }, [load])

  async function move(assignment: Assignment, action: 'publish' | 'close' | 'archive') {
    if (action === 'archive' && !window.confirm('Archive this assignment? Students will no longer see it in their lists. Submissions and grades are kept.')) return
    setBusy(assignment.id)
    setError(null)
    try {
      if (action === 'publish') await assignmentsService.publishAssignment(assignment.id)
      if (action === 'close') await assignmentsService.closeAssignment(assignment.id)
      if (action === 'archive') await assignmentsService.archiveAssignment(assignment.id)
      await load()
    } catch (e) {
      setError(apiErrorMessage(e, 'That change could not be made.'))
    } finally {
      setBusy(null)
    }
  }

  async function remove(assignment: Assignment) {
    if (!window.confirm(`Delete “${assignment.title}”? This cannot be undone.`)) return
    setBusy(assignment.id)
    setError(null)
    try {
      await assignmentsService.deleteAssignment(assignment.id)
      await load()
    } catch (e) {
      setError(apiErrorMessage(e, 'The assignment could not be deleted.'))
    } finally {
      setBusy(null)
    }
  }

  return (
    <div className="p-6">
      <div className="flex justify-between items-center mb-6">
        <h2 className="text-2xl font-bold">Assignments</h2>
        <Link to="/instructor/assignments/new"><Button>Create assignment</Button></Link>
      </div>

      <label className="mb-4 flex items-center gap-2 text-sm">
        <input type="checkbox" checked={showArchived} onChange={(e) => setShowArchived(e.target.checked)} />
        Show archived assignments instead
      </label>

      {error && <p role="alert" className="text-red-600 mb-4 text-sm">{error}</p>}

      {loading ? (
        <p>Loading assignments…</p>
      ) : assignments.length === 0 ? (
        <Card className="p-6 text-center text-text-light">
          <p>{showArchived ? 'No archived assignments.' : 'No assignments yet. Click “Create assignment” to add your first brief.'}</p>
        </Card>
      ) : (
        <ul className="grid gap-4">
          {assignments.map((a) => (
            <li key={a.id}>
              <Card className="p-4">
                <div className="flex flex-col md:flex-row md:items-start md:justify-between gap-4">
                  <div>
                    <h3 className="text-lg font-medium">{a.title}</h3>
                    <p className="mt-1 text-xs text-text-light">
                      <span className="rounded bg-slate-100 px-2 py-0.5 font-medium">{LABEL[a.status]}</span>
                      {a.course?.title ? ` · ${a.course.title}` : ''}
                      {a.max_marks != null ? ` · ${Number(a.max_marks)} marks` : ''}
                    </p>
                    {a.instructions && <p className="text-sm text-text-light mt-2 whitespace-pre-wrap">{a.instructions}</p>}
                  </div>
                  <div className="text-sm text-text-light md:text-right">
                    <p className="whitespace-nowrap">Due: {a.due_at ? dateFormatter.format(new Date(a.due_at)) : '—'}</p>
                    <p>{a.submissions_count ?? 0} submitted · {a.graded_count ?? 0} marked</p>
                  </div>
                </div>
                <div className="mt-3 flex flex-wrap gap-3">
                  <Link to={`/instructor/assignments/${a.id}`}><Button size="sm" variant="ghost">Submissions</Button></Link>
                  {a.status === 'draft' && (
                    <Button size="sm" disabled={busy === a.id} onClick={() => move(a, 'publish')}>Publish</Button>
                  )}
                  {a.status === 'published' && (
                    <Button size="sm" variant="ghost" disabled={busy === a.id} onClick={() => move(a, 'close')}>Close</Button>
                  )}
                  {a.status === 'closed' && (
                    <Button size="sm" variant="ghost" disabled={busy === a.id} onClick={() => move(a, 'publish')}>Reopen</Button>
                  )}
                  {a.status !== 'archived' && (
                    <Link to={`/instructor/assignments/${a.id}/edit`} aria-label={`Edit ${a.title}`}><Button size="sm" variant="ghost">Edit</Button></Link>
                  )}
                  {a.status !== 'archived' && (
                    <Button size="sm" variant="ghost" disabled={busy === a.id} onClick={() => move(a, 'archive')}>Archive</Button>
                  )}
                  {(a.submissions_count ?? 0) === 0 ? (
                    <Button size="sm" variant="ghost" disabled={busy === a.id} aria-label={`Delete ${a.title}`} onClick={() => remove(a)}>Delete</Button>
                  ) : (
                    <span className="self-center text-xs text-text-light">Cannot be deleted: students have handed work in. Archive it to hide it.</span>
                  )}
                </div>
              </Card>
            </li>
          ))}
        </ul>
      )}
    </div>
  )
}
