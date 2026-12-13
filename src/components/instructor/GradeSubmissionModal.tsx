import { useState } from 'react'
import { Button } from '@/components/ui/Button'
import { Modal } from '@/components/ui/Modal'
import { assignmentsService } from '@/services/assignments'
import type { SubmissionWithFiles } from '@/types'

interface GradeSubmissionModalProps {
  submission: SubmissionWithFiles
  /** The assignment's maximum marks: marks are always out of this (#71). */
  maxMarks: number
  onGraded: () => void
}

// Marks and feedback for one submission. A grade stays hidden from the student until it is
// released: tick "Release to student" to do it in the same step, or release later from the list.
export function GradeSubmissionModal({ submission, maxMarks, onGraded }: GradeSubmissionModalProps) {
  const [isOpen, setIsOpen] = useState(false)
  const [score, setScore] = useState(submission.grade ? String(Number(submission.grade.score)) : '')
  const [feedback, setFeedback] = useState(submission.grade?.feedback ?? '')
  const [release, setRelease] = useState(false)
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState<string | null>(null)

  const alreadyReleased = submission.grade_released === true

  const handleSubmit = async () => {
    const parsed = Number(score)
    if (score.trim() === '' || !Number.isFinite(parsed)) {
      setError('Enter the marks as a number.')
      return
    }
    if (parsed < 0 || parsed > maxMarks) {
      setError(`Marks must be between 0 and ${maxMarks}.`)
      return
    }
    setLoading(true)
    setError(null)
    const result = await assignmentsService.gradeSubmission(submission.id, { score: parsed, feedback, release: release && !alreadyReleased })
    setLoading(false)
    if (result.error) {
      setError(result.error.message)
      return
    }
    onGraded()
    setIsOpen(false)
  }

  return (
    <>
      <Button onClick={() => setIsOpen(true)}>{submission.grade ? 'Edit grade' : 'Grade'}</Button>
      <Modal isOpen={isOpen} onClose={() => setIsOpen(false)} title="Grade Submission">
        <div className="space-y-4">
          <div>
            <label htmlFor="score" className="block text-sm font-medium text-gray-700">
              Marks (out of {maxMarks})
            </label>
            <input
              type="number"
              id="score"
              min={0}
              max={maxMarks}
              step="0.5"
              value={score}
              onChange={(e) => setScore(e.target.value)}
              className="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm"
            />
          </div>
          <div>
            <label htmlFor="feedback" className="block text-sm font-medium text-gray-700">
              Feedback
            </label>
            <textarea
              id="feedback"
              rows={4}
              value={feedback}
              onChange={(e) => setFeedback(e.target.value)}
              className="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm"
            />
          </div>
          {alreadyReleased ? (
            <p className="text-sm text-gray-600">This grade is already released: the student will see your changes and be told.</p>
          ) : (
            <label className="flex items-center gap-2 text-sm">
              <input type="checkbox" checked={release} onChange={(e) => setRelease(e.target.checked)} />
              Release to student now
            </label>
          )}
          {error && <p role="alert" className="text-red-500 text-sm">{error}</p>}
          <div className="flex justify-end space-x-2">
            <Button variant="ghost" onClick={() => setIsOpen(false)}>
              Cancel
            </Button>
            <Button onClick={handleSubmit} disabled={loading}>
              {loading ? 'Saving...' : 'Save Grade'}
            </Button>
          </div>
        </div>
      </Modal>
    </>
  )
}
