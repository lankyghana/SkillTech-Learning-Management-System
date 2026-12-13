import { useEffect, useState, type FormEvent } from 'react'
import { Link, useParams } from 'react-router-dom'
import { apiErrorMessage } from '@/lib/apiError'
import { getAttempt, markAttempt, type AttemptAnswer, type AttemptDetail } from '@/services/instructorQuizzes'
import { card, cardTitle, field, primaryButton, secondaryButton } from '@/pages/instructor/course/styles'
import type { Load } from '@/pages/instructor/useMyCourses'

// One student's attempt (#73). Questions that need a person (essays, short answers without a key)
// take marks between 0 and what the question is worth, and optional feedback. Auto-marked ones are
// shown as the system marked them. Once every manual question is marked the attempt's score is final.

type Draft = Record<string, { marks: string; feedback: string }>

const initialDraft = (attempt: AttemptDetail): Draft =>
  Object.fromEntries(
    attempt.questions
      .filter((question) => question.marking === 'manual')
      .map((question) => [question.question_id, { marks: question.marks_awarded === null ? '' : String(question.marks_awarded), feedback: question.feedback ?? '' }]),
  )

const Answer = ({ question }: { question: AttemptAnswer }) => {
  if (question.options.length > 0) {
    return (
      <ul className="space-y-1 text-sm">
        {question.options.map((option) => {
          const chosen = question.selected_option_ids.includes(option.id)
          return (
            <li key={option.id} className={chosen ? 'font-semibold' : 'text-slate-700'}>
              {chosen ? '● ' : '○ '}
              {option.label}
              {option.is_correct ? ' (correct answer)' : ''}
            </li>
          )
        })}
      </ul>
    )
  }

  return <p className="whitespace-pre-wrap rounded-xl bg-slate-50 p-3 text-sm">{question.answer_text?.trim() ? question.answer_text : 'No answer given.'}</p>
}

