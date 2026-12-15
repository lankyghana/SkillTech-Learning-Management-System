import { useCallback, useEffect, useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { apiErrorMessage } from '@/lib/apiError'
import { getQuiz, startAttempt, type StudentQuiz } from '@/services/studentQuizzes'
import { availabilityNote } from '@/pages/student/Quizzes'
import { Card } from '@/components/ui/Card'
import { Button } from '@/components/ui/Button'

// One quiz before and after attempts (#58): instructions, the limits, the student's own attempts, and
// Start or Continue. Starting is checked by the server; a refusal is shown, not hidden.

type State = { status: 'loading' } | { status: 'error'; message: string } | { status: 'ready'; quiz: StudentQuiz }

const STATUS_LABEL: Record<string, string> = { in_progress: 'In progress', submitted: 'Submitted', awaiting_review: 'Waiting to be marked', graded: 'Marked', expired: 'Time ran out' }

export const QuizDetails = () => {
  const { id = '' } = useParams()
  const navigate = useNavigate()
  const [state, setState] = useState<State>({ status: 'loading' })
  const [starting, setStarting] = useState(false)
  const [problem, setProblem] = useState<string | null>(null)

  const load = useCallback(
    (signal?: AbortSignal) => {
      setState({ status: 'loading' })
      getQuiz(id, signal)
        .then((quiz) => setState({ status: 'ready', quiz }))
        .catch((failure) => {
          if (!signal?.aborted) setState({ status: 'error', message: apiErrorMessage(failure, 'We couldn’t load this quiz.') })
        })
    },
    [id]
  )

  useEffect(() => {
    const controller = new AbortController()
    load(controller.signal)
    return () => controller.abort()
  }, [load])

  const start = async () => {
    setStarting(true)
    setProblem(null)
    try {
      const attempt = await startAttempt(id)
      navigate(`/dashboard/quiz-attempts/${attempt.id}`)
    } catch (failure) {
      // The server's answer wins: the page may have been open since before the window closed.
      setProblem(apiErrorMessage(failure, 'We couldn’t start this quiz.'))
      setStarting(false)
      load()
    }
  }

  if (state.status === 'loading') return <p className="p-6" role="status">Loading quiz…</p>
  if (state.status === 'error') {
    return (
      <div className="p-6" role="alert">
        <p className="mb-3 text-red-700">{state.message}</p>
        <button type="button" className="font-semibold text-primary" onClick={() => load()}>Try again</button>
      </div>
    )
  }

  const { quiz } = state
  const resuming = quiz.in_progress_attempt_id !== null

  return (
    <div className="space-y-4 p-6">
      <Link to="/dashboard/quizzes" className="text-sm font-semibold text-primary">← All quizzes</Link>
      <h2 className="text-2xl font-bold">{quiz.title}</h2>
      {quiz.course_title && <p className="text-sm text-text-light">{quiz.course_title}</p>}

      <Card className="space-y-2 p-4">
        {quiz.instructions && <p className="whitespace-pre-wrap">{quiz.instructions}</p>}
        <ul className="text-sm text-text-light">
          <li>{availabilityNote(quiz)}</li>
          <li>{quiz.duration_minutes ? `You have ${quiz.duration_minutes} minutes once you start. The clock keeps running if you leave.` : 'There is no time limit.'}</li>
          <li>{quiz.questions_count} question{quiz.questions_count === 1 ? '' : 's'} · {quiz.total_marks} marks</li>
          <li>Attempts: {quiz.attempts_used} of {quiz.max_attempts} used</li>
        </ul>
      </Card>

      {problem && <p className="text-sm text-red-700" role="alert">{problem}</p>}

      {quiz.can_start ? (
        <Button onClick={() => void start()} isLoading={starting}>{resuming ? 'Continue attempt' : 'Start quiz'}</Button>
      ) : (
        quiz.blocked && <p className="text-sm text-amber-800" role="status">{quiz.blocked.message}</p>
      )}

      {quiz.attempts && quiz.attempts.length > 0 && (
        <Card className="p-4">
          <h3 className="mb-2 font-semibold">Your attempts</h3>
          <ul className="space-y-1 text-sm">
            {quiz.attempts.map((attempt) => (
              <li key={attempt.id}>
                Attempt {attempt.attempt_no}: {STATUS_LABEL[attempt.status] ?? attempt.status}
                {attempt.timed_out ? ' (time ran out)' : ''}
                {attempt.result ? ` · ${attempt.result.score} / ${attempt.result.total_marks}` : ''}
              </li>
            ))}
          </ul>
        </Card>
      )}
    </div>
  )
}

export default QuizDetails
