import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { apiErrorMessage } from '@/lib/apiError'
import { listQuizzes, type StudentQuiz } from '@/services/studentQuizzes'
import { Card } from '@/components/ui/Card'

// The student's quizzes (#58). What a student can do now (start, resume, wait, or why not) comes
// from the server, which checks the window, the time limit and the attempt limit on its own clock.

type State = { status: 'loading' } | { status: 'error'; message: string } | { status: 'ready'; quizzes: StudentQuiz[] }

const when = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' })

export const availabilityNote = (quiz: StudentQuiz) => {
  if (quiz.in_progress_attempt_id) return 'Attempt in progress'
  if (quiz.availability === 'upcoming' && quiz.opens_at) return `Opens ${when.format(new Date(quiz.opens_at))}`
  if (quiz.availability === 'closed') return 'Closed'
  return quiz.closes_at ? `Open until ${when.format(new Date(quiz.closes_at))}` : 'Open'
}

export const StudentQuizzes = () => {
  const [state, setState] = useState<State>({ status: 'loading' })
  const [reload, setReload] = useState(0)

  useEffect(() => {
    const controller = new AbortController()
    setState({ status: 'loading' })
    listQuizzes(controller.signal)
      .then((quizzes) => setState({ status: 'ready', quizzes }))
      .catch((failure) => {
        if (!controller.signal.aborted) setState({ status: 'error', message: apiErrorMessage(failure, 'We couldn’t load your quizzes.') })
      })
    return () => controller.abort()
  }, [reload])

  return (
    <div className="p-6">
      <h2 className="mb-6 text-2xl font-bold">Quizzes</h2>

      {state.status === 'loading' && <p role="status">Loading quizzes…</p>}
      {state.status === 'error' && (
        <div role="alert">
          <p className="mb-3 text-red-700">{state.message}</p>
          <button type="button" className="font-semibold text-primary" onClick={() => setReload((count) => count + 1)}>Try again</button>
        </div>
      )}
      {state.status === 'ready' && state.quizzes.length === 0 && <p className="text-text-light">You have no quizzes yet.</p>}
      {state.status === 'ready' && state.quizzes.length > 0 && (
        <div className="grid gap-4">
          {state.quizzes.map((quiz) => (
            <Card key={quiz.id} className="p-4">
              <div className="flex flex-wrap items-center justify-between gap-3">
                <div>
                  <h3 className="text-lg font-medium">{quiz.title}</h3>
                  {quiz.course_title && <p className="text-xs text-text-light">{quiz.course_title}</p>}
                  <p className="mt-1 text-sm text-text-light">
                    {availabilityNote(quiz)} · {quiz.duration_minutes ? `${quiz.duration_minutes} min` : 'No time limit'} · {quiz.attempts_used} of {quiz.max_attempts} attempt{quiz.max_attempts === 1 ? '' : 's'} used
                  </p>
                  {quiz.blocked && !quiz.in_progress_attempt_id && <p className="mt-1 text-sm text-amber-800">{quiz.blocked.message}</p>}
                </div>
                <Link to={`/dashboard/quizzes/${quiz.id}`} className="font-semibold text-primary">
                  {quiz.in_progress_attempt_id ? 'Continue' : 'View'}
                </Link>
              </div>
            </Card>
          ))}
        </div>
      )}
    </div>
  )
}

export default StudentQuizzes
