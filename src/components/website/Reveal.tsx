import { useEffect, useRef, useState, type ElementType, type ReactNode } from 'react'
import clsx from 'clsx'

// Fades and lifts its content into place the first time it scrolls into view (website redesign).
// The motion itself lives in index.css (.site-reveal), which turns it off under reduced motion.

type Props = {
  children: ReactNode
  as?: ElementType
  className?: string
  /** Milliseconds to wait, for staggering siblings. */
  delay?: number
}

export const Reveal = ({ children, as: Tag = 'div', className, delay = 0 }: Props) => {
  const ref = useRef<HTMLElement | null>(null)
  const [visible, setVisible] = useState(false)

  useEffect(() => {
    const node = ref.current
    if (!node) return
    if (typeof IntersectionObserver === 'undefined') {
      setVisible(true)
      return
    }
    const observer = new IntersectionObserver(
      (entries) => {
        if (entries.some((entry) => entry.isIntersecting)) {
          setVisible(true)
          observer.disconnect()
        }
      },
      { threshold: 0.15, rootMargin: '0px 0px -40px 0px' }
    )
    observer.observe(node)
    return () => observer.disconnect()
  }, [])

  return (
    <Tag ref={ref} className={clsx('site-reveal', visible && 'is-visible', className)} style={{ '--reveal-delay': `${delay}ms` } as React.CSSProperties}>
      {children}
    </Tag>
  )
}
