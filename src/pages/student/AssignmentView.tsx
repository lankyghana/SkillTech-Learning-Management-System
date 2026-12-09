import React, { useEffect, useState } from 'react'
import { useParams } from 'react-router-dom'
import { Card } from '@/components/ui/Card'
import { Button } from '@/components/ui/Button'
import apiClient from '@/services/apiClient'
import { useAuthStore } from '@/store/authStore'
import { uploadFile } from '@/services/uploads'
import type { Assignment, Submission } from '@/types'

export default function AssignmentView() {
  const { id } = useParams<{ id: string }>()
  const { user } = useAuthStore()
  const [assignment, setAssignment] = useState<Assignment | null>(null)
  const [submission, setSubmission] = useState<Submission | null>(null)
  const [body, setBody] = useState('')
  const [file, setFile] = useState<File | null>(null)
  const [loading, setLoading] = useState(false)
  const [notFound, setNotFound] = useState(false)

  useEffect(() => {
    if (!id) return
    let mounted = true
    ;(async () => {
      try {
        const response = await apiClient.get<Assignment & { submission?: Submission | null }>(`/api/student/assignments/${id}`)
        if (!mounted) return
        if (!response.data || response.data.status !== 'published') {
          setNotFound(true)
          return
        }
        setAssignment(response.data)
        setSubmission(response.data.submission ?? null)
      } catch (e) {
        if (mounted) setNotFound(true)
        console.error(e)
      }
    })()
    return () => { mounted = false }
  }, [id])

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault()
    if (!id || !user) return
    setLoading(true)
    try {
      let fileUrl: string | undefined
      if (file) {
        const uploadResult = await uploadFile(file)
        if (uploadResult.error) throw uploadResult.error
        fileUrl = uploadResult.data?.url
      }
      const res = await apiClient.post<Submission>(`/api/student/assignments/${id}/submissions`, {
        body,
        file_url: fileUrl,
      })
      setSubmission(res.data)
      setBody('')
      setFile(null)
    } catch (err) {
      console.error(err)
      alert('Failed to submit')
    } finally {
      setLoading(false)
    }
  }

  if (notFound) return <div className="p-6">Assignment not available.</div>
  if (!assignment) return <div className="p-6">Loading...</div>

  const submissionState = submission
    ? submission.grade
      ? 'graded'
      : 'submitted'
    : 'not started'

  return (
    <div className="p-6 max-w-3xl">
      <Card className="p-6">
        <h2 className="text-xl font-bold">{assignment.title}</h2>
        {assignment.course?.title && <p className="text-xs text-text-light mt-1">{assignment.course.title}</p>}
        <p className="mt-2 text-sm text-text-light">{assignment.instructions}</p>
        {assignment.requirements && (
          <div className="mt-3">
            <h3 className="font-medium">Requirements</h3>
            <p className="text-sm text-text-light">{assignment.requirements}</p>
          </div>
        )}
        <div className="mt-3 text-sm space-y-1">
          {assignment.max_marks != null && <p>Maximum marks: {assignment.max_marks}</p>}
          {assignment.due_at && <p>Deadline: {new Date(assignment.due_at).toLocaleString()}</p>}
          <p>Status: {assignment.status}</p>
          <p>Submission state: {submissionState}</p>
          {submission?.grade && <p>Score: {submission.grade.score}/{submission.grade.max_score}</p>}
        </div>
        {assignment.status === 'published' && (
          <form onSubmit={handleSubmit} className="mt-4 space-y-4">
            <div>
              <label htmlFor="assignment-submission-body" className="block text-sm font-medium mb-1">Text submission</label>
              <textarea id="assignment-submission-body" name="body" className="w-full p-2 border rounded" rows={6} value={body} onChange={e => setBody(e.target.value)} />
            </div>
            <div>
              <label htmlFor="assignment-submission-file" className="block text-sm font-medium mb-1">File</label>
              <input id="assignment-submission-file" name="file" type="file" onChange={e => setFile(e.target.files?.[0] ?? null)} />
            </div>
            <div>
              <Button type="submit" isLoading={loading}>Submit</Button>
            </div>
          </form>
        )}
      </Card>
    </div>
  )
}
