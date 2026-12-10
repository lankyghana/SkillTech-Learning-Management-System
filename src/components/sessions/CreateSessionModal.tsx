import { FormEvent, useEffect, useState } from 'react'
import axios from 'axios'
import { format } from 'date-fns'
import { CalendarClock, Link2, Loader2, Video } from 'lucide-react'
import { Modal } from '@/components/ui/Modal'
import { Input } from '@/components/ui/Input'
import { Button } from '@/components/ui/Button'
import { apiErrorMessages } from '@/lib/apiError'
import {
  createSession,
  fetchCoursesForSession,
  updateSession,
  type AdminSession,
  type SessionChanges,
  type SessionCourse,
  type SessionStatus,
} from '@/services/sessions'

interface CreateSessionModalProps {
  isOpen: boolean
  onClose: () => void
  /** Called with the saved session, after it was created or changed. */
  onSaved?: (session: AdminSession) => void
  /** A session to change. Without one, the form schedules a new session. */
  session?: AdminSession | null
}

type FormState = {
  courseId: string
  title: string
  description: string
  date: string
  time: string
  meetingLink: string
  duration: string
  status: SessionStatus
}

const defaultState: FormState = {
  courseId: '',
  title: '',
  description: '',
  date: '',
  time: '',
  meetingLink: '',
  duration: '60',
  status: 'scheduled',
}

const STATUS_LABELS: Record<SessionStatus, string> = {
  scheduled: 'Scheduled',
  live: 'Live now',
  completed: 'Completed',
  cancelled: 'Cancelled',
}

/** The form's fields for a session that already exists. Date and time are the viewer's own. */
const stateFor = (session: AdminSession): FormState => {
  const start = new Date(session.scheduled_at)

  return {
    courseId: session.course_id,
    title: session.title,
    description: session.description ?? '',
    date: format(start, 'yyyy-MM-dd'),
    time: format(start, 'HH:mm'),
    meetingLink: session.meeting_link ?? '',
    duration: String(session.duration_minutes),
    status: session.status,
  }
}

const combineDateTime = (date: string, time: string) => {
  if (!date || !time) return null
  const candidate = new Date(`${date}T${time}`)
  return Number.isNaN(candidate.getTime()) ? null : candidate
}

/** Which form field each field of the API's validation errors belongs to. */
const FIELD_FOR_API: Record<string, keyof FormState> = {
  course_id: 'courseId',
  title: 'title',
  description: 'description',
  meeting_link: 'meetingLink',
  scheduled_at: 'date',
  duration_minutes: 'duration',
  status: 'status',
}

