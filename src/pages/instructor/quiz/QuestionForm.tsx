import { useState, type FormEvent } from 'react'
import { field, primaryButton, secondaryButton } from '@/pages/instructor/course/styles'
import type { QuestionInput, QuestionType, QuizQuestion } from '@/services/instructorQuizzes'

// One question's editor (#72). Which fields appear depends on the type, and a question of a quiz
// that students have attempted shows only its wording: marks, options and answers are locked.

export const TYPE_LABELS: Record<QuestionType, string> = {
  multiple_choice: 'Multiple choice (one answer)',
  multiple_response: 'Multiple response (several answers)',
  true_false: 'True or false',
  short_answer: 'Short answer',
  essay: 'Essay',
}

export type OptionDraft = { label: string; is_correct: boolean }

export type QuestionDraft = {
  type: QuestionType
  prompt: string
  marks: string
  modelAnswer: string
  options: OptionDraft[]
  correctAnswer: boolean
  acceptedAnswers: string
  caseSensitive: boolean
}

const blankOptions = (): OptionDraft[] => [
  { label: '', is_correct: true },
  { label: '', is_correct: false },
]

export const draftFrom = (question?: QuizQuestion): QuestionDraft => ({
  type: question?.type ?? 'multiple_choice',
  prompt: question?.prompt ?? '',
  marks: question ? String(question.marks) : '1',
  modelAnswer: question?.model_answer ?? '',
  options: question && question.options.length > 0 && question.type !== 'true_false' ? question.options.map(({ label, is_correct }) => ({ label, is_correct })) : blankOptions(),
  correctAnswer: question?.correct_answer ?? true,
  acceptedAnswers: (question?.accepted_answers ?? []).join('\n'),
  caseSensitive: question?.case_sensitive ?? false,
})

/** What is sent to the server: the full question, or only its wording when scoring is locked. */
export const payloadFrom = (draft: QuestionDraft, locked: boolean): QuestionInput => {
  const wording = { prompt: draft.prompt.trim(), model_answer: draft.modelAnswer.trim() || null }
  if (locked) return wording

  const base: QuestionInput = { ...wording, type: draft.type, marks: Number(draft.marks) }

  if (draft.type === 'multiple_choice' || draft.type === 'multiple_response') {
    return { ...base, options: draft.options.map((option) => ({ label: option.label.trim(), is_correct: option.is_correct })).filter((option) => option.label !== '') }
  }
  if (draft.type === 'true_false') return { ...base, correct_answer: draft.correctAnswer }
  if (draft.type === 'short_answer') {
    return {
      ...base,
      accepted_answers: draft.acceptedAnswers.split('\n').map((answer) => answer.trim()).filter(Boolean),
      case_sensitive: draft.caseSensitive,
    }
  }

  return base
}

type Props = {
  question?: QuizQuestion
  /** The quiz has attempts: only the wording may change. */
  locked: boolean
  busy: boolean
  onSave: (payload: QuestionInput) => void
  onCancel: () => void
}

