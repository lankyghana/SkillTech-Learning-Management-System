import { useAuth } from '@/hooks/useAuth'
import { portalHomeFor } from '@/lib/portalRouting'
import { PillButton } from '../PillButton'
import { Reveal } from '../Reveal'
import { publicAssetUrl } from '@/utils/assets'

// Home hero (Figma 156:115): a quiet "Cohort 07 / Enrolling now" label, a 66px light headline whose third word
// cycles through skills / careers / confidence, the hand-drawn swoosh under "a cohort", and the
// short pitch with "Join a cohort" on the right.

const REEL = ['skills', 'careers', 'confidence', 'skills']

export const Hero = () => {
  const { user } = useAuth()

  return (
    <section aria-labelledby="home-hero-title" className="mx-auto w-full max-w-[1440px] px-5 pb-5 pt-[clamp(12px,2.5svh,40px)] sm:px-10 sm:pb-10 sm:pt-10 lg:px-16 lg:pb-6 lg:pt-[clamp(20px,4svh,56px)]">
      <Reveal>
        <p className="font-portal text-[13px] font-semibold uppercase tracking-[0.14em] text-slate-600">
          Cohort 07 <span className="mx-1.5 text-slate-300">/</span> <span className="text-blue-600">Enrolling now</span>
        </p>
      </Reveal>

      <div className="mt-6 flex flex-col gap-8 lg:flex-row lg:items-end lg:justify-between lg:gap-10">
        <Reveal delay={80}>
          <h1 id="home-hero-title" className="font-portal text-[clamp(30px,3.8svh,40px)] font-light leading-[1.2] tracking-[-0.02em] text-slate-900 sm:text-[56px] lg:text-[clamp(48px,7.5svh,66px)]">
            <span className="block">
              Build real tech{' '}
              <span className="relative inline-block h-[1.2em] w-[5.2em] overflow-hidden align-bottom">
                <span className="sr-only">skills</span>
                <span aria-hidden="true" className="site-reel absolute left-0 top-0 flex flex-col">
                  {REEL.map((word, i) => (
                    <span key={i} className="block h-[1.2em] font-light italic text-blue-600">
                      {word}
                    </span>
                  ))}
                </span>
              </span>
            </span>
            <span className="block">
              with{' '}
              <span className="relative inline-block">
                a cohort
                <img src={publicAssetUrl('/website/swoosh.svg')} alt="" aria-hidden="true" className="site-swoosh pointer-events-none absolute -bottom-[0.12em] left-[2%] h-auto w-[96%]" />
              </span>{' '}
              behind you
            </span>
          </h1>
        </Reveal>

        <Reveal delay={200} className="flex max-w-[380px] flex-col items-start gap-6 lg:pb-2">
          <p className="font-portal text-[16px] leading-[1.6] text-slate-600 lg:text-[15px]">
            Live classes, real projects and mentors who know your name. In Accra and online, and you can pay in four parts.
          </p>
          {user ? <PillButton to={portalHomeFor(user.role) ?? '/'} label="Go to my portal" /> : <PillButton to="/register" label="Join a cohort" />}
        </Reveal>
      </div>
    </section>
  )
}
