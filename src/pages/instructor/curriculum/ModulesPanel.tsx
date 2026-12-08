import { useState, type FormEvent } from 'react'
import clsx from 'clsx'
import type { CurriculumLesson, CurriculumModule } from '@/services/curriculum'
import { card, cardTitle, field, primaryButton, secondaryButton, smallButton } from '@/pages/instructor/course/styles'
import { StatusChip } from '@/pages/instructor/course/StatusChip'

// The "Modules" column of the Figma "Instructor / Course content editor": each module with its
// number, title and status, and its lessons underneath. Arrow buttons stand in for the drag
// handles so the order can be changed from the keyboard too.

const arrow =
  'flex h-7 w-7 items-center justify-center rounded-full text-sm text-slate-500 transition hover:bg-slate-100 hover:text-slate-900 disabled:opacity-30 disabled:hover:bg-transparent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary'

const number = (index: number) => String(index + 1).padStart(2, '0')

type TitleFormProps = {
  label: string
  submitLabel: string
  initial?: string
  busy: boolean
  onSubmit: (title: string) => Promise<boolean>
  onCancel: () => void
}

/** A one-field form for naming a new module or lesson, or renaming a module. */
const TitleForm = ({ label, submitLabel, initial = '', busy, onSubmit, onCancel }: TitleFormProps) => {
  const [title, setTitle] = useState(initial)

  const submit = async (event: FormEvent) => {
    event.preventDefault()
    if (!title.trim()) return
    if (await onSubmit(title.trim())) setTitle('')
  }

  return (
    <form onSubmit={submit} aria-label={label} className="flex flex-col gap-2 rounded-2xl border border-dashed border-slate-300 p-3">
      <label className="flex flex-col gap-1.5 text-sm font-medium text-slate-700">
        {label}
        <input className={field} value={title} onChange={(e) => setTitle(e.target.value)} maxLength={255} autoFocus />
      </label>
      <div className="flex gap-2">
        <button type="submit" className={clsx(primaryButton, 'px-4 py-2')} disabled={busy || !title.trim()}>
          {submitLabel}
        </button>
        <button type="button" className={clsx(secondaryButton, 'px-4 py-2')} onClick={onCancel}>
          Cancel
        </button>
      </div>
    </form>
  )
}

export type ModulesPanelProps = {
  modules: CurriculumModule[]
  selectedLessonId: string | null
  busy: boolean
  onSelectLesson: (lesson: CurriculumLesson) => void
  onAddModule: (title: string) => Promise<boolean>
  onRenameModule: (module: CurriculumModule, title: string) => Promise<boolean>
  onToggleModule: (module: CurriculumModule) => void
  onRemoveModule: (module: CurriculumModule) => void
  onMoveModule: (index: number, step: -1 | 1) => void
  onAddLesson: (module: CurriculumModule, title: string) => Promise<boolean>
  onMoveLesson: (module: CurriculumModule, index: number, step: -1 | 1) => void
}

type ModuleItemProps = Omit<ModulesPanelProps, 'modules' | 'onAddModule'> & {
  module: CurriculumModule
  index: number
  count: number
}

