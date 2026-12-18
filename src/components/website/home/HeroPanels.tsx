import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react'
import { Link } from 'react-router-dom'
import clsx from 'clsx'
import { ArrowIcon } from '../PillButton'
import { AvatarStack } from './Avatar'
import { publicAssetUrl } from '@/utils/assets'

// "Website / Hero accordion" (Figma 156:141): three photo panels side by side. The open one fills
// the row and shows its story and a floating widget; the others shrink to 128px with a vertical
// label. Resting the pointer on, focusing or clicking a closed panel opens it, and the width eases across.
// On small screens the panels stack and the closed ones become short bars.

type Panel = {
  key: string
  label: string
  image: string
  tint: number
  text: string
  to: string
  widget: ReactNode
}

const BARS = [
  { h: 30, c: 'bg-slate-200' },
  { h: 48, c: 'bg-blue-600' },
  { h: 40, c: 'bg-blue-100' },
  { h: 66, c: 'bg-[#172554]' },
  { h: 44, c: 'bg-slate-200' },
  { h: 36, c: 'bg-slate-200' },
  { h: 50, c: 'bg-slate-200' },
]

const Widget = ({ children, className }: { children: ReactNode; className?: string }) => (
  <div className={clsx('rounded-[22px] bg-white p-4 shadow-[0_20px_40px_-20px_rgba(15,23,42,0.45)]', className)}>{children}</div>
)

const PANELS: Panel[] = [
  {
    key: 'learners',
    label: 'Learners',
    image: publicAssetUrl('/website/panel-learners.jpg'),
    tint: 0.42,
    text: 'Sixteen weeks of live classes, projects you can show, and a mentor who checks in every Friday.',
    to: '/courses',
    widget: (
      <Widget className="w-[242px]">
        <p className="font-portal text-[13px] font-semibold text-slate-900">Study time this week</p>
        <div className="mt-4 flex h-[66px] items-end gap-2" aria-hidden="true">
          {BARS.map((bar, i) => (
            <span key={i} className={clsx('site-bar w-[18px] rounded-full', bar.c)} style={{ height: bar.h, '--bar-delay': `${i * 70}ms` } as React.CSSProperties} />
          ))}
        </div>
        <p className="mt-3 font-portal-mono text-[12px] text-slate-600">6h 40m so far</p>
      </Widget>
    ),
  },
  {
    key: 'instructors',
    label: 'Instructors',
    image: publicAssetUrl('/website/panel-instructors.jpg'),
    tint: 0.14,
    text: 'Teach a class that shows up. Lessons, grading and your roster in one calm place.',
    to: '/instructor-login',
    widget: (
      <Widget className="w-[260px]">
        <p className="font-portal text-[13px] font-semibold text-slate-600">Waiting to grade</p>
        <p className="mt-1 font-portal text-[26px] font-light text-slate-900">
          14 <span className="text-[15px] text-slate-600">submissions</span>
        </p>
        <div className="mt-3">
          <AvatarStack people={['akosua', 'kofi', 'nana', 'yaw']} />
        </div>
        <div className="mt-4 flex gap-1" aria-hidden="true">
          {Array.from({ length: 10 }, (_, i) => (
            <span key={i} className={clsx('h-2 flex-1 rounded-full', i < 8 ? 'bg-blue-600' : 'bg-slate-200')} />
          ))}
        </div>
        <p className="mt-2 font-portal-mono text-[12px] text-slate-600">Marked 84 of 100</p>
      </Widget>
    ),
  },
  {
    key: 'graduates',
    label: 'Graduates',
    image: publicAssetUrl('/website/panel-graduates.jpg'),
    tint: 0,
    text: 'Leave with a certificate, a portfolio and an alumni group that shares real jobs.',
    to: '/register',
    widget: (
      <Widget className="w-[260px]">
        <span className="flex size-9 items-center justify-center rounded-full bg-blue-100">
          <img src={publicAssetUrl('/website/icon-certificate.svg')} alt="" width={20} height={20} />
        </span>
        <p className="mt-3 font-portal text-[12px] font-semibold uppercase tracking-[0.1em] text-slate-600">Certificate of completion</p>
        <p className="mt-1 font-portal text-[18px] font-semibold text-slate-900">Akosua Mensah</p>
        <p className="font-portal text-[13px] text-slate-600">Web Development, Cohort 07</p>
        <p className="mt-3 border-t border-slate-200 pt-3 font-portal text-[13px] text-slate-600">
          Interview calls <span className="font-portal-mono font-medium text-slate-900">2</span> before week 12
        </p>
      </Widget>
    ),
  },
]

