import clsx from 'clsx'
import { Reveal } from '@/components/website/Reveal'
import { Accent, Eyebrow, SectionTitle } from '@/components/website/SectionTitle'
import { Container, PageTitle } from '@/components/website/info/InfoShared'
import { PillButton } from '@/components/website/PillButton'
import { publicAssetUrl } from '@/utils/assets'

// "Website / About" (Figma 159:590): hero, photo with stat widgets, four panels, team, CTA.

const STATS = [
  { label: 'Seats per cohort', value: '5,000', position: 'sm:left-10 sm:bottom-[92px]' },
  { label: 'Start to certificate', value: '4 months', position: 'sm:left-[290px] sm:bottom-[22px]' },
  { label: 'Mentor check-ins', value: 'Every Friday', position: 'sm:right-8 sm:top-10', small: true },
]

type Panel = { title: string; body: string; icon: string; image?: string; overlay?: string }

const PANELS: Panel[] = [
  { title: 'Cohorts with start dates', body: 'Everyone starts and finishes together, on the same weekly plan.', icon: 'icon-users.svg', image: 'panel-cohorts.jpg', overlay: 'opacity-10' },
  { title: 'Concierge onboarding', body: 'We help you choose a course and finish enrolment without guesswork.', icon: 'icon-compass.svg' },
  { title: 'Live facilitation', body: 'Two evening classes a week with an instructor who knows you.', icon: 'icon-video.svg', image: 'panel-live.jpg', overlay: 'opacity-45' },
  { title: 'Progress you can see', body: 'Lessons, grades and payments in one calm portal.', icon: 'icon-chart.svg', image: 'panel-progress.jpg', overlay: 'opacity-15' },
]

// The avatars come from one sprite sheet; each person is a different crop of it.
const TEAM = [
  { name: 'Kwabena Asare', role: 'Lead instructor, Web', bg: 'bg-blue-100', crop: 'left-[-113.04%] top-[-5.22%]' },
  { name: 'Efua Darko', role: 'Instructor, UX Research', bg: 'bg-purple-50', crop: 'left-[-113.04%] top-[-222.61%]' },
  { name: 'Selorm Agbeko', role: 'Instructor, Careers', bg: 'bg-green-50', crop: 'left-[-221.74%] top-[-222.61%]' },
  { name: 'Adwoa Boateng', role: 'Admissions', bg: 'bg-amber-50', crop: 'left-[-221.74%] top-[-5.22%]' },
]

