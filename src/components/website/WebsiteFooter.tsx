import { Link } from 'react-router-dom'
import { PortalLogo } from '@/components/layouts/portal/PortalAssets'

// "Website / Footer v3", over the same light moving dots as the home hero (.site-dots), here
// strongest along the bottom and fading out towards the top so the links stay easy to read.

const heading = 'font-portal text-[14px] font-semibold text-slate-900'
const item = 'font-portal text-[15px] text-slate-600 transition-colors hover:text-blue-600'

export const WebsiteFooter = () => (
  <footer className="relative isolate overflow-hidden bg-white">
    <div aria-hidden="true" className="pointer-events-none absolute inset-0 -z-10 [mask-image:linear-gradient(to_top,black_0%,black_35%,transparent_100%)]">
      <div className="site-glow absolute -bottom-[45%] -left-[10%] size-[520px] rounded-full bg-blue-100/60 blur-[110px]" />
      <div className="site-dots absolute inset-0" />
    </div>
    <div className="mx-auto flex max-w-[1440px] flex-col gap-10 px-5 pb-8 pt-14 sm:px-8 lg:px-16">
      <div className="flex flex-col gap-10 lg:flex-row lg:gap-12">
        <div className="flex max-w-[380px] flex-col gap-4">
          <PortalLogo className="h-[52px] w-[183px]" />
          <p className="font-portal text-[15px] leading-[1.55] text-slate-600">Cohort-based learning with live classes, real projects and mentors.</p>
        </div>
        <span className="hidden flex-1 lg:block" />
        <div className="grid grid-cols-2 gap-10 sm:grid-cols-3 lg:flex lg:gap-12">
          <div className="flex flex-col gap-3">
            <p className={heading}>Platform</p>
            <Link to="/courses" className={item}>
              Programs
            </Link>
            <Link to="/#how-it-works" className={item}>
              How it works
            </Link>
            <Link to="/about" className={item}>
              About us
            </Link>
          </div>
          <div className="flex flex-col gap-3">
            <p className={heading}>Support</p>
            <Link to="/help-center" className={item}>
              Help center
            </Link>
            <a href="mailto:support@skilltechcohort.com" className={`${item} break-all`}>
              support@skilltechcohort.com
            </a>
          </div>
          <div className="flex flex-col gap-3">
            <p className={heading}>Legal</p>
            <Link to="/privacy-policy" className={item}>
              Privacy policy
            </Link>
            <Link to="/privacy-policy#terms" className={item}>
              Terms of use
            </Link>
          </div>
        </div>
      </div>
      <div className="flex flex-col gap-2 border-t border-slate-200 pt-5 font-portal text-[13px] text-slate-600 sm:flex-row">
        <p>© 2026 SkillTech Cohort. All rights reserved.</p>
        <span className="flex-1" />
        <p>Made in Accra</p>
      </div>
    </div>
  </footer>
)
