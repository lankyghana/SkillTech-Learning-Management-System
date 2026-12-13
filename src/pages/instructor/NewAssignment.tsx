import React, { useEffect, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { assignmentsService } from '@/services/assignments'
import { listMyCourses, type InstructorCourse } from '@/services/instructorCourses'
import { Card } from '@/components/ui/Card'
import { Input } from '@/components/ui/Input'
import { Button } from '@/components/ui/Button'

// Create an assignment (#69). It starts as a draft; "Publish now" makes it visible to the course's
// students straight away. Only courses the instructor teaches are offered, and the server checks again.

export default function NewAssignment() {
  const [courses, setCourses] = useState<InstructorCourse[]>([])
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
    const result = await assignmentsService.createAssignment({
      title,
      instructions,
      course_id: courseId || undefined,
      max_marks: marks,
      submission_type: submissionType,
      opens_at: opensAt || undefined,
      due_at: dueAt || undefined,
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

  return (
    <div className="p-6 max-w-2xl">
      <Card className="p-6">
        <h2 className="text-xl font-bold mb-4">New Assignment</h2>
        <form onSubmit={handleSubmit} className="space-y-4">
          <div>
            <label htmlFor="assignment-course" className="block text-sm font-medium mb-1">Course</label>
            <select id="assignment-course" value={courseId} onChange={(e) => setCourseId(e.target.value)} className="w-full p-2 border rounded" required>
              {courses.length === 0 && <option value="">No courses assigned to you</option>}
              {courses.map((course) => (
                <option key={course.id} value={course.id}>{course.title}</option>
              ))}
            </select>
          </div>
          <Input label="Title" value={title} onChange={(e) => setTitle(e.target.value)} required />
          <div>
            <label htmlFor="assignment-instructions" className="block text-sm font-medium mb-1">Instructions</label>
            <textarea id="assignment-instructions" name="instructions" value={instructions} onChange={(e) => setInstructions(e.target.value)} className="w-full p-2 border rounded" rows={6} />
          </div>
          <Input label="Maximum marks" type="number" min={1} step="0.5" value={maxMarks} onChange={(e) => setMaxMarks(e.target.value)} required />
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
          <label className="flex items-center gap-2 text-sm">
            <input type="checkbox" checked={publish} onChange={(e) => setPublish(e.target.checked)} />
            Publish now (students are told). Leave unticked to save a draft.
          </label>
          {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
          <div>
            <Button type="submit" isLoading={loading}>{publish ? 'Create and publish' : 'Save draft'}</Button>
          </div>
        </form>
      </Card>
    </div>
  )
}
