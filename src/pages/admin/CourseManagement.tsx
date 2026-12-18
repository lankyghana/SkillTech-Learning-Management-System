import { useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import { Search } from 'lucide-react'
import { AdminErrorNotice } from '@/components/admin/AdminErrorNotice'
import AdminPageHeader from '@/components/admin/AdminPageHeader'
import { adminButton } from '@/components/admin/adminButtonStyles'
import { Avatar } from '@/components/admin/Avatar'
import { CourseInstructorsDialog } from '@/components/admin/CourseInstructorsDialog'
import { StatusChip, type ChipTone } from '@/components/admin/StatusChip'
import { useAdminCourses, type AdminCourse, type CurrentInstructor } from '@/hooks/useAdminCourses'
import { apiErrorMessage } from '@/lib/apiError'
import { durationText } from '@/lib/courseDuration'
import { formatTeachingPeriod } from '@/lib/teachingPeriod'
import apiClient from '@/services/apiClient'
import { formatCurrency } from '@/utils/format'

const STATUSES: Record<AdminCourse['status'], { label: string; tone: ChipTone }> = {
  published: { label: 'Published', tone: 'green' },
  draft: { label: 'Draft', tone: 'amber' },
  archived: { label: 'Archived', tone: 'grey' },
}

const actionStyles =
  'rounded font-semibold focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary hover:underline'

/** Lead instructors first, then by name, so the row shows the person in charge. */
const teachingNow = (course: AdminCourse): CurrentInstructor[] =>
  [...(course.current_instructors ?? [])].sort(
    (a, b) => Number(b.pivot?.role === 'lead') - Number(a.pivot?.role === 'lead') || (a.full_name || a.name).localeCompare(b.full_name || b.name)
  )

/** Who teaches the course now (#37), as in the Figma table; opens the assignments dialog. */
const InstructorCell = ({ course, onManage }: { course: AdminCourse; onManage: () => void }) => {
  const [first, ...others] = teachingNow(course)

  if (!first) {
    return (
      <button type="button" onClick={onManage} className={`${actionStyles} text-primary`} aria-label={`Assign an instructor to ${course.title}`}>
        Assign instructor
      </button>
    )
  }

  const name = first.full_name || first.name
  return (
    <button
      type="button"
      onClick={onManage}
      aria-label={`Instructors for ${course.title}: ${[name, ...others.map((other) => other.full_name || other.name)].join(', ')}`}
      className="flex items-center gap-2.5 rounded text-left focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
    >
      <Avatar name={name} src={first.avatar_url} size="sm" />
      <span className="text-text hover:underline">{name}</span>
      {others.length > 0 && <span className="whitespace-nowrap text-xs text-text-soft">+{others.length} more</span>}
    </button>
  )
}

const periodOf = (course: AdminCourse) => {
  const pivot = teachingNow(course)[0]?.pivot
  return pivot ? formatTeachingPeriod(pivot.starts_on, pivot.ends_on) : null
}

export const CourseManagement = () => {
  const { state, retry, refresh, removeCourse, setCourseStatus } = useAdminCourses()
  const [managing, setManaging] = useState<AdminCourse | null>(null)
  const [search, setSearch] = useState('')
  const [statusFilter, setStatusFilter] = useState<AdminCourse['status'] | 'all'>('all')
  const [actionError, setActionError] = useState('')
  const [changing, setChanging] = useState<string | null>(null)

  const courses = useMemo(() => (state.status === 'ready' ? state.courses : []), [state])

  const filtered = useMemo(() => {
    const needle = search.trim().toLowerCase()
    return courses.filter(
      (course) =>
        (statusFilter === 'all' || course.status === statusFilter) &&
        (!needle || course.title?.toLowerCase().includes(needle) || course.short_description?.toLowerCase().includes(needle))
    )
  }, [courses, search, statusFilter])

  const handleDelete = async (course: AdminCourse) => {
    if (!confirm('Delete this course? This action cannot be undone.')) return

    setActionError('')
    try {
      await apiClient.delete(`/api/courses/${course.id}`)
      removeCourse(course.id)
    } catch (error) {
      setActionError(apiErrorMessage(error, 'Failed to delete the course.'))
    }
  }

  /** Publishing offers the course in the catalogue; unpublishing takes it out and keeps every enrolment. */
  const handlePublication = async (course: AdminCourse, status: 'published' | 'draft') => {
    if (
      status === 'draft' &&
      !confirm(
        'Unpublish this course? It leaves the catalogue and no one new can enrol. Students already enrolled keep their enrolment and their access, but no payment can be made for the course until it is published again.'
      )
    ) {
      return
    }

    setActionError('')
    setChanging(course.id)
    try {
      await apiClient.put(`/api/courses/${course.id}`, { status })
      setCourseStatus(course.id, status)
    } catch (error) {
      setActionError(apiErrorMessage(error, status === 'published' ? 'Failed to publish the course.' : 'Failed to unpublish the course.'))
    } finally {
      setChanging(null)
    }
  }

  const published = courses.filter((course) => course.status === 'published').length

  return (
    <div className="font-admin">
      <AdminPageHeader
        title="Courses"
        subtitle={
          state.status === 'ready'
            ? `${courses.length.toLocaleString('en-GB')} courses, ${published.toLocaleString('en-GB')} published.`
            : 'Launch courses, set pricing and keep the catalogue tidy.'
        }
        actions={
          <>
            <Link to="/admin/cohorts" className={adminButton('outline')}>
              Cohorts
            </Link>
            <Link to="/admin/courses/new" className={adminButton('primary')}>
              New course
            </Link>
          </>
        }
      />

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <div className="relative min-w-[200px] max-w-[360px] flex-1">
          <Search className="pointer-events-none absolute left-3.5 top-1/2 h-4 w-4 -translate-y-1/2 text-text-soft" aria-hidden="true" />
          <input
            type="text"
            aria-label="Search courses"
            placeholder="Search course title or summary"
            value={search}
            onChange={(event) => setSearch(event.target.value)}
            className="h-10 w-full rounded-full border border-slate-200 bg-white pl-10 pr-4 text-sm text-text placeholder:text-text-soft focus:outline-none focus:ring-2 focus:ring-primary"
          />
        </div>
        <select
          aria-label="Course status"
          value={statusFilter}
          onChange={(event) => setStatusFilter(event.target.value as AdminCourse['status'] | 'all')}
          className="h-10 rounded-full border border-slate-200 bg-white px-4 text-sm text-text focus:outline-none focus:ring-2 focus:ring-primary"
        >
          <option value="all">Status: any</option>
          <option value="published">Status: published</option>
          <option value="draft">Status: draft</option>
          <option value="archived">Status: archived</option>
        </select>
        {state.status === 'ready' && (
          <p className="font-admin-mono text-xs text-text-soft">
            Showing {filtered.length} of {courses.length}
          </p>
        )}
      </div>

      {actionError && (
        <div role="alert" className="mb-4 rounded-[20px] border border-red-200 bg-red-50 px-5 py-3 text-sm text-red-800">
          {actionError}
        </div>
      )}

      {state.status === 'error' ? (
        <AdminErrorNotice message={state.message} onRetry={retry} />
      ) : (
        <section aria-label="Courses" className="rounded-[28px] bg-white p-4 sm:p-6">
          {state.status === 'loading' ? (
            <div aria-busy="true" className="space-y-4 py-2">
              <span className="sr-only">Loading courses</span>
              {[0, 1, 2, 3].map((row) => (
                <div key={row} aria-hidden="true" className="h-10 animate-pulse rounded bg-slate-100" />
              ))}
            </div>
          ) : filtered.length === 0 ? (
            <p className="py-10 text-center text-sm text-text-soft">
              {courses.length === 0 ? 'There are no courses yet.' : 'No courses match this filter.'}
            </p>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full min-w-[920px] text-left text-sm">
                <thead>
                  <tr className="border-b border-slate-100 text-text-soft">
                    <th scope="col" className="py-3 pr-4 font-normal">Course</th>
                    <th scope="col" className="py-3 pr-4 font-normal">Instructor</th>
                    <th scope="col" className="py-3 pr-4 font-normal">Teaching period</th>
                    <th scope="col" className="py-3 pr-4 font-normal">Duration</th>
                    <th scope="col" className="py-3 pr-4 font-normal">Price</th>
                    <th scope="col" className="py-3 pr-4 font-normal">Status</th>
                    <th scope="col" className="py-3 font-normal"><span className="sr-only">Actions</span></th>
                  </tr>
                </thead>
                <tbody>
                  {filtered.map((course) => {
                    const status = STATUSES[course.status] ?? { label: String(course.status), tone: 'grey' as ChipTone }
                    return (
                      <tr key={course.id} className="border-b border-slate-100 last:border-0">
                        <td className="max-w-[320px] py-4 pr-4">
                          <p className="truncate text-[15px] font-semibold text-text">{course.title}</p>
                          <p className="truncate text-xs text-text-soft">{course.short_description || 'No summary yet'}</p>
                        </td>
                        <td className="py-4 pr-4">
                          <InstructorCell course={course} onManage={() => setManaging(course)} />
                        </td>
                        <td className="whitespace-nowrap py-4 pr-4 text-text-soft">{periodOf(course) ?? '—'}</td>
                        <td className="whitespace-nowrap py-4 pr-4 text-text-soft">
                          {durationText(course.duration_value, course.duration_unit, course.duration_weeks) ?? '—'}
                        </td>
                        <td className="whitespace-nowrap py-4 pr-4 font-admin-mono text-text">
                          {course.is_free ? 'Free' : formatCurrency(Number(course.price), course.currency)}
                        </td>
                        <td className="py-4 pr-4">
                          <StatusChip tone={status.tone}>{status.label}</StatusChip>
                        </td>
                        <td className="py-4">
                          <div className="flex items-center justify-end gap-4">
                            <Link to={`/admin/courses/${course.id}/edit`} aria-label={`Edit ${course.title}`} className={`${actionStyles} text-primary`}>
                              Edit
                            </Link>
                            <button type="button" onClick={() => setManaging(course)} aria-label={`Instructors for ${course.title}`} className={`${actionStyles} text-primary`}>
                              Instructors
                            </button>
                            <Link to={`/admin/courses/${course.id}/curriculum`} aria-label={`Curriculum for ${course.title}`} className={`${actionStyles} text-primary`}>
                              Curriculum
                            </Link>
                            <button
                              type="button"
                              onClick={() => handlePublication(course, course.status === 'published' ? 'draft' : 'published')}
                              disabled={changing === course.id}
                              aria-label={`${course.status === 'published' ? 'Unpublish' : 'Publish'} ${course.title}`}
                              className={`${actionStyles} text-primary disabled:opacity-50`}
                            >
                              {course.status === 'published' ? 'Unpublish' : 'Publish'}
                            </button>
                            <button type="button" onClick={() => handleDelete(course)} aria-label={`Delete ${course.title}`} className={`${actionStyles} text-red-600`}>
                              Delete
                            </button>
                          </div>
                        </td>
                      </tr>
                    )
                  })}
                </tbody>
              </table>
            </div>
          )}
        </section>
      )}

      {managing && <CourseInstructorsDialog course={managing} onClose={() => setManaging(null)} onChanged={refresh} />}
    </div>
  )
}
