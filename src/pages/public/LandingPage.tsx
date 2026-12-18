import { Hero } from '@/components/website/home/Hero'
import { HeroPanels } from '@/components/website/home/HeroPanels'
import { HeroBackdrop } from '@/components/website/home/HeroBackdrop'
import { ProgramCards, ProgramMarquee } from '@/components/website/home/Programs'
import { useHomePrograms } from '@/components/website/home/useHomePrograms'
import { SixteenWeeks } from '@/components/website/home/SixteenWeeks'
import { BrandStrip } from '@/components/website/home/BrandStrip'
import { LearnerNotes } from '@/components/website/home/LearnerNotes'
import { HomeCta, HomeFaq } from '@/components/website/home/FaqAndCta'
import { StackSection } from '@/components/website/StackSection'

// The public home page, rebuilt from the Figma "10 Website / Home" frame (156:93). The nav and
// footer come from PublicLayout; each section lives in components/website/home. The programme
// cards scroll sideways as you scroll down, and the later sections stack over each other.

const LandingPage = () => {
  const { programs, loading } = useHomePrograms()
  return (
    <div className="bg-white">
      <div className="relative isolate">
        <HeroBackdrop />
        <Hero />
        <HeroPanels />
      </div>
      <ProgramMarquee programs={programs} />
      <ProgramCards programs={programs} loading={loading} />
      {/* From here each section slides up over the one before it. */}
      <StackSection layer={1} className="bg-white">
        <SixteenWeeks />
      </StackSection>
      <StackSection layer={2} cover className="bg-white pt-16 lg:pt-20">
        <BrandStrip />
      </StackSection>
      <StackSection layer={3} cover className="bg-slate-100">
        <LearnerNotes />
      </StackSection>
      <StackSection layer={4} cover className="bg-slate-50">
        <HomeFaq />
      </StackSection>
      <div className="relative z-[5] -mt-px overflow-hidden rounded-t-[32px] bg-white shadow-[0_-24px_48px_-28px_rgba(15,23,42,0.28)] sm:rounded-t-[44px]">
        <HomeCta />
      </div>
    </div>
  )
}

export default LandingPage
export { LandingPage }
