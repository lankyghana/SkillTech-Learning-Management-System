import { useEffect, useState } from 'react'
import { apiErrorMessage } from '@/lib/apiError'
import { listRoster, type Roster as RosterData } from '@/services/instructorRoster'
import { card, cardTitle, field, secondaryButton } from '@/pages/instructor/course/styles'
import { useMyCourses, type Load } from '@/pages/instructor/useMyCourses'

// The students of one course the instructor teaches (#74): who is in the class, how far they have
// got, and where their assignments stand. No payment information is part of this screen or of the
// API behind it.

const dateFormat = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium' })

export const Roster = () => {
  const { courses, available, courseId, chooseCourse, retry } = useMyCourses()
  const [term, setTerm] = useState('')
  const [query, setQuery] = useState('')
  const [page, setPage] = useState(1)
  const [roster, setRoster] = useState<Load<RosterData>>({ status: 'loading' })
  const [reload, setReload] = useState(0)

  // A new search or course starts again from the first page.
  useEffect(() => setPage(1), [courseId, query])

  useEffect(() => {
    const handle = window.setTimeout(() => setQuery(term.trim()), 300)
    return () => window.clearTimeout(handle)
  }, [term])

  useEffect(() => {
    if (!courseId) return
    const controller = new AbortController()
    setRoster({ status: 'loading' })
    listRoster(courseId, { q: query || undefined, page }, controller.signal)
      .then((data) => setRoster({ status: 'ready', data }))
      .catch((failure) => {
        if (!controller.signal.aborted) setRoster({ status: 'error', message: apiErrorMessage(failure, 'We couldn’t load the students.') })
      })
    return () => controller.abort()
  }, [courseId, query, page, reload])

  if (courses.status === 'loading') return <p className="p-6" role="status">Loading your courses…</p>
  if (courses.status === 'error') {
    return (
      <div className="p-6" role="alert">
        <p className="mb-3 text-red-700">{courses.message}</p>
        <button type="button" className={secondaryButton} onClick={retry}>Try again</button>
      </div>
    )
  }
  if (!courseId) {
    return (
      <div className="p-6">
        <h2 className="mb-4 text-2xl font-bold">Roster</h2>
        <p className={`${card} text-slate-600`}>You are not assigned to any course yet, so there are no students to show.</p>
      </div>
    )
  }

  return (
    <div className="space-y-6 p-6">
      <h2 className="text-2xl font-bold">Roster</h2>

      <div className="flex flex-wrap gap-4">
        <div className="min-w-[14rem] max-w-md flex-1">
          <label htmlFor="roster-course" className="mb-1 block text-sm font-medium">Course</label>
          <select id="roster-course" className={field} value={courseId} onChange={(event) => chooseCourse(event.target.value)}>
            {available.map((course) => <option key={course.id} value={course.id}>{course.title}</option>)}
          </select>
        </div>
        <div className="min-w-[14rem] max-w-md flex-1">
          <label htmlFor="roster-search" className="mb-1 block text-sm font-medium">Find a student</label>
          <input id="roster-search" type="search" className={field} value={term} onChange={(event) => setTerm(event.target.value)} placeholder="Name or email" />
        </div>
      </div>

      <section className={card}>
        <h3 className={`${cardTitle} mb-4`}>
          Students{roster.status === 'ready' ? ` (${roster.data.meta.class_size})` : ''}
        </h3>

        {roster.status === 'loading' && <p role="status">Loading students…</p>}
        {roster.status === 'error' && (
          <div role="alert">
            <p className="mb-3 text-red-700">{roster.message}</p>
            <button type="button" className={secondaryButton} onClick={() => setReload((n) => n + 1)}>Try again</button>
          </div>
        )}
        {roster.status === 'ready' && roster.data.data.length === 0 && (
          <p className="text-slate-600">{query ? 'No student matches that search.' : 'No students have joined this course yet.'}</p>
        )}
        {roster.status === 'ready' && roster.data.data.length > 0 && (
          <>
            <div className="overflow-x-auto">
              <table className="w-full text-left text-sm">
                <thead>
                  <tr className="text-slate-600">
                    <th className="py-2 pr-3 font-medium">Student</th>
                    <th className="py-2 pr-3 font-medium">Joined</th>
                    <th className="py-2 pr-3 font-medium">Progress</th>
                    <th className="py-2 pr-3 font-medium">Handed in</th>
                    <th className="py-2 pr-3 font-medium">Late</th>
                    <th className="py-2 pr-3 font-medium">Missing</th>
                    <th className="py-2 font-medium">To mark</th>
                  </tr>
                </thead>
                <tbody>
                  {roster.data.data.map((student) => (
                    <tr key={student.id} className="border-t border-slate-100">
                      <td className="py-2 pr-3">
                        <p className="font-medium">{student.name}</p>
                        <p className="text-xs text-slate-600">{student.email}</p>
                      </td>
                      <td className="py-2 pr-3">{student.enrolled_at ? dateFormat.format(new Date(student.enrolled_at)) : '—'}</td>
                      <td className="py-2 pr-3">
                        {student.progress.progress_percentage}%
                        <span className="block text-xs text-slate-600">{student.progress.completed_lessons} of {student.progress.total_lessons} lessons</span>
                      </td>
                      <td className="py-2 pr-3">{student.assignments.submitted} / {student.assignments.total}</td>
                      <td className="py-2 pr-3">{student.assignments.late}</td>
                      <td className="py-2 pr-3">{student.assignments.missing}</td>
                      <td className="py-2">{student.assignments.awaiting_grade}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>

            {roster.data.meta.last_page > 1 && (
              <nav className="mt-4 flex items-center justify-between" aria-label="Pages">
                <button type="button" className={secondaryButton} disabled={page <= 1} onClick={() => setPage(page - 1)}>Previous</button>
                <span className="text-sm text-slate-600">Page {roster.data.meta.current_page} of {roster.data.meta.last_page}</span>
                <button type="button" className={secondaryButton} disabled={page >= roster.data.meta.last_page} onClick={() => setPage(page + 1)}>Next</button>
              </nav>
            )}
          </>
        )}
      </section>
    </div>
  )
}

export default Roster