// How long the panels take to resize; hover changes wait for it so a panel sliding under a
// still pointer can't immediately steal the open state back (that caused a flicker).
const RESIZE_MS = 750

// True below the large breakpoint, where the panels stack instead of sitting side by side.
const STACKED_QUERY = '(max-width: 1023px)'
const useStacked = () => {
  const query = typeof window !== 'undefined' && typeof window.matchMedia === 'function' ? window.matchMedia(STACKED_QUERY) : null
  const [stacked, setStacked] = useState(() => query?.matches ?? false)
  useEffect(() => {
    if (!query) return
    const onChange = () => setStacked(query.matches)
    onChange()
    query.addEventListener?.('change', onChange)
    return () => query.removeEventListener?.('change', onChange)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])
  return stacked
}
const HOVER_INTENT_MS = 90

export const HeroPanels = () => {
  const [active, setActive] = useState(0)
  const hovered = useRef<number | null>(null)
  const timer = useRef<number | undefined>(undefined)
  const busyUntil = useRef(0)

  const open = useCallback((i: number) => {
    window.clearTimeout(timer.current)
    setActive((current) => {
      if (current !== i) busyUntil.current = Date.now() + RESIZE_MS
      return i
    })
  }, [])

  // Hover-intent: open the panel under the pointer once it has rested there briefly and any
  // resize in progress has finished.
  const settle = useCallback(() => {
    window.clearTimeout(timer.current)
    const wait = Math.max(HOVER_INTENT_MS, busyUntil.current - Date.now())
    timer.current = window.setTimeout(() => {
      if (hovered.current !== null) open(hovered.current)
    }, wait)
  }, [open])

  useEffect(() => () => window.clearTimeout(timer.current), [])

  // Phones and tablets (stacked panels): each panel unfolds by itself as it scrolls up into the
  // middle of the screen, and stays open. Panels only grow below the reader, so nothing above
  // them jumps. Wide screens keep the hover/click behaviour with one panel open at a time.
  const stacked = useStacked()
  const [unfolded, setUnfolded] = useState<Set<number>>(() => new Set([0]))
  const panelRefs = useRef<(HTMLDivElement | null)[]>([])

  useEffect(() => {
    if (!stacked || typeof IntersectionObserver === 'undefined') return
    const observer = new IntersectionObserver(
      (entries) => {
        entries.forEach((entry) => {
          if (!entry.isIntersecting) return
          const index = panelRefs.current.indexOf(entry.target as HTMLDivElement)
          if (index >= 0) setUnfolded((prev) => (prev.has(index) ? prev : new Set(prev).add(index)))
        })
      },
      { rootMargin: '-35% 0px -45% 0px' }
    )
    panelRefs.current.forEach((node) => node && observer.observe(node))
    return () => observer.disconnect()
  }, [stacked])

  return (
    <section aria-label="Who SkillTech is for" className="mx-auto w-full max-w-[1440px] px-5 pb-16 sm:px-10 lg:px-16 lg:pb-24">
      <div
        // On a desktop screen the panels shrink (to 380px at the least) so the whole picture is on screen when the page opens.
        className="flex flex-col gap-3 lg:h-[clamp(380px,calc(100svh-340px),480px)] lg:flex-row lg:gap-[14px]"
        onMouseLeave={() => {
          hovered.current = null
          window.clearTimeout(timer.current)
        }}
      >
        {PANELS.map((panel, i) => {
          const isOpen = stacked ? unfolded.has(i) : i === active
          return (
            <div
              key={panel.key}
              ref={(node) => {
                panelRefs.current[i] = node
              }}
              onMouseEnter={() => {
                if (stacked) return
                hovered.current = i
                settle()
              }}
              className={clsx(
                'site-panel relative lg:h-auto lg:min-w-0 lg:shrink-0 lg:basis-[128px]',
                isOpen ? 'h-[clamp(200px,calc(100svh-530px),460px)] sm:h-[480px]' : 'h-[76px]'
              )}
              // Browsers jump (rather than ease) between flex-grow 0 and 1, so closed panels keep a tiny
              // grow. The two changing panels' grows always add up to ~1, so the width moves linearly.
              style={{ flexGrow: isOpen ? 1 : 0.001 }}
            >
              {/* The rounded, clipped card. The arrow cut-out sits outside this clip (below) so it can
                  overlap the card's edge by a pixel and hide the edge's anti-aliasing. */}
              <div className="absolute inset-0 overflow-hidden rounded-[30px] bg-[#172554]">
              <img
                src={panel.image}
                alt=""
                className={clsx(
                  'absolute inset-0 size-full object-cover transition-transform duration-[900ms] ease-[cubic-bezier(0.65,0,0.35,1)] will-change-transform',
                  isOpen ? 'scale-100' : 'scale-110'
                )}
              />
              <span
                aria-hidden="true"
                className="absolute inset-0 bg-[#172554] transition-opacity duration-700"
                style={{ opacity: isOpen ? panel.tint : 0.25 }}
              />

              {/* Closed: a vertical label (horizontal on phones) that opens the panel. */}
              <button
                type="button"
                onClick={() => (stacked ? setUnfolded((prev) => new Set(prev).add(i)) : open(i))}
                onFocus={() => !stacked && open(i)}
                aria-expanded={isOpen}
                aria-controls={`panel-${panel.key}`}
                className={clsx(
                  'absolute inset-0 z-10 flex items-center justify-between px-6 text-left transition-opacity focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-inset focus-visible:ring-white/70 lg:flex-col-reverse lg:items-center lg:justify-between lg:px-0 lg:pb-12 lg:pt-6',
                  isOpen ? 'pointer-events-none opacity-0 duration-150' : 'opacity-100 duration-500 delay-300'
                )}
                tabIndex={isOpen ? -1 : 0}
              >
                <span className="whitespace-nowrap font-portal text-[22px] font-semibold text-white lg:rotate-180 lg:text-[30px] lg:[writing-mode:vertical-rl]">{panel.label}</span>
                <span className="flex size-10 shrink-0 items-center justify-center rounded-full bg-white text-[#172554]">
                  <ArrowIcon />
                </span>
              </button>

              {/* Open: the story, a floating widget and the notched arrow. The content keeps a fixed
                  width on wide screens so nothing re-wraps while the panel is resizing. */}
              <div
                id={`panel-${panel.key}`}
                aria-hidden={!isOpen}
                className={clsx(
                  'absolute inset-y-0 left-0 flex w-full flex-col justify-between p-6 transition-[opacity,transform] ease-out sm:p-8 lg:w-[560px]',
                  isOpen ? 'translate-x-0 opacity-100 duration-500 delay-[350ms]' : 'pointer-events-none -translate-x-3 opacity-0 duration-150'
                )}
              >
                <div className="max-w-[360px] text-white">
                  <h2 className="font-portal text-[30px] font-semibold leading-tight text-white sm:text-[36px]">{panel.label}</h2>
                  <p className="mt-3 font-portal text-[15px] leading-[1.55] text-white/90">{panel.text}</p>
                </div>
                <div
                  className={clsx(
                    // On a short phone the floating card is dropped so the whole panel fits on screen.
                    'origin-bottom-left transition-[transform,opacity] ease-out max-lg:[@media(max-height:760px)]:hidden',
                    isOpen ? 'translate-y-0 opacity-100 duration-500 delay-[450ms]' : 'translate-y-4 opacity-0 duration-150'
                  )}
                >
                  {panel.widget}
                </div>
              </div>

              </div>

              <div
                className={clsx(
                  'absolute -bottom-px -right-px z-20 transition-opacity',
                  isOpen ? 'opacity-100 duration-300 delay-500' : 'pointer-events-none opacity-0 duration-150'
                )}
              >
                {/* The white cut-out and its two curved corners as ONE shape. (Three separate pieces left
                    hairline seams where the photo showed through.) */}
                <svg aria-hidden="true" viewBox="0 0 93 93" className="pointer-events-none absolute bottom-0 right-0 size-[93px]">
                  <path d="M0 92C14.36 92 26 80.36 26 66V56A30 30 0 0 1 56 26H66C80.36 26 92 14.36 92 0H93V93H0Z" fill="#fff" />
                </svg>
                <div className="relative pb-px pl-[40px] pr-px pt-[40px]">
                  <Link
                    to={panel.to}
                    tabIndex={isOpen ? 0 : -1}
                    aria-label={`More for ${panel.label.toLowerCase()}`}
                    className="group flex size-[52px] items-center justify-center rounded-full bg-[#172554] text-white transition-transform duration-300 hover:-rotate-45 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-600 focus-visible:ring-offset-2"
                  >
                    <ArrowIcon />
                  </Link>
                </div>
              </div>
            </div>
          )
        })}
      </div>
    </section>
  )
}
