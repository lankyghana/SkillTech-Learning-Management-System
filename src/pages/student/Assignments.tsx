import { useCallback, useEffect, useState } from 'react'
import { assignmentsService } from '@/services/assignments'
import { Link } from 'react-router-dom'
import { Card } from '@/components/ui/Card'
import { Button } from '@/components/ui/Button'
import type { Assignment } from '@/types'

type Load = { status: 'loading' } | { status: 'error' } | { status: 'ready'; assignments: Assignment[] }

export default function StudentAssignments() {
  const [load, setLoad] = useState<Load>({ status: 'loading' })

  const fetchAssignments = useCallback(async (isCurrent: () => boolean) => {
    // The service reports a failure as `error` instead of throwing, so both are handled the same way:
    // the student is told it did not load, never shown an empty list as if they had no work.
    const res = await assignmentsService.getAssignments().catch((error: unknown) => ({ error: error instanceof Error ? error : new Error('Failed to load assignments'), data: undefined }))
    if (!isCurrent()) return
    if (res.error) {
      setLoad({ status: 'error' })
      return
    }
    // Published ones take work; closed ones stay listed so submitted work and feedback can be read.
    // A draft or archived one is never shown to a student.
    setLoad({ status: 'ready', assignments: (res.data ?? []).filter((a) => a.status !== 'draft' && a.status !== 'archived') })
  }, [])

  useEffect(() => {
    let mounted = true
    void fetchAssignments(() => mounted)
    return () => {
      mounted = false
    }
  }, [fetchAssignments])

  const retry = () => {
    setLoad({ status: 'loading' })
    void fetchAssignments(() => true)
  }

  return (
    <div className="p-6">
      <h2 className="text-2xl font-bold mb-6">Assignments</h2>

      {load.status === 'loading' && <p aria-busy="true">Loading assignments…</p>}

      {load.status === 'error' && (
        <div role="alert" className="rounded border border-red-200 bg-red-50 p-4 text-sm text-red-700">
          <p>We couldn’t load your assignments. Check your connection and try again.</p>
          <Button className="mt-3" size="sm" onClick={retry}>Try again</Button>
        </div>
      )}

      {load.status === 'ready' && load.assignments.length === 0 && (
        <Card className="p-6 text-center text-text-light">
          <p>You have no assignments yet.</p>
        </Card>
      )}

      {load.status === 'ready' && load.assignments.length > 0 && (
        <div className="grid gap-4">
          {load.assignments.map((a) => (
            <Card key={a.id} className="p-4">
              <div className="flex items-center justify-between">
                <h3 className="text-lg font-medium">{a.title}</h3>
                {a.status === 'closed' && (
                  <span className="text-xs px-2 py-1 rounded bg-gray-200">Closed</span>
                )}
              </div>
              {a.course?.title && <p className="text-xs text-text-light mt-1">{a.course.title}</p>}
              <p className="text-sm text-text-light mt-2">{a.instructions}</p>
              <div className="mt-3 flex items-center gap-4 text-sm">
                {a.due_at && <span>Due: {new Date(a.due_at).toLocaleString()}</span>}
                <Link to={`/dashboard/assignments/${a.id}`}>View & Submit</Link>
              </div>
            </Card>
          ))}
        </div>
      )}
    </div>
  )
}
