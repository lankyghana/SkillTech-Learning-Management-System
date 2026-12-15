import { useState, type FormEvent } from 'react'
import { field, primaryButton } from '@/pages/instructor/course/styles'
import type { QuizDetail, QuizSettings, ResultsRelease, AttemptScoring } from '@/services/instructorQuizzes'

// The quiz's configuration (#72): availability window, duration, attempt limit, pass mark and
// results. Total marks are the sum of the questions, shown here but not typed in. Once students have
// attempted the quiz, the pass mark and attempt scoring are locked and the attempt limit can only go up.

/** An ISO time as the `YYYY-MM-DDTHH:mm` a datetime-local input wants, in the browser's time zone. */
export const toInputTime = (iso: string | null) => {
  if (!iso) return ''
  const date = new Date(iso)
  const pad = (value: number) => String(value).padStart(2, '0')
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`
}

const toIso = (value: string) => (value ? new Date(value).toISOString() : null)

const RELEASES: Record<ResultsRelease, string> = {
  immediate: 'As soon as an attempt is marked',
  after_close: 'When the quiz closes',
  manual: 'When I release them',
}

type Props = { quiz: QuizDetail; busy: boolean; onSave: (changes: QuizSettings) => void }

export const QuizSettingsForm = ({ quiz, busy, onSave }: Props) => {
  const [title, setTitle] = useState(quiz.title)
  const [instructions, setInstructions] = useState(quiz.instructions ?? '')
  const [opensAt, setOpensAt] = useState(toInputTime(quiz.opens_at))
  const [closesAt, setClosesAt] = useState(toInputTime(quiz.closes_at))
  const [duration, setDuration] = useState(quiz.duration_minutes ? String(quiz.duration_minutes) : '')
  const [attempts, setAttempts] = useState(String(quiz.max_attempts))
  const [scoring, setScoring] = useState<AttemptScoring>(quiz.attempt_scoring)
  const [passMarks, setPassMarks] = useState(quiz.pass_marks !== null ? String(quiz.pass_marks) : '')
  const [shuffle, setShuffle] = useState(quiz.shuffle_questions)
  const [release, setRelease] = useState<ResultsRelease>(quiz.results_release)

  const submit = (event: FormEvent) => {
    event.preventDefault()
    onSave({
      title: title.trim(),
      instructions: instructions.trim() || null,
      opens_at: toIso(opensAt),
      closes_at: toIso(closesAt),
      duration_minutes: duration ? Number(duration) : null,
      max_attempts: Number(attempts),
      attempt_scoring: scoring,
      pass_marks: passMarks === '' ? null : Number(passMarks),
      shuffle_questions: shuffle,
      results_release: release,
    })
  }

  return (
    <form onSubmit={submit} className="space-y-4" aria-label="Quiz settings">
      {quiz.locked && (
        <p className="rounded-2xl bg-amber-50 p-3 text-sm text-amber-900" role="note">
          {quiz.attempts_count} attempt{quiz.attempts_count === 1 ? '' : 's'} so far. The pass mark and attempt scoring are locked, and the attempt limit can be raised but not lowered.
        </p>
      )}

      <div>
        <label htmlFor="quiz-title" className="mb-1 block text-sm font-medium">Title</label>
        <input id="quiz-title" className={field} value={title} onChange={(event) => setTitle(event.target.value)} required maxLength={255} />
      </div>
      <div>
        <label htmlFor="quiz-instructions" className="mb-1 block text-sm font-medium">Instructions for students</label>
        <textarea id="quiz-instructions" rows={3} className={field} value={instructions} onChange={(event) => setInstructions(event.target.value)} />
      </div>

      <div className="grid gap-4 sm:grid-cols-2">
        <div>
          <label htmlFor="quiz-opens" className="mb-1 block text-sm font-medium">Opens</label>
          <input id="quiz-opens" type="datetime-local" className={field} value={opensAt} onChange={(event) => setOpensAt(event.target.value)} />
        </div>
        <div>
          <label htmlFor="quiz-closes" className="mb-1 block text-sm font-medium">Closes</label>
          <input id="quiz-closes" type="datetime-local" className={field} value={closesAt} onChange={(event) => setClosesAt(event.target.value)} />
        </div>
        <div>
          <label htmlFor="quiz-duration" className="mb-1 block text-sm font-medium">Time limit (minutes, optional)</label>
          <input id="quiz-duration" type="number" min="1" max="1440" className={field} value={duration} onChange={(event) => setDuration(event.target.value)} />
        </div>
        <div>
          <label htmlFor="quiz-attempts" className="mb-1 block text-sm font-medium">Attempts allowed</label>
          <input id="quiz-attempts" type="number" min={quiz.locked ? quiz.max_attempts : 1} max="20" className={field} value={attempts} onChange={(event) => setAttempts(event.target.value)} required />
        </div>
        <div>
          <label htmlFor="quiz-scoring" className="mb-1 block text-sm font-medium">Score counted</label>
          <select id="quiz-scoring" className={field} value={scoring} disabled={quiz.locked} onChange={(event) => setScoring(event.target.value as AttemptScoring)}>
            <option value="highest">Highest attempt</option>
            <option value="latest">Latest attempt</option>
          </select>
        </div>
        <div>
          <label htmlFor="quiz-pass" className="mb-1 block text-sm font-medium">Pass mark (optional)</label>
          <input id="quiz-pass" type="number" min="0" step="0.01" className={field} value={passMarks} disabled={quiz.locked} onChange={(event) => setPassMarks(event.target.value)} />
        </div>
        <div>
          <label htmlFor="quiz-release" className="mb-1 block text-sm font-medium">Show results</label>
          <select id="quiz-release" className={field} value={release} onChange={(event) => setRelease(event.target.value as ResultsRelease)}>
            {Object.entries(RELEASES).map(([value, label]) => (
              <option key={value} value={value}>{label}</option>
            ))}
          </select>
        </div>
        <div className="flex items-end">
          <p className="text-sm text-slate-700">Total marks: <strong data-testid="total-marks">{quiz.total_marks}</strong> <span className="text-slate-500">(the sum of the questions)</span></p>
        </div>
      </div>

      <label className="inline-flex items-center gap-2 text-sm">
        <input type="checkbox" checked={shuffle} onChange={(event) => setShuffle(event.target.checked)} />
        Show the questions in a different order to each student
      </label>

      <div>
        <button type="submit" className={primaryButton} disabled={busy}>Save settings</button>
      </div>
    </form>
  )
}
