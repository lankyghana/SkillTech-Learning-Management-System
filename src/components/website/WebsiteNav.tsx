import { useEffect, useRef, useState } from 'react'
import { createPortal } from 'react-dom'
import { Link, NavLink, useLocation } from 'react-router-dom'
import clsx from 'clsx'
import { useAuth } from '@/hooks/useAuth'
import { portalHomeFor } from '@/lib/portalRouting'
import { PortalLogo } from '@/components/layouts/portal/PortalAssets'

// "Website / Nav v3": logo, centred links with a Programs menu, a round sign-in button and a
// "Join a cohort" pill. It stays at the top while scrolling and gains a hairline once the page
// moves. Below the large breakpoint the links fold into a menu button that slides a full-screen
// menu in from the right.

export const PROGRAM_TRACKS = ['Web Development', 'UI/UX Design', 'Python Programming', 'Backend Development', 'Virtual Assistant']

const link =
  'font-portal text-[15px] font-medium text-slate-900 transition-colors hover:text-blue-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-600 rounded-md'

const UserIcon = () => (
  <svg aria-hidden="true" viewBox="0 0 20 20" width="20" height="20" fill="none">
    <circle cx="10" cy="6.5" r="3.25" stroke="currentColor" strokeWidth="1.6" />
    <path d="M3.75 17c.9-3 3.4-4.75 6.25-4.75S15.35 14 16.25 17" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" />
  </svg>
)

const Chevron = ({ open }: { open: boolean }) => (
  <svg aria-hidden="true" viewBox="0 0 16 16" width="16" height="16" fill="none" className={clsx('transition-transform duration-300', open && 'rotate-180')}>
    <path d="m4 6 4 4 4-4" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round" />
  </svg>
)

