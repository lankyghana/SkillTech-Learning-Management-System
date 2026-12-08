import { useCallback, useEffect, useRef, useState, type MouseEvent } from 'react'

// Flip cards turn over on hover with a mouse. Touch screens have no hover, so there the first tap
// turns the card over (and stays on the page) and a second tap on the flipped card follows its
// link. Tapping anywhere else turns it back. With a mouse, clicks go straight through.

const canHover = () => typeof window !== 'undefined' && typeof window.matchMedia === 'function' && window.matchMedia('(hover: hover)').matches

export const useTapToFlip = <T extends HTMLElement>() => {
  const [flipped, setFlipped] = useState(false)
  const ref = useRef<T>(null)

  useEffect(() => {
    if (!flipped) return
    const away = (event: Event) => {
      if (!ref.current?.contains(event.target as Node)) setFlipped(false)
    }
    document.addEventListener('pointerdown', away)
    return () => document.removeEventListener('pointerdown', away)
  }, [flipped])

  const onClick = useCallback(
    (event: MouseEvent) => {
      if (canHover() || flipped) return
      event.preventDefault()
      setFlipped(true)
    },
    [flipped]
  )

  return { ref, flipped, onClick }
}
