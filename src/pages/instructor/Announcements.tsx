import { useEffect, useState, type FormEvent } from 'react'
import { apiErrorMessages } from '@/lib/apiError'
import {
  archiveAnnouncement,
  createCourseAnnouncement,
  listCourseAnnouncements,
  publishAnnouncement,
  updateCourseAnnouncement,
  withdrawAnnouncement,
  type CourseAnnouncement,
} from '@/services/instructorAnnouncements'
import { card, cardTitle, field, primaryButton, secondaryButton, smallButton } from '@/pages/instructor/course/styles'
import { useMyCourses, type Load } from '@/pages/instructor/useMyCourses'

// Announcements to the students of one course the instructor teaches (#75). The audience is always
// that course. A published announcement reaches students as a notification and on their dashboard;
// withdrawing it takes it back. The text is plain: it is shown as text, never as markup.

const dateFormat = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' })

const PHASE: Record<string, string> = {
  draft: 'Draft',
  scheduled: 'Scheduled',
  live: 'Live',
  expired: 'Expired',
  unpublished: 'Withdrawn',
  archived: 'Archived',
}

export const Announcements = () => {
  const { courses, available, courseId, chooseCourse, retry } = useMyCourses()
  const [items, setItems] = useState<Load<CourseAnnouncement[]>>({ status: 'loading' })
  const [reload, setReload] = useState(0)
  const [editing, setEditing] = useState<string | null>(null)
  const [title, setTitle] = useState('')
  const [content, setContent] = useState('')
  const [busy, setBusy] = useState(false)
  const [problems, setProblems] = useState<string[]>([])
  const [notice, setNotice] = useState<string | null>(null)

  useEffect(() => {
    if (!courseId) return
    const controller = new AbortController()
    setItems({ status: 'loading' })
    listCourseAnnouncements(courseId, controller.signal)
      .then((data) => setItems({ status: 'ready', data }))
      .catch((failure) => {
        if (!controller.signal.aborted) setItems({ status: 'error', message: apiErrorMessages(failure, 'We couldn’t load the announcements.')[0] })
      })
    return () => controller.abort()
  }, [courseId, reload])

  const reset = () => {
    setEditing(null)
    setTitle('')
    setContent('')
  }

  const run = async (action: () => Promise<unknown>, done: string, fallback: string) => {
    setBusy(true)
    setProblems([])
    setNotice(null)
    try {
      await action()
      setNotice(done)
      setReload((n) => n + 1)
      return true
    } catch (failure) {
      setProblems(apiErrorMessages(failure, fallback))
      return false
    } finally {
      setBusy(false)
    }
  }

  const save = async (event: FormEvent) => {
    event.preventDefault()
    if (!courseId) return
    const body = { title: title.trim(), content: content.trim() }
    const ok = await run(
      () => (editing ? updateCourseAnnouncement(editing, body) : createCourseAnnouncement(courseId, body)),
      editing ? 'Changes saved.' : 'Saved as a draft. Publish it when you are ready for students to see it.',
      'We couldn’t save the announcement.',
    )
    if (ok) reset()
  }

  const edit = (item: CourseAnnouncement) => {
    setEditing(item.id)
    setTitle(item.title)
    setContent(item.content)
    setNotice(null)
    setProblems([])
  }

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
        <h2 className="mb-4 text-2xl font-bold">Announcements</h2>
        <p className={`${card} text-slate-600`}>You are not assigned to any course yet, so there is no class to write to.</p>
      </div>
    )
  }

  return (
    <div className="space-y-6 p-6">
      <h2 className="text-2xl font-bold">Announcements</h2>

      <div className="max-w-md">
        <label htmlFor="announcement-course" className="mb-1 block text-sm font-medium">Course</label>
        <select id="announcement-course" className={field} value={courseId} onChange={(event) => { reset(); chooseCourse(event.target.value) }}>
          {available.map((course) => <option key={course.id} value={course.id}>{course.title}</option>)}
        </select>
      </div>

      {notice && <p role="status" className="text-green-700">{notice}</p>}
      {problems.length > 0 && (
        <ul role="alert" className="list-disc pl-5 text-red-700">{problems.map((problem) => <li key={problem}>{problem}</li>)}</ul>
      )}

      <form onSubmit={save} className={`${card} space-y-3`} aria-label={editing ? 'Edit announcement' : 'New announcement'}>
        <h3 className={cardTitle}>{editing ? 'Edit announcement' : 'New announcement'}</h3>
        <p className="text-sm text-slate-600">It goes only to the students of this course.</p>
        <div>
          <label htmlFor="announcement-title" className="mb-1 block text-sm font-medium">Title</label>
          <input id="announcement-title" className={field} value={title} onChange={(event) => setTitle(event.target.value)} minLength={2} maxLength={191} required />
        </div>
        <div>
          <label htmlFor="announcement-content" className="mb-1 block text-sm font-medium">Message</label>
          <textarea id="announcement-content" className={field} rows={4} value={content} onChange={(event) => setContent(event.target.value)} maxLength={5000} required />
        </div>
        <div className="flex gap-3">
          <button type="submit" className={primaryButton} disabled={busy || title.trim().length < 2 || content.trim() === ''}>
            {editing ? 'Save changes' : 'Save draft'}
          </button>
          {editing && <button type="button" className={secondaryButton} onClick={reset}>Cancel</button>}
        </div>
      </form>

      <section className={card}>
        <h3 className={`${cardTitle} mb-4`}>Your announcements in this course</h3>
        {items.status === 'loading' && <p role="status">Loading announcements…</p>}
        {items.status === 'error' && (
          <div role="alert">
            <p className="mb-3 text-red-700">{items.message}</p>
            <button type="button" className={secondaryButton} onClick={() => setReload((n) => n + 1)}>Try again</button>
          </div>
        )}
        {items.status === 'ready' && items.data.length === 0 && <p className="text-slate-600">You have not written any announcements for this course yet.</p>}
        {items.status === 'ready' && items.data.length > 0 && (
          <ul className="divide-y divide-slate-100">
            {items.data.map((item) => (
              <li key={item.id} className="space-y-2 py-3">
                <div className="flex flex-wrap items-baseline justify-between gap-2">
                  <p className="font-semibold">{item.title}</p>
                  <span className="rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-medium">{PHASE[item.phase] ?? item.phase}</span>
                </div>
                <p className="whitespace-pre-wrap text-sm text-slate-700">{item.content}</p>
                <p className="text-xs text-slate-600">
                  {item.published_at ? `Published ${dateFormat.format(new Date(item.published_at))}` : `Created ${item.created_at ? dateFormat.format(new Date(item.created_at)) : ''}`}
                </p>
                <div className="flex flex-wrap gap-2">
                  {(item.status === 'draft' || item.status === 'unpublished') && (
                    <button type="button" className={`${smallButton} bg-primary text-white`} disabled={busy}
                      onClick={() => void run(() => publishAnnouncement(item.id), 'Published. Students have been notified.', 'We couldn’t publish it.')}>Publish</button>
                  )}
                  {item.status === 'published' && (
                    <button type="button" className={`${smallButton} border border-slate-300`} disabled={busy}
                      onClick={() => void run(() => withdrawAnnouncement(item.id), 'Withdrawn. Students no longer see it.', 'We couldn’t withdraw it.')}>Withdraw</button>
                  )}
                  {item.status !== 'archived' && (
                    <button type="button" className={`${smallButton} border border-slate-300`} disabled={busy} onClick={() => edit(item)}>Edit</button>
                  )}
                  {item.status !== 'archived' && (
                    <button type="button" className={`${smallButton} border border-slate-300`} disabled={busy}
                      onClick={() => void run(() => archiveAnnouncement(item.id), 'Archived.', 'We couldn’t archive it.')}>Archive</button>
                  )}
                </div>
              </li>
            ))}
          </ul>
        )}
      </section>
    </div>
  )
}

export default Announcements
