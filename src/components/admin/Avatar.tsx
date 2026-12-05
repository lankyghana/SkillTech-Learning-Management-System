import { useState } from 'react'
import clsx from 'clsx'

const SIZES = {
  sm: 'h-7 w-7 text-[11px]',
  md: 'h-11 w-11 text-sm',
  lg: 'h-24 w-24 text-3xl',
} as const

const initialsOf = (name: string) =>
  name
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((part) => part[0]?.toUpperCase())
    .join('')

interface AvatarProps {
  name: string
  src?: string | null
  size?: keyof typeof SIZES
  className?: string
}

/** A person's photo, or their initials when there is none or it fails to load. */
export const Avatar = ({ name, src, size = 'md', className }: AvatarProps) => {
  const [broken, setBroken] = useState<string | null>(null)
  const photo = src && src !== broken ? src : null

  if (photo) {
    return <img src={photo} alt="" onError={() => setBroken(photo)} className={clsx('shrink-0 rounded-full object-cover', SIZES[size], className)} />
  }

  return (
    <span
      aria-hidden="true"
      className={clsx(
        'flex shrink-0 items-center justify-center rounded-full bg-primary-surface font-bold text-admin-navy',
        SIZES[size],
        className
      )}
    >
      {initialsOf(name)}
    </span>
  )
}
