import { useCallback, useEffect, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { apiErrorMessage } from '@/lib/apiError'
import { listAttempts, releaseQuizResults, type AttemptList } from '@/services/instructorQuizzes'
import { card, cardTitle, primaryButton, secondaryButton } from '@/pages/instructor/course/styles'
import type { Load } from '@/pages/instructor/useMyCourses'

// The attempts on one quiz (#73): who is waiting for marking, scores, and the button that lets
// students see results when the quiz is set to be released by its instructor.

const dateFormat = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' })

const STATUS_LABEL: Record<string, string> = {
  in_progress: 'In progress',
  submitted: 'Submitted',
  awaiting_review: 'Needs marking',
  graded: 'Marked',
  expired: 'Timed out',
}

const score = (value: number | null, total: number) => (value === null ? '—' : `${value} / ${total}`)

export const QuizAttempts = () => {
  const { id = '' } = useParams()
  const [state, setState] = useState<Load<AttemptList>>({ status: 'loading' })
  const [filter, setFilter] = useState<'all' | 'awaiting_review'>('all')
  const [releasing, setReleasing] = useState(false)
  const [notice, setNotice] = useState<{ tone: 'success' | 'error'; text: string } | null>(null)

  const load = useCallback(
    (signal?: AbortSignal) =>
      listAttempts(id, filter === 'all' ? undefined : filter, signal)
        .then((data) => setState({ status: 'ready', data }))
        .catch((failure) => {
          if (!signal?.aborted) setState({ status: 'error', message: apiErrorMessage(failure, 'We couldn’t load the attempts.') })
        }),
    [id, filter],
  )

  useEffect(() => {
    const controller = new AbortController()
    void load(controller.signal)
    return () => controller.abort()
  }, [load])

  const release = async () => {
    setReleasing(true)
    setNotice(null)
    try {
      await releaseQuizResults(id)
      setNotice({ tone: 'success', text: 'Results are now visible to students.' })
      await load()
    } catch (failure) {
      setNotice({ tone: 'error', text: apiErrorMessage(failure, 'We couldn’t release the results.') })
    } finally {
      setReleasing(false)
    }
  }

  if (state.status === 'loading') return <p className="p-6" role="status">Loading attempts…</p>
  if (state.status === 'error') {
    return (
      <div className="p-6" role="alert">
        <p className="mb-3 text-red-700">{state.message}</p>
        <button type="button" className={secondaryButton} onClick={() => void load()}>Try again</button>
      </div>
    )
  }

  const { data: attempts, quiz, awaiting_review: waiting } = state.data
  const manualRelease = quiz.results_release === 'manual'

  return (
    <div className="space-y-6 p-6">
      <div>
        <Link to={`/instructor/quizzes/${quiz.id}`} className="text-sm text-primary">← Back to the quiz</Link>
        <h2 className="mt-1 text-2xl font-bold">{quiz.title}: attempts</h2>
        <p className="text-sm text-slate-600">
          {waiting > 0 ? `${waiting} attempt${waiting === 1 ? '' : 's'} waiting to be marked.` : 'Nothing is waiting to be marked.'}
        </p>
      </div>

      {notice && (
        <p role={notice.tone === 'error' ? 'alert' : 'status'} className={notice.tone === 'error' ? 'text-red-700' : 'text-green-700'}>{notice.text}</p>
      )}

      <section className={`${card} flex flex-wrap items-center justify-between gap-3`} aria-label="Results release">
        <div>
          <h3 className={cardTitle}>Results for students</h3>
          <p className="text-sm text-slate-600">
            {quiz.results_released
              ? `Visible to students${quiz.results_released_at ? ` since ${dateFormat.format(new Date(quiz.results_released_at))}` : ''}.`
              : manualRelease
                ? 'Students cannot see their results until you release them.'
                : 'Released automatically, following the quiz settings.'}
          </p>
          {manualRelease && !quiz.results_released && waiting > 0 && (
            <p className="text-sm text-amber-800">{waiting} attempt{waiting === 1 ? ' is' : 's are'} not marked yet. Those students will have no score until you mark them.</p>
          )}
        </div>
        {manualRelease && !quiz.results_released && (
          <button type="button" className={primaryButton} onClick={() => void release()} disabled={releasing}>
            Release results
          </button>
        )}
      </section>

      <section className={card}>
        <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
          <h3 className={cardTitle}>Attempts</h3>
          <label className="text-sm">
            <span className="mr-2">Show</span>
            <select value={filter} onChange={(event) => setFilter(event.target.value as 'all' | 'awaiting_review')} className="rounded-xl border border-slate-200 px-3 py-1.5">
              <option value="all">All attempts</option>
              <option value="awaiting_review">Needs marking</option>
            </select>
          </label>
        </div>

        {attempts.length === 0 ? (
          <p className="text-slate-600">{filter === 'all' ? 'No one has attempted this quiz yet.' : 'Nothing needs marking.'}</p>
        ) : (
          <table className="w-full text-left text-sm">
            <thead>
              <tr className="text-slate-600">
                <th className="py-2 pr-3 font-medium">Student</th>
                <th className="py-2 pr-3 font-medium">Attempt</th>
                <th className="py-2 pr-3 font-medium">Submitted</th>
                <th className="py-2 pr-3 font-medium">Status</th>
                <th className="py-2 pr-3 font-medium">Score</th>
                <th className="py-2 font-medium"><span className="sr-only">Open</span></th>
              </tr>
            </thead>
            <tbody>
              {attempts.map((attempt) => (
                <tr key={attempt.id} className="border-t border-slate-100">
                  <td className="py-2 pr-3">
                    <p className="font-medium">{attempt.student.name}</p>
                    <p className="text-xs text-slate-600">{attempt.student.email}</p>
                  </td>
                  <td className="py-2 pr-3">{attempt.attempt_no}</td>
                  <td className="py-2 pr-3">{attempt.submitted_at ? dateFormat.format(new Date(attempt.submitted_at)) : '—'}</td>
                  <td className="py-2 pr-3">
                    {STATUS_LABEL[attempt.status] ?? attempt.status}
                    {attempt.needs_marking > 0 ? ` (${attempt.needs_marking} to mark)` : ''}
                  </td>
                  <td className="py-2 pr-3">{score(attempt.score, attempt.total_marks)}</td>
                  <td className="py-2 text-right">
                    <Link to={`/instructor/quiz-attempts/${attempt.id}`} className="font-semibold text-primary" aria-label={`${attempt.status === 'awaiting_review' ? 'Mark' : 'Review'} ${attempt.student.name}, attempt ${attempt.attempt_no}`}>
                      {attempt.status === 'awaiting_review' ? 'Mark' : 'Review'}
                    </Link>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </section>
    </div>
  )
}

export default QuizAttempts