export const WebsiteNav = () => {
  const { user } = useAuth()
  const location = useLocation()
  const [scrolled, setScrolled] = useState(false)
  const [menuOpen, setMenuOpen] = useState(false)
  const [programsOpen, setProgramsOpen] = useState(false)
  const programsRef = useRef<HTMLDivElement>(null)
  const portal = user ? portalHomeFor(user.role) : null

  // index.css makes <body> the scroller, so listen there as well as on the window.
  useEffect(() => {
    const onScroll = () => setScrolled(Math.max(window.scrollY, document.body.scrollTop) > 8)
    onScroll()
    window.addEventListener('scroll', onScroll, { passive: true })
    document.body.addEventListener('scroll', onScroll, { passive: true })
    return () => {
      window.removeEventListener('scroll', onScroll)
      document.body.removeEventListener('scroll', onScroll)
    }
  }, [])

  // While the full-screen menu is open the page behind it can't scroll, and Escape closes it.
  useEffect(() => {
    if (!menuOpen) return
    const previous = document.body.style.overflow
    document.body.style.overflow = 'hidden'
    const onKey = (event: KeyboardEvent) => event.key === 'Escape' && setMenuOpen(false)
    document.addEventListener('keydown', onKey)
    return () => {
      document.body.style.overflow = previous
      document.removeEventListener('keydown', onKey)
    }
  }, [menuOpen])

  // A new page closes any open menu.
  useEffect(() => {
    setMenuOpen(false)
    setProgramsOpen(false)
  }, [location.pathname, location.hash])

  useEffect(() => {
    if (!programsOpen) return
    const close = (event: MouseEvent | KeyboardEvent) => {
      if (event instanceof KeyboardEvent ? event.key === 'Escape' : !programsRef.current?.contains(event.target as Node)) setProgramsOpen(false)
    }
    document.addEventListener('mousedown', close)
    document.addEventListener('keydown', close)
    return () => {
      document.removeEventListener('mousedown', close)
      document.removeEventListener('keydown', close)
    }
  }, [programsOpen])

  return (
    <header className={clsx('sticky top-0 z-50 bg-white/90 backdrop-blur transition-shadow duration-300', scrolled && 'shadow-[0_1px_0_#e2e8f0]')}>
      <div className="mx-auto flex max-w-[1440px] items-center gap-6 px-5 py-[22px] sm:px-8 lg:px-16">
        <Link to="/" aria-label="SkillTech Cohort home" className="rounded-md focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-600">
          <PortalLogo className="h-[46px] w-[161px]" />
        </Link>

        <span className="flex-1" />

        <nav aria-label="Main" className="hidden items-center gap-[34px] lg:flex">
          <div ref={programsRef} className="relative">
            <button type="button" aria-expanded={programsOpen} onClick={() => setProgramsOpen((open) => !open)} className={clsx(link, 'flex items-center gap-1')}>
              Programs
              <Chevron open={programsOpen} />
            </button>
            <div
              className={clsx(
                'absolute left-1/2 top-full mt-4 w-[260px] -translate-x-1/2 rounded-3xl border border-slate-200 bg-white p-2 shadow-[0_24px_60px_-20px_rgba(15,23,42,0.25)] transition-all duration-300',
                programsOpen ? 'visible translate-y-0 opacity-100' : 'invisible -translate-y-2 opacity-0'
              )}
            >
              {PROGRAM_TRACKS.map((track) => (
                <Link key={track} to={`/courses?search=${encodeURIComponent(track)}`} className="block rounded-2xl px-4 py-2.5 font-portal text-[15px] text-slate-700 transition-colors hover:bg-blue-50 hover:text-blue-700">
                  {track}
                </Link>
              ))}
              <Link to="/courses" className="mt-1 block rounded-2xl bg-slate-50 px-4 py-2.5 font-portal text-[15px] font-semibold text-slate-900 transition-colors hover:bg-blue-50">
                All programs →
              </Link>
            </div>
          </div>
          <Link to="/#how-it-works" className={link}>
            How it works
          </Link>
          <NavLink to="/about" className={({ isActive }) => clsx(link, isActive && 'text-blue-600')}>
            About us
          </NavLink>
          <NavLink to="/help-center" className={({ isActive }) => clsx(link, isActive && 'text-blue-600')}>
            Help
          </NavLink>
        </nav>

        <span className="hidden flex-1 lg:block" />

        <div className="flex items-center gap-6">
          <Link
            to={portal ?? '/login'}
            aria-label={portal ? 'Open your portal' : 'Sign in'}
            className="flex size-[42px] items-center justify-center rounded-full border border-slate-300 text-slate-900 transition-colors hover:border-slate-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-600"
          >
            <UserIcon />
          </Link>
          <Link
            to={portal ?? '/register'}
            className="hidden rounded-full border border-slate-300 px-5 py-[11px] font-portal text-[14px] font-semibold text-slate-900 transition-colors hover:border-slate-900 hover:bg-slate-900 hover:text-white focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-600 sm:block"
          >
            {portal ? 'My portal' : 'Join a cohort'}
          </Link>
          <button
            type="button"
            aria-expanded={menuOpen}
            aria-controls="site-menu"
            aria-label={menuOpen ? 'Close menu' : 'Open menu'}
            onClick={() => setMenuOpen((open) => !open)}
            className="flex size-[42px] items-center justify-center rounded-full border border-slate-300 lg:hidden"
          >
            <svg aria-hidden="true" viewBox="0 0 20 20" width="20" height="20" fill="none">
              {menuOpen ? (
                <path d="m5 5 10 10M15 5 5 15" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" />
              ) : (
                <path d="M3 6h14M3 10h14M3 14h14" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" />
              )}
            </svg>
          </button>
        </div>
      </div>

      {typeof document !== 'undefined' &&
        createPortal(<MobileMenu open={menuOpen} portal={portal} onClose={() => setMenuOpen(false)} />, document.body)}
    </header>
  )
}

const MENU_LINKS: [string, string][] = [
  ['/courses', 'Programs'],
  ['/#how-it-works', 'How it works'],
  ['/about', 'About us'],
  ['/help-center', 'Help'],
]

