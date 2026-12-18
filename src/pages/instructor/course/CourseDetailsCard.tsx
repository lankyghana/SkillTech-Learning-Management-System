import { useState, type FormEvent } from 'react'
import { format, parseISO } from 'date-fns'
import { apiErrorMessage } from '@/lib/apiError'
import { formatCurrency } from '@/utils/format'
import { updateCourseDetails, type CourseDetailsInput } from '@/services/courseMaterials'
import type { InstructorCourseDetail } from '@/services/instructorCourses'
import { RichTextEditor } from '@/components/ui/RichTextEditor'
import { card, cardTitle, field, primaryButton } from '@/pages/instructor/course/styles'

// Course information (#67). The instructor edits the teaching content; what a student pays, when
// the course runs and whether it is on sale are shown but stay with administrators.

const day = (value: string | null) => (value ? format(parseISO(value), 'd MMM yyyy') : 'Not set')

const STATUS: Record<string, string> = { published: 'Published', draft: 'Draft', archived: 'Archived' }

type Props = {
  course: InstructorCourseDetail
  onSaved: (values: CourseDetailsInput) => void
}

export const CourseDetailsCard = ({ course, onSaved }: Props) => {
  const [values, setValues] = useState<CourseDetailsInput>({
    title: course.title ?? '',
    short_description: course.short_description ?? '',
    description: course.description ?? '',
  })
  const [state, setState] = useState<{ status: 'idle' | 'saving' | 'saved' } | { status: 'error'; message: string }>({ status: 'idle' })

  const set = (key: keyof CourseDetailsInput) => (event: { target: { value: string } }) => {
    setValues((current) => ({ ...current, [key]: event.target.value }))
    if (state.status !== 'saving') setState({ status: 'idle' })
  }

  const submit = async (event: FormEvent) => {
    event.preventDefault()
    if (!values.title.trim()) {
      setState({ status: 'error', message: 'The course needs a title.' })
      return
    }
    setState({ status: 'saving' })
    try {
      const input = { ...values, title: values.title.trim() }
      await updateCourseDetails(course.id, input)
      setState({ status: 'saved' })
      onSaved(input)
    } catch (failure) {
      setState({ status: 'error', message: apiErrorMessage(failure, 'We couldn’t save the course details.') })
    }
  }

  return (
    <section aria-labelledby="course-details" className={card}>
      <h2 id="course-details" className={cardTitle}>
        Course details
      </h2>
      <form onSubmit={submit} className="mt-4 flex flex-col gap-4" noValidate>
        <label className="flex flex-col gap-1.5 text-sm font-medium text-slate-700">
          Course title
          <input className={field} value={values.title} onChange={set('title')} maxLength={255} required />
        </label>
        <label className="flex flex-col gap-1.5 text-sm font-medium text-slate-700">
          Short description
          <input className={field} value={values.short_description} onChange={set('short_description')} placeholder="One line for course cards" />
        </label>
        <div className="flex flex-col gap-1.5 text-sm font-medium text-slate-700">
          Description
          <RichTextEditor
            id="instructor-course-details-description"
            label="Description"
            value={values.description}
            onChange={(html) => setValues((current) => ({ ...current, description: html }))}
          />
        </div>

        {state.status === 'error' ? (
          <p role="alert" className="text-sm text-red-700">
            {state.message}
          </p>
        ) : null}

        <div className="flex items-center gap-3">
          <button type="submit" className={primaryButton} disabled={state.status === 'saving'}>
            {state.status === 'saving' ? 'Saving…' : 'Save details'}
          </button>
          {state.status === 'saved' ? (
            <p role="status" className="text-sm text-emerald-700">
              Saved
            </p>
          ) : null}
        </div>
      </form>
    </section>
  )
}

/** Fields only administrators change, shown so the instructor knows where they stand. */
export const AdminFieldsCard = ({ course }: { course: InstructorCourseDetail }) => {
  const price = course.price === null || course.price === undefined ? 'Not set' : formatCurrency(Number(course.price), course.currency ?? undefined)
  const rows: [string, string][] = [
    ['Price', price],
    ['Starts', day(course.start_date)],
    ['Ends', day(course.end_date)],
    ['Status', STATUS[course.status] ?? course.status],
  ]

  return (
    <section aria-labelledby="admin-fields" className={card}>
      <h2 id="admin-fields" className={cardTitle}>
        Set by administrators
      </h2>
      <dl className="mt-3 divide-y divide-slate-100 text-sm">
        {rows.map(([label, value]) => (
          <div key={label} className="flex items-center justify-between gap-3 py-2.5">
            <dt className="text-slate-500">{label}</dt>
            <dd className="font-medium text-slate-900">{value}</dd>
          </div>
        ))}
      </dl>
      <p className="mt-2 text-xs text-slate-500">Price, currency, dates and publishing are managed by an administrator. Ask them if these need to change.</p>
    </section>
  )
}