export const QuestionForm = ({ question, locked, busy, onSave, onCancel }: Props) => {
  const [draft, setDraft] = useState<QuestionDraft>(() => draftFrom(question))
  const set = <K extends keyof QuestionDraft>(key: K, value: QuestionDraft[K]) => setDraft((current) => ({ ...current, [key]: value }))
  const choice = draft.type === 'multiple_choice' || draft.type === 'multiple_response'
  const humanMarked = draft.type === 'essay' || (draft.type === 'short_answer' && draft.acceptedAnswers.trim() === '')

  const setOption = (index: number, changes: Partial<OptionDraft>) =>
    set(
      'options',
      draft.options.map((option, position) => {
        if (position === index) return { ...option, ...changes }
        // One correct answer only: ticking one clears the others.
        return draft.type === 'multiple_choice' && changes.is_correct ? { ...option, is_correct: false } : option
      })
    )

  const submit = (event: FormEvent) => {
    event.preventDefault()
    onSave(payloadFrom(draft, locked))
  }

  return (
    <form onSubmit={submit} className="space-y-4 rounded-2xl border border-slate-200 bg-slate-50 p-4" aria-label={question ? 'Edit question' : 'New question'}>
      {locked && <p className="text-sm text-slate-600">Students have attempted this quiz, so only the wording can be corrected. Marks, options and answers are locked.</p>}

      <div className="grid gap-4 sm:grid-cols-[1fr_8rem]">
        <div>
          <label htmlFor="question-type" className="mb-1 block text-sm font-medium">Question type</label>
          <select id="question-type" className={field} value={draft.type} disabled={Boolean(question)} onChange={(event) => set('type', event.target.value as QuestionType)}>
            {Object.entries(TYPE_LABELS).map(([value, label]) => (
              <option key={value} value={value}>{label}</option>
            ))}
          </select>
        </div>
        <div>
          <label htmlFor="question-marks" className="mb-1 block text-sm font-medium">Marks</label>
          <input id="question-marks" type="number" min="0.01" step="0.01" className={field} value={draft.marks} disabled={locked} onChange={(event) => set('marks', event.target.value)} required />
        </div>
      </div>

      <p className="text-xs font-semibold" data-testid="marking-note">
        {humanMarked ? 'Marked by an instructor after students submit.' : 'Marked automatically.'}
      </p>

      <div>
        <label htmlFor="question-prompt" className="mb-1 block text-sm font-medium">Question</label>
        <textarea id="question-prompt" rows={3} className={field} value={draft.prompt} onChange={(event) => set('prompt', event.target.value)} required />
      </div>

      {choice && (
        <fieldset className="space-y-2" disabled={locked}>
          <legend className="mb-1 text-sm font-medium">Options — tick the correct {draft.type === 'multiple_choice' ? 'one' : 'ones'}</legend>
          {draft.options.map((option, index) => (
            <div key={index} className="flex items-center gap-2">
              <input
                type={draft.type === 'multiple_choice' ? 'radio' : 'checkbox'}
                name="correct-option"
                aria-label={`Option ${index + 1} is correct`}
                checked={option.is_correct}
                onChange={(event) => setOption(index, { is_correct: event.target.checked })}
              />
              <input className={field} aria-label={`Option ${index + 1}`} value={option.label} onChange={(event) => setOption(index, { label: event.target.value })} />
              {draft.options.length > 2 && (
                <button type="button" className="text-sm text-red-600" onClick={() => set('options', draft.options.filter((_, position) => position !== index))}>
                  Remove
                </button>
              )}
            </div>
          ))}
          {draft.options.length < 10 && (
            <button type="button" className="text-sm font-semibold text-primary" onClick={() => set('options', [...draft.options, { label: '', is_correct: false }])}>
              Add option
            </button>
          )}
        </fieldset>
      )}

      {draft.type === 'true_false' && (
        <fieldset disabled={locked}>
          <legend className="mb-1 text-sm font-medium">Correct answer</legend>
          {[true, false].map((value) => (
            <label key={String(value)} className="mr-4 inline-flex items-center gap-2 text-sm">
              <input type="radio" name="correct-answer" checked={draft.correctAnswer === value} onChange={() => set('correctAnswer', value)} />
              {value ? 'True' : 'False'}
            </label>
          ))}
        </fieldset>
      )}

      {draft.type === 'short_answer' && (
        <div className="space-y-2">
          <label htmlFor="question-accepted" className="block text-sm font-medium">Accepted answers (one per line, optional)</label>
          <textarea id="question-accepted" rows={3} className={field} value={draft.acceptedAnswers} disabled={locked} onChange={(event) => set('acceptedAnswers', event.target.value)} />
          <p className="text-xs text-slate-600">Leave empty to mark this question yourself. With accepted answers, matching answers are marked automatically.</p>
          <label className="inline-flex items-center gap-2 text-sm">
            <input type="checkbox" checked={draft.caseSensitive} disabled={locked} onChange={(event) => set('caseSensitive', event.target.checked)} />
            Match upper and lower case exactly
          </label>
        </div>
      )}

      {(draft.type === 'essay' || draft.type === 'short_answer') && (
        <div>
          <label htmlFor="question-model" className="mb-1 block text-sm font-medium">Model answer (only you see this)</label>
          <textarea id="question-model" rows={3} className={field} value={draft.modelAnswer} onChange={(event) => set('modelAnswer', event.target.value)} />
        </div>
      )}

      <div className="flex gap-2">
        <button type="submit" className={primaryButton} disabled={busy}>{question ? 'Save question' : 'Add question'}</button>
        <button type="button" className={secondaryButton} onClick={onCancel}>Cancel</button>
      </div>
    </form>
  )
}
