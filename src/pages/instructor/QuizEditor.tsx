import { useCallback, useEffect, useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { apiErrorMessages } from '@/lib/apiError'
import {
  addQuestion,
  deleteQuiz,
  getQuiz,
  publishQuiz,
  removeQuestion,
  reorderQuestions,
  unpublishQuiz,
  updateQuestion,
  updateQuiz,
  type QuestionInput,
  type QuizDetail,
  type QuizSettings,
} from '@/services/instructorQuizzes'
import { QuestionForm, TYPE_LABELS } from '@/pages/instructor/quiz/QuestionForm'
import { QuizSettingsForm } from '@/pages/instructor/quiz/QuizSettingsForm'
import { card, cardTitle, primaryButton, secondaryButton } from '@/pages/instructor/course/styles'

// Quiz authoring (#72): configure a quiz, write its questions and publish it. A quiz is a draft,
// invisible to students, until it is published. Everything shown is what the server stored.

type State = { status: 'loading' } | { status: 'error'; message: string } | { status: 'ready'; quiz: QuizDetail }

const STATUS_LABEL: Record<string, string> = { draft: 'Draft', published: 'Published', closed: 'Closed', archived: 'Archived' }

export const QuizEditor = () => {
  const { id = '' } = useParams()
  const navigate = useNavigate()
  const [state, setState] = useState<State>({ status: 'loading' })
  const [editing, setEditing] = useState<string | 'new' | null>(null)
  const [busy, setBusy] = useState(false)
  const [problems, setProblems] = useState<string[]>([])
  const [saved, setSaved] = useState<string | null>(null)

  const load = useCallback(
    (signal?: AbortSignal) => {
      setState({ status: 'loading' })
      getQuiz(id, signal)
        .then((quiz) => setState({ status: 'ready', quiz }))
        .catch((failure) => {
          if (!signal?.aborted) setState({ status: 'error', message: apiErrorMessages(failure, 'We couldn’t load this quiz.')[0] })
        })
    },
    [id]
  )

  useEffect(() => {
    const controller = new AbortController()
    load(controller.signal)
    return () => controller.abort()
  }, [load])

  /** Runs one change. The quiz the server answers with replaces the one on screen. */
  const run = async (change: () => Promise<QuizDetail>, message: string, fallback: string) => {
    setBusy(true)
    setProblems([])
    setSaved(null)
    try {
      const quiz = await change()
      setState({ status: 'ready', quiz })
      setSaved(message)
      return true
    } catch (failure) {
      setProblems(apiErrorMessages(failure, fallback))
      return false
    } finally {
      setBusy(false)
    }
  }

  if (state.status === 'loading') return <p className="p-6" role="status">Loading quiz…</p>
  if (state.status === 'error') {
    return (
      <div className="p-6" role="alert">
        <p className="mb-3 text-red-700">{state.message}</p>
        <button type="button" className={secondaryButton} onClick={() => load()}>Try again</button>
      </div>
    )
  }

  const { quiz } = state
  const isPublished = quiz.status === 'published'

  const saveQuestion = async (questionId: string | 'new', payload: QuestionInput) => {
    const ok = await run(
      () => (questionId === 'new' ? addQuestion(quiz.id, payload) : updateQuestion(quiz.id, questionId, payload)),
      'Question saved.',
      'We couldn’t save this question.'
    )
    if (ok) setEditing(null)
  }

  const move = (index: number, by: -1 | 1) => {
    const ids = quiz.questions.map((question) => question.id)
    ;[ids[index], ids[index + by]] = [ids[index + by], ids[index]]
    void run(() => reorderQuestions(quiz.id, ids), 'Order saved.', 'We couldn’t reorder the questions.')
  }

  const remove = async () => {
    if (!window.confirm(quiz.attempts_count > 0 ? 'Students have attempted this quiz, so it will be archived, not erased. Continue?' : 'Delete this quiz and its questions?')) return
    setBusy(true)
    try {
      await deleteQuiz(quiz.id)
      navigate(`/instructor/quizzes?course=${quiz.course_id}`)
    } catch (failure) {
      setProblems(apiErrorMessages(failure, 'We couldn’t delete this quiz.'))
      setBusy(false)
    }
  }

  return (
    <div className="space-y-6 p-6">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <Link to={`/instructor/quizzes?course=${quiz.course_id}`} className="text-sm font-semibold text-primary">← All quizzes</Link>
          <h2 className="mt-1 text-2xl font-bold">{quiz.title}</h2>
          <p className="text-sm text-slate-600">
            <span data-testid="quiz-status">{STATUS_LABEL[quiz.status] ?? quiz.status}</span>
            {quiz.status === 'draft' ? ' · students cannot see it' : ''} · {quiz.questions_count} question{quiz.questions_count === 1 ? '' : 's'} · {quiz.total_marks} marks
          </p>
        </div>
        <div className="flex gap-2">
          {quiz.attempts_count > 0 && (
            <Link to={`/instructor/quizzes/${quiz.id}/attempts`} className={secondaryButton}>
              Attempts ({quiz.attempts_count})
            </Link>
          )}
          {isPublished ? (
            <button type="button" className={secondaryButton} disabled={busy || quiz.locked} onClick={() => void run(() => unpublishQuiz(quiz.id), 'Quiz is a draft again.', 'We couldn’t unpublish this quiz.')}>
              Unpublish
            </button>
          ) : (
            <button type="button" className={primaryButton} disabled={busy || quiz.status === 'archived'} onClick={() => void run(() => publishQuiz(quiz.id), 'Quiz published.', 'We couldn’t publish this quiz.')}>
              Publish
            </button>
          )}
          <button type="button" className={secondaryButton} disabled={busy} onClick={() => void remove()}>Delete</button>
        </div>
      </div>

      {problems.length > 0 && (
        <ul className="list-disc rounded-2xl bg-red-50 p-4 pl-8 text-sm text-red-800" role="alert">
          {problems.map((problem) => <li key={problem}>{problem}</li>)}
        </ul>
      )}
      {saved && <p className="text-sm text-green-700" role="status">{saved}</p>}

      <section className={card}>
        <h3 className={`${cardTitle} mb-4`}>Settings</h3>
        <QuizSettingsForm key={quiz.id} quiz={quiz} busy={busy} onSave={(changes: QuizSettings) => void run(() => updateQuiz(quiz.id, changes), 'Settings saved.', 'We couldn’t save the settings.')} />
      </section>

      <section className={card}>
        <div className="mb-4 flex items-center justify-between">
          <h3 className={cardTitle}>Questions</h3>
          {!quiz.locked && editing !== 'new' && <button type="button" className={primaryButton} onClick={() => setEditing('new')}>Add question</button>}
        </div>

        {quiz.questions.length === 0 && editing !== 'new' && <p className="text-sm text-slate-600">No questions yet. Add at least one before you publish.</p>}

        <ol className="space-y-3">
          {quiz.questions.map((question, index) => (
            <li key={question.id} className="rounded-2xl border border-slate-200 p-4">
              {editing === question.id ? (
                <QuestionForm question={question} locked={quiz.locked} busy={busy} onSave={(payload) => void saveQuestion(question.id, payload)} onCancel={() => setEditing(null)} />
              ) : (
                <div className="flex flex-wrap items-start justify-between gap-3">
                  <div>
                    <p className="font-medium">{index + 1}. {question.prompt}</p>
                    <p className="mt-1 text-xs text-slate-600">
                      {TYPE_LABELS[question.type]} · {question.marks} mark{question.marks === 1 ? '' : 's'} ·{' '}
                      <span className={question.needs_human_marking ? 'font-semibold text-amber-800' : ''}>
                        {question.needs_human_marking ? 'Marked by an instructor' : 'Marked automatically'}
                      </span>
                    </p>
                    {question.options.length > 0 && (
                      <ul className="mt-2 text-sm">
                        {question.options.map((option) => (
                          <li key={option.id}>{option.is_correct ? '✓' : '○'} {option.label}</li>
                        ))}
                      </ul>
                    )}
                  </div>
                  <div className="flex gap-2 text-sm">
                    <button type="button" aria-label={`Move question ${index + 1} up`} disabled={busy || index === 0} onClick={() => move(index, -1)}>↑</button>
                    <button type="button" aria-label={`Move question ${index + 1} down`} disabled={busy || index === quiz.questions.length - 1} onClick={() => move(index, 1)}>↓</button>
                    <button type="button" className="font-semibold text-primary" onClick={() => setEditing(question.id)}>Edit</button>
                    {!quiz.locked && (
                      <button type="button" className="text-red-600" disabled={busy} onClick={() => void run(() => removeQuestion(quiz.id, question.id), 'Question removed.', 'We couldn’t remove this question.')}>
                        Remove
                      </button>
                    )}
                  </div>
                </div>
              )}
            </li>
          ))}
        </ol>

        {editing === 'new' && (
          <div className="mt-4">
            <QuestionForm locked={false} busy={busy} onSave={(payload) => void saveQuestion('new', payload)} onCancel={() => setEditing(null)} />
          </div>
        )}
      </section>
    </div>
  )
}

export default QuizEditor