export const About = () => {
  return (
    <div className="bg-white font-portal">
      {/* Hero */}
      <Container className="pb-10 pt-10 lg:pb-10">
        <Reveal className="flex flex-col gap-6 lg:flex-row lg:items-end lg:gap-10">
          <div className="flex flex-1 flex-col gap-4">
            <Eyebrow>About us</Eyebrow>
            <PageTitle>
              Learning works best
              <br className="hidden sm:block" />{' '}
              when it is <Accent>live</Accent>
            </PageTitle>
          </div>
          <p className="max-w-[380px] text-[16px] leading-[1.55] text-slate-600">
            We put learners into cohorts with real start dates, two live classes a week and someone who checks in.
          </p>
        </Reveal>
      </Container>

      {/* Photo */}
      <Container className="pb-16 lg:pb-24">
        <Reveal className="relative">
          <div className="relative h-[300px] overflow-hidden rounded-[28px] sm:h-[440px] sm:rounded-[36px] lg:h-[520px]">
            <img src={publicAssetUrl('/website/info/about-photo.jpg')} alt="An instructor helping two learners at a laptop" className="absolute inset-0 size-full object-cover" />
            {STATS.map((stat) => (
              <div
                key={stat.label}
                className={clsx(
                  'absolute hidden w-[230px] flex-col gap-1.5 rounded-[22px] bg-white/95 px-[18px] py-4 shadow-[0_20px_40px_-24px_rgba(15,23,42,0.45)] sm:flex',
                  stat.small && 'w-[240px]',
                  stat.position
                )}
              >
                <span className="text-[12px] font-semibold text-slate-600">{stat.label}</span>
                <span className={clsx('font-light leading-none text-slate-900', stat.small ? 'text-[34px] tracking-[-0.02em]' : 'text-[44px] tracking-[-0.02em]')}>{stat.value}</span>
              </div>
            ))}
          </div>
          {/* On phones the widgets sit under the photo instead of on it. */}
          <div className="mt-3 grid grid-cols-2 gap-3 sm:hidden">
            {STATS.map((stat) => (
              <div key={stat.label} className="flex flex-col gap-1.5 rounded-[20px] bg-slate-50 px-4 py-3.5 last:col-span-2">
                <span className="text-[12px] font-semibold text-slate-600">{stat.label}</span>
                <span className="text-[28px] font-light leading-none tracking-[-0.02em] text-slate-900">{stat.value}</span>
              </div>
            ))}
          </div>
        </Reveal>
      </Container>

      {/* What we do */}
      <section className="bg-slate-50 py-16 lg:py-24">
        <Container className="flex flex-col gap-10">
          <Reveal>
            <SectionTitle eyebrow="What we do" className="[&_h2]:lg:text-[48px]">
              Four things, done <Accent>properly</Accent>
            </SectionTitle>
          </Reveal>
          <div className="grid gap-3.5 sm:grid-cols-2 lg:grid-cols-4">
            {PANELS.map((panel, index) => (
              <Reveal key={panel.title} delay={index * 80}>
                <article
                  className={clsx(
                    'relative flex h-[320px] flex-col gap-2.5 overflow-hidden rounded-[30px] px-[26px] py-7 transition-[transform,box-shadow] duration-300 hover:-translate-y-1.5 hover:shadow-[0_24px_48px_-28px_rgba(23,37,84,0.6)] motion-reduce:transition-none motion-reduce:hover:translate-y-0 sm:h-[380px] lg:h-[420px]',
                    panel.image ? 'text-white' : 'bg-white text-slate-900'
                  )}
                >
                  {panel.image && (
                    <>
                      <img src={publicAssetUrl(`/website/info/${panel.image}`)} alt="" className="absolute inset-0 size-full object-cover" />
                      <div className={clsx('absolute inset-0 bg-[#172554]', panel.overlay)} />
                      <div className="absolute inset-x-0 bottom-0 h-1/2 bg-gradient-to-t from-[#172554]/50 to-transparent" />
                    </>
                  )}
                  <span className={clsx('relative flex size-[52px] items-center justify-center rounded-full', panel.image ? 'bg-white/20 backdrop-blur-sm' : 'bg-blue-50')}>
                    <img src={publicAssetUrl(`/website/info/${panel.icon}`)} alt="" width={24} height={24} />
                  </span>
                  <span className="flex-1" />
                  <h3 className={clsx('relative font-portal text-[22px] font-semibold tracking-[-0.01em] xl:text-[24px]', panel.image ? 'text-white' : 'text-slate-900')}>{panel.title}</h3>
                  <p className={clsx('relative text-[15px] leading-[1.5]', panel.image ? 'text-white/85' : 'text-slate-600')}>{panel.body}</p>
                </article>
              </Reveal>
            ))}
          </div>
        </Container>
      </section>

      {/* Team */}
      <section className="py-16 lg:py-24">
        <Container className="flex flex-col gap-10">
          <Reveal>
            <SectionTitle className="[&_h2]:lg:text-[48px]">
              The people in the <Accent>room</Accent>
            </SectionTitle>
          </Reveal>
          <div className="grid grid-cols-2 gap-x-4 gap-y-8 lg:grid-cols-4">
            {TEAM.map((person, index) => (
              <Reveal key={person.name} delay={index * 80} className="group flex flex-col gap-3">
                <div className={clsx('flex h-[200px] items-end justify-center overflow-hidden rounded-[150px] sm:h-[300px]', person.bg)}>
                  <div className="relative aspect-square h-[80%] overflow-hidden rounded-full transition-transform duration-500 group-hover:-translate-y-2 motion-reduce:transition-none motion-reduce:group-hover:translate-y-0">
                    <img src={publicAssetUrl('/website/info/avatars.jpg')} alt="" className={clsx('absolute size-[434.78%] max-w-none', person.crop)} />
                  </div>
                </div>
                <div>
                  <h3 className="font-portal text-[18px] font-semibold tracking-[-0.01em] text-slate-900 sm:text-[22px]">{person.name}</h3>
                  <p className="mt-1 text-[14px] text-slate-600 sm:mt-3 sm:text-[15px]">{person.role}</p>
                </div>
              </Reveal>
            ))}
          </div>
        </Container>
      </section>

      {/* CTA */}
      <Container className="pb-16 lg:pb-24">
        <Reveal>
          <div className="relative flex flex-col items-start gap-8 overflow-hidden rounded-[28px] p-8 sm:rounded-[36px] sm:p-14 lg:flex-row lg:items-center lg:gap-10">
            <img src={publicAssetUrl('/website/info/panel-progress.jpg')} alt="" className="absolute inset-0 size-full object-cover" />
            <h2 className="font-portal relative flex-1 text-[34px] font-light leading-[1.15] tracking-[-0.02em] text-white sm:text-[48px]">
              Come learn <em className="font-light italic text-blue-100">out loud</em> with us
            </h2>
            <PillButton to="/register" label="Join a cohort" tone="light" className="relative shrink-0 border border-slate-300" />
          </div>
        </Reveal>
      </Container>
    </div>
  )
}
