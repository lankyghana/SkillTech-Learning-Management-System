import React, { useEffect, useState } from 'react'
import { useParams } from 'react-router-dom'
import { Card } from '@/components/ui/Card'
import { Button } from '@/components/ui/Button'
import apiClient from '@/services/apiClient'
import { useAuthStore } from '@/store/authStore'
import { uploadFile } from '@/services/uploads'
import type { Submission, SubmissionFile } from '@/types'

interface Assignment {
  id: string
  title: string
  instructions: string
}

export default function AssignmentView() {
  const { id } = useParams<{ id: string }>()
  const { user } = useAuthStore()
  const [assignment, setAssignment] = useState<Assignment | null>(null)
  const [submission, setSubmission] = useState<Submission | null>(null)
  const [body, setBody] = useState('')
  const [file, setFile] = useState<File | null>(null)
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    if (!id) return
    let mounted = true
    ;(async () => {
      try {
        const response = await apiClient.get<Assignment>(`/api/student/assignments/${id}`)
        if (!mounted) return
        setAssignment(response.data)
        try {
          const sub = await apiClient.get<Submission>(`/api/student/assignments/${id}/submission`)
          if (mounted) setSubmission(sub.data)
        } catch {
          // no submission yet
        }
      } catch (e) {
        console.error(e)
      }
    })()
    return () => { mounted = false }
  }, [id])

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault()
    if (!id || !user) return
    setLoading(true)
    setError(null)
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
      setError('Failed to submit. Please try again.')
    } finally {
      setLoading(false)
    }
  }

  if (!assignment) return <div className="p-6">Loading...</div>

  return (
    <div className="p-6 max-w-3xl">
      <Card className="p-6">
        <h2 className="text-xl font-bold">{assignment.title}</h2>
        <p className="mt-2 text-sm text-text-light">{assignment.instructions}</p>

        {submission && (
          <div className="mt-4 border-t pt-4">
            <h3 className="font-medium">Your submission</h3>
            {submission.body && <p className="text-sm text-text-light mt-1">{submission.body}</p>}
            {submission.submission_files?.length ? (
              <ul className="mt-2 text-sm">
                {submission.submission_files.map((f: SubmissionFile) => (
                  <li key={f.id}>{f.original_name}</li>
                ))}
              </ul>
            ) : null}
            <p className="text-xs text-text-light mt-2">Submitted at: {new Date(submission.submitted_at).toLocaleString()}</p>
          </div>
        )}

        <form onSubmit={handleSubmit} className="mt-4 space-y-4">
          <div>
            <label htmlFor="assignment-submission-body" className="block text-sm font-medium mb-1">Text submission</label>
            <textarea id="assignment-submission-body" name="body" className="w-full p-2 border rounded" rows={6} value={body} onChange={e => setBody(e.target.value)} />
          </div>
          <div>
            <label htmlFor="assignment-submission-file" className="block text-sm font-medium mb-1">File</label>
            <input id="assignment-submission-file" name="file" type="file" onChange={e => setFile(e.target.files?.[0] ?? null)} />
          </div>
          {error && <p className="text-sm text-red-600">{error}</p>}
          <div>
            <Button type="submit" isLoading={loading}>Submit</Button>
          </div>
        </form>
      </Card>
    </div>
  )
}