export const CreateSessionModal = ({ isOpen, onClose, onSaved, session }: CreateSessionModalProps) => {
  const editing = Boolean(session)
  const [form, setForm] = useState<FormState>(defaultState)
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [formError, setFormError] = useState<string | null>(null)
  const [loadingCourses, setLoadingCourses] = useState(false)
  const [submitting, setSubmitting] = useState(false)
  const [courses, setCourses] = useState<SessionCourse[]>([])

  useEffect(() => {
    if (!isOpen) {
      setForm(defaultState)
      setErrors({})
      setFormError(null)
      return
    }

    setForm(session ? stateFor(session) : defaultState)

    // An existing session keeps its course, so there is nothing to choose from.
    if (session) return

    const controller = new AbortController()
    const loadCourses = async () => {
      setLoadingCourses(true)
      setFormError(null)
      try {
        setCourses(await fetchCoursesForSession(controller.signal))
      } catch (err) {
        if (axios.isCancel(err)) return
        setFormError(apiErrorMessages(err, 'We couldn’t load the courses. Close this window and try again.')[0])
      } finally {
        if (!controller.signal.aborted) setLoadingCourses(false)
      }
    }

    loadCourses()
    return () => controller.abort()
  }, [isOpen, session])

  const updateField = (key: keyof FormState, value: string) => {
    setForm((prev) => ({ ...prev, [key]: value }))
    setErrors((prev) => ({ ...prev, [key]: '', ...(key === 'date' || key === 'time' ? { date: '', time: '' } : {}) }))
  }

  const initial = session ? stateFor(session) : null
  const timeChanged = !initial || initial.date !== form.date || initial.time !== form.time

  const validate = () => {
    const next: Record<string, string> = {}
    if (!editing && !form.courseId) next.courseId = 'Select a course'
    if (form.title.trim().length < 2) next.title = 'Title is required'
    if (!form.date) next.date = 'Select a date'
    if (!form.time) next.time = 'Select a time'
    if (!/^https:\/\/\S+$/i.test(form.meetingLink.trim())) next.meetingLink = 'Enter the meeting link, starting with https://'

    const start = combineDateTime(form.date, form.time)
    if (form.date && form.time && !start) {
      next.date = 'Invalid date or time'
    } else if (start && timeChanged && start.getTime() <= Date.now()) {
      // The server checks too; this saves a round trip.
      next.date = 'Choose a time in the future'
    }

    const minutes = Number(form.duration)
    if (!Number.isInteger(minutes) || minutes < 15 || minutes > 480) next.duration = 'Between 15 and 480 minutes'

    setErrors(next)
    return { valid: Object.keys(next).length === 0, start }
  }

  const showApiError = (err: unknown) => {
    if (axios.isAxiosError(err) && err.response?.status === 422) {
      const fields = (err.response.data as { errors?: Record<string, string[]> } | undefined)?.errors ?? {}
      const mapped: Record<string, string> = {}
      for (const [apiField, messages] of Object.entries(fields)) {
        const field = FIELD_FOR_API[apiField]
        if (field && messages[0]) mapped[field] = messages[0]
      }
      if (Object.keys(mapped).length > 0) {
        setErrors(mapped)
        return
      }
    }
    setFormError(apiErrorMessages(err, editing ? 'We couldn’t save the changes.' : 'We couldn’t schedule the session.')[0])
  }

  const handleSubmit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setFormError(null)

    const { valid, start } = validate()
    if (!valid || !start) return

    setSubmitting(true)
    try {
      let saved: AdminSession
      if (session) {
        // Only what changed. An unchanged time is not sent, so editing the title of a session that
        // has begun is not refused for a time that has passed.
        const changes: SessionChanges = {}
        if (form.title.trim() !== session.title) changes.title = form.title.trim()
        if (form.description.trim() !== (session.description ?? '')) changes.description = form.description.trim() || null
        if (form.meetingLink.trim() !== (session.meeting_link ?? '')) changes.meeting_link = form.meetingLink.trim()
        if (timeChanged) changes.scheduled_at = start.toISOString()
        if (Number(form.duration) !== session.duration_minutes) changes.duration_minutes = Number(form.duration)
        if (form.status !== session.status) changes.status = form.status

        saved = Object.keys(changes).length > 0 ? await updateSession(session.id, changes) : session
      } else {
        saved = await createSession({
          course_id: form.courseId,
          title: form.title.trim(),
          description: form.description.trim() || undefined,
          meeting_link: form.meetingLink.trim(),
          scheduled_at: start.toISOString(),
          duration_minutes: Number(form.duration),
        })
      }

      onSaved?.(saved)
      onClose()
    } catch (err) {
      showApiError(err)
    } finally {
      setSubmitting(false)
    }
  }

  const disableSubmit = submitting || (!editing && (loadingCourses || !courses.length))

  return (
    <Modal isOpen={isOpen} onClose={onClose} title={editing ? 'Edit live session' : 'Schedule live session'} size="lg">
      <form onSubmit={handleSubmit} className="space-y-5" noValidate>
        <div className="grid gap-4 md:grid-cols-2">
          <div>
            <label htmlFor="session-course" className="text-xs font-semibold uppercase tracking-[0.3em] text-text-soft">Course</label>
            <div className="mt-2">
              <select
                id="session-course"
                name="courseId"
                className="w-full rounded-2xl border bg-white/80 px-4 py-3 text-sm font-medium text-text shadow-inner shadow-white/40 transition focus:border-primary focus:bg-white focus:outline-none focus:ring-4 focus:ring-primary/10 disabled:opacity-70"
                value={form.courseId}
                onChange={(e) => updateField('courseId', e.target.value)}
                disabled={loadingCourses || editing}
              >
                {editing ? (
                  <option value={session?.course_id}>{session?.course?.title ?? 'This course'}</option>
                ) : (
                  <>
                    <option value="">{loadingCourses ? 'Loading courses…' : 'Select a course'}</option>
                    {courses.map((course) => (
                      <option key={course.id} value={course.id}>
                        {course.title}
                      </option>
                    ))}
                  </>
                )}
              </select>
              {errors.courseId && <p className="mt-2 text-sm text-red-600">{errors.courseId}</p>}
              {!editing && !courses.length && !loadingCourses && !formError && (
                <p className="mt-2 text-sm text-text-soft">No published courses to schedule a session for.</p>
              )}
            </div>
          </div>
          <Input
            label="Session title"
            value={form.title}
            onChange={(e) => updateField('title', e.target.value)}
            error={errors.title}
            placeholder="Live working session"
          />
        </div>

        <div className="grid gap-4 md:grid-cols-2">
          <Input
            type="date"
            label="Session date"
            value={form.date}
            onChange={(e) => updateField('date', e.target.value)}
            error={errors.date}
            min={editing ? undefined : format(new Date(), 'yyyy-MM-dd')}
          />
          <Input
            type="time"
            label="Start time"
            value={form.time}
            onChange={(e) => updateField('time', e.target.value)}
            error={errors.time}
          />
        </div>

        <Input
          label="Meeting link"
          placeholder="https://zoom.us/j/..."
          value={form.meetingLink}
          onChange={(e) => updateField('meetingLink', e.target.value)}
          error={errors.meetingLink}
          helperText="Share the video room students should join."
        />

        <div className="grid gap-4 md:grid-cols-2">
          <Input
            label="Duration (minutes)"
            type="number"
            min={15}
            max={480}
            value={form.duration}
            onChange={(e) => updateField('duration', e.target.value)}
            error={errors.duration}
          />
          <Input
            label="Optional description"
            placeholder="What will you cover?"
            value={form.description}
            onChange={(e) => updateField('description', e.target.value)}
            error={errors.description}
          />
        </div>

        {editing && (
          <div>
            <label htmlFor="session-status" className="text-xs font-semibold uppercase tracking-[0.3em] text-text-soft">Status</label>
            <select
              id="session-status"
              name="status"
              className="mt-2 w-full rounded-2xl border bg-white/80 px-4 py-3 text-sm font-medium text-text focus:border-primary focus:outline-none focus:ring-4 focus:ring-primary/10 md:w-1/2"
              value={form.status}
              onChange={(e) => updateField('status', e.target.value)}
            >
              {(Object.keys(STATUS_LABELS) as SessionStatus[]).map((status) => (
                <option key={status} value={status}>
                  {STATUS_LABELS[status]}
                </option>
              ))}
            </select>
            {errors.status && <p className="mt-2 text-sm text-red-600">{errors.status}</p>}
          </div>
        )}

        {formError && <p role="alert" className="rounded-2xl bg-red-50 px-4 py-3 text-sm text-red-700">{formError}</p>}

        <div className="flex flex-wrap justify-end gap-3">
          <Button type="button" variant="ghost" onClick={onClose} disabled={submitting}>
            Cancel
          </Button>
          <Button type="submit" disabled={disableSubmit} className="gap-2">
            {submitting ? (
              <>
                <Loader2 className="h-4 w-4 animate-spin" /> {editing ? 'Saving' : 'Scheduling'}
              </>
            ) : (
              <>
                <CalendarClock className="h-4 w-4" /> {editing ? 'Save changes' : 'Schedule session'}
              </>
            )}
          </Button>
        </div>

        <div className="rounded-2xl border border-slate-100 px-4 py-3 text-xs text-text-soft">
          <p className="flex items-center gap-2">
            <Video className="h-3.5 w-3.5" />
            {editing
              ? 'Students are notified if you change the time, length or link, or cancel the session.'
              : 'Students enrolled in the selected course are notified when you schedule the session.'}
          </p>
          <p className="mt-1 flex items-center gap-2">
            <Link2 className="h-3.5 w-3.5" /> Meeting links are shared exactly as entered—double-check before saving.
          </p>
        </div>
      </form>
    </Modal>
  )
}

export default CreateSessionModal
