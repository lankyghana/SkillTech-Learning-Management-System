import type { CSSProperties, ReactNode } from 'react'
import clsx from 'clsx'
import { Reveal } from '../Reveal'
import { Avatar } from './Avatar'
import { publicAssetUrl } from '@/utils/assets'

// "Learner notes" (Figma 156:357): four notes pinned to a wall, each on its own paper with tape
// or punch holes, tilted a few degrees. On wide screens they sit where the design pins them; on
// smaller screens they stack. Each one straightens and lifts under the pointer (.site-note).

const N = publicAssetUrl('/website/notes')

type NoteProps = { tilt: number; className?: string; delay: number; children: ReactNode }

const Note = ({ tilt, className, delay, children }: NoteProps) => (
  <Reveal delay={delay} className={clsx('relative xl:absolute', className)}>
    <figure className="site-note relative m-0" style={{ transform: `rotate(${tilt}deg)` } as CSSProperties}>
      {children}
    </figure>
  </Reveal>
)

const Holes = ({ count, vertical }: { count: number; vertical?: boolean }) => (
  <>
    {Array.from({ length: count }, (_, i) => (
      <img
        key={i}
        src={`${N}/note-hole.svg`}
        alt=""
        aria-hidden="true"
        className="absolute size-[10px]"
        style={vertical ? { left: -5, top: 14 + i * 24 } : { top: 14, left: 30 + i * 36 }}
      />
    ))}
  </>
)

