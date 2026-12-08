import { Link } from 'react-router-dom'
import clsx from 'clsx'
import { ArrowIcon, PillButton } from '../PillButton'
import { Reveal } from '../Reveal'
import { Accent, SectionTitle } from '../SectionTitle'
import { FlipHint } from '../FlipHint'
import { HorizontalScroll } from '../HorizontalScroll'
import { useTapToFlip } from '../useTapToFlip'
import { publicAssetUrl } from '@/utils/assets'

// Home programme sections: the endless track-name marquee (Figma 156:190) and the five
// flip cards (156:212). The cards slide sideways as you scroll down, and each one turns over on
// hover, keyboard focus or (on touch screens) a tap to show what you get.

const HOME_PROGRAMS = [
  { name: 'Web Development', price: 'GHS 600', duration: '2 months', image: publicAssetUrl('/website/program-web-development.jpg') },
  { name: 'UI/UX Design', price: 'GHS 500', duration: '2 months', image: publicAssetUrl('/website/program-uiux-design.jpg') },
  { name: 'Python Programming', price: 'GHS 500', duration: '2 months', image: publicAssetUrl('/website/program-python.jpg') },
  { name: 'Backend Development', price: 'GHS 500', duration: '7 weeks', image: publicAssetUrl('/website/program-backend.jpg') },
  { name: 'Virtual Assistant', price: 'GHS 200', duration: '2 months', image: publicAssetUrl('/website/program-virtual-assistant.jpg') },
]

const PERKS = ['Live classes every Thursday', 'A mentor who checks in weekly', 'Pay in instalments, no stress']

const programLink = (name: string) => `/courses?search=${encodeURIComponent(name)}`

export const ProgramMarquee = () => {
  // The row is drawn twice so sliding it left by half loops without a seam.
  const row = (copy: number) =>
    HOME_PROGRAMS.map((p, i) => (
    <span key={`${copy}-${p.name}`} className="flex shrink-0 items-center gap-10 pr-10">
      <span className={clsx('whitespace-nowrap', i % 2 === 1 ? 'italic text-blue-600' : 'text-slate-900')}>{p.name}</span>
      <img src={publicAssetUrl('/website/star.svg')} alt="" aria-hidden="true" className="size-[26px] shrink-0 sm:size-[34px]" />
    </span>
  ))

  return (
    <section aria-label="Our programmes" className="overflow-hidden border-y border-slate-100 py-6">
      <p className="sr-only">{HOME_PROGRAMS.map((p) => p.name).join(', ')}</p>
      <div aria-hidden="true" className="site-marquee flex w-max font-portal text-[38px] font-light leading-[1.6] tracking-[-0.02em] sm:text-[58px]">
        {row(0)}
        {row(1)}
      </div>
    </section>
  )
}

const FlipCard = ({ program, index }: { program: (typeof HOME_PROGRAMS)[number]; index: number }) => {
  const tap = useTapToFlip<HTMLAnchorElement>()
  return (
  <Reveal delay={index * 90} className={clsx('site-flip h-[330px] w-[280px] shrink-0 sm:h-[360px] sm:w-[340px]', tap.flipped && 'is-flipped')}>
    <Link
      ref={tap.ref}
      onClick={tap.onClick}
      to={programLink(program.name)}
      aria-label={`${program.name}, ${program.price} for ${program.duration}. Live classes every Thursday, a weekly mentor, pay in instalments.`}
      className="site-flip-inner relative block size-full rounded-[28px] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-600 focus-visible:ring-offset-4"
    >
      {/* Front */}
      <span className="site-flip-face absolute inset-0 flex flex-col rounded-[28px] bg-white p-[10px] shadow-[0_1px_2px_rgba(15,23,42,0.06)]">
        <img src={program.image} alt="" className="h-[170px] w-full rounded-[20px] object-cover" />
        <span className="flex flex-1 items-end justify-between gap-2 px-2.5 pb-2.5">
          <span className="flex flex-col gap-1">
            <span className="font-portal text-[19px] font-semibold leading-tight text-slate-900">{program.name}</span>
            <span className="font-portal text-[17px] font-bold text-slate-900">
              {program.price} <span className="text-[13px] font-normal text-slate-600">/ {program.duration}</span>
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
            <span className="font-portal text-[13px] text-blue-100">{program.duration}</span>
          </span>
          <img src={publicAssetUrl('/website/flip-back-arrow.svg')} alt="" aria-hidden="true" className="size-12" />
        </span>
      </span>
    </Link>
  </Reveal>
  )
}

export const ProgramCards = () => (
  <section aria-labelledby="home-programs-title" className="bg-slate-50">
    <HorizontalScroll
      trackClassName="px-5 sm:px-10 lg:px-16"
      header={
        <div className="mx-auto mb-10 flex w-full max-w-[1440px] flex-col gap-6 px-5 sm:flex-row sm:items-end sm:justify-between sm:px-10 lg:px-16">
          <Reveal>
            <SectionTitle eyebrow="PROGRAMS">
              <span id="home-programs-title">
                Five tracks, one <Accent>weekly rhythm</Accent>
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
      {HOME_PROGRAMS.map((program, i) => (
        <FlipCard key={program.name} program={program} index={i} />
      ))}
    </HorizontalScroll>
  </section>
)