export const QuizAttemptMarking = () => {
  const { id = '' } = useParams()
  const [state, setState] = useState<Load<AttemptDetail>>({ status: 'loading' })
  const [draft, setDraft] = useState<Draft>({})
  const [saving, setSaving] = useState(false)
  const [notice, setNotice] = useState<{ tone: 'success' | 'error'; text: string } | null>(null)

  useEffect(() => {
    const controller = new AbortController()
    getAttempt(id, controller.signal)
      .then((data) => {
        setState({ status: 'ready', data })
        setDraft(initialDraft(data))
      })
      .catch((failure) => {
        if (!controller.signal.aborted) setState({ status: 'error', message: apiErrorMessage(failure, 'We couldn’t load this attempt.') })
      })
    return () => controller.abort()
  }, [id])

  if (state.status === 'loading') return <p className="p-6" role="status">Loading the attempt…</p>
  if (state.status === 'error') return <p className="p-6 text-red-700" role="alert">{state.message}</p>

  const attempt = state.data
  const manual = attempt.questions.filter((question) => question.marking === 'manual')

  const problemWith = (question: AttemptAnswer): string | null => {
    const value = draft[question.question_id]?.marks ?? ''
    if (value.trim() === '') return null
    const marks = Number(value)
    if (Number.isNaN(marks) || marks < 0 || marks > question.marks) return `Marks must be between 0 and ${question.marks}.`
    return null
  }

  const save = async (event: FormEvent) => {
    event.preventDefault()
    const entries = manual.filter((question) => (draft[question.question_id]?.marks ?? '').trim() !== '')
    if (entries.length === 0) {
      setNotice({ tone: 'error', text: 'Enter marks for at least one question.' })
      return
    }
    if (entries.some((question) => problemWith(question))) {
      setNotice({ tone: 'error', text: 'Fix the marks that are out of range first.' })
      return
    }

    setSaving(true)
    setNotice(null)
    try {
      const updated = await markAttempt(
        attempt.id,
        entries.map((question) => ({
          question_id: question.question_id,
          marks_awarded: Number(draft[question.question_id].marks),
          feedback: draft[question.question_id].feedback.trim() || null,
        })),
      )
      setState({ status: 'ready', data: updated })
      setDraft(initialDraft(updated))
      setNotice({ tone: 'success', text: updated.status === 'graded' ? 'Marks saved. This attempt is fully marked.' : 'Marks saved.' })
    } catch (failure) {
      setNotice({ tone: 'error', text: apiErrorMessage(failure, 'We couldn’t save the marks.') })
    } finally {
      setSaving(false)
    }
  }

  return (
    <div className="space-y-6 p-6">
      <div>
        <Link to={`/instructor/quizzes/${attempt.quiz.id}/attempts`} className="text-sm text-primary">← Back to attempts</Link>
        <h2 className="mt-1 text-2xl font-bold">{attempt.student.name}: attempt {attempt.attempt_no}</h2>
        <p className="text-sm text-slate-600">
          {attempt.quiz.title} · {attempt.status === 'graded' ? `Final score ${attempt.score} / ${attempt.quiz.total_marks}` : `${attempt.auto_score ?? 0} marked by the system so far`}
        </p>
      </div>

      {notice && <p role={notice.tone === 'error' ? 'alert' : 'status'} className={notice.tone === 'error' ? 'text-red-700' : 'text-green-700'}>{notice.text}</p>}

      <form onSubmit={save} className="space-y-4" aria-label="Mark this attempt">
        {attempt.questions.map((question, index) => {
          const isManual = question.marking === 'manual'
          const entry = draft[question.question_id]
          const problem = isManual ? problemWith(question) : null
          return (
            <section key={question.question_id} className={card} aria-label={`Question ${index + 1}`}>
              <h3 className={cardTitle}>Question {index + 1} <span className="text-sm font-normal text-slate-600">({question.marks} mark{question.marks === 1 ? '' : 's'})</span></h3>
              <p className="my-2 whitespace-pre-wrap">{question.prompt}</p>
              <Answer question={question} />

              {isManual ? (
                <div className="mt-4 grid gap-3 sm:grid-cols-[8rem_1fr]">
                  <div>
                    <label htmlFor={`marks-${question.question_id}`} className="mb-1 block text-sm font-medium">Marks (0–{question.marks})</label>
                    <input id={`marks-${question.question_id}`} type="number" step="0.5" min={0} max={question.marks} className={field} value={entry?.marks ?? ''} aria-invalid={problem ? true : undefined}
                      onChange={(event) => setDraft({ ...draft, [question.question_id]: { ...entry, marks: event.target.value } })} />
                    {problem && <p className="mt-1 text-xs text-red-700" role="alert">{problem}</p>}
                  </div>
                  <div>
                    <label htmlFor={`feedback-${question.question_id}`} className="mb-1 block text-sm font-medium">Feedback (optional)</label>
                    <textarea id={`feedback-${question.question_id}`} rows={2} maxLength={5000} className={field} value={entry?.feedback ?? ''}
                      onChange={(event) => setDraft({ ...draft, [question.question_id]: { ...entry, feedback: event.target.value } })} />
                  </div>
                </div>
              ) : (
                <p className="mt-3 text-sm text-slate-600">Marked by the system: {question.marks_awarded ?? 0} / {question.marks}.</p>
              )}
            </section>
          )
        })}

        {manual.length > 0 ? (
          <div className="flex gap-3">
            <button type="submit" className={primaryButton} disabled={saving}>Save marks</button>
            <Link to={`/instructor/quizzes/${attempt.quiz.id}/attempts`} className={secondaryButton}>Done</Link>
          </div>
        ) : (
          <p className="text-sm text-slate-600">Every question in this quiz is marked by the system, so there is nothing to mark by hand.</p>
        )}
      </form>
    </div>
  )
}

export default QuizAttemptMarking