export const LearnerNotes = () => (
  <section aria-labelledby="home-notes-title" className="overflow-hidden bg-slate-100">
    <div className="relative mx-auto w-full max-w-[1440px] px-5 py-16 sm:px-10 lg:px-16 xl:h-[680px] xl:px-0 xl:py-0">
      <Reveal className="max-w-[380px] xl:absolute xl:left-[120px] xl:top-[120px]">
        <p className="font-portal-mono text-[12px] font-medium tracking-[0.06em] text-blue-600">LEARNER NOTES</p>
        <h2 id="home-notes-title" className="mt-3 font-portal text-[38px] font-light leading-[1.12] text-slate-900 sm:text-[48px]">
          Pinned to our wall, word for word.
        </h2>
        <p className="mt-6 max-w-[340px] font-portal text-[17px] leading-[1.5] text-slate-600">Handwritten, typed, or sent at 2am. We keep every note a learner leaves us.</p>
      </Reveal>

      <div aria-hidden="true" className="pointer-events-none hidden xl:block">
        <img src={`${N}/hand-arrow.svg`} alt="" className="absolute left-[290px] top-[430px] h-[48px] w-[210px]" />
        <p className="absolute left-[150px] top-[478px] rotate-6 font-['Caveat',cursive] text-[30px] font-bold text-blue-600">no edits, promise</p>
      </div>

      <div className="mt-12 flex flex-wrap items-start justify-center gap-10 xl:mt-0 xl:block">
        {/* Abena: torn white paper with blue tape. */}
        <Note tilt={-2} delay={0} className="xl:left-[37.5%] xl:top-[100px]">
          <div className="relative h-[300px] w-[min(480px,86vw)]">
            <img src={`${N}/note-paper-abena.svg`} alt="" aria-hidden="true" className="absolute inset-0 size-full" />
            <img src={`${N}/note-tape-abena.svg`} alt="" aria-hidden="true" className="absolute left-[39%] top-[-16px] h-7 w-[110px] rotate-[4deg]" />
            <blockquote className="relative m-0 px-6 pt-12 font-portal text-[21px] font-light leading-[1.3] text-slate-900 sm:px-10 sm:text-[26px]">
              “The Thursday sessions kept me <em className="italic text-blue-600">honest</em>. I shipped three projects and got two interview calls before week twelve.”
            </blockquote>
            <figcaption className="absolute bottom-[34px] left-6 flex items-center gap-3 sm:left-10">
              <Avatar person="abena" size={44} />
              <span className="flex flex-col">
                <span className="font-portal text-[15px] font-bold text-slate-900">Abena Owusu</span>
                <span className="font-portal text-[13px] text-slate-600">Cohort 6, now a junior front-end developer</span>
              </span>
            </figcaption>
          </div>
        </Note>

        {/* Kwabena: navy card from an instructor. */}
        <Note tilt={4} delay={120} className="xl:left-[72.3%] xl:top-[80px]">
          <div className="relative h-[270px] w-[320px]">
            <img src={`${N}/note-paper-kwabena.svg`} alt="" aria-hidden="true" className="absolute inset-0 size-full" />
            <img src={`${N}/note-tape-kwabena.svg`} alt="" aria-hidden="true" className="absolute left-[110px] top-[-20px] h-7 w-24 -rotate-[5deg]" />
            <p className="relative px-8 pt-10 font-portal-mono text-[11px] font-medium text-blue-100">FROM AN INSTRUCTOR</p>
            <blockquote className="relative m-0 mt-2 px-8 font-portal text-[21px] font-light leading-[1.35] text-white">“I teach the cohort I wish I had. Small rooms, real feedback, nobody gets lost.”</blockquote>
            <figcaption className="absolute bottom-[38px] left-8 flex items-center gap-3">
              <Avatar person="kwabena" size={38} />
              <span className="flex flex-col">
                <span className="font-portal text-[14px] font-bold text-white">Kwabena Asare</span>
                <span className="font-portal text-[12px] text-blue-100">Web Development</span>
              </span>
            </figcaption>
          </div>
        </Note>

        {/* Esi: handwritten on lined notebook paper. */}
        <Note tilt={-3} delay={240} className="xl:left-[69.4%] xl:top-[370px]">
          <div className="relative h-[240px] w-[360px]">
            <img src={`${N}/note-paper-esi.svg`} alt="" aria-hidden="true" className="absolute inset-0 size-full" />
            {[62, 92, 122, 152, 182, 212].map((top) => (
              <span key={top} aria-hidden="true" className="absolute left-[14px] h-px w-[330px] bg-blue-100" style={{ top }} />
            ))}
            <span aria-hidden="true" className="absolute left-[52px] top-5 h-[212px] w-px bg-red-500/45" />
            <Holes count={9} />
            <blockquote className="relative m-0 w-[338px] pl-[66px] pt-9 font-['Caveat',cursive] text-[27px] font-bold leading-[1.11] text-[#172554]">
              Paid in three instalments and{' '}
              <span className="relative">
                never once felt behind.
                <img src={`${N}/note-underline.svg`} alt="" aria-hidden="true" className="absolute -bottom-0.5 left-0 h-[3px] w-full" />
              </span>{' '}
              The reminders actually helped!!
            </blockquote>
            <figcaption className="absolute left-[66px] top-[196px] font-['Caveat',cursive] text-[20px] font-bold text-slate-600">Esi, Cohort 5 · Virtual Assistance</figcaption>
          </div>
        </Note>

        {/* Abena's term in numbers: a blue ticket. */}
        <Note tilt={3} delay={360} className="xl:left-[39.8%] xl:top-[465px]">
          <div className="relative h-[130px] w-[280px]">
            <img src={`${N}/note-paper-ticket.svg`} alt="" aria-hidden="true" className="absolute inset-0 size-full" />
            <Holes count={5} vertical />
            <p className="relative pl-7 pt-[22px] font-portal-mono text-[11px] font-medium text-blue-100">ABENA&apos;S TERM, IN NUMBERS</p>
            <dl className="relative m-0 mt-1 flex gap-0 pl-7">
              {[
                ['3', 'projects'],
                ['2', 'interviews'],
                ['12', 'weeks'],
              ].map(([n, label]) => (
                <div key={label} className="flex w-[82px] flex-col-reverse">
                  <dt className="font-portal text-[12px] font-semibold text-blue-100">{label}</dt>
                  <dd className="m-0 font-portal-mono text-[36px] font-medium leading-tight text-white">{n}</dd>
                </div>
              ))}
            </dl>
          </div>
        </Note>
      </div>
    </div>
  </section>
)
