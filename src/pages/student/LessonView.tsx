import { useCallback, useEffect, useMemo, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { LessonVideo } from '@/components/ui/LessonVideo'
import { RichText } from '@/components/ui/RichText'
import { isRichTextEmpty } from '@/lib/richText'
import { apiErrorMessage } from '@/lib/apiError'
import { getCourseLessons, getStudentCourse, setLessonCompletion, type CourseLessons, type LessonDetail } from '@/services/studentCourse'

// One lesson, read by an enrolled student: its video (when it has one) above the formatted text,
// a way to mark it complete, and the lessons either side of it. The server sends the content only
// to people who may read it; everyone else gets the reason instead.

const card = 'rounded-3xl bg-white p-[22px]'
const link = 'rounded-full border border-slate-300 px-5 py-2.5 text-sm font-semibold text-slate-900 hover:bg-slate-50'

const WHY: Record<string, string> = {
  ACCESS_RESTRICTED: 'Your access to course content is paused. Check your notices for what to do next.',
  NOT_ENROLLED: 'You’re not enrolled in this course.',
  ENROLLMENT_WITHDRAWN: 'Your enrolment in this course has ended.',
  UNAUTHENTICATED: 'Sign in to read this lesson.',
}

type Ordered = { lesson: LessonDetail; moduleTitle: string }

export const LessonView = () => {
  const { id, lessonId } = useParams<{ id: string; lessonId: string }>()
  const [lessons, setLessons] = useState<CourseLessons | null>(null)
  const [done, setDone] = useState<Set<string>>(new Set())
  const [error, setError] = useState<string | null>(null)
  const [saving, setSaving] = useState(false)
  const [saveError, setSaveError] = useState<string | null>(null)

  useEffect(() => {
    if (!id) return
    const controller = new AbortController()
    setLessons(null)
    setError(null)
    // Progress comes from the course dashboard; the lesson page still works when it cannot be read.
    Promise.all([getCourseLessons(id, controller.signal), getStudentCourse(id, controller.signal).catch(() => null)])
      .then(([content, course]) => {
        setLessons(content)
        setDone(new Set((course?.modules ?? []).flatMap((m) => m.lessons).filter((l) => l.completed).map((l) => l.id)))
      })
      .catch((failure: unknown) => {
        if (!controller.signal.aborted) setError(apiErrorMessage(failure, 'We couldn’t load this lesson. Please try again.'))
      })
    return () => controller.abort()
  }, [id])

  const ordered = useMemo<Ordered[]>(
    () =>
      [...(lessons?.modules ?? [])]
        .sort((a, b) => a.order_index - b.order_index)
        .flatMap((m) => [...m.lessons].sort((a, b) => a.order_index - b.order_index).map((lesson) => ({ lesson, moduleTitle: m.title }))),
    [lessons]
  )
  const index = ordered.findIndex((item) => item.lesson.id === lessonId)
  const current = index >= 0 ? ordered[index] : null
  const previous = index > 0 ? ordered[index - 1] : null
  const next = index >= 0 && index < ordered.length - 1 ? ordered[index + 1] : null

  const toggle = useCallback(async () => {
    if (!id || !lessonId) return
    const complete = !done.has(lessonId)
    setSaving(true)
    setSaveError(null)
    try {
      const result = await setLessonCompletion(id, lessonId, complete)
      setDone((prev) => {
        const nextSet = new Set(prev)
        if (result.completed) nextSet.add(lessonId)
        else nextSet.delete(lessonId)
        return nextSet
      })
    } catch (failure) {
      setSaveError(apiErrorMessage(failure, 'We couldn’t save your progress. Please try again.'))
    } finally {
      setSaving(false)
    }
  }, [id, lessonId, done])

  const back = (
    <Link to={`/dashboard/courses/${id}`} className="self-start text-sm font-semibold text-primary hover:underline">
      ← Back to the course
    </Link>
  )

  if (error) {
    return (
      <section role="alert" className="flex flex-col items-start gap-3 rounded-3xl bg-white p-7">
        <h1 className="text-2xl font-bold text-slate-900">We couldn’t load this lesson</h1>
        <p className="max-w-xl text-[15px] text-slate-600">{error}</p>
        {back}
      </section>
    )
  }

  if (!lessons) {
    return (
      <div className="flex flex-col gap-4" aria-busy="true" aria-label="Loading lesson">
        <div className="h-10 w-2/3 animate-pulse rounded-2xl bg-white" />
        <div className="aspect-video w-full max-w-[720px] animate-pulse rounded-3xl bg-white" />
      </div>
    )
  }

  if (!current) {
    return (
      <section className="flex flex-col items-start gap-3 rounded-3xl bg-white p-7">
        <h1 className="text-2xl font-bold text-slate-900">This lesson isn’t available</h1>
        <p className="max-w-xl text-[15px] text-slate-600">It may have been removed, or it isn’t published yet.</p>
        {back}
      </section>
    )
  }

  const { lesson, moduleTitle } = current
  const allowed = lessons.content_access.allowed
  const hasText = !isRichTextEmpty(lesson.content)
  const hasVideo = !!lesson.video_url
  const isDone = done.has(lesson.id)

  return (
    <article className="flex max-w-[860px] flex-col gap-6" aria-labelledby="lesson-title">
      {back}

      <header className="flex flex-col gap-2">
        <p className="font-portal-mono text-[12px] tracking-[0.02em] text-slate-600">{moduleTitle}</p>
        <h1 id="lesson-title" className="text-[32px] font-bold leading-[1.1] tracking-tight text-slate-900 sm:text-[38px]">
          {lesson.title}
        </h1>
        {lesson.description ? <p className="text-[16px] leading-relaxed text-slate-600">{lesson.description}</p> : null}
      </header>

      {!allowed ? (
        <section role="status" className={card}>
          <p className="text-[15px] text-slate-700">{WHY[lessons.content_access.reason ?? ''] ?? 'You can’t open this lesson right now.'}</p>
        </section>
      ) : (
        <>
          {hasVideo ? <LessonVideo url={lesson.video_url} title={lesson.video_title} /> : null}
          {hasText ? (
            <section className={card} aria-label="Lesson notes">
              <RichText value={lesson.content} links className="text-[16px] leading-[1.7] text-slate-700" />
            </section>
          ) : null}
          {!hasVideo && !hasText ? (
            <section className={card}>
              <p className="text-[15px] text-slate-600">Your instructor hasn’t added anything to this lesson yet.</p>
            </section>
          ) : null}
        </>
      )}

      <footer className="flex flex-col gap-3 border-t border-slate-200 pt-5">
        {allowed ? (
          <div className="flex flex-wrap items-center gap-3">
            <button
              type="button"
              onClick={toggle}
              disabled={saving}
              aria-pressed={isDone}
              className={
                isDone
                  ? 'rounded-full border border-primary bg-blue-50 px-5 py-2.5 text-sm font-semibold text-primary disabled:opacity-60'
                  : 'rounded-full bg-blue-950 px-5 py-2.5 text-sm font-semibold text-white hover:bg-blue-900 disabled:opacity-60'
              }
            >
              {isDone ? 'Completed ✓ (undo)' : 'Mark as complete'}
            </button>
            {saveError ? (
              <p role="alert" className="text-sm text-red-600">
                {saveError}
              </p>
            ) : null}
          </div>
        ) : null}
        <nav aria-label="Lessons" className="flex flex-wrap justify-between gap-3">
          {previous ? (
            <Link to={`/dashboard/courses/${id}/lessons/${previous.lesson.id}`} className={link}>
              ← {previous.lesson.title}
            </Link>
          ) : (
            <span />
          )}
          {next ? (
            <Link to={`/dashboard/courses/${id}/lessons/${next.lesson.id}`} className={link}>
              {next.lesson.title} →
            </Link>
          ) : null}
        </nav>
      </footer>
    </article>
  )
}

export default LessonView
