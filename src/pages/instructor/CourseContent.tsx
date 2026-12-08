import { useCallback, useEffect, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { apiErrorMessage } from '@/lib/apiError'
import { getMyCourse, type InstructorCourseDetail } from '@/services/instructorCourses'
import {
  addLesson,
  addModule,
  getCurriculum,
  moved,
  removeLesson,
  removeModule,
  reorderLessons,
  reorderModules,
  updateLesson,
  updateModule,
  type CurriculumLesson,
  type CurriculumModule,
  type CurriculumOutline,
  type LessonChanges,
} from '@/services/curriculum'
import { ModulesPanel } from '@/pages/instructor/curriculum/ModulesPanel'
import { LessonEditor, LessonVisibility, RemovalNote } from '@/pages/instructor/curriculum/LessonEditor'
import { card, secondaryButton } from '@/pages/instructor/course/styles'

// The instructor's modules and lessons (#68), after the Figma "Instructor / Course content
// editor". Everything is saved on the server; new modules and lessons start as drafts, and a
// lesson reaches students only when it and its module are published. Loaded through the
// instructor scope, so a course the instructor does not teach is refused.

type State =
  | { status: 'loading' }
  | { status: 'error'; message: string }
  | { status: 'ready'; course: InstructorCourseDetail; outline: CurriculumOutline }

const plural = (count: number, word: string) => `${count} ${word}${count === 1 ? '' : 's'}`

const findLesson = (outline: CurriculumOutline, lessonId: string | null) => {
  for (const [moduleIndex, module] of outline.modules.entries()) {
    const lessonIndex = module.lessons.findIndex((lesson) => lesson.id === lessonId)
    if (lessonIndex >= 0) return { module, lesson: module.lessons[lessonIndex], label: `${moduleIndex + 1}.${lessonIndex + 1}` }
  }
  return null
}

export const CourseContent = () => {
  const { id = '' } = useParams()
  const [state, setState] = useState<State>({ status: 'loading' })
  const [selectedId, setSelectedId] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const [problem, setProblem] = useState<string | null>(null)
  const [dirty, setDirty] = useState(false)

  const load = useCallback(
    (signal?: AbortSignal) => {
      setState({ status: 'loading' })
      Promise.all([getMyCourse(id, signal), getCurriculum(id, signal)])
        .then(([course, outline]) => {
          setState({ status: 'ready', course, outline })
          setSelectedId((current) => current ?? outline.modules.find((module) => module.lessons.length > 0)?.lessons[0]?.id ?? null)
        })
        .catch((failure) => {
          if (!signal?.aborted) setState({ status: 'error', message: apiErrorMessage(failure, 'We couldn’t load this course.') })
        })
    },
    [id]
  )

  useEffect(() => {
    const controller = new AbortController()
    load(controller.signal)
    return () => controller.abort()
  }, [load])

  /** Runs one change; the server's outline replaces the one on screen. */
  const run = useCallback(async (change: () => Promise<CurriculumOutline>, fallback: string) => {
    setBusy(true)
    setProblem(null)
    try {
      const outline = await change()
      setState((current) => (current.status === 'ready' ? { ...current, outline } : current))
      return outline
    } catch (failure) {
      setProblem(apiErrorMessage(failure, fallback))
      return null
    } finally {
      setBusy(false)
    }
  }, [])

  const onDirtyChange = useCallback((value: boolean) => setDirty(value), [])

  if (state.status === 'error') {
    return (
      <div role="alert" className="rounded-3xl border border-red-200 bg-red-50 p-8 text-center text-sm text-red-800">
        <p>{state.message}</p>
        <Link to="/instructor/courses" className="mt-3 inline-block font-semibold underline">
          Back to my courses
        </Link>
      </div>
    )
  }

  if (state.status === 'loading') {
    return (
      <div aria-busy="true" className="rounded-3xl bg-white p-8 text-center text-sm text-slate-500">
        Loading modules and lessons…
      </div>
    )
  }

  const { course, outline } = state
  const modules = outline.modules
  const lessonCount = modules.reduce((total, module) => total + module.lessons.length, 0)
  const selected = findLesson(outline, selectedId)

  const select = (lesson: CurriculumLesson) => {
    if (lesson.id === selectedId) return
    if (dirty && !window.confirm('Leave this lesson? Your unsaved changes will be lost.')) return
    setDirty(false)
    setSelectedId(lesson.id)
  }

  const addNewLesson = async (module: CurriculumModule, title: string) => {
    if (dirty && !window.confirm('Leave this lesson? Your unsaved changes will be lost.')) return false
    const next = await run(() => addLesson(id, module.id, title), 'We couldn’t add the lesson.')
    if (!next) return false
    const lessons = next.modules.find((item) => item.id === module.id)?.lessons ?? []
    const created = lessons[lessons.length - 1]
    if (created) {
      setDirty(false)
      setSelectedId(created.id)
    }
    return true
  }

  return (
    <div className="flex flex-col gap-5">
      <div className="flex flex-col gap-4 lg:flex-row lg:items-center">
        <div className="min-w-0 flex-1">
          <h1 className="text-4xl font-bold tracking-tight text-slate-900 sm:text-[44px] sm:leading-none">{course.title}</h1>
          <p className="mt-1.5 text-[15px] text-slate-600">
            {plural(modules.length, 'module')}, {plural(lessonCount, 'lesson')}, {plural(course.students_count, 'student')}.
          </p>
        </div>
        <div className="flex flex-wrap gap-3">
          <Link to={`/instructor/courses/${course.id}/edit`} className={secondaryButton}>
            Course details and materials
          </Link>
          <Link to="/instructor/courses" className={secondaryButton}>
            My courses
          </Link>
        </div>
      </div>

      {problem && (
        <p role="alert" className="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
          {problem}
        </p>
      )}

      <div className="grid gap-4 xl:grid-cols-[310px_minmax(0,1fr)_300px]">
        <ModulesPanel
          modules={modules}
          selectedLessonId={selectedId}
          busy={busy}
          onSelectLesson={select}
          onAddModule={async (title) => Boolean(await run(() => addModule(id, title), 'We couldn’t add the module.'))}
          onRenameModule={async (module, title) => Boolean(await run(() => updateModule(id, module.id, { title }), 'We couldn’t rename the module.'))}
          onToggleModule={(module) => void run(() => updateModule(id, module.id, { published: !module.published }), 'We couldn’t change the module.')}
          onRemoveModule={async (module) => {
            const next = await run(() => removeModule(id, module.id), 'We couldn’t remove the module.')
            if (next && module.lessons.some((lesson) => lesson.id === selectedId)) {
              setDirty(false)
              setSelectedId(null)
            }
          }}
          onMoveModule={(index, step) =>
            void run(
              () =>
                reorderModules(
                  id,
                  moved(
                    modules.map((module) => module.id),
                    index,
                    step
                  )
                ),
              'We couldn’t move the module.'
            )
          }
          onAddLesson={addNewLesson}
          onMoveLesson={(module, index, step) =>
            void run(
              () =>
                reorderLessons(
                  id,
                  module.id,
                  moved(
                    module.lessons.map((lesson) => lesson.id),
                    index,
                    step
                  )
                ),
              'We couldn’t move the lesson.'
            )
          }
        />

        {selected ? (
          <>
            <LessonEditor
              key={selected.lesson.id}
              lesson={selected.lesson}
              module={selected.module}
              label={selected.label}
              busy={busy}
              onDirtyChange={onDirtyChange}
              onSave={async (changes: LessonChanges) => Boolean(await run(() => updateLesson(id, selected.lesson.id, changes), 'We couldn’t save the lesson.'))}
              onRemove={async () => {
                const next = await run(() => removeLesson(id, selected.lesson.id), 'We couldn’t remove the lesson.')
                if (next) {
                  setDirty(false)
                  setSelectedId(null)
                }
              }}
            />
            <div className="flex flex-col gap-4">
              <LessonVisibility lesson={selected.lesson} module={selected.module} />
              <RemovalNote />
            </div>
          </>
        ) : (
          <>
            <div className={`${card} flex items-center justify-center text-center text-sm text-slate-500`}>
              {modules.length === 0 ? 'Add a module to start building the course.' : 'Choose a lesson to edit it, or add one to a module.'}
            </div>
            <RemovalNote />
          </>
        )}
      </div>
    </div>
  )
}

export default CourseContent
