import { useLayoutEffect, useRef, useState, type ReactNode } from 'react'
import clsx from 'clsx'

// Stacked sections: each one stays put once you have scrolled to its end, and the next section
// slides up over it like a sheet (rounded top, soft shadow). Tall sections still scroll all the
// way through first, because they pin by their bottom edge: top = screen height - own height.

type Props = {
  children: ReactNode
  /** Paint order; later sections need a higher layer to slide over earlier ones. */
  layer: number
  /** Give this section the rounded, shadowed top edge of a sheet sliding over the one before. */
  cover?: boolean
  className?: string
}

export const StackSection = ({ children, layer, cover = false, className }: Props) => {
  const ref = useRef<HTMLDivElement>(null)
  const [top, setTop] = useState(0)

  useLayoutEffect(() => {
    const node = ref.current
    if (!node) return
    const measure = () => setTop(Math.min(0, window.innerHeight - node.offsetHeight))
    measure()
    const observer = typeof ResizeObserver !== 'undefined' ? new ResizeObserver(measure) : null
    observer?.observe(node)
    window.addEventListener('resize', measure)
    return () => {
      observer?.disconnect()
      window.removeEventListener('resize', measure)
    }
  }, [])

  return (
    <div
      ref={ref}
      className={clsx(
        'sticky motion-reduce:static',
        cover && 'overflow-hidden rounded-t-[32px] shadow-[0_-24px_48px_-28px_rgba(15,23,42,0.28)] sm:rounded-t-[44px]',
        className
      )}
      style={{ top, zIndex: layer }}
    >
      {children}
    </div>
  )
}
