import { PillButton } from '@/components/website/PillButton'
import { Reveal } from '@/components/website/Reveal'
import { SheetAvatar } from './SheetAvatar'
import { publicAssetUrl } from '@/utils/assets'

// "Advisor" call to action at the foot of the Programs page.

export const AdvisorBanner = () => (
  <Reveal className="group relative flex flex-col items-start gap-6 overflow-hidden rounded-[36px] px-6 py-10 sm:px-10 md:flex-row md:items-center md:gap-8 lg:px-14 lg:py-12">
    <img
      src={publicAssetUrl('/website/programs/advisor-bg.jpg')}
      alt=""
      loading="lazy"
      className="pointer-events-none absolute inset-0 size-full object-cover transition-transform duration-[1200ms] ease-out group-hover:scale-105"
    />
    <div className="relative flex h-[150px] w-[120px] shrink-0 flex-col items-center justify-end overflow-hidden rounded-[60px] bg-blue-600">
      <SheetAvatar person="adwoa" className="size-[120px] transition-transform duration-500 group-hover:scale-105" />
    </div>
    <div className="relative flex min-w-0 flex-1 flex-col gap-2">
      <h2 className="font-portal text-[32px] font-light leading-[1.15] tracking-[-0.02em] text-white sm:text-[40px]">Not sure which track fits?</h2>
      <p className="font-portal text-[17px] text-white/80">Adwoa from admissions will help you choose in a 15 minute call.</p>
    </div>
    <PillButton to="/help-center" label="Book a call" tone="light" className="relative shrink-0 border border-slate-300" />
  </Reveal>
)
