import { useState } from 'react'
import clsx from 'clsx'
import { Reveal } from '../Reveal'
import { Accent, SectionTitle } from '../SectionTitle'
import { publicAssetUrl } from '@/utils/assets'

// "How it runs" (Figma 156:281): four module cards over sixteen weeks. The active card wears the
// blue photo with white type; hover, focus or tap another to move it there. The four little bars
// show how far through the course each module sits.

const MODULES = [
  { n: '01', weeks: 'Weeks 1 to 4', title: 'Resume and portfolio', text: 'Templates and resources to show your work.' },
  { n: '02', weeks: 'Weeks 5 to 8', title: 'Jobs and referrals', text: 'Find openings and reach out the right way.' },
  { n: '03', weeks: 'Weeks 9 to 13', title: 'Technical interviews', text: 'Practice rounds until problem solving feels calm.' },
  { n: '04', weeks: 'Weeks 14 to 16', title: 'Offers and negotiation', text: 'Compare offers and ask for what you are worth.' },
]

export const SixteenWeeks = () => {
  const [active, setActive] = useState(0)

  return (
    <section id="how-it-works" aria-labelledby="home-weeks-title" className="scroll-mt-24 py-16 lg:py-24">
      <div className="mx-auto w-full max-w-[1440px] px-5 sm:px-10 lg:px-16">
        <Reveal>
          <SectionTitle eyebrow="HOW IT RUNS">
            <span id="home-weeks-title">
              Sixteen weeks, <Accent>four modules</Accent>
            </span>
          </SectionTitle>
        </Reveal>

        <div className="mt-10 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
          {MODULES.map((m, i) => {
            const on = i === active
            return (
              <Reveal key={m.n} delay={i * 90}>
                <button
                  type="button"
                  aria-pressed={on}
                  onMouseEnter={() => setActive(i)}
                  onFocus={() => setActive(i)}
                  onClick={() => setActive(i)}
                  className={clsx(
                    'relative flex h-full min-h-[300px] w-full flex-col overflow-hidden rounded-[28px] p-[26px] text-left transition-[background-color,transform,box-shadow] duration-500 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-600 focus-visible:ring-offset-4 motion-reduce:transition-none',
                    on ? '-translate-y-1 bg-[#172554] shadow-[0_30px_50px_-30px_rgba(23,37,84,0.8)]' : 'bg-slate-50 hover:bg-slate-100'
                  )}
                >
                  <img
                    src={publicAssetUrl('/website/panel-graduates.jpg')}
                    alt=""
                    className={clsx('absolute inset-0 size-full object-cover transition-opacity duration-500 motion-reduce:transition-none', on ? 'opacity-100' : 'opacity-0')}
                  />
                  <span className="relative flex flex-1 flex-col">
                    <span className={clsx('font-portal text-[56px] font-light leading-none transition-colors duration-500', on ? 'text-white' : 'text-slate-300')}>{m.n}</span>
                    <span className={clsx('mt-3 font-portal-mono text-[12px] font-medium uppercase tracking-[0.06em]', on ? 'text-blue-100' : 'text-slate-600')}>{m.weeks}</span>
                    <span className="mt-3 flex gap-1.5" aria-hidden="true">
                      {MODULES.map((_, b) => (
                        <span
                          key={b}
                          className={clsx(
                            'h-1.5 flex-1 rounded-full transition-colors duration-500',
                            b <= i ? (on ? 'bg-white' : 'bg-blue-600') : on ? 'bg-white/25' : 'bg-slate-200'
                          )}
                        />
                      ))}
                    </span>
                    <span className={clsx('mt-auto pt-10 font-portal text-[22px] font-semibold leading-tight', on ? 'text-white' : 'text-slate-900')}>{m.title}</span>
                    <span className={clsx('mt-2 font-portal text-[15px] leading-[1.5]', on ? 'text-white/85' : 'text-slate-600')}>{m.text}</span>
                  </span>
                </button>
              </Reveal>
            )
          })}
        </div>
      </div>
    </section>
  )
}
