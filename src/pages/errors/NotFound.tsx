import { Reveal } from '@/components/website/Reveal'
import { Accent, Eyebrow } from '@/components/website/SectionTitle'
import { PillButton } from '@/components/website/PillButton'
import { Container } from '@/components/website/info/InfoShared'

// "Website / 404" (Figma 159:1031): copy and two pill links beside a big "4 0 4" whose zero is
// a capsule cut from the blue silk photo.

export const NotFound = () => {
  return (
    <div className="bg-white font-portal">
      <Container className="flex flex-col-reverse items-center gap-10 pb-16 pt-10 lg:min-h-[640px] lg:flex-row lg:gap-12">
        <Reveal className="flex w-full flex-col items-start gap-5 lg:w-[520px] lg:shrink-0">
          <Eyebrow>Page not found</Eyebrow>
          <h1 className="font-portal text-[48px] font-light leading-[1.05] tracking-[-0.03em] text-slate-900 sm:text-[64px] lg:text-[72px]">
            This page
            <br />
            <Accent>skipped</Accent> class
          </h1>
          <p className="max-w-[460px] text-[17px] leading-[1.55] text-slate-600">The link may be old, or the page has moved. Everything else is right where you left it.</p>
          <div className="flex flex-wrap gap-3">
            <PillButton to="/" label="Back to home" />
            <PillButton to="/courses" label="Browse programs" tone="light" className="border border-slate-300" />
          </div>
        </Reveal>

        <Reveal delay={120} className="flex flex-1 items-center justify-center">
          <p className="flex items-center gap-3 font-light leading-none text-[#172554] sm:gap-[18px]">
            <span className="sr-only">404</span>
            <span aria-hidden="true" className="text-[150px] sm:text-[220px] xl:text-[300px]">
              4
            </span>
            <span
              aria-hidden="true"
              className="h-[165px] w-[100px] animate-[notfound-float_6s_ease-in-out_infinite] rounded-full bg-[url('/website/info/panel-cohorts.jpg')] bg-cover bg-center motion-reduce:animate-none sm:h-[242px] sm:w-[147px] xl:h-[330px] xl:w-[200px]"
            />
            <span aria-hidden="true" className="text-[150px] sm:text-[220px] xl:text-[300px]">
              4
            </span>
          </p>
        </Reveal>
      </Container>
      <style>{'@keyframes notfound-float{0%,100%{transform:translateY(0)}50%{transform:translateY(-10px)}}'}</style>
    </div>
  )
}
