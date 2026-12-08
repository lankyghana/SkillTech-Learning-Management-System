import { PortalLogo } from '@/components/layouts/portal/PortalAssets'
import { Reveal } from '../Reveal'
import { publicAssetUrl } from '@/utils/assets'

// Brand strip (Figma 156:336): the logo card on the left, and two tilted student ID cards on
// the blue waves on the right. The cards fan out a little further under the pointer.

const StudentCard = ({ name, id, tone }: { name: string; id: string; tone: 'photo' | 'white' }) => (
  <div
    className={
      tone === 'photo'
        ? 'relative flex h-[200px] w-[300px] flex-col overflow-hidden rounded-[22px] px-6 py-[22px] text-white sm:h-[220px] sm:w-[360px]'
        : 'relative flex h-[200px] w-[300px] flex-col overflow-hidden rounded-[22px] bg-white px-6 py-[22px] shadow-[0_30px_60px_-30px_rgba(2,6,23,0.7)] sm:h-[220px] sm:w-[360px]'
    }
  >
    {tone === 'photo' && <img src={publicAssetUrl('/website/student-card.jpg')} alt="" className="absolute inset-0 size-full object-cover" />}
    <span className="relative flex items-center justify-between">
      <span className={tone === 'photo' ? 'font-portal text-[15px] font-bold' : 'font-portal text-[15px] font-bold text-[#172554]'}>SkillTech Cohort</span>
      <span aria-hidden="true" className={tone === 'photo' ? 'h-7 w-[38px] rounded-md bg-white/60' : 'h-7 w-[38px] rounded-md bg-blue-100'} />
    </span>
    <span className={tone === 'photo' ? 'relative mt-auto font-portal text-[20px] font-semibold' : 'relative mt-auto font-portal text-[20px] font-semibold text-slate-900'}>{name}</span>
    <span className={tone === 'photo' ? 'relative font-portal-mono text-[13px] font-medium' : 'relative font-portal-mono text-[13px] font-medium text-slate-600'}>{id}</span>
  </div>
)

export const BrandStrip = () => (
  <section aria-label="SkillTech Cohort" className="mx-auto w-full max-w-[1440px] px-5 pb-16 sm:px-10 lg:px-16 lg:pb-24">
    <div className="flex flex-col gap-4 lg:h-[420px] lg:flex-row">
      <Reveal className="flex flex-1 flex-col items-center justify-center gap-6 rounded-[32px] bg-slate-50 px-6 py-14">
        <PortalLogo className="h-[74px] w-[260px] sm:h-[97px] sm:w-[340px] lg:h-[120px] lg:w-[421px]" />
        <p className="text-center font-portal text-[18px] font-light text-slate-600 sm:text-[20px]">One cohort. One community. Live from Accra.</p>
      </Reveal>
      <Reveal delay={120} className="group relative flex min-h-[420px] flex-col items-center justify-center overflow-hidden rounded-[32px] lg:w-[560px] lg:shrink-0">
        <img src={publicAssetUrl('/website/blue-waves.jpg')} alt="" className="absolute inset-0 size-full object-cover transition-transform duration-[1500ms] ease-out group-hover:scale-105 motion-reduce:transition-none" />
        <div className="relative -mb-14 -rotate-[5deg] transition-transform duration-500 group-hover:-translate-x-4 group-hover:-translate-y-2 group-hover:-rotate-[9deg] motion-reduce:transition-none">
          <StudentCard name="Akosua Mensah" id="SKT-C07-0142" tone="photo" />
        </div>
        <div className="relative rotate-[4deg] transition-transform duration-500 group-hover:translate-x-4 group-hover:translate-y-2 group-hover:rotate-[8deg] motion-reduce:transition-none">
          <StudentCard name="Kofi Adjei" id="SKT-C07-0188" tone="white" />
        </div>
      </Reveal>
    </div>
  </section>
)
