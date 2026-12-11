import { useCallback, useEffect, useRef, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { apiErrorDetails, apiErrorMessage } from '@/lib/apiError'
import { getAttempt, saveAnswers, submitAttempt, type AnswerInput, type AttemptQuestion, type QuizAttempt } from '@/services/studentQuizzes'
import { Card } from '@/components/ui/Card'
import { Button } from '@/components/ui/Button'

// Taking a quiz (#58). The server owns the clock and every rule:
//  - the countdown starts from the server's `seconds_remaining` and is re-synced on every save, so
//    this screen never decides when time is up; when it reaches zero the server is asked, and it
//    answers with the attempt already submitted;
//  - answers are saved a moment after each change and again when the tab is hidden, so a refresh,
//    a crash or closing the browser loses nothing already saved, and reopening resumes the attempt.

type Answer = { selected: string[]; text: string }
type State = { status: 'loading' } | { status: 'error'; message: string } | { status: 'ready'; attempt: QuizAttempt }
type SaveState = 'idle' | 'saving' | 'saved' | 'error'

export const SAVE_DELAY_MS = 800
const RETRY_DELAY_MS = 5000

export const formatClock = (seconds: number) => `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`

const toInput = (questionId: string, answer: Answer | undefined, question?: AttemptQuestion): AnswerInput => {
  const words = question?.type === 'short_answer' || question?.type === 'essay'

  return words
    ? { question_id: questionId, answer_text: answer?.text ?? '' }
    : { question_id: questionId, selected_option_ids: answer?.selected ?? [] }
}

const finishedMessage = (attempt: QuizAttempt) => {
  if (attempt.timed_out) return 'Time ran out. Your attempt was submitted with the answers you had saved.'
  if (attempt.status === 'awaiting_review') return 'Submitted. Some answers are waiting to be marked by your instructor.'
  return 'Submitted. Thank you.'
}

export const StudentQuizAttempt = () => {
  const { id = '' } = useParams()
  const [state, setState] = useState<State>({ status: 'loading' })
  const [answers, setAnswers] = useState<Record<string, Answer>>({})
  const [secondsLeft, setSecondsLeft] = useState<number | null>(null)
  const [saveState, setSaveState] = useState<SaveState>('idle')
  const [confirming, setConfirming] = useState(false)
  const [submitting, setSubmitting] = useState(false)
  const [problem, setProblem] = useState<string | null>(null)

  const answersRef = useRef<Record<string, Answer>>({})
  const questionsRef = useRef<AttemptQuestion[]>([])
  const dirty = useRef<Set<string>>(new Set())
  const deadline = useRef<number | null>(null)
  const saveTimer = useRef<ReturnType<typeof setTimeout> | undefined>(undefined)

  /** Counts down from what the server says is left, on the browser's steady timer. */
  const sync = useCallback((seconds: number | null) => {
    deadline.current = seconds === null ? null : performance.now() + seconds * 1000
    setSecondsLeft(seconds)
  }, [])

  const show = useCallback(
    (attempt: QuizAttempt) => {
      questionsRef.current = attempt.questions ?? []
      const restored: Record<string, Answer> = {}
      for (const [questionId, saved] of Object.entries(attempt.answers ?? {})) {
        restored[questionId] = { selected: saved.selected_option_ids ?? [], text: saved.answer_text ?? '' }
      }
      // Anything typed but not yet saved stays; the server's copy fills the rest.
      for (const questionId of dirty.current) if (answersRef.current[questionId]) restored[questionId] = answersRef.current[questionId]
      answersRef.current = restored
      setAnswers(restored)
      sync(attempt.status === 'in_progress' ? attempt.seconds_remaining : null)
      setState({ status: 'ready', attempt })
    },
    [sync]
  )

  const load = useCallback(
    async (signal?: AbortSignal) => {
      try {
        show(await getAttempt(id, signal))
      } catch (failure) {
        if (!signal?.aborted) setState({ status: 'error', message: apiErrorMessage(failure, 'We couldn’t load this attempt.') })
      }
    },
    [id, show]
  )

  useEffect(() => {
    const controller = new AbortController()
    void load(controller.signal)
    return () => controller.abort()
  }, [load])

  /** Saves what has changed. A refusal because time is up (409) is answered by asking the server for the attempt. */
  const flush = useCallback(async (): Promise<boolean> => {
    if (dirty.current.size === 0) return true
    const ids = [...dirty.current]
    dirty.current.clear()
    setSaveState('saving')

    try {
      const receipt = await saveAnswers(id, ids.map((questionId) => toInput(questionId, answersRef.current[questionId], questionsRef.current.find((question) => question.id === questionId))))
      sync(receipt.seconds_remaining)
      setSaveState('saved')
      return true
    } catch (failure) {
      ids.forEach((questionId) => dirty.current.add(questionId))
      if (apiErrorDetails(failure).status === 409) {
        dirty.current.clear()
        await load()
      } else {
        setSaveState('error')
        saveTimer.current = setTimeout(() => void flush(), RETRY_DELAY_MS)
      }
      return false
    }
  }, [id, load, sync])

  const change = (question: AttemptQuestion, next: Answer) => {
    answersRef.current = { ...answersRef.current, [question.id]: next }
    setAnswers(answersRef.current)
    dirty.current.add(question.id)
    clearTimeout(saveTimer.current)
    saveTimer.current = setTimeout(() => void flush(), SAVE_DELAY_MS)
  }

  const inProgress = state.status === 'ready' && state.attempt.status === 'in_progress'

  // The countdown. At zero the server is asked what happened to the attempt; it submits it if time is up.
  useEffect(() => {
    if (!inProgress) return
    const timer = setInterval(() => {
      if (deadline.current === null) return
      const left = Math.max(0, Math.ceil((deadline.current - performance.now()) / 1000))
      setSecondsLeft(left)
      if (left === 0) {
        clearInterval(timer)
        void flush().then((saved) => (saved ? load() : undefined))
      }
    }, 1000)
    return () => clearInterval(timer)
  }, [inProgress, flush, load])

  // Leaving the tab or closing the browser: save what is pending while we still can.
  useEffect(() => {
    if (!inProgress) return
    const onHide = () => {
      if (document.visibilityState === 'hidden') void flush()
    }
    document.addEventListener('visibilitychange', onHide)
    return () => {
      document.removeEventListener('visibilitychange', onHide)
      clearTimeout(saveTimer.current)
    }
  }, [inProgress, flush])

  const submit = async () => {
    if (state.status !== 'ready') return
    setSubmitting(true)
    setProblem(null)
    clearTimeout(saveTimer.current)
    try {
      const attempt = await submitAttempt(id, state.attempt.questions?.map((question) => toInput(question.id, answersRef.current[question.id], question)) ?? [])
      dirty.current.clear()
      show(attempt)
    } catch (failure) {
      setProblem(apiErrorMessage(failure, 'We couldn’t submit your attempt. Your answers are saved; try again.'))
    } finally {
      setSubmitting(false)
      setConfirming(false)
    }
  }

  if (state.status === 'loading') return <p className="p-6" role="status">Loading your attempt…</p>
  if (state.status === 'error') {
    return (
      <div className="p-6" role="alert">
        <p className="mb-3 text-red-700">{state.message}</p>
        <button type="button" className="font-semibold text-primary" onClick={() => void load()}>Try again</button>
      </div>
    )
  }

  const { attempt } = state

  if (attempt.status !== 'in_progress') {
    return (
      <div className="space-y-4 p-6">
        <h2 className="text-2xl font-bold">{attempt.quiz.title}</h2>
        <Card className="space-y-2 p-4">
          <p role="status">{finishedMessage(attempt)}</p>
          {attempt.result && (
            <p className="font-semibold">
              You scored {attempt.result.score} out of {attempt.result.total_marks}
              {attempt.result.passed === null ? '' : attempt.result.passed ? ' — passed' : ' — not passed'}.
            </p>
          )}
        </Card>
        <Link to={`/dashboard/quizzes/${attempt.quiz.id}`} className="font-semibold text-primary">Back to the quiz</Link>
      </div>
    )
  }

  return (
    <div className="space-y-4 p-6">
      <div className="sticky top-0 z-10 flex flex-wrap items-center justify-between gap-3 rounded-2xl bg-white p-3 shadow">
        <h2 className="text-xl font-bold">{attempt.quiz.title}</h2>
        <div className="flex items-center gap-4 text-sm">
          <span aria-live="polite" data-testid="save-state">
            {saveState === 'saving' ? 'Saving…' : saveState === 'saved' ? 'All answers saved' : saveState === 'error' ? 'Not saved yet — retrying' : ''}
          </span>
          {secondsLeft !== null && (
            <span role="timer" aria-label="Time left" className={secondsLeft <= 60 ? 'font-bold text-red-700' : 'font-semibold'}>
              {formatClock(secondsLeft)}
            </span>
          )}
        </div>
      </div>

      {attempt.quiz.instructions && <p className="whitespace-pre-wrap text-sm text-text-light">{attempt.quiz.instructions}</p>}

      <ol className="space-y-4">
        {(attempt.questions ?? []).map((question, index) => {
          const answer = answers[question.id] ?? { selected: [], text: '' }
          const name = `question-${question.id}`

          return (
            <li key={question.id}>
              <Card className="space-y-3 p-4">
                <fieldset>
                  <legend className="font-medium">{index + 1}. {question.prompt} <span className="text-xs text-text-light">({question.marks} mark{question.marks === 1 ? '' : 's'})</span></legend>

                  {(question.type === 'multiple_choice' || question.type === 'true_false' || question.type === 'multiple_response') && (
                    <div className="mt-2 space-y-1">
                      {question.options.map((option) => {
                        const multiple = question.type === 'multiple_response'
                        const checked = answer.selected.includes(option.id)

                        return (
                          <label key={option.id} className="flex items-center gap-2 text-sm">
                            <input
                              type={multiple ? 'checkbox' : 'radio'}
                              name={name}
                              checked={checked}
                              onChange={() => change(question, { ...answer, selected: multiple ? (checked ? answer.selected.filter((value) => value !== option.id) : [...answer.selected, option.id]) : [option.id] })}
                            />
                            {option.label}
                          </label>
                        )
                      })}
                    </div>
                  )}

                  {question.type === 'short_answer' && (
                    <input className="mt-2 w-full rounded-xl border border-slate-300 p-2" aria-label={`Answer to question ${index + 1}`} value={answer.text} onChange={(event) => change(question, { ...answer, text: event.target.value })} />
                  )}
                  {question.type === 'essay' && (
                    <textarea className="mt-2 w-full rounded-xl border border-slate-300 p-2" rows={6} aria-label={`Answer to question ${index + 1}`} value={answer.text} onChange={(event) => change(question, { ...answer, text: event.target.value })} />
                  )}
                </fieldset>
              </Card>
            </li>
          )
        })}
      </ol>

      {problem && <p className="text-sm text-red-700" role="alert">{problem}</p>}

      {confirming ? (
        <div className="flex flex-wrap items-center gap-3" role="group" aria-label="Confirm submission">
          <p className="text-sm">Submit your answers? You cannot change them afterwards.</p>
          <Button onClick={() => void submit()} isLoading={submitting}>Yes, submit</Button>
          <Button variant="outline" onClick={() => setConfirming(false)} disabled={submitting}>Keep working</Button>
        </div>
      ) : (
        <Button onClick={() => setConfirming(true)}>Submit quiz</Button>
      )}
    </div>
  )
}

export default StudentQuizAttempt
