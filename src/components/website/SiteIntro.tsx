import { useEffect, useState } from 'react'
import { PortalLogo } from '@/components/layouts/portal/PortalAssets'

// The welcome screen when someone first opens the website: a calm light screen with the moving
// dots, the logo sweeping in, a thin blue line filling, and two lines of copy rising in one after
// the other. It is paced to be read, then the screen parts in the middle (top half up, bottom
// half down) to reveal the page. It plays once per browser session; add ?welcome to the address
// to see it again. Any key, or a tap, skips it. With reduced motion it simply fades away.

export const INTRO_SEEN_KEY = 'skilltech-intro-seen'

const SHOW_MS = 5200 // how long the screen stays, so every line has time to be read
const OPEN_MS = 1400 // the halves parting
const MAX_WAIT_MS = 8000 // never hold anyone longer than this, even on a slow connection

const shouldPlay = () => {
  if (typeof window === 'undefined') return false
  try {
    if (new URLSearchParams(window.location.search).has('welcome')) return true
    return !window.sessionStorage.getItem(INTRO_SEEN_KEY)
  } catch {
    return true
  }
}

export const SiteIntro = () => {
  const [phase, setPhase] = useState<'showing' | 'opening' | 'done'>(() => (shouldPlay() ? 'showing' : 'done'))

  // Runs once on mount. (Depending on `phase` would cancel the closing timer when it changes.)
  const playing = phase === 'showing'
  useEffect(() => {
    if (!playing) return
    const reduced = typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches
    const start = performance.now()
    const timers: number[] = []
    let opened = false
    const previousOverflow = document.body.style.overflow
    document.body.style.overflow = 'hidden'

    const open = () => {
      if (opened) return
      opened = true
      try {
        window.sessionStorage.setItem(INTRO_SEEN_KEY, '1')
      } catch {
        /* private browsing: it plays again next time */
      }
      const url = new URL(window.location.href)
      if (url.searchParams.has('welcome')) {
        url.searchParams.delete('welcome')
        window.history.replaceState(window.history.state, '', url.pathname + url.search + url.hash)
      }
      setPhase('opening')
      document.body.style.overflow = previousOverflow
      timers.push(window.setTimeout(() => setPhase('done'), reduced ? 400 : OPEN_MS))
    }

    const ready = () => timers.push(window.setTimeout(open, Math.max(0, (reduced ? 1800 : SHOW_MS) - (performance.now() - start))))
    if (document.readyState === 'complete') ready()
    else window.addEventListener('load', ready, { once: true })
    timers.push(window.setTimeout(open, MAX_WAIT_MS))

    const onKey = (event: KeyboardEvent) => {
      if (['Escape', 'Enter', ' '].includes(event.key)) open()
    }
    window.addEventListener('keydown', onKey)
    const skip = () => open()
    window.addEventListener('pointerdown', skip)

    return () => {
      timers.forEach((t) => window.clearTimeout(t))
      window.removeEventListener('load', ready)
      window.removeEventListener('keydown', onKey)
      window.removeEventListener('pointerdown', skip)
      document.body.style.overflow = previousOverflow
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  if (phase === 'done') return null

  return (
    <div className={`site-intro ${phase === 'opening' ? 'is-opening' : ''}`} role="status" aria-label="Welcome to SkillTech Cohort">
      {/* The screen, in two halves that part to reveal the page. The top half overlaps by a hair so no line shows. */}
      <div aria-hidden="true" className="site-intro-half site-intro-top" />
      <div aria-hidden="true" className="site-intro-half site-intro-bottom" />

      <div className="site-intro-center">
        <div aria-hidden="true" className="site-intro-dots site-dots" />
        <div className="site-intro-logo">
          <PortalLogo className="h-[64px] w-[224px] sm:h-[84px] sm:w-[294px]" />
        </div>
        <div aria-hidden="true" className="site-intro-line">
          <span />
        </div>
        <p className="site-intro-title">
          Build real tech skills <em>with a cohort behind you</em>
        </p>
        <p className="site-intro-words">
          <span className="whitespace-nowrap">Live classes ·</span> <span className="whitespace-nowrap">Real projects ·</span>{' '}
          <span className="whitespace-nowrap">Mentors who know your name</span>
        </p>
      </div>
    </div>
  )
}
