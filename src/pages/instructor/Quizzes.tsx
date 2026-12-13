import { useEffect, useState, type FormEvent } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router-dom'
import { apiErrorMessages } from '@/lib/apiError'
import { listMyCourses, type InstructorCourse } from '@/services/instructorCourses'
import { createQuiz, listQuizzes, type QuizSummary } from '@/services/instructorQuizzes'
import { card, cardTitle, field, primaryButton, secondaryButton } from '@/pages/instructor/course/styles'

// The instructor's quizzes (#72), one course at a time. Only the courses the instructor is
// assigned to are offered, so a quiz can only be created on one of them.

type Load<T> = { status: 'loading' } | { status: 'error'; message: string } | { status: 'ready'; data: T }

const dateFormat = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' })

export const Quizzes = () => {
  const navigate = useNavigate()
  const [params, setParams] = useSearchParams()
  const [courses, setCourses] = useState<Load<InstructorCourse[]>>({ status: 'loading' })
  const [quizzes, setQuizzes] = useState<Load<QuizSummary[]>>({ status: 'loading' })
  const [reload, setReload] = useState(0)
  const [title, setTitle] = useState('')
  const [creating, setCreating] = useState(false)
  const [problem, setProblem] = useState<string | null>(null)

  useEffect(() => {
    const controller = new AbortController()
    listMyCourses(controller.signal)
      .then((data) => setCourses({ status: 'ready', data }))
      .catch((failure) => {
        if (!controller.signal.aborted) setCourses({ status: 'error', message: apiErrorMessages(failure, 'We couldn’t load your courses.')[0] })
      })
    return () => controller.abort()
  }, [reload])

  const available = courses.status === 'ready' ? courses.data : []
  const courseId = available.find((course) => course.id === params.get('course'))?.id ?? available[0]?.id ?? null

  useEffect(() => {
    if (!courseId) return
    const controller = new AbortController()
    setQuizzes({ status: 'loading' })
    listQuizzes(courseId, controller.signal)
      .then((data) => setQuizzes({ status: 'ready', data }))
      .catch((failure) => {
        if (!controller.signal.aborted) setQuizzes({ status: 'error', message: apiErrorMessages(failure, 'We couldn’t load the quizzes.')[0] })
      })
    return () => controller.abort()
  }, [courseId, reload])

  const create = async (event: FormEvent) => {
    event.preventDefault()
    if (!courseId) return
    setCreating(true)
    setProblem(null)
    try {
      const quiz = await createQuiz(courseId, { title: title.trim() })
      navigate(`/instructor/quizzes/${quiz.id}`)
    } catch (failure) {
      setProblem(apiErrorMessages(failure, 'We couldn’t create the quiz.')[0])
      setCreating(false)
    }
  }

  if (courses.status === 'loading') return <p className="p-6" role="status">Loading your courses…</p>
  if (courses.status === 'error') {
    return (
      <div className="p-6" role="alert">
        <p className="mb-3 text-red-700">{courses.message}</p>
        <button type="button" className={secondaryButton} onClick={() => setReload((count) => count + 1)}>Try again</button>
      </div>
    )
  }

  if (!courseId) {
    return (
      <div className="p-6">
        <h2 className="mb-4 text-2xl font-bold">Quizzes</h2>
        <p className={`${card} text-slate-600`}>You are not assigned to any course yet, so there is nothing to build a quiz for. An administrator assigns instructors to courses.</p>
      </div>
    )
  }

  return (
    <div className="space-y-6 p-6">
      <h2 className="text-2xl font-bold">Quizzes</h2>

      <div className="max-w-md">
        <label htmlFor="quiz-course" className="mb-1 block text-sm font-medium">Course</label>
        <select id="quiz-course" className={field} value={courseId} onChange={(event) => setParams({ course: event.target.value })}>
          {available.map((course) => (
            <option key={course.id} value={course.id}>{course.title}</option>
          ))}
        </select>
      </div>

      <form onSubmit={create} className={`${card} flex flex-wrap items-end gap-3`} aria-label="New quiz">
        <div className="min-w-[16rem] flex-1">
          <label htmlFor="new-quiz-title" className="mb-1 block text-sm font-medium">New quiz title</label>
          <input id="new-quiz-title" className={field} value={title} onChange={(event) => setTitle(event.target.value)} required maxLength={255} />
        </div>
        <button type="submit" className={primaryButton} disabled={creating || title.trim() === ''}>Create quiz</button>
        {problem && <p className="w-full text-sm text-red-700" role="alert">{problem}</p>}
      </form>

      <section className={card}>
        <h3 className={`${cardTitle} mb-4`}>Quizzes in this course</h3>
        {quizzes.status === 'loading' && <p role="status">Loading quizzes…</p>}
        {quizzes.status === 'error' && (
          <div role="alert">
            <p className="mb-3 text-red-700">{quizzes.message}</p>
            <button type="button" className={secondaryButton} onClick={() => setReload((count) => count + 1)}>Try again</button>
          </div>
        )}
        {quizzes.status === 'ready' && quizzes.data.length === 0 && <p className="text-slate-600">No quizzes in this course yet. Give the new quiz a title above to start.</p>}
        {quizzes.status === 'ready' && quizzes.data.length > 0 && (
          <ul className="divide-y divide-slate-100">
            {quizzes.data.map((quiz) => (
              <li key={quiz.id} className="flex flex-wrap items-center justify-between gap-3 py-3">
                <div>
                  <Link to={`/instructor/quizzes/${quiz.id}`} className="font-semibold text-primary">{quiz.title}</Link>
                  <p className="text-xs text-slate-600">
                    {quiz.status === 'draft' ? 'Draft' : quiz.status === 'published' ? 'Published' : quiz.status} · {quiz.questions_count} question{quiz.questions_count === 1 ? '' : 's'} · {quiz.total_marks} marks
                    {quiz.closes_at ? ` · closes ${dateFormat.format(new Date(quiz.closes_at))}` : ''}
                    {quiz.attempts_count > 0 ? ` · ${quiz.attempts_count} attempt${quiz.attempts_count === 1 ? '' : 's'}` : ''}
                  </p>
                </div>
                {quiz.attempts_count > 0 && <Link to={`/instructor/quizzes/${quiz.id}/attempts`} className="text-sm font-semibold text-primary">View attempts</Link>}
              </li>
            ))}
          </ul>
        )}
      </section>
    </div>
  )
}

export default Quizzes