const ModuleItem = ({ module, index, count, selectedLessonId, busy, onSelectLesson, onRenameModule, onToggleModule, onRemoveModule, onMoveModule, onAddLesson, onMoveLesson }: ModuleItemProps) => {
  const [mode, setMode] = useState<'idle' | 'renaming' | 'adding' | 'confirming'>('idle')
  const lessons = module.lessons

  return (
    <li aria-label={module.title} className="border-t border-slate-100 pt-3 first:border-t-0 first:pt-0">
      <div className="flex items-start gap-2">
        <div className="flex shrink-0 flex-col">
          <button type="button" className={arrow} aria-label={`Move ${module.title} up`} disabled={busy || index === 0} onClick={() => onMoveModule(index, -1)}>
            ↑
          </button>
          <button type="button" className={arrow} aria-label={`Move ${module.title} down`} disabled={busy || index === count - 1} onClick={() => onMoveModule(index, 1)}>
            ↓
          </button>
        </div>
        <div className="min-w-0 flex-1">
          <div className="flex items-start gap-2">
            <span className="mt-0.5 font-portal-mono text-xs text-slate-500">{number(index)}</span>
            <h3 className="min-w-0 flex-1 text-[15px] font-semibold leading-snug text-slate-900">{module.title}</h3>
            <StatusChip published={module.published} />
          </div>
          {mode === 'confirming' ? (
            <div role="group" aria-label={`Remove ${module.title}`} className="mt-2 flex flex-wrap items-center gap-2 text-xs">
              <span className="text-slate-600">
                Remove this module{lessons.length > 0 ? ` and its ${lessons.length === 1 ? 'lesson' : `${lessons.length} lessons`}` : ''}? Student progress is kept.
              </span>
              <button type="button" className={clsx(smallButton, 'bg-red-600 text-white hover:bg-red-700')} disabled={busy} onClick={() => onRemoveModule(module)}>
                Remove
              </button>
              <button type="button" className={clsx(smallButton, 'text-slate-600 hover:bg-slate-100')} onClick={() => setMode('idle')}>
                Keep
              </button>
            </div>
          ) : (
            <div className="mt-1 flex flex-wrap gap-1">
              <button type="button" className={clsx(smallButton, 'text-primary hover:bg-blue-50')} disabled={busy} onClick={() => onToggleModule(module)}>
                {module.published ? 'Unpublish' : 'Publish'}
                <span className="sr-only"> {module.title}</span>
              </button>
              <button type="button" className={clsx(smallButton, 'text-slate-700 hover:bg-slate-100')} disabled={busy} onClick={() => setMode('renaming')}>
                Rename<span className="sr-only"> {module.title}</span>
              </button>
              <button type="button" className={clsx(smallButton, 'text-red-600 hover:bg-red-50')} disabled={busy} onClick={() => setMode('confirming')}>
                Remove<span className="sr-only"> {module.title}</span>
              </button>
            </div>
          )}
        </div>
      </div>

      {mode === 'renaming' && (
        <div className="mt-2">
          <TitleForm
            label="Module title"
            submitLabel="Save"
            initial={module.title}
            busy={busy}
            onSubmit={async (title) => {
              const saved = await onRenameModule(module, title)
              if (saved) setMode('idle')
              return saved
            }}
            onCancel={() => setMode('idle')}
          />
        </div>
      )}

      <ol className="mt-2 flex flex-col gap-1" aria-label={`Lessons in ${module.title}`}>
        {lessons.map((lesson, lessonIndex) => {
          const selected = lesson.id === selectedLessonId
          return (
            <li key={lesson.id} className={clsx('flex items-center gap-1 rounded-xl pl-1 pr-2', selected ? 'bg-blue-50' : 'hover:bg-slate-50')}>
              <button type="button" className={arrow} aria-label={`Move ${lesson.title} up`} disabled={busy || lessonIndex === 0} onClick={() => onMoveLesson(module, lessonIndex, -1)}>
                ↑
              </button>
              <button
                type="button"
                className={arrow}
                aria-label={`Move ${lesson.title} down`}
                disabled={busy || lessonIndex === lessons.length - 1}
                onClick={() => onMoveLesson(module, lessonIndex, 1)}
              >
                ↓
              </button>
              <button
                type="button"
                aria-current={selected ? 'true' : undefined}
                onClick={() => onSelectLesson(lesson)}
                className={clsx(
                  'min-w-0 flex-1 rounded-lg py-2 text-left text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary',
                  selected ? 'font-medium text-primary' : 'text-slate-700'
                )}
              >
                {index + 1}.{lessonIndex + 1} {lesson.title}
              </button>
              {!lesson.published && <StatusChip published={false} />}
            </li>
          )
        })}
      </ol>

      <div className="mt-2">
        {mode === 'adding' ? (
          <TitleForm
            label="Lesson title"
            submitLabel="Add lesson"
            busy={busy}
            onSubmit={async (title) => {
              const added = await onAddLesson(module, title)
              if (added) setMode('idle')
              return added
            }}
            onCancel={() => setMode('idle')}
          />
        ) : (
          <button
            type="button"
            onClick={() => setMode('adding')}
            disabled={busy}
            className="w-full rounded-2xl border border-dashed border-slate-300 py-2.5 text-sm font-medium text-primary transition hover:bg-blue-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
          >
            + Add lesson<span className="sr-only"> to {module.title}</span>
          </button>
        )}
      </div>
    </li>
  )
}

export const ModulesPanel = ({ modules, onAddModule, ...rest }: ModulesPanelProps) => {
  const [adding, setAdding] = useState(false)

  return (
    <section aria-labelledby="modules-title" className={clsx(card, 'flex flex-col gap-4')}>
      <div className="flex items-center justify-between gap-2">
        <h2 id="modules-title" className={cardTitle}>
          Modules
        </h2>
        <button
          type="button"
          onClick={() => setAdding(true)}
          disabled={rest.busy}
          className="rounded-full border border-slate-900 px-3 py-1.5 text-xs font-semibold text-slate-900 transition hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
        >
          + Module
        </button>
      </div>

      {adding && (
        <TitleForm
          label="Module title"
          submitLabel="Add module"
          busy={rest.busy}
          onSubmit={async (title) => {
            const added = await onAddModule(title)
            if (added) setAdding(false)
            return added
          }}
          onCancel={() => setAdding(false)}
        />
      )}

      {modules.length === 0 && !adding ? (
        <p className="rounded-2xl bg-slate-50 p-4 text-sm text-slate-600">No modules yet. Add the first module, then its lessons.</p>
      ) : (
        <ol className="flex flex-col gap-3">
          {modules.map((module, index) => (
            <ModuleItem key={module.id} module={module} index={index} count={modules.length} {...rest} />
          ))}
        </ol>
      )}
    </section>
  )
}
