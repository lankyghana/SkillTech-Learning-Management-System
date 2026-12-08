import { useEffect, useState, type ReactNode } from 'react'
import { Link } from 'react-router-dom'
import clsx from 'clsx'

import { PortalLogo } from '@/components/layouts/portal/PortalAssets'

// "Website / Sign in" family: a 16px page inset, the form on the left (600px wide on desktop) and
// a rounded art panel filling the rest. The art panel is hidden below the lg breakpoint.

/** True just after mount, to start the entrance transitions. */
export const useEntered = () => {
  const [entered, setEntered] = useState(false)
  useEffect(() => {
    // A short timeout rather than requestAnimationFrame, which never fires in a background tab.
    const timer = window.setTimeout(() => setEntered(true), 30)
    return () => window.clearTimeout(timer)
  }, [])
  return entered
}

type Props = {
  /** The art panel (see `components/website/auth/AuthArt`). */
  art: ReactNode
  children: ReactNode
  /** Small print pinned to the bottom of the form side. */
  footer?: ReactNode
}

export const AuthShell = ({ art, children, footer }: Props) => {
  const entered = useEntered()

  return (
    <div className="min-h-screen bg-white font-portal text-slate-900 lg:flex lg:gap-4 lg:p-4">
      <div className="flex min-h-screen w-full flex-col gap-6 px-6 pb-8 pt-6 sm:px-10 lg:min-h-[calc(100vh-2rem)] lg:w-[600px] lg:shrink-0 lg:px-16 lg:pt-2">
        <div className="flex items-center gap-2.5">
          <Link
            to="/"
            className="rounded-lg focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-600 focus-visible:ring-offset-2"
          >
            <PortalLogo className="h-[44px] w-[154px]" />
          </Link>
          <span className="flex-1" />
          <Link
            to="/"
            className="text-sm font-semibold text-slate-600 transition-colors hover:text-slate-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-600"
          >
            Back to site
          </Link>
        </div>

        <span className="flex-1" />

        <div
          className={clsx(
            'flex w-full flex-col items-start gap-[18px] motion-safe:transition-[opacity,transform] motion-safe:duration-700 motion-safe:ease-[cubic-bezier(0.2,0.9,0.2,1)]',
            !entered && 'motion-safe:translate-y-5 motion-safe:opacity-0'
          )}
        >
          {children}
        </div>

        <span className="flex-1" />

        {footer && <div className="text-[13px] text-slate-600">{footer}</div>}
      </div>

      <div className="relative hidden flex-1 lg:block">
        <div className="sticky top-4 h-[calc(100vh-2rem)] min-h-[600px] overflow-hidden rounded-[32px] bg-[#172554]">
          {art}
        </div>
      </div>
    </div>
  )
}

/** Light heading with the last words in blue italics, as on every auth screen. */
export const AuthHeading = ({ lead, accent, size = 'md' }: { lead: string; accent?: string; size?: 'md' | 'lg' }) => (
  <h1
    className={clsx(
      'font-portal font-light leading-[1.15] text-slate-900',
      size === 'lg' ? 'text-[40px] tracking-[-0.8px] sm:text-[52px] sm:tracking-[-1.04px]' : 'text-[38px] tracking-[-0.76px] sm:text-[48px] sm:tracking-[-0.96px]'
    )}
  >
    {lead}
    {accent && (
      <>
        {' '}
        <span className="italic text-blue-600">{accent}</span>
      </>
    )}
  </h1>
)

/** Splits a dynamic title so its last word gets the accent style. */
export const AuthTitle = ({ title }: { title: string }) => {
  const at = title.lastIndexOf(' ')
  return at === -1 ? <AuthHeading lead={title} /> : <AuthHeading lead={title.slice(0, at)} accent={title.slice(at + 1)} />
}

export const AuthLead = ({ children }: { children: ReactNode }) => (
  <p className="text-base leading-[1.55] text-slate-600">{children}</p>
)

/** Square tinted tile holding an icon (reset password, verify email). */
export const AuthIconTile = ({ src }: { src: string }) => (
  <div className="flex size-16 items-center justify-center rounded-[20px] bg-blue-50">
    <img src={src} alt="" width={30} height={30} />
  </div>
)

export const AuthError = ({ children, role }: { children: ReactNode; role?: 'alert' }) => (
  <div role={role} className="w-full rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
    {children}
  </div>
)

/** "New here? Create an account" style line. */
export const AuthSwitch = ({ children }: { children: ReactNode }) => (
  <p className="flex flex-wrap gap-x-1.5 text-[15px] text-slate-600">{children}</p>
)

export const authLinkClass =
  'font-semibold text-blue-600 transition-colors hover:text-blue-700 hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-600 rounded'
