import { useEffect, useState } from 'react'
import { Card } from '@/components/ui/Card'
import apiClient from '@/services/apiClient'

type Result = {
  id: string
  type: 'assignment' | 'quiz'
  title: string
  score: string | number
  max_score: string | number
  feedback: string | null
  released_at: string
  questions?: { question_id: string; prompt: string; score: string | number | null; max_score: string | number; is_correct: boolean | null; feedback: string | null }[]
}
type CourseResults = { course_id: string; course_title: string; results: Result[] }

export default function StudentResults() {
  const [courses, setCourses] = useState<CourseResults[]>([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState(false)

  useEffect(() => {
    let active = true
    apiClient.get<CourseResults[]>('/api/student/results')
      .then(({ data }) => { if (active) setCourses(data) })
      .catch(() => { if (active) setError(true) })
      .finally(() => { if (active) setLoading(false) })
    return () => { active = false }
  }, [])

  return (
    <main className="p-6">
      <h1 className="mb-6 text-2xl font-bold">Grades and results</h1>
      {loading ? <p role="status">Loading results…</p> : null}
      {error ? <p role="alert">Results could not be loaded. Please try again.</p> : null}
      {!loading && !error && courses.length === 0 ? <p>No released results yet.</p> : null}
      <div className="grid gap-6">
        {courses.map(course => (
          <section key={course.course_id} aria-label={course.course_title}>
            <h2 className="mb-3 text-lg font-semibold">{course.course_title}</h2>
            <div className="grid gap-3">
              {course.results.map(result => (
                <Card key={result.id} className="p-4">
                  <div className="flex flex-wrap items-baseline justify-between gap-2">
                    <h3 className="font-semibold">{result.title}</h3>
                    <p className="font-semibold">{result.score} / {result.max_score}</p>
                  </div>
                  <p className="mt-1 text-xs text-text-light">{result.type === 'quiz' ? 'Quiz' : 'Assignment'} · Released {new Date(result.released_at).toLocaleDateString()}</p>
                  {result.feedback ? <p className="mt-3 whitespace-pre-wrap">{result.feedback}</p> : null}
                  {result.questions?.length ? (
                    <details className="mt-3">
                      <summary className="cursor-pointer font-medium">Question results</summary>
                      <ul className="mt-2 grid gap-2">
                        {result.questions.map(question => (
                          <li key={question.question_id} className="rounded-lg bg-slate-50 p-3">
                            <p>{question.prompt}</p>
                            <p className="mt-1 text-sm">{question.score ?? 'Pending'} / {question.max_score}{question.is_correct === null ? '' : question.is_correct ? ' · Correct' : ' · Incorrect'}</p>
                            {question.feedback ? <p className="mt-1 text-sm text-text-light">{question.feedback}</p> : null}
                          </li>
                        ))}
                      </ul>
                    </details>
                  ) : null}
                </Card>
              ))}
            </div>
          </section>
        ))}
      </div>
    </main>
  )
}
