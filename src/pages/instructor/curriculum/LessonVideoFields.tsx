import { LessonVideo } from '@/components/ui/LessonVideo'
import { isYoutubeLinkOrEmpty } from '@/lib/youtube'
import { field } from '@/pages/instructor/course/styles'

// The video part of a lesson: a YouTube link and the title students see above the player. Any usual
// YouTube link works; a preview shows as soon as the link is recognised.

type Props = {
  idPrefix: string
  url: string
  title: string
  onChange: (next: { video_url: string; video_title: string }) => void
  disabled?: boolean
  inputClassName?: string
}

export const LessonVideoFields = ({ idPrefix, url, title, onChange, disabled, inputClassName }: Props) => {
  const trimmed = url.trim()
  const valid = isYoutubeLinkOrEmpty(trimmed)
  const input = inputClassName ?? field

  return (
    <fieldset className="flex flex-col gap-3 rounded-2xl border border-slate-200 p-4" disabled={disabled}>
      <legend className="px-1 text-sm font-medium text-slate-700">Video (optional)</legend>
      <label htmlFor={`${idPrefix}-video-url`} className="flex flex-col gap-1.5 text-sm font-medium text-slate-700">
        YouTube link
        <input
          id={`${idPrefix}-video-url`}
          type="url"
          inputMode="url"
          className={input}
          value={url}
          onChange={(e) => onChange({ video_url: e.target.value, video_title: title })}
          placeholder="https://www.youtube.com/watch?v=…"
          maxLength={500}
          aria-invalid={!valid}
          aria-describedby={valid ? undefined : `${idPrefix}-video-error`}
        />
      </label>
      {!valid && (
        <p id={`${idPrefix}-video-error`} role="alert" className="-mt-1 text-xs text-red-600">
          That is not a YouTube link. Paste the address from the video’s page or its Share button.
        </p>
      )}
      <label htmlFor={`${idPrefix}-video-title`} className="flex flex-col gap-1.5 text-sm font-medium text-slate-700">
        Video title
        <input
          id={`${idPrefix}-video-title`}
          className={input}
          value={title}
          onChange={(e) => onChange({ video_url: url, video_title: e.target.value })}
          placeholder="What students see above the video"
          maxLength={255}
        />
      </label>
      {trimmed !== '' && valid && <LessonVideo url={trimmed} title={title} className="max-w-[560px]" />}
    </fieldset>
  )
}
