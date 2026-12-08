import { Link } from 'react-router-dom'
import { useTapToFlip } from '../useTapToFlip'
import clsx from 'clsx'
import { formatCurrency } from '@/utils/format'
import { formatDuration, isPublished, programImage, resolvePrice, type ProgramCourse } from './programData'
import { publicAssetUrl } from '@/utils/assets'

// "Website / Program card": a white card that flips over on hover to a navy "What you get" side.

const perks = ['Live classes every week', 'A mentor who checks in weekly', 'Pay in instalments, no stress']

export const ProgramCard = ({ course }: { course: ProgramCourse }) => {
  const price = resolvePrice(course)
  const priceLabel = price ? formatCurrency(price.amount, price.currency) : '—'
  const duration = formatDuration(course)
  const tap = useTapToFlip<HTMLAnchorElement>()
  const open = isPublished(course) && Boolean(course.slug)

  const front = (
    <div className="absolute inset-0 flex flex-col gap-3.5 rounded-[28px] bg-white p-2.5 shadow-[0_1px_2px_rgba(15,23,42,0.04)] [backface-visibility:hidden]">
      <div className="h-[170px] shrink-0 overflow-hidden rounded-[20px] bg-slate-100">
        <img src={programImage(course)} alt="" loading="lazy" className="size-full object-cover" />
      </div>
      <div className="flex flex-col gap-1.5 px-2.5 pb-2.5 pt-0.5">
        <h3 className="truncate font-portal text-[19px] font-semibold tracking-[-0.01em] text-slate-900">{course.title}</h3>
        <div className="flex items-center pt-2">
          <div className="flex min-w-0 flex-1 flex-col">
            <span className="font-portal text-[17px] font-bold text-slate-900">{priceLabel}</span>
            <span className="font-portal text-[13px] text-slate-600">{open ? duration : 'Coming soon'}</span>
          </div>
          <span className="flex size-10 shrink-0 items-center justify-center rounded-full bg-slate-50">
            <img src={publicAssetUrl('/website/programs/icon-arrow-card.svg')} alt="" width={18} height={18} />
          </span>
        </div>
      </div>
    </div>
  )

  const back = (
    <div className="absolute inset-0 flex flex-col overflow-hidden rounded-[28px] bg-[#172554] px-[22px] pb-5 pt-[24px] text-left [backface-visibility:hidden] [transform:rotateY(180deg)]">
      <p className="font-portal-mono text-[11px] font-medium text-blue-100">WHAT YOU GET</p>
      <p className="mt-2 line-clamp-2 shrink-0 font-portal text-[20px] font-bold leading-[1.2] text-white xl:text-[22px]">{course.title}</p>
      <ul className="mt-3.5 flex shrink-0 flex-col gap-1.5">
        {perks.map((perk) => (
          <li key={perk} className="flex items-center gap-2 font-portal text-[14px] leading-[1.35] text-white">
            <img src={publicAssetUrl('/website/programs/dot.svg')} alt="" width={6} height={6} className="shrink-0" />
            {perk}
          </li>
        ))}
      </ul>
      <span className="flex-1" />
      <span className="h-px w-full shrink-0 bg-white" />
      <div className="mt-3.5 flex shrink-0 items-center">
        <div className="flex flex-1 flex-col gap-1">
          <span className="font-portal-mono text-[20px] font-medium text-white">{priceLabel}</span>
          <span className="font-portal text-[13px] font-semibold text-blue-100">{duration}</span>
        </div>
        <img src={publicAssetUrl('/website/programs/back-arrow.svg')} alt="" width={48} height={48} className="transition-transform duration-300 group-hover:translate-x-0.5" />
      </div>
    </div>
  )

  const flipper = (
    <div
      className={clsx(
        'relative size-full transition-transform duration-700 ease-[cubic-bezier(0.2,0.8,0.2,1)] [transform-style:preserve-3d] group-focus-visible:[transform:rotateY(180deg)] motion-reduce:transition-none [@media(hover:hover)]:group-hover:[transform:rotateY(180deg)]',
        tap.flipped && '[transform:rotateY(180deg)]'
      )}
    >
      {front}
      {back}
    </div>
  )

  const shell = 'group block h-[297px] rounded-[28px] [perspective:1400px] transition-transform duration-300'

  if (!open) {
    return (
      <div className={clsx(shell, 'cursor-default opacity-80')}>
        <div className="relative size-full">{front}</div>
      </div>
    )
  }

  return (
    <Link
      ref={tap.ref}
      onClick={tap.onClick}
      to={`/courses/${course.slug}`}
      aria-label={`View course: ${course.title}`}
      className={clsx(shell, 'hover:-translate-y-1 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-600 focus-visible:ring-offset-4')}
    >
      {flipper}
    </Link>
  )
}

export const ProgramCardSkeleton = () => (
  <div className="h-[297px] animate-pulse rounded-[28px] bg-white p-2.5" aria-hidden="true">
    <div className="h-[170px] rounded-[20px] bg-slate-200/70" />
    <div className="mt-4 space-y-3 px-2.5">
      <div className="h-5 w-3/4 rounded bg-slate-200/70" />
      <div className="h-4 w-1/3 rounded bg-slate-200/70" />
      <div className="h-3 w-1/4 rounded bg-slate-200/70" />
    </div>
  </div>
)