// The phone menu: a white sheet that slides in from the right and covers the whole screen, with
// big links that settle in one after another. It sits in a portal because the sticky header's
// backdrop blur would otherwise trap a fixed element inside the header.
const MobileMenu = ({ open, portal, onClose }: { open: boolean; portal: string | null; onClose: () => void }) => {
  const closeRef = useRef<HTMLButtonElement>(null)

  useEffect(() => {
    if (open) closeRef.current?.focus({ preventScroll: true })
  }, [open])

  return (
    <div
      id="site-menu"
      role="dialog"
      aria-modal="true"
      aria-label="Menu"
      aria-hidden={!open}
      className={clsx(
        'fixed inset-0 z-[80] flex flex-col bg-white transition-[transform,visibility] duration-500 ease-[cubic-bezier(0.65,0,0.35,1)] motion-reduce:transition-none lg:hidden',
        open ? 'visible translate-x-0' : 'invisible translate-x-full'
      )}
    >
      <div className="flex items-center justify-between px-5 py-[22px] sm:px-8">
        <Link to="/" onClick={onClose} aria-label="SkillTech Cohort home" tabIndex={open ? 0 : -1}>
          <PortalLogo className="h-[46px] w-[161px]" />
        </Link>
        <button
          ref={closeRef}
          type="button"
          onClick={onClose}
          aria-label="Close menu"
          tabIndex={open ? 0 : -1}
          className="flex size-[42px] items-center justify-center rounded-full border border-slate-300 text-slate-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-600"
        >
          <svg aria-hidden="true" viewBox="0 0 20 20" width="20" height="20" fill="none">
            <path d="m5 5 10 10M15 5 5 15" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" />
          </svg>
        </button>
      </div>

      <nav aria-label="Mobile" className="flex flex-1 flex-col justify-center gap-1 px-5 sm:px-8">
        {MENU_LINKS.map(([to, label], i) => (
          <Link
            key={label}
            to={to}
            onClick={onClose}
            tabIndex={open ? 0 : -1}
            className={clsx(
              'group flex items-center justify-between border-b border-slate-100 py-5 font-portal text-[34px] font-light tracking-[-0.02em] text-slate-900 transition-[opacity,transform,color] duration-500 hover:text-blue-600 motion-reduce:transition-none',
              open ? 'translate-x-0 opacity-100' : 'translate-x-8 opacity-0'
            )}
            style={{ transitionDelay: open ? `${180 + i * 70}ms` : '0ms' }}
          >
            {label}
            <svg aria-hidden="true" viewBox="0 0 19 19" width="22" height="22" fill="none" className="text-slate-400 transition-transform duration-300 group-hover:translate-x-1 group-hover:text-blue-600">
              <path d="M3.958 9.5h11.084M10.292 14.25 15.042 9.5l-4.75-4.75" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round" />
            </svg>
          </Link>
        ))}
      </nav>

      <div
        className={clsx(
          'flex flex-col gap-3 px-5 pb-10 pt-6 transition-[opacity,transform] duration-500 motion-reduce:transition-none sm:px-8',
          open ? 'translate-y-0 opacity-100' : 'translate-y-4 opacity-0'
        )}
        style={{ transitionDelay: open ? '480ms' : '0ms' }}
      >
        <Link
          to={portal ?? '/register'}
          onClick={onClose}
          tabIndex={open ? 0 : -1}
          className="flex items-center justify-center rounded-full bg-[#172554] py-4 font-portal text-[16px] font-semibold text-white"
        >
          {portal ? 'My portal' : 'Join a cohort'}
        </Link>
        {!portal && (
          <Link
            to="/login"
            onClick={onClose}
            tabIndex={open ? 0 : -1}
            className="flex items-center justify-center rounded-full border border-slate-300 py-4 font-portal text-[16px] font-semibold text-slate-900"
          >
            Sign in
          </Link>
        )}
        <a href="mailto:support@skilltechcohort.com" tabIndex={open ? 0 : -1} className="mt-2 text-center font-portal text-[14px] text-slate-600">
          support@skilltechcohort.com
        </a>
      </div>
    </div>
  )
}
