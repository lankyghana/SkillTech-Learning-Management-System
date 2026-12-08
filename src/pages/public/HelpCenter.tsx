import { useMemo, useRef, useState, type FormEvent } from 'react'
import clsx from 'clsx'
import { Reveal } from '@/components/website/Reveal'
import { Accent } from '@/components/website/SectionTitle'
import { AccordionItem } from '@/components/website/info/Accordion'
import { Container, PillAnchor, PillSubmit } from '@/components/website/info/InfoShared'
import { HELP_TOPICS, QUICK_SEARCHES, SUPPORT_EMAIL, TOP_QUESTIONS, matchesQuery } from '@/components/website/info/helpData'
import { publicAssetUrl } from '@/utils/assets'

// "Website / Help center" (Figma 159:731): search hero, four topic cards, top questions, contact.

export const HelpCenter = () => {
  const [query, setQuery] = useState('')
  const [openTopic, setOpenTopic] = useState<string | null>(null)
  const [openTop, setOpenTop] = useState<number | null>(0)
  const topicsRef = useRef<HTMLElement>(null)

  const topics = useMemo(
    () => HELP_TOPICS.map((topic) => ({ ...topic, questions: topic.questions.filter((q) => matchesQuery(q, query)) })).filter((topic) => topic.questions.length > 0),
    [query]
  )
  const searching = query.trim().length > 0

  const showResults = () => topicsRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' })

  const onSubmit = (event: FormEvent) => {
    event.preventDefault()
    showResults()
  }

  return (
    <div className="bg-white font-portal">
      {/* Hero with search */}
      <Container className="pb-12 pt-4 lg:pb-16">
        <Reveal>
          <div className="relative flex flex-col items-center gap-[22px] overflow-hidden rounded-[28px] px-5 py-12 text-center sm:rounded-[36px] sm:p-16">
            <img src={publicAssetUrl('/website/info/panel-cohorts.jpg')} alt="" className="absolute inset-0 size-full object-cover" />
            <p className="relative font-portal-mono text-[12px] font-medium uppercase tracking-[0.14em] text-white">Help center</p>
            <h1 className="font-portal relative text-[44px] font-light leading-[1.1] tracking-[-0.03em] text-white sm:text-[60px] lg:text-[72px]">How can we help?</h1>
            <form role="search" onSubmit={onSubmit} className="relative flex w-full max-w-[760px] items-center gap-3.5 rounded-full bg-white py-2 pl-5 pr-2 shadow-[0_24px_50px_-30px_rgba(23,37,84,0.7)] sm:pl-6">
              <img src={publicAssetUrl('/website/info/icon-search.svg')} alt="" width={22} height={22} className="shrink-0" />
              <label htmlFor="help-search" className="sr-only">
                Search help articles
              </label>
              <input
                id="help-search"
                type="search"
                value={query}
                onChange={(event) => setQuery(event.target.value)}
                placeholder="Search payments, enrolment, classes"
                className="min-w-0 flex-1 bg-transparent py-3 text-[16px] text-slate-900 placeholder:text-slate-600 focus:outline-none sm:text-[17px]"
              />
              <PillSubmit label="Search" className="hidden sm:inline-flex" />
            </form>
            <div className="relative flex flex-wrap justify-center gap-2">
              {QUICK_SEARCHES.map((chip) => (
                <button
                  key={chip.label}
                  type="button"
                  onClick={() => {
                    setQuery(chip.query)
                    showResults()
                  }}
                  className={clsx(
                    'rounded-full px-3.5 py-2 text-[14px] font-semibold text-white backdrop-blur-sm transition-colors duration-200 hover:bg-white/35 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white motion-reduce:transition-none',
                    query === chip.query ? 'bg-white/40' : 'bg-white/20'
                  )}
                >
                  {chip.label}
                </button>
              ))}
            </div>
          </div>
        </Reveal>
      </Container>

      {/* Topics */}
      <section ref={topicsRef} aria-label="Help topics" className="scroll-mt-28">
        <Container className="pb-16 lg:pb-20">
          {searching && (
            <div className="mb-4 flex flex-wrap items-center justify-between gap-3" aria-live="polite">
              <p className="text-[15px] text-slate-600">
                {topics.length > 0 ? (
                  <>
                    Showing answers for <span className="font-semibold text-slate-900">“{query.trim()}”</span>
                  </>
                ) : (
                  <>
                    No answers match <span className="font-semibold text-slate-900">“{query.trim()}”</span>. Try another word or email us.
                  </>
                )}
              </p>
              <button type="button" onClick={() => setQuery('')} className="text-[14px] font-semibold text-blue-600 hover:underline">
                Clear search
              </button>
            </div>
          )}
          <div className="grid gap-3.5 md:grid-cols-2">
            {topics.map((topic, index) => (
              <Reveal key={topic.title} delay={index * 80} className="h-full">
                <div className="flex h-full flex-col gap-3.5 rounded-[30px] bg-slate-50 px-5 py-6 transition-[transform,box-shadow] duration-300 hover:-translate-y-1 hover:shadow-[0_22px_44px_-30px_rgba(15,23,42,0.35)] motion-reduce:transition-none motion-reduce:hover:translate-y-0 sm:px-[30px] sm:py-7">
                  <div className="flex items-center gap-3.5">
                    <span className={clsx('flex size-[52px] shrink-0 items-center justify-center rounded-2xl', topic.tint)}>
                      <img src={publicAssetUrl(`/website/info/${topic.icon}`)} alt="" width={26} height={26} />
                    </span>
                    <h2 className="font-portal text-[22px] font-semibold tracking-[-0.01em] text-slate-900 sm:text-[24px]">{topic.title}</h2>
                  </div>
                  <div className="-mb-3">
                    {topic.questions.map((item) => {
                      const key = `${topic.title}:${item.question}`
                      return (
                        <AccordionItem
                          key={key}
                          size="compact"
                          question={item.question}
                          answer={item.answer}
                          open={openTopic === key}
                          onToggle={() => setOpenTopic(openTopic === key ? null : key)}
                        />
                      )
                    })}
                  </div>
                </div>
              </Reveal>
            ))}
          </div>
        </Container>
      </section>

      {/* Top questions */}
      <section className="bg-slate-50 py-16 lg:py-20">
        <Container className="flex flex-col gap-8 lg:flex-row lg:gap-20">
          <Reveal className="lg:w-[380px] lg:shrink-0">
            <h2 className="font-portal text-[36px] font-light leading-[1.15] tracking-[-0.02em] text-slate-900 sm:text-[44px]">
              Asked <Accent>this week</Accent>
            </h2>
          </Reveal>
          <Reveal delay={80} className="flex-1">
            {TOP_QUESTIONS.map((item, index) => (
              <AccordionItem key={item.question} question={item.question} answer={item.answer} open={openTop === index} onToggle={() => setOpenTop(openTop === index ? null : index)} />
            ))}
          </Reveal>
        </Container>
      </section>

      {/* Contact */}
      <Container className="py-16 lg:py-20">
        <Reveal>
          <div className="relative flex flex-col items-start gap-8 overflow-hidden rounded-[28px] px-7 py-10 sm:rounded-[36px] sm:px-14 sm:py-12 lg:flex-row lg:items-center lg:gap-10">
            <img src={publicAssetUrl('/website/info/panel-progress.jpg')} alt="" className="absolute inset-0 size-full object-cover" />
            <div className="relative flex flex-1 flex-col gap-3">
              <h2 className="font-portal text-[34px] font-light leading-[1.15] tracking-[-0.02em] text-white sm:text-[44px]">Still need a person?</h2>
              <a href={`mailto:${SUPPORT_EMAIL}`} className="flex items-center gap-2.5 font-portal-mono text-[15px] font-medium text-white hover:underline sm:text-[16px]">
                <img src={publicAssetUrl('/website/info/icon-mail.svg')} alt="" width={20} height={20} />
                <span className="break-all">{SUPPORT_EMAIL}</span>
              </a>
              <p className="text-[15px] text-white/75">We reply within one working day.</p>
            </div>
            <PillAnchor href={`mailto:${SUPPORT_EMAIL}`} label="Email support" className="relative" />
          </div>
        </Reveal>
      </Container>
    </div>
  )
}
