import { useCallback, useEffect, useState } from 'react'
import { useParams } from 'react-router-dom'
import { assignmentsService, type MissingWork } from '@/services/assignments'
import { Card } from '@/components/ui/Card'
import { Button } from '@/components/ui/Button'
import { GradeSubmissionModal } from '@/components/instructor/GradeSubmissionModal'
import { apiErrorMessage } from '@/lib/apiError'
import type { Assignment, SubmissionWithFiles } from '@/types'

// Work handed in to one assignment (#70) and its marking (#71): who is late, who has not handed in,
// what is waiting to be marked, and what students can already see.

const when = (iso?: string | null) => (iso ? new Date(iso).toLocaleString() : '—')

const Badge = ({ tone, children }: { tone: 'red' | 'amber' | 'green' | 'slate'; children: string }) => {
  const colours = { red: 'bg-red-100 text-red-800', amber: 'bg-amber-100 text-amber-800', green: 'bg-green-100 text-green-800', slate: 'bg-slate-100 text-slate-700' }
  return <span className={`rounded px-2 py-0.5 text-xs font-medium ${colours[tone]}`}>{children}</span>
}

type FileWithLink = NonNullable<SubmissionWithFiles['submission_files']>[number] & { download_url?: string }

export default function AssignmentSubmissions() {
  const { id } = useParams()
  const [assignment, setAssignment] = useState<Assignment | null>(null)
  const [submissions, setSubmissions] = useState<SubmissionWithFiles[]>([])
  const [missing, setMissing] = useState<MissingWork | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [notice, setNotice] = useState<string | null>(null)

  const load = useCallback(async (assignmentId: string) => {
    try {
      const [detail, list, absent] = await Promise.all([
        assignmentsService.getAssignment(assignmentId),
        assignmentsService.listSubmissionsForAssignment(assignmentId),
        assignmentsService.listMissing(assignmentId),
      ])
      setAssignment(detail)
      setSubmissions(list || [])
      setMissing(absent)
      setError(null)
    } catch (e) {
      setError(apiErrorMessage(e, 'These submissions could not be loaded.'))
    }
  }, [])

  useEffect(() => {
    if (id) void load(id)
  }, [id, load])

  const unreleased = submissions.filter((s) => s.is_graded && !s.grade_released).length
  const maxMarks = Number(assignment?.max_marks ?? 100)

  async function releaseOne(submissionId: string) {
    try {
      await assignmentsService.releaseGrade(submissionId)
      setNotice('Released to the student.')
      if (id) await load(id)
    } catch (e) {
      setError(apiErrorMessage(e, 'That grade could not be released.'))
    }
  }

  async function releaseAll() {
    if (!id) return
    try {
      const { released } = await assignmentsService.releaseAllGrades(id)
      setNotice(`${released} grade${released === 1 ? '' : 's'} released.`)
      await load(id)
    } catch (e) {
      setError(apiErrorMessage(e, 'The grades could not be released.'))
    }
  }

  return (
    <div className="p-6">
      <h2 className="text-2xl font-bold">{assignment?.title ?? 'Submissions'}</h2>
      {assignment && (
        <p className="mt-1 text-sm text-text-light">
          {assignment.course?.title ? `${assignment.course.title} · ` : ''}Out of {maxMarks} · Due {when(assignment.due_at)} · {assignment.status}
        </p>
      )}

      {error && <p role="alert" className="mt-3 text-sm text-red-600">{error}</p>}
      {notice && <p role="status" className="mt-3 text-sm text-green-700">{notice}</p>}

      <div className="mt-4 flex flex-wrap items-center gap-3">
        <p className="text-sm">{submissions.length} submitted · {unreleased} marked but not released</p>
        {unreleased > 0 && <Button size="sm" onClick={releaseAll}>Release all grades ({unreleased})</Button>}
      </div>

      <div className="mt-4 grid gap-4">
        {submissions.map((s) => (
          <Card key={s.id} className="p-4">
            <div className="flex flex-wrap justify-between gap-3">
              <div>
                <div className="font-medium">{s.user?.full_name ?? s.user?.name ?? s.user?.email ?? s.user_id}</div>
                <div className="text-sm text-text-light">Submitted: {when(s.submitted_at)}</div>
                <div className="mt-2 flex flex-wrap gap-2">
                  {s.is_late && <Badge tone="red">Late</Badge>}
                  {!s.is_graded && <Badge tone="amber">Not marked</Badge>}
                  {s.is_graded && !s.grade_released && <Badge tone="slate">Marked, not released</Badge>}
                  {s.is_graded && s.grade_released && <Badge tone="green">Released</Badge>}
                  {s.grade_outdated && <Badge tone="amber">Resubmitted after marking</Badge>}
                </div>
              </div>
              <div className="flex items-start gap-2">
                {s.is_graded && !s.grade_released && (
                  <Button variant="ghost" onClick={() => releaseOne(s.id)}>Release</Button>
                )}
                <GradeSubmissionModal submission={s} maxMarks={maxMarks} onGraded={() => id && load(id)} />
              </div>
            </div>

            {s.grade && <div className="mt-2 text-sm text-text-light">Marks: {Number(s.grade.score)}/{Number(s.grade.max_score)}</div>}
            {s.body && <div className="mt-2 whitespace-pre-wrap text-sm">{s.body}</div>}
            {s.submission_files?.length ? (
              <ul className="mt-2 text-sm">
                {(s.submission_files as FileWithLink[]).map((file) => (
                  <li key={file.id}>
                    {file.download_url ? (
                      <a href={file.download_url} className="text-primary underline" target="_blank" rel="noreferrer">{file.original_name}</a>
                    ) : (
                      file.original_name
                    )}
                  </li>
                ))}
              </ul>
            ) : null}
          </Card>
        ))}
        {submissions.length === 0 && !error && <Card className="p-4 text-sm text-text-light">Nothing has been handed in yet.</Card>}
      </div>

      {missing && missing.students.length > 0 && (
        <section className="mt-8" aria-label="Not handed in">
          <h3 className="text-lg font-semibold">Not handed in ({missing.students.length})</h3>
          <p className="text-sm text-text-light">{missing.past_deadline ? 'The deadline has passed for these students.' : 'The deadline has not passed yet.'}</p>
          <ul className="mt-2 grid gap-1 text-sm">
            {missing.students.map((student) => (
              <li key={student.id}>{student.name} <span className="text-text-light">({student.email})</span></li>
            ))}
          </ul>
        </section>
      )}
    </div>
  )
}
