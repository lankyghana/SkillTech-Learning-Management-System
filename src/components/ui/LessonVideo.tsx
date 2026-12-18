import { ExternalLink } from 'lucide-react'
import clsx from 'clsx'
import { youtubeEmbedUrl, youtubeId, youtubeWatchUrl } from '@/lib/youtube'

interface LessonVideoProps {
  /** The stored YouTube link. Only the video id is read from it. */
  url: string | null | undefined
  title?: string | null
  className?: string
}

/**
 * A lesson's YouTube video: a 16:9 player with its title above and a plain link to YouTube below, for
 * anyone whose network blocks embedded players. The player address is built here from the video id.
 */
export function LessonVideo({ url, title, className }: LessonVideoProps) {
  const id = youtubeId(url)
  if (!id) return null
  const label = title?.trim() || 'Lesson video'

  return (
    <figure className={clsx('flex flex-col gap-2', className)}>
      {title?.trim() ? <figcaption className="text-[15px] font-semibold text-slate-900">{title.trim()}</figcaption> : null}
      <div className="relative aspect-video w-full overflow-hidden rounded-2xl bg-slate-900">
        <iframe
          src={youtubeEmbedUrl(id)}
          title={label}
          loading="lazy"
          allow="accelerometer; encrypted-media; gyroscope; picture-in-picture; fullscreen"
          allowFullScreen
          referrerPolicy="strict-origin-when-cross-origin"
          className="absolute inset-0 size-full border-0"
        />
      </div>
      <a href={youtubeWatchUrl(id)} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1.5 self-start text-xs font-semibold text-slate-600 hover:text-primary">
        Watch on YouTube
        <ExternalLink className="h-3.5 w-3.5" aria-hidden="true" />
      </a>
    </figure>
  )
}
