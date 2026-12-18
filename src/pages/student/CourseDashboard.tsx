import { useCallback, useEffect, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import clsx from 'clsx'
import { PortalAvatar, PortalIcon } from '@/components/layouts/portal/PortalAssets'
import { apiErrorDetails, apiErrorMessage } from '@/lib/apiError'
import { fileSize } from '@/services/courseMaterials'
import { getCourseMaterials, getStudentCourse, setLessonCompletion, type CourseMaterialLink, type StudentCourseDetails } from '@/services/studentCourse'
import { publicAssetUrl } from '@/utils/assets'
import { RichText } from '@/components/ui/RichText'
import { isRichTextEmpty } from '@/lib/richText'

// Course details for an enrolled student (#53), laid out after the Figma "Student / Course
// lesson" screen: the progress card and module outline on the left, the course itself on the
// right. The server only sends published modules and lessons and the instructors assigned today.

const card = 'rounded-3xl bg-white p-[22px]'
const sectionTitle = 'text-[20px] font-semibold text-slate-900'
const mono = 'font-portal-mono text-[12px] tracking-[0.02em]'

const ROLE_LABEL: Record<string, string> = { lead: 'Lead instructor', assistant: 'Assistant instructor' }

const plural = (count: number, word: string) => `${count} ${word}${count === 1 ? '' : 's'}`

const durationLabel = (value: number | null, unit: string | null) => {
  if (!value || !unit) return null
  const singular = unit.replace(/s$/, '')
  return plural(value, singular)
}

const materialDetail = (material: CourseMaterialLink) => {
  if (material.file_type === 'link') {
    try {
      return `Link, ${new URL(material.file_url ?? '').host}`
    } catch {
      return 'Link'
    }
  }
  const extension = material.file_name?.split('.').pop()?.toUpperCase()
  return [extension, fileSize(material.size_bytes ?? null)].filter(Boolean).join(', ') || 'File'
}

/* ------------------------------------------------------------------ Outline */

type OutlineProps = {
  courseId: string
  modules: StudentCourseDetails['modules']
  saving: string | null
  onToggle: (lessonId: string, completed: boolean) => void
}

const Outline = ({ courseId, modules, saving, onToggle }: OutlineProps) => {
  if (modules.length === 0) {
    return <p className="px-1 text-sm text-slate-600">Your instructors haven’t published any modules yet. They’ll appear here as soon as they do.</p>
  }

  return (
    <ol className="flex flex-col gap-6" aria-label="Course outline">
      {modules.map((module, m) => (
        <li key={module.id}>
          <p className={clsx(mono, 'text-slate-600')}>Module {m + 1}</p>
          <h3 className="mt-1 text-[19px] font-semibold leading-snug text-slate-900">{module.title}</h3>
          {module.description ? <p className="mt-1 whitespace-pre-line text-sm text-slate-600">{module.description}</p> : null}
          {module.lessons.length > 0 ? (
            <ol className="mt-2.5 flex flex-col gap-1" aria-label={`Lessons in ${module.title}`}>
              {module.lessons.map((lesson, l) => (
                <li key={lesson.id} className="flex items-center gap-3 rounded-xl px-2.5 py-2 text-sm text-slate-700">
                  <button
                    type="button"
                    aria-pressed={lesson.completed === true}
                    aria-label={`Mark ${lesson.title} complete`}
                    disabled={saving === lesson.id}
                    onClick={() => onToggle(lesson.id, lesson.completed !== true)}
                    className={clsx(
                      'grid size-[17px] shrink-0 place-items-center rounded-full border-[1.5px] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary disabled:opacity-50',
                      lesson.completed ? 'border-primary bg-primary text-white' : 'border-slate-300 hover:border-primary'
                    )}
                  >
                    {lesson.completed ? (
                      <svg aria-hidden="true" viewBox="0 0 12 12" className="size-2.5" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
                        <path d="M2.5 6.5l2.2 2.2L9.5 3.8" />
                      </svg>
                    ) : null}
                  </button>
                  <Link
                    to={`/dashboard/courses/${courseId}/lessons/${lesson.id}`}
                    className={clsx('rounded hover:text-primary hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary', lesson.completed && 'text-slate-500')}
                  >
                    {m + 1}.{l + 1} {lesson.title}
                  </Link>
                </li>
              ))}
            </ol>
          ) : (
            <p className="mt-2 px-2.5 text-sm text-slate-500">Lessons coming soon.</p>
          )}
        </li>
      ))}
    </ol>
  )
}

/* ------------------------------------------------------------------ Materials */

const Materials = ({ courseId }: { courseId: string }) => {
  const [materials, setMaterials] = useState<CourseMaterialLink[] | null>(null)
  const [failed, setFailed] = useState(false)

  useEffect(() => {
    const controller = new AbortController()
    getCourseMaterials(courseId, controller.signal)
      .then(setMaterials)
      .catch(() => {
        if (!controller.signal.aborted) setFailed(true)
      })
    return () => controller.abort()
  }, [courseId])

  return (
    <section aria-labelledby="course-materials-title" className="flex flex-col gap-3">
      <h2 id="course-materials-title" className={sectionTitle}>
        Materials
      </h2>
      {failed ? (
        <p className="text-sm text-slate-600">We couldn’t load the materials. Refresh the page to try again.</p>
      ) : materials === null ? (
        <div className="h-[68px] animate-pulse rounded-2xl bg-white" aria-label="Loading materials" />
      ) : materials.length === 0 ? (
        <p className="text-sm text-slate-600">No materials have been shared for this course yet.</p>
      ) : (
        <ul className="flex flex-col gap-2.5">
          {materials.map((material) => (
            <li key={material.id} className="flex items-center gap-3 rounded-2xl bg-white px-4 py-3">
              <PortalIcon name={material.file_type === 'link' ? 'upright' : 'note'} size={18} className="shrink-0 text-slate-700" />
              <div className="min-w-0 flex-1">
                <p className="truncate font-portal-mono text-[14px] text-slate-900">{material.title}</p>
                <p className="text-xs text-slate-500">{materialDetail(material)}</p>
              </div>
              {material.file_url ? (
                <a
                  href={material.file_url}
                  target="_blank"
                  rel="noreferrer"
                  aria-label={`${material.file_type === 'link' ? 'Open' : 'Download'} ${material.title}`}
                  className="flex size-9 shrink-0 items-center justify-center rounded-full text-primary transition hover:bg-blue-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                >
                  <PortalIcon name={material.file_type === 'link' ? 'upright' : 'up'} size={18} className={material.file_type === 'link' ? undefined : 'rotate-180'} />
                </a>
              ) : null}
            </li>
          ))}
        </ul>
      )}
    </section>
  )
}

/* ------------------------------------------------------------------ Page */

export const CourseDashboard = () => {
  const { id } = useParams<{ id: string }>()
  const [data, setData] = useState<StudentCourseDetails | null>(null)
  const [error, setError] = useState<{ message: string; notEnrolled: boolean } | null>(null)
  const [saving, setSaving] = useState<string | null>(null)
  const [saveError, setSaveError] = useState<string | null>(null)

  /** Records the change, then shows what the server says: its progress figure is the only one. */
  const toggleLesson = useCallback(
    (lessonId: string, completed: boolean) => {
      if (!id) return
      setSaving(lessonId)
      setSaveError(null)
      setLessonCompletion(id, lessonId, completed)
        .then((result) =>
          setData((current) =>
            current
              ? {
                  ...current,
                  enrollment: { ...current.enrollment, ...result.progress },
                  modules: current.modules.map((module) => ({
                    ...module,
                    lessons: module.lessons.map((lesson) => (lesson.id === lessonId ? { ...lesson, completed: result.completed } : lesson)),
                  })),
                }
              : current
          )
        )
        .catch((failure: unknown) => setSaveError(apiErrorMessage(failure, 'We couldn’t save that. Please try again.')))
        .finally(() => setSaving(null))
    },
    [id]
  )

  const load = useCallback(
    (signal?: AbortSignal) => {
      if (!id) return
      setError(null)
      getStudentCourse(id, signal)
        .then(setData)
        .catch((failure: unknown) => {
          if (signal?.aborted) return
          const { status } = apiErrorDetails(failure)
          setError({
            notEnrolled: status === 404,
            message: apiErrorMessage(failure, 'We couldn’t load this course. Please try again.'),
          })
        })
    },
    [id]
  )

  useEffect(() => {
    const controller = new AbortController()
    setData(null)
    load(controller.signal)
    return () => controller.abort()
  }, [load])

  if (error) {
    return (
      <section role="alert" className="flex flex-col items-start gap-3 rounded-3xl bg-white p-7">
        <h1 className="text-2xl font-bold text-slate-900">{error.notEnrolled ? 'You’re not enrolled in this course' : 'We couldn’t load this course'}</h1>
        <p className="max-w-xl text-[15px] text-slate-600">
          {error.notEnrolled ? 'Only students enrolled in a course can open it. Check your courses or browse the programmes.' : error.message}
        </p>
        <div className="flex flex-wrap gap-3">
          {!error.notEnrolled ? (
            <button type="button" onClick={() => load()} className="rounded-full bg-blue-950 px-5 py-2.5 text-sm font-semibold text-white hover:bg-blue-900">
              Try again
            </button>
          ) : null}
          <Link to="/dashboard/courses" className="rounded-full border border-slate-300 px-5 py-2.5 text-sm font-semibold text-slate-900 hover:bg-slate-50">
            My courses
          </Link>
        </div>
      </section>
    )
  }

  if (!data || !id) {
    return (
      <div className="grid gap-6 lg:grid-cols-[330px_minmax(0,1fr)]" aria-busy="true" aria-label="Loading course">
        <div className="h-[160px] animate-pulse rounded-3xl bg-white" />
        <div className="flex flex-col gap-4">
          <div className="h-12 w-2/3 animate-pulse rounded-2xl bg-white" />
          <div className="h-40 animate-pulse rounded-3xl bg-white" />
        </div>
      </div>
    )
  }

  const { course, instructors, modules, enrollment } = data
  const lessonCount = modules.reduce((total, module) => total + module.lessons.length, 0)
  const progress = Math.round(enrollment.progress_percentage ?? 0)
  const duration = durationLabel(course.duration_value, course.duration_unit)

  return (
    <div className="flex flex-col gap-5">
      <nav aria-label="Breadcrumb" className={clsx(mono, 'flex flex-wrap items-center gap-2 text-slate-600')}>
        <Link to="/dashboard/courses" className="uppercase text-primary hover:underline">
          My courses
        </Link>
        <span aria-hidden="true">/</span>
        <span aria-current="page" className="min-w-0 truncate">
          {course.title}
        </span>
      </nav>

      <div className="grid gap-6 lg:grid-cols-[330px_minmax(0,1fr)] lg:gap-8">
        {/* The course itself first on phones; the outline sits beside it from large screens up. */}
        <div className="order-2 flex flex-col gap-6 lg:order-1">
          <div className="relative overflow-hidden rounded-3xl bg-primary p-[22px] text-white">
            <img src={publicAssetUrl('/portal/texture-rings.svg')} alt="" aria-hidden="true" className="pointer-events-none absolute -right-[60px] -top-[40px] h-[200px] w-[300px] max-w-none opacity-60" />
            <p className="relative text-sm font-medium">Course progress</p>
            <p className="relative mt-1 text-[64px] font-bold leading-none tracking-[-0.03em]">
              {progress}
              <span className="ml-1 text-2xl">%</span>
            </p>
            <p className={clsx(mono, 'relative mt-2 text-blue-100')}>
              {enrollment.completed_lessons !== undefined ? `${enrollment.completed_lessons} of ${plural(enrollment.total_lessons ?? lessonCount, 'lesson')} complete` : `${plural(lessonCount, 'lesson')} in ${plural(modules.length, 'module')}`}
            </p>
          </div>
          {saveError ? (
            <p role="alert" className="rounded-xl bg-red-50 px-3 py-2 text-sm text-red-800">
              {saveError}
            </p>
          ) : null}
          <Outline courseId={id} modules={modules} saving={saving} onToggle={toggleLesson} />
        </div>

        <div className="order-1 flex min-w-0 flex-col gap-7 lg:order-2">
          <header className="flex flex-col gap-3">
            <h1 className="text-[34px] font-bold leading-[1.1] tracking-tight text-slate-900 sm:text-[40px]">{course.title}</h1>
            <p className={clsx(mono, 'flex flex-wrap gap-x-5 gap-y-1 text-slate-600')}>
              {duration ? <span className="text-primary">{duration}</span> : null}
              <span>{plural(modules.length, 'module')}</span>
              <span>{plural(lessonCount, 'lesson')}</span>
            </p>
            <Link
              to={`/dashboard/courses/${id}/sessions`}
              className="self-start rounded-full border border-slate-300 px-5 py-2.5 text-sm font-semibold text-slate-900 hover:bg-slate-50"
            >
              Live sessions
            </Link>
          </header>

          <section aria-labelledby="course-about-title" className={card}>
            <h2 id="course-about-title" className={sectionTitle}>
              About this course
            </h2>
            {isRichTextEmpty(course.description) ? (
              <p className="mt-2 text-[15px] leading-relaxed text-slate-700">No description yet.</p>
            ) : (
              <RichText value={course.description} className="mt-2 text-[15px] leading-relaxed text-slate-700" />
            )}
          </section>

          <section aria-labelledby="course-instructors-title" className="flex flex-col gap-3">
            <h2 id="course-instructors-title" className={sectionTitle}>
              Your instructors
            </h2>
            {instructors.length === 0 ? (
              <p className="text-sm text-slate-600">Instructors for this course will be announced soon.</p>
            ) : (
              <ul className="grid grid-cols-[repeat(auto-fill,minmax(230px,1fr))] gap-2.5">
                {instructors.map((instructor) => (
                  <li key={instructor.id} className="flex items-center gap-3 rounded-2xl bg-white px-4 py-3">
                    <PortalAvatar name={instructor.name} src={instructor.avatar_url} size={44} />
                    <div className="min-w-0">
                      <p className="truncate font-semibold text-slate-900">{instructor.name}</p>
                      <p className="text-xs text-slate-500">{ROLE_LABEL[instructor.role] ?? 'Instructor'}</p>
                    </div>
                  </li>
                ))}
              </ul>
            )}
          </section>

          <Materials courseId={id} />
        </div>
      </div>
    </div>
  )
}
