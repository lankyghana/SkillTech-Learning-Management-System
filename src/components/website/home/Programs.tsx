import { Link } from 'react-router-dom'
import clsx from 'clsx'
import { numberWord } from '../programs/programData'
import type { HomeProgram } from './useHomePrograms'
import { ArrowIcon, PillButton } from '../PillButton'
import { Reveal } from '../Reveal'
import { Accent, SectionTitle } from '../SectionTitle'
import { FlipHint } from '../FlipHint'
import { HorizontalScroll } from '../HorizontalScroll'
import { useTapToFlip } from '../useTapToFlip'
import { publicAssetUrl } from '@/utils/assets'

// Home programme sections: the endless track-name marquee (Figma 156:190) and the flip cards
// (156:212). The cards slide sideways as you scroll down, and each one turns over on hover, keyboard
// focus or (on touch screens) a tap to show what you get.
//
// The tracks come from useHomePrograms: the published courses, so a new course shows up without a release.

const PERKS = ['Live classes every Thursday', 'A mentor who checks in weekly', 'Pay in instalments, no stress']

export const ProgramMarquee = ({ programs }: { programs: HomeProgram[] }) => {
  if (programs.length === 0) return null

  // Repeat the names until one pass is wider than a big screen, so sliding by half never shows a gap.
  const names = Array.from({ length: Math.max(1, Math.ceil(8 / programs.length)) }).flatMap(() => programs)

  // The row is drawn twice so sliding it left by half loops without a seam.
  const row = (copy: number) =>
    names.map((p, i) => (
      <span key={`${copy}-${i}`} className="flex shrink-0 items-center gap-10 pr-10">
        <span className={clsx('whitespace-nowrap', i % 2 === 1 ? 'italic text-blue-600' : 'text-slate-900')}>{p.name}</span>
        <img src={publicAssetUrl('/website/star.svg')} alt="" aria-hidden="true" className="size-[26px] shrink-0 sm:size-[34px]" />
      </span>
    ))

  return (
    <section aria-label="Our programmes" className="overflow-hidden border-y border-slate-100 py-6">
      <p className="sr-only">{programs.map((p) => p.name).join(', ')}</p>
      <div aria-hidden="true" className="site-marquee flex w-max font-portal text-[38px] font-light leading-[1.6] tracking-[-0.02em] sm:text-[58px]">
        {row(0)}
        {row(1)}
      </div>
    </section>
  )
}

const FlipCard = ({ program, index }: { program: HomeProgram; index: number }) => {
  const tap = useTapToFlip<HTMLAnchorElement>()
  return (
  <Reveal delay={index * 90} className={clsx('site-flip h-[330px] w-[280px] shrink-0 sm:h-[360px] sm:w-[340px]', tap.flipped && 'is-flipped')}>
    <Link
      ref={tap.ref}
      onClick={tap.onClick}
      to={program.to}
      aria-label={`${program.name}, ${program.price}${program.duration ? ` for ${program.duration}` : ''}. Live classes every Thursday, a weekly mentor, pay in instalments.`}
      className="site-flip-inner relative block size-full rounded-[28px] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-600 focus-visible:ring-offset-4"
    >
      {/* Front */}
      <span className="site-flip-face absolute inset-0 flex flex-col rounded-[28px] bg-white p-[10px] shadow-[0_1px_2px_rgba(15,23,42,0.06)]">
        <img src={program.image} alt="" className="h-[170px] w-full rounded-[20px] object-cover" />
        <span className="flex flex-1 items-end justify-between gap-2 px-2.5 pb-2.5">
          <span className="flex flex-col gap-1">
            <span className="font-portal text-[19px] font-semibold leading-tight text-slate-900">{program.name}</span>
            <span className="font-portal text-[17px] font-bold text-slate-900">
              {program.price}
              {program.duration && <span className="text-[13px] font-normal text-slate-600"> / {program.duration}</span>}
            </span>
          </span>
          <span className="flex size-10 shrink-0 items-center justify-center rounded-full bg-slate-50 text-[#172554]">
            <ArrowIcon />
          </span>
        </span>
      </span>

      {/* Back */}
      <span className="site-flip-face site-flip-back absolute inset-0 flex flex-col rounded-[28px] bg-[#172554] p-6 text-white">
        <span className="font-portal-mono text-[11px] font-medium tracking-[0.08em] text-blue-100">WHAT YOU GET</span>
        <span className="mt-2 font-portal text-[22px] font-bold leading-tight">{program.name}</span>
        <span className="mt-3 flex flex-col gap-1.5">
          {PERKS.map((perk) => (
            <span key={perk} className="flex items-start gap-2 font-portal text-[14px] leading-snug text-white/90">
              <span aria-hidden="true" className="mt-[7px] size-1.5 shrink-0 rounded-full bg-blue-100" />
              {perk}
            </span>
          ))}
        </span>
        <span className="mt-auto flex items-end justify-between border-t border-white/20 pt-3">
          <span className="flex flex-col">
            <span className="font-portal-mono text-[20px] font-medium">{program.price}</span>
            {program.duration && <span className="font-portal text-[13px] text-blue-100">{program.duration}</span>}
          </span>
          <img src={publicAssetUrl('/website/flip-back-arrow.svg')} alt="" aria-hidden="true" className="size-12" />
        </span>
      </span>
    </Link>
  </Reveal>
  )
}

const CardSkeleton = () => (
  <div aria-hidden="true" className="h-[330px] w-[280px] shrink-0 animate-pulse rounded-[28px] bg-white p-[10px] sm:h-[360px] sm:w-[340px]">
    <div className="h-[170px] rounded-[20px] bg-slate-200/70" />
    <div className="mt-6 space-y-3 px-2.5">
      <div className="h-5 w-3/4 rounded bg-slate-200/70" />
      <div className="h-4 w-1/3 rounded bg-slate-200/70" />
    </div>
  </div>
)

export const ProgramCards = ({ programs, loading }: { programs: HomeProgram[]; loading: boolean }) => {
  if (!loading && programs.length === 0) return null
  const count = programs.length

  return (
    <section aria-labelledby="home-programs-title" className="bg-slate-50">
      {/* Remounted once the courses arrive so the sideways travel is measured against the real row. */}
      <HorizontalScroll
        key={loading ? 'loading' : 'ready'}
        trackClassName="px-5 sm:px-10 lg:px-16"
        header={
          <div className="mx-auto mb-10 flex w-full max-w-[1440px] flex-col gap-6 px-5 sm:flex-row sm:items-end sm:justify-between sm:px-10 lg:px-16">
            <Reveal>
              <SectionTitle eyebrow="PROGRAMS">
                <span id="home-programs-title">
                  {loading || count > 12 ? 'Our tracks' : count === 1 ? 'One track' : `${numberWord(count)[0].toUpperCase()}${numberWord(count).slice(1)} tracks`},{' '}
                  one <Accent>weekly rhythm</Accent>
                </span>
              </SectionTitle>
            </Reveal>
            <Reveal delay={120} className="flex flex-col items-start gap-3 sm:items-end">
              <FlipHint className="rotate-2" />
              <PillButton to="/courses" label="All programs" tone="light" className="border border-slate-300" />
            </Reveal>
          </div>
        }
      >
        {loading
          ? Array.from({ length: 5 }).map((_, i) => <CardSkeleton key={i} />)
          : programs.map((program, i) => <FlipCard key={program.key} program={program} index={i} />)}
      </HorizontalScroll>
    </section>
  )
}
