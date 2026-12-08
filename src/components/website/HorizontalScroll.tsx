import { useEffect, useLayoutEffect, useRef, useState, type ReactNode } from 'react'
import clsx from 'clsx'

// Scroll down, cards move sideways: the section pins to the screen while a row of cards slides
// left as you keep scrolling, then lets go once the last card is in view. The extra height it
// needs is exactly how far the row has to travel. With reduced motion (or when everything already
// fits) it falls back to an ordinary row you can swipe.

type Props = { header: ReactNode; children: ReactNode; className?: string; trackClassName?: string }

const reducedMotion = () => typeof window !== 'undefined' && typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches

export const HorizontalScroll = ({ header, children, className, trackClassName }: Props) => {
  const outerRef = useRef<HTMLDivElement>(null)
  const viewportRef = useRef<HTMLDivElement>(null)
  const trackRef = useRef<HTMLDivElement>(null)
  const barRef = useRef<HTMLSpanElement>(null)
  const [distance, setDistance] = useState(0)
  const [pinned, setPinned] = useState(() => !reducedMotion())

  // How far the row must travel: its full width minus what the screen shows.
  useLayoutEffect(() => {
    if (!pinned) return
    const measure = () => {
      const track = trackRef.current
      const viewport = viewportRef.current
      if (!track || !viewport) return
      const d = Math.max(0, track.scrollWidth - viewport.clientWidth)
      setDistance(d)
      if (d === 0) setPinned(false)
    }
    measure()
    const observer = typeof ResizeObserver !== 'undefined' ? new ResizeObserver(measure) : null
    if (observer && trackRef.current) observer.observe(trackRef.current)
    window.addEventListener('resize', measure)
    return () => {
      observer?.disconnect()
      window.removeEventListener('resize', measure)
    }
  }, [pinned])

  // Follow the page scroll (the page scrolls on <body>, see index.css) once per frame.
  useEffect(() => {
    if (!pinned || distance === 0) return
    let frame = 0
    const update = () => {
      frame = 0
      const outer = outerRef.current
      if (!outer || !trackRef.current) return
      const travel = outer.offsetHeight - window.innerHeight
      const progress = travel > 0 ? Math.min(1, Math.max(0, -outer.getBoundingClientRect().top / travel)) : 0
      trackRef.current.style.transform = `translate3d(${-progress * distance}px, 0, 0)`
      if (barRef.current) barRef.current.style.transform = `scaleX(${progress})`
    }
    const onScroll = () => {
      if (!frame) frame = requestAnimationFrame(update)
    }
    update()
    window.addEventListener('scroll', onScroll, { passive: true })
    document.body.addEventListener('scroll', onScroll, { passive: true })
    window.addEventListener('resize', onScroll)
    return () => {
      cancelAnimationFrame(frame)
      window.removeEventListener('scroll', onScroll)
      document.body.removeEventListener('scroll', onScroll)
      window.removeEventListener('resize', onScroll)
    }
  }, [pinned, distance])

  if (!pinned) {
    return (
      <div className={clsx('py-16 lg:py-24', className)}>
        {header}
        <div className={clsx('flex snap-x gap-5 overflow-x-auto pb-4', trackClassName)}>{children}</div>
      </div>
    )
  }

  return (
    <div ref={outerRef} className={clsx('relative', className)} style={{ height: `calc(100vh + ${distance}px)` }}>
      <div className="sticky top-0 flex h-screen flex-col justify-center overflow-hidden pt-20">
        {header}
        <div ref={viewportRef} className="overflow-visible">
          <div ref={trackRef} className={clsx('flex w-max gap-5 will-change-transform', trackClassName)}>
            {children}
          </div>
        </div>
        <div aria-hidden="true" className="mx-5 mt-8 h-[3px] overflow-hidden rounded-full bg-slate-200 sm:mx-10 lg:mx-16">
          <span ref={barRef} className="block h-full origin-left scale-x-0 rounded-full bg-blue-600" />
        </div>
      </div>
    </div>
  )
}
