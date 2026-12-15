import React, { useEffect, useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { assignmentsService } from '@/services/assignments'
import { listMyCourses, type InstructorCourse } from '@/services/instructorCourses'
import { apiErrorMessage } from '@/lib/apiError'
import { Card } from '@/components/ui/Card'
import { Input } from '@/components/ui/Input'
import { Button } from '@/components/ui/Button'
import type { Assignment } from '@/types'

// Create an assignment (#69), or edit one (#185). A new one starts as a draft; "Publish now" makes it
// visible to the course's students straight away. Only courses the instructor teaches are offered, and
// the server checks again. When editing, the fields the server will refuse to change are shown locked,
// with the reason: the course once work is handed in, the maximum marks once any is graded.

/** An ISO time as the value a datetime-local input expects, in the browser's own time zone. */
const toLocalInput = (iso: string | null | undefined) => {
  if (!iso) return ''
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) return ''
  const pad = (n: number) => String(n).padStart(2, '0')
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`
}

/** What a datetime-local input holds, as the exact moment the server should store. */
const toIso = (local: string) => (local ? new Date(local).toISOString() : undefined)

export default function NewAssignment() {
  const { id } = useParams<{ id: string }>()
  const editing = Boolean(id)
  const [courses, setCourses] = useState<InstructorCourse[]>([])
  const [existing, setExisting] = useState<Assignment | null>(null)
  const [courseId, setCourseId] = useState('')
  const [title, setTitle] = useState('')
  const [instructions, setInstructions] = useState('')
  const [maxMarks, setMaxMarks] = useState('100')
  const [submissionType, setSubmissionType] = useState<'text' | 'file' | 'text_and_file'>('text_and_file')
  const [opensAt, setOpensAt] = useState('')
  const [dueAt, setDueAt] = useState('')
  const [allowLate, setAllowLate] = useState(true)
  const [publish, setPublish] = useState(false)
  const [loading, setLoading] = useState(false)
  const [loadingExisting, setLoadingExisting] = useState(editing)
  const [error, setError] = useState<string | null>(null)
  const navigate = useNavigate()

  useEffect(() => {
    let active = true
    listMyCourses()
      .then((list) => {
        if (!active) return
        setCourses(list)
        setCourseId((current) => current || list[0]?.id || '')
      })
      .catch(() => active && setError('Your courses could not be loaded.'))
    return () => {
      active = false
    }
  }, [])

  useEffect(() => {
    if (!id) return
    let active = true
    setLoadingExisting(true)
    assignmentsService
      .getAssignment(id)
      .then((assignment) => {
        if (!active) return
        setExisting(assignment)
        setCourseId(assignment.course_id ?? '')
        setTitle(assignment.title)
        setInstructions(assignment.instructions ?? '')
        setMaxMarks(String(Number(assignment.max_marks ?? 100)))
        setSubmissionType(assignment.submission_type ?? 'text_and_file')
        setOpensAt(toLocalInput(assignment.opens_at))
        setDueAt(toLocalInput(assignment.due_at))
        setAllowLate(assignment.allow_late ?? true)
      })
      .catch((failure) => active && setError(apiErrorMessage(failure, 'This assignment could not be loaded.')))
      .finally(() => active && setLoadingExisting(false))
    return () => {
      active = false
    }
  }, [id])

  const hasWork = (existing?.submissions_count ?? 0) > 0
  const hasGrades = (existing?.graded_count ?? 0) > 0
  const archived = existing?.status === 'archived'

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault()
    setLoading(true)
    setError(null)
    const marks = Number(maxMarks)
    if (!Number.isFinite(marks) || marks <= 0) {
      setError('Maximum marks must be more than zero.')
      setLoading(false)
      return
    }

    if (id) {
      try {
        await assignmentsService.updateAssignment(id, {
          title,
          instructions,
          // A field the server would refuse to change is not sent at all.
          ...(hasWork ? {} : { course_id: courseId || undefined }),
          ...(hasGrades ? {} : { max_marks: marks }),
          submission_type: submissionType,
          // Clearing a date sends null, which the server stores as "no date".
          opens_at: toIso(opensAt) ?? null,
          due_at: toIso(dueAt) ?? null,
          allow_late: allowLate,
        })
        navigate('/instructor/assignments')
      } catch (failure) {
        setError(apiErrorMessage(failure, 'The changes could not be saved.'))
        setLoading(false)
      }
      return
    }

    const result = await assignmentsService.createAssignment({
      title,
      instructions,
      course_id: courseId || undefined,
      max_marks: marks,
      submission_type: submissionType,
      opens_at: toIso(opensAt),
      due_at: toIso(dueAt),
      allow_late: allowLate,
      publish,
    })
    setLoading(false)
    if (result.error) {
      setError(result.error.message)
      return
    }
    navigate('/instructor/assignments')
  }

  if (editing && loadingExisting) return <div className="p-6">Loading assignment…</div>

  if (editing && (archived || !existing)) {
    return (
      <div className="p-6 max-w-2xl">
        <Card className="p-6">
          <h2 className="text-xl font-bold mb-2">Edit assignment</h2>
          {error && <p role="alert" className="mb-3 text-sm text-red-600">{error}</p>}
          {archived && <p className="text-sm">An archived assignment cannot be edited. Its submissions and grades are kept.</p>}
          <Link to="/instructor/assignments" className="mt-4 inline-block text-sm font-medium text-primary underline">Back to assignments</Link>
        </Card>
      </div>
    )
  }

  return (
    <div className="p-6 max-w-2xl">
      <Card className="p-6">
        <h2 className="text-xl font-bold mb-4">{editing ? 'Edit assignment' : 'New Assignment'}</h2>
        <form onSubmit={handleSubmit} className="space-y-4">
          <div>
            <label htmlFor="assignment-course" className="block text-sm font-medium mb-1">Course</label>
            <select id="assignment-course" value={courseId} onChange={(e) => setCourseId(e.target.value)} className="w-full p-2 border rounded" required disabled={hasWork} aria-describedby={hasWork ? 'assignment-course-note' : undefined}>
              {courses.length === 0 && <option value="">No courses assigned to you</option>}
              {courses.map((course) => (
                <option key={course.id} value={course.id}>{course.title}</option>
              ))}
              {/* An assignment of a course the instructor no longer teaches still shows its own course. */}
              {editing && courseId && !courses.some((course) => course.id === courseId) && <option value={courseId}>{existing?.course?.title ?? 'Current course'}</option>}
            </select>
            {hasWork && <p id="assignment-course-note" className="mt-1 text-xs text-text-light">Students have handed work in, so this assignment stays in its course.</p>}
          </div>
          <Input label="Title" value={title} onChange={(e) => setTitle(e.target.value)} required />
          <div>
            <label htmlFor="assignment-instructions" className="block text-sm font-medium mb-1">Instructions</label>
            <textarea id="assignment-instructions" name="instructions" value={instructions} onChange={(e) => setInstructions(e.target.value)} className="w-full p-2 border rounded" rows={6} />
          </div>
          <div>
            <Input label="Maximum marks" type="number" min={1} step="0.5" value={maxMarks} onChange={(e) => setMaxMarks(e.target.value)} required disabled={hasGrades} />
            {hasGrades && <p className="mt-1 text-xs text-text-light">Some work has been marked against this maximum, so it can no longer change.</p>}
          </div>
          <div>
            <label htmlFor="assignment-type" className="block text-sm font-medium mb-1">Students hand in</label>
            <select id="assignment-type" value={submissionType} onChange={(e) => setSubmissionType(e.target.value as typeof submissionType)} className="w-full p-2 border rounded">
              <option value="text_and_file">Text and/or a file</option>
              <option value="text">Text only</option>
              <option value="file">A file only</option>
            </select>
          </div>
          <Input label="Opens" type="datetime-local" value={opensAt} onChange={(e) => setOpensAt(e.target.value)} />
          <Input label="Due date" type="datetime-local" value={dueAt} onChange={(e) => setDueAt(e.target.value)} />
          <label className="flex items-center gap-2 text-sm">
            <input type="checkbox" checked={allowLate} onChange={(e) => setAllowLate(e.target.checked)} />
            Accept work after the deadline (it is marked late)
          </label>
          {!editing && (
            <label className="flex items-center gap-2 text-sm">
              <input type="checkbox" checked={publish} onChange={(e) => setPublish(e.target.checked)} />
              Publish now (students are told). Leave unticked to save a draft.
            </label>
          )}
          {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
          <div className="flex items-center gap-4">
            <Button type="submit" isLoading={loading}>{editing ? 'Save changes' : publish ? 'Create and publish' : 'Save draft'}</Button>
            {editing && <Link to="/instructor/assignments" className="text-sm font-medium text-primary underline">Cancel</Link>}
          </div>
        </form>
      </Card>
    </div>
  )
}
