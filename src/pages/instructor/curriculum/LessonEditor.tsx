import { useEffect, useState } from 'react'
import clsx from 'clsx'
import type { CurriculumLesson, CurriculumModule, LessonChanges } from '@/services/curriculum'
import { card, cardTitle, field, primaryButton, secondaryButton, smallButton } from '@/pages/instructor/course/styles'
import { StatusChip } from '@/pages/instructor/course/StatusChip'

// The middle and right columns of the Figma "Instructor / Course content editor": the selected
// lesson's title, summary and content with "Save draft" and "Publish lesson", and a panel that
// says plainly whether students can see it. The page gives it key={lesson.id}, so opening
// another lesson starts a fresh form; refreshing the outline never discards what is typed.

type Draft = { title: string; description: string; content: string }

const draftOf = (lesson: CurriculumLesson): Draft => ({
  title: lesson.title,
  description: lesson.description ?? '',
  content: lesson.content ?? '',
})

export const isDirty = (lesson: CurriculumLesson, draft: Draft) => {
  const saved = draftOf(lesson)
  return saved.title !== draft.title || saved.description !== draft.description || saved.content !== draft.content
}

type Props = {
  lesson: CurriculumLesson
  module: CurriculumModule
  label: string
  busy: boolean
  onSave: (changes: LessonChanges) => Promise<boolean>
  onRemove: () => void
  onDirtyChange: (dirty: boolean) => void
}

export const LessonEditor = ({ lesson, module, label, busy, onSave, onRemove, onDirtyChange }: Props) => {
  const [draft, setDraft] = useState<Draft>(() => draftOf(lesson))
  const [saved, setSaved] = useState(false)
  const [confirming, setConfirming] = useState(false)
  const dirty = isDirty(lesson, draft)

  useEffect(() => {
    onDirtyChange(dirty)
  }, [dirty, onDirtyChange])

  const save = async (published?: boolean) => {
    if (!draft.title.trim()) return
    const changes: LessonChanges = { title: draft.title.trim(), description: draft.description || null, content: draft.content || null }
    if (published !== undefined) changes.published = published
    const ok = await onSave(changes)
    if (ok) setDraft({ title: changes.title ?? '', description: changes.description ?? '', content: changes.content ?? '' })
    setSaved(ok)
  }

  const status = dirty ? 'Unsaved changes' : saved ? 'Saved' : ''

  return (
    <section aria-label={`Lesson ${label}`} className={clsx(card, 'flex flex-col gap-5')}>
      <div className="flex items-center gap-2">
        <span className="font-portal-mono text-xs text-slate-600">Lesson {label}</span>
        <StatusChip published={lesson.published} />
        <span role="status" className="ml-auto font-portal-mono text-xs text-slate-500">
          {status}
        </span>
      </div>

      <label className="flex flex-col gap-1.5 text-sm font-medium text-slate-700">
        Lesson title
        <input className={field} value={draft.title} onChange={(e) => setDraft({ ...draft, title: e.target.value })} maxLength={255} required />
      </label>

      <label className="flex flex-col gap-1.5 text-sm font-medium text-slate-700">
        Summary
        <input
          className={field}
          value={draft.description}
          onChange={(e) => setDraft({ ...draft, description: e.target.value })}
          maxLength={5000}
          placeholder="One line on what the lesson covers"
        />
      </label>

      <div className="flex flex-col gap-1.5">
        <label htmlFor="lesson-content" className="text-sm font-medium text-slate-700">
          Lesson content
        </label>
        <textarea
          id="lesson-content"
          aria-describedby="lesson-content-hint"
          className={clsx(field, 'min-h-[260px] leading-relaxed')}
          value={draft.content}
          onChange={(e) => setDraft({ ...draft, content: e.target.value })}
        />
        <p id="lesson-content-hint" className="text-xs text-slate-500">
          Plain text or HTML. Link course files from the materials list to share them.
        </p>
      </div>

      <div className="flex flex-col gap-3 border-t border-slate-100 pt-4 sm:flex-row sm:items-center">
        <p className="text-xs text-slate-500 sm:max-w-[200px]">Students only see this lesson once it and its module are published.</p>
        <div className="flex flex-wrap gap-2 sm:ml-auto">
          {lesson.published ? (
            <>
              <button type="button" className={secondaryButton} disabled={busy} onClick={() => save(false)}>
                Unpublish
              </button>
              <button type="button" className={primaryButton} disabled={busy || !dirty || !draft.title.trim()} onClick={() => save()}>
                Save changes
              </button>
            </>
          ) : (
            <>
              <button type="button" className={secondaryButton} disabled={busy || !draft.title.trim()} onClick={() => save()}>
                Save draft
              </button>
              <button type="button" className={primaryButton} disabled={busy || !draft.title.trim()} onClick={() => save(true)}>
                Publish lesson
              </button>
            </>
          )}
        </div>
      </div>

      <div className="flex flex-wrap items-center gap-2 text-xs">
        {confirming ? (
          <>
            <span className="text-slate-600">Remove this lesson for everyone? Student progress is kept.</span>
            <button type="button" className={clsx(smallButton, 'bg-red-600 text-white hover:bg-red-700')} disabled={busy} onClick={onRemove}>
              Remove lesson
            </button>
            <button type="button" className={clsx(smallButton, 'text-slate-600 hover:bg-slate-100')} onClick={() => setConfirming(false)}>
              Keep
            </button>
          </>
        ) : (
          <button type="button" className={clsx(smallButton, '-ml-3 text-red-600 hover:bg-red-50')} disabled={busy} onClick={() => setConfirming(true)}>
            Remove lesson
          </button>
        )}
        <span className="sr-only">From {module.title}</span>
      </div>
    </section>
  )
}

const Row = ({ title, detail, on }: { title: string; detail: string; on: boolean }) => (
  <div className="flex items-start justify-between gap-3 border-t border-slate-100 py-3 first:border-t-0">
    <div>
      <p className="text-sm font-medium text-slate-900">{title}</p>
      <p className="text-xs text-slate-500">{detail}</p>
    </div>
    <span className={clsx('rounded-md px-2 py-0.5 text-[11px] font-semibold', on ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600')}>{on ? 'Yes' : 'No'}</span>
  </div>
)

/** Whether students can see the lesson, and why not. */
export const LessonVisibility = ({ lesson, module }: { lesson: CurriculumLesson; module: CurriculumModule }) => {
  const reason = !lesson.published
    ? 'Off until you publish the lesson'
    : !module.published
      ? `Module “${module.title}” is still a draft`
      : 'Students in this course can open it'

  return (
    <section aria-labelledby="lesson-settings-title" className={card}>
      <h2 id="lesson-settings-title" className={clsx(cardTitle, 'mb-2')}>
        Lesson settings
      </h2>
      <Row title="Visible to students" detail={reason} on={lesson.visible_to_students} />
      <Row title="Lesson published" detail={lesson.published ? 'Published' : 'Draft'} on={lesson.published} />
      <Row title="Module published" detail={module.title} on={module.published} />
    </section>
  )
}

export const RemovalNote = () => (
  <section aria-labelledby="removal-title" className={card}>
    <h2 id="removal-title" className={clsx(cardTitle, 'mb-2')}>
      Removing content
    </h2>
    <p className="text-sm leading-relaxed text-slate-600">
      A removed module or lesson disappears for students and from this editor, but it is archived, not erased. Progress students recorded against it is kept.
    </p>
  </section>
)
