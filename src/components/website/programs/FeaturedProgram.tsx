import type { ReactNode } from 'react'
import clsx from 'clsx'
import { PillButton } from '@/components/website/PillButton'
import { Reveal } from '@/components/website/Reveal'
import { SheetAvatar } from './SheetAvatar'
import { formatShortDate, priceText, resolvePrice, type ProgramCourse } from './programData'
import { publicAssetUrl } from '@/utils/assets'
import { richTextExcerpt } from '@/lib/richText'

// "Featured" panel on the Programs page: the most popular course on a blue silk photo, with
// floating widgets for its next start date, cohort size and price.

const Widget = ({ children, className, delay }: { children: ReactNode; className?: string; delay: number }) => (
  <Reveal delay={delay} className={clsx('xl:absolute', className)}>
    <div className="flex flex-col gap-2 rounded-[22px] bg-white/95 px-[18px] py-4 shadow-[0_18px_40px_-20px_rgba(15,23,42,0.45)] backdrop-blur transition-transform duration-300 hover:-translate-y-1">
      {children}
    </div>
  </Reveal>
)

export const FeaturedProgram = ({ course }: { course: ProgramCourse }) => {
  const price = resolvePrice(course)
  const start = formatShortDate(course.start_date)
  const learners = course.enrollment_count ?? 0
  const instalment = price && price.amount > 0 ? new Intl.NumberFormat(undefined, { maximumFractionDigits: 2 }).format(price.amount / 4) : null

  return (
    <Reveal className="group relative flex min-h-[400px] flex-col gap-3.5 overflow-hidden rounded-[32px] px-6 py-8 sm:px-10 sm:py-9">
      <img
        src={publicAssetUrl('/website/programs/featured-panel.jpg')}
        alt=""
        className="pointer-events-none absolute inset-0 size-full object-cover transition-transform duration-[1200ms] ease-out group-hover:scale-105"
      />
      <span className="absolute inset-0 bg-[#172554] opacity-[0.28]" aria-hidden="true" />

      <p className="relative font-portal text-[12px] font-semibold tracking-[0.14em] text-white">MOST POPULAR</p>
      <h2 className="relative max-w-[640px] font-portal text-[38px] font-light leading-[1.1] tracking-[-0.02em] text-white sm:text-[56px]">{course.title}</h2>
      {(course.short_description || richTextExcerpt(course.description)) && (
        <p className="relative max-w-[460px] font-portal text-[17px] leading-[1.5] text-white">{course.short_description || richTextExcerpt(course.description)}</p>
      )}

      <div className="relative mt-2 flex flex-wrap gap-3 xl:static xl:mt-0">
        {start && (
          <Widget delay={120} className="w-[220px] xl:right-[332px] xl:top-[60px]">
            <p className="font-portal text-[12px] font-semibold text-slate-600">Next start</p>
            <p className="font-portal text-[22px] font-bold text-slate-900">{start}</p>
          </Widget>
        )}
        {learners > 0 && (
          <Widget delay={200} className="w-[220px] xl:right-[102px] xl:top-[40px] xl:w-[200px]">
            <div className="flex">
              {(['akosua', 'kofi', 'nana', 'elikem'] as const).map((person) => (
                <SheetAvatar key={person} person={person} className="-mr-2 size-[30px] ring-2 ring-white last:mr-0" />
              ))}
            </div>
            <p className="font-portal text-[12px] text-slate-600">
              {learners} {learners === 1 ? 'learner' : 'learners'} enrolled
            </p>
          </Widget>
        )}
        {(price || course.is_free) && (
          <Widget delay={280} className="w-[240px] xl:right-[172px] xl:top-[220px]">
            <p className="font-portal text-[12px] font-semibold text-slate-600">Price</p>
            <p className="flex items-baseline gap-2">
              <span className="font-portal text-[26px] font-bold text-slate-900">{priceText(course)}</span>
              {instalment && <span className="font-portal text-[13px] text-blue-600">or 4 x {instalment}</span>}
            </p>
          </Widget>
        )}
      </div>

      <span className="flex-1" />
      {course.slug && (
        <div className="relative mt-4">
          <PillButton to={`/courses/${course.slug}`} label="See the course" tone="light" className="border border-slate-300" />
        </div>
      )}
    </Reveal>
  )
}
