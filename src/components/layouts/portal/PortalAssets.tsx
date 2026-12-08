import clsx from 'clsx'
import type { CSSProperties } from 'react'
import { publicAssetUrl } from '@/utils/assets'

// Assets exported from the Figma design system ("SkillTech" file, Student and Instructor portals).
// Files live in public/portal/.

export type PortalIconName =
  | 'grid'
  | 'book'
  | 'clip'
  | 'list'
  | 'chart'
  | 'wallet'
  | 'note'
  | 'user'
  | 'settings'
  | 'help'
  | 'logout'
  | 'search'
  | 'mail'
  | 'bell'
  | 'upright'
  | 'up'
  | 'video'
  | 'plus'
  | 'users'
  | 'mega'
  | 'cal'

/**
 * A Figma icon drawn through a CSS mask, so it keeps the exact Figma shape while its colour
 * follows `currentColor` (for example blue when the menu item is the current page).
 */
export const PortalIcon = ({ name, size = 22, className }: { name: PortalIconName; size?: number; className?: string }) => {
  const url = `url(${publicAssetUrl(`/portal/icon-${name}.svg`)})`
  const style: CSSProperties = {
    width: size,
    height: size,
    maskImage: url,
    WebkitMaskImage: url,
    maskSize: '100% 100%',
    WebkitMaskSize: '100% 100%',
    maskRepeat: 'no-repeat',
    WebkitMaskRepeat: 'no-repeat',
  }
  return <span aria-hidden="true" className={clsx('inline-block shrink-0 bg-current', className)} style={style} />
}

/** The SkillTech Cohort logo, cropped from the source image exactly as in Figma (168 × 48). */
export const PortalLogo = ({ className }: { className?: string }) => (
  <span className={clsx('relative block h-12 w-[168px] shrink-0 overflow-hidden mix-blend-multiply', className)}>
    <img
      src={publicAssetUrl('/portal/logo.jpg')}
      alt="SkillTech Cohort"
      className="absolute left-[-10.29%] top-[-86.87%] h-[279.33%] w-[119.62%] max-w-none"
    />
  </span>
)

/** Round profile picture, falling back to initials when the user has no photo. */
export const PortalAvatar = ({ name, src, size = 44 }: { name: string; src?: string | null; size?: number }) => {
  const initials =
    name
      .split(/\s+/)
      .filter(Boolean)
      .slice(0, 2)
      .map((part) => part.charAt(0).toUpperCase())
      .join('') || 'S'

  return src ? (
    <img src={src} alt="" className="shrink-0 rounded-full object-cover" style={{ width: size, height: size }} />
  ) : (
    <span
      aria-hidden="true"
      className="flex shrink-0 items-center justify-center rounded-full bg-sky-200 text-sm font-bold text-blue-950"
      style={{ width: size, height: size }}
    >
      {initials}
    </span>
  )
}
