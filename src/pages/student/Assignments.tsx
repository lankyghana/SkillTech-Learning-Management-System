import { useEffect, useState } from 'react'
import { assignmentsService } from '@/services/assignments'
import { Link } from 'react-router-dom'
import { Card } from '@/components/ui/Card'
import type { Assignment } from '@/types'

export default function StudentAssignments() {
  const [assignments, setAssignments] = useState<Assignment[]>([])

  useEffect(() => {
    let mounted = true
    ;(async () => {
      try {
        const res = await assignmentsService.getAssignments()
        if (!mounted) return
        // Published ones take work; closed ones stay listed so submitted work and feedback can be read.
        const list = (res.data ?? []).filter(a => a.status === 'published' || a.status === 'closed')
        setAssignments(list)
      } catch (e) {
        console.error(e)
      }
    })()
    return () => { mounted = false }
  }, [])

  return (
    <div className="p-6">
      <h2 className="text-2xl font-bold mb-6">Assignments</h2>
      <div className="grid gap-4">
        {assignments.map(a => (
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
    </div>
  )
}
