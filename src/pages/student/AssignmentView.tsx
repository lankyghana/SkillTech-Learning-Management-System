import React, { useEffect, useRef, useState } from 'react'
import { useParams } from 'react-router-dom'
import { Card } from '@/components/ui/Card'
import { Button } from '@/components/ui/Button'
import apiClient from '@/services/apiClient'
import { useAuthStore } from '@/store/authStore'
import { apiErrorMessage } from '@/lib/apiError'
import { uploadAccept, uploadHint, uploadProblem } from '@/lib/uploadLimits'
import type { Submission, SubmissionFile } from '@/types'

type SubmittedFile = SubmissionFile & { download_url?: string }
type MySubmission = Omit<Submission, 'submission_files'> & { submission_files?: SubmittedFile[] }

interface Assignment {
  id: string
  title: string
  instructions: string
  // The signed-in student's own work, if any, with private download links.
  my_submission?: MySubmission | null
}

export default function AssignmentView() {
  const { id } = useParams<{ id: string }>()
  const { user } = useAuthStore()
  const [assignment, setAssignment] = useState<Assignment | null>(null)
  const [submission, setSubmission] = useState<MySubmission | null>(null)
  const [body, setBody] = useState('')
  const [file, setFile] = useState<File | null>(null)
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const fileInput = useRef<HTMLInputElement>(null)

  useEffect(() => {
    if (!id) return
    let mounted = true
    ;(async () => {
      try {
        const response = await apiClient.get<Assignment>(`/api/student/assignments/${id}`)
        if (!mounted) return
        setAssignment(response.data)
        setSubmission(response.data.my_submission ?? null)
      } catch (e) {
        console.error(e)
      }
    })()
    return () => { mounted = false }
  }, [id])

  function chooseFile(chosen: File | null) {
    const problem = chosen ? uploadProblem('submission', chosen) : null
    setError(problem)
    setFile(problem ? null : chosen)
    if (problem && fileInput.current) fileInput.current.value = ''
  }

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault()
    if (!id || !user) return
    if (!body.trim() && !file) {
      setError('Add some text or attach a file.')
      return
    }
    setLoading(true)
    setError(null)
    try {
      // The file travels with the submission itself, so it is stored privately for this assignment.
      const form = new FormData()
      if (body.trim()) form.append('body', body)
      if (file) form.append('file', file)
      const res = await apiClient.post<MySubmission>(`/api/student/assignments/${id}/submissions`, form, {
        headers: { 'Content-Type': 'multipart/form-data' },
      })
      setSubmission(res.data)
      setBody('')
      setFile(null)
      if (fileInput.current) fileInput.current.value = ''
    } catch (err) {
      setError(apiErrorMessage(err, 'Failed to submit. Please try again.'))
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
                {submission.submission_files.map((f) => (
                  <li key={f.id}>
                    {f.download_url ? (
                      <a href={f.download_url} className="text-primary underline" target="_blank" rel="noreferrer">
                        {f.original_name}
                      </a>
                    ) : (
                      f.original_name
                    )}
                  </li>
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
            <input
              ref={fileInput}
              id="assignment-submission-file"
              name="file"
              type="file"
              accept={uploadAccept('submission')}
              aria-describedby="assignment-submission-file-hint"
              onChange={e => chooseFile(e.target.files?.[0] ?? null)}
            />
            <p id="assignment-submission-file-hint" className="mt-1 text-xs text-text-light">{uploadHint('submission')}</p>
          </div>
          {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
          <div>
            <Button type="submit" isLoading={loading}>Submit</Button>
          </div>
        </form>
      </Card>
    </div>
  )
}
