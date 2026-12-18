import { useEffect, useState } from 'react'
import clsx from 'clsx'
import { RichTextEditor } from '@/components/ui/RichTextEditor'
import { canonicalLessonHtml } from '@/lib/richText'
import { isYoutubeLinkOrEmpty, youtubeId, youtubeWatchUrl } from '@/lib/youtube'
import { LessonVideoFields } from '@/pages/instructor/curriculum/LessonVideoFields'
import type { CurriculumLesson, CurriculumModule, LessonChanges } from '@/services/curriculum'
import { card, cardTitle, field, primaryButton, secondaryButton, smallButton } from '@/pages/instructor/course/styles'
import { StatusChip } from '@/pages/instructor/course/StatusChip'

// The middle and right columns of the Figma "Instructor / Course content editor": the selected
// lesson's title, summary and content with "Save draft" and "Publish lesson", and a panel that
// says plainly whether students can see it. The page gives it key={lesson.id}, so opening
// another lesson starts a fresh form; refreshing the outline never discards what is typed.

type Draft = { title: string; description: string; content: string; video_url: string; video_title: string }

const draftOf = (lesson: CurriculumLesson): Draft => ({
  title: lesson.title,
  description: lesson.description ?? '',
  content: lesson.content ?? '',
  video_url: lesson.video_url ?? '',
  video_title: lesson.video_title ?? '',
})

/** Any usual YouTube link as the one form the server keeps, so a saved link does not look edited. */
const canonicalVideo = (value: string) => {
  const id = youtubeId(value)
  return id ? youtubeWatchUrl(id) : value.trim()
}

export const isDirty = (lesson: CurriculumLesson, draft: Draft) => {
  const saved = draftOf(lesson)
  return (
    saved.title !== draft.title ||
    saved.description !== draft.description ||
    canonicalLessonHtml(saved.content) !== canonicalLessonHtml(draft.content) ||
    canonicalVideo(saved.video_url) !== canonicalVideo(draft.video_url) ||
    saved.video_title.trim() !== draft.video_title.trim()
  )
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

  const videoOk = isYoutubeLinkOrEmpty(draft.video_url)

  const save = async (published?: boolean) => {
    if (!draft.title.trim() || !videoOk) return
    const video_url = canonicalVideo(draft.video_url)
    const changes: LessonChanges = {
      title: draft.title.trim(),
      description: draft.description || null,
      content: draft.content || null,
      video_url: video_url || null,
      video_title: video_url ? draft.video_title.trim() || null : null,
    }
    if (published !== undefined) changes.published = published
    const ok = await onSave(changes)
    if (ok) {
      setDraft({
        title: changes.title ?? '',
        description: changes.description ?? '',
        content: changes.content ?? '',
        video_url: changes.video_url ?? '',
        video_title: changes.video_title ?? '',
      })
    }
    setSaved(ok)
  }

  const canSave = !!draft.title.trim() && videoOk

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
        <RichTextEditor id="lesson-content" label="Lesson content" links value={draft.content} onChange={(html) => setDraft({ ...draft, content: html })} className="[&_.rich-text]:min-h-[260px]" />
        <p id="lesson-content-hint" className="text-xs text-slate-500">
          Use the toolbar for bold, italics, headings, lists and links. To share a course file, select some text and add its link.
        </p>
      </div>

      <LessonVideoFields
        idPrefix="lesson"
        url={draft.video_url}
        title={draft.video_title}
        onChange={(video) => setDraft({ ...draft, ...video })}
      />

      <div className="flex flex-col gap-3 border-t border-slate-100 pt-4 sm:flex-row sm:items-center">
        <p className="text-xs text-slate-500 sm:max-w-[200px]">Students only see this lesson once it and its module are published.</p>
        <div className="flex flex-wrap gap-2 sm:ml-auto">
          {lesson.published ? (
            <>
              <button type="button" className={secondaryButton} disabled={busy || !canSave} onClick={() => save(false)}>
                Unpublish
              </button>
              <button type="button" className={primaryButton} disabled={busy || !dirty || !canSave} onClick={() => save()}>
                Save changes
              </button>
            </>
          ) : (
            <>
              <button type="button" className={secondaryButton} disabled={busy || !canSave} onClick={() => save()}>
                Save draft
              </button>
              <button type="button" className={primaryButton} disabled={busy || !canSave} onClick={() => save(true)}>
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
