import { useState } from 'react'
import { useAuth } from '@/hooks/useAuth'
import { portalHomeFor } from '@/lib/portalRouting'
import { AccordionItem } from '../info/Accordion'
import { PillButton } from '../PillButton'
import { Reveal } from '../Reveal'
import { Eyebrow } from '../SectionTitle'
import { publicAssetUrl } from '@/utils/assets'

// Home FAQ (Figma 156:364): four questions, one open at a time, using the shared
// "Website / FAQ item" row. Then the closing call to action on the blue waves (156:398).

const QUESTIONS = [
  { q: 'When does the next cohort start?', a: 'Monday 11 January. Enrolment closes on Friday 8 January.' },
  { q: 'When are live classes held?', a: 'Tuesday and Thursday evenings, 18:00 to 19:30, with recordings up within 24 hours.' },
  { q: 'What if I miss a class?', a: 'Watch the recording and bring questions to the Friday mentor check-in.' },
  { q: 'Can I pay in installments?', a: 'Yes. Four parts, with a 7-day grace period on each one.' },
]

export const HomeFaq = () => {
  const [open, setOpen] = useState<number | null>(0)

  return (
    <section aria-labelledby="home-faq-title" className="bg-slate-50 py-16 lg:py-24">
      <div className="mx-auto flex w-full max-w-[1440px] flex-col gap-10 px-5 sm:px-10 lg:flex-row lg:gap-20 lg:px-16">
        <Reveal className="flex flex-col gap-3 lg:w-[420px] lg:shrink-0">
          <Eyebrow>QUESTIONS</Eyebrow>
          <h2 id="home-faq-title" className="font-portal text-[38px] font-light leading-[1.1] tracking-[-0.02em] text-slate-900 sm:text-[48px]">
            Answers before you apply
          </h2>
          <p className="font-portal text-[15px] text-slate-600">
            Still unsure?{' '}
            <a href="mailto:support@skilltechcohort.com" className="text-slate-900 underline decoration-slate-300 underline-offset-4 hover:decoration-blue-600">
              support@skilltechcohort.com
            </a>
          </p>
        </Reveal>
        <Reveal delay={120} className="flex-1">
          {QUESTIONS.map((item, i) => (
            <AccordionItem key={item.q} question={item.q} answer={item.a} open={open === i} onToggle={() => setOpen(open === i ? null : i)} />
          ))}
        </Reveal>
      </div>
    </section>
  )
}

export const HomeCta = () => {
  const { user } = useAuth()

  return (
    <section aria-labelledby="home-cta-title" className="mx-auto w-full max-w-[1440px] px-5 py-16 sm:px-10 lg:px-16 lg:py-24">
      <Reveal className="group relative flex flex-col gap-8 overflow-hidden rounded-[36px] p-8 sm:p-12 lg:flex-row lg:items-end lg:gap-10 lg:p-16">
        <img src={publicAssetUrl('/website/blue-waves.jpg')} alt="" className="absolute inset-0 size-full object-cover transition-transform duration-[2000ms] ease-out group-hover:scale-105 motion-reduce:transition-none" />
        <div className="relative flex flex-1 flex-col gap-3.5 text-white">
          <p className="font-portal text-[12px] font-semibold tracking-[0.14em]">COHORT 07</p>
          <h2 id="home-cta-title" className="font-portal text-white text-[40px] font-light leading-[1.1] tracking-[-0.02em] sm:text-[60px]">
            Starts Monday <em className="italic text-blue-100">11 January</em>
          </h2>
          <p className="font-portal text-[17px]">Enrolment closes Friday 8 January.</p>
        </div>
        <div className="relative">
          {user ? <PillButton to={portalHomeFor(user.role) ?? '/'} label="Go to my portal" tone="light" /> : <PillButton to="/register" label="Join a cohort" tone="light" />}
        </div>
      </Reveal>
    </section>
  )
}
