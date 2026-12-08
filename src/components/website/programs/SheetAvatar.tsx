import clsx from 'clsx'
import { publicAssetUrl } from '@/utils/assets'

// The Figma "Avatar" component: 3D profile pictures cropped from one sheet image.

const crops = {
  akosua: [-4.35, -5.22],
  kwabena: [-113.04, -5.22],
  adwoa: [-221.74, -5.22],
  kofi: [-330.43, -5.22],
  nana: [-4.35, -113.91],
  elikem: [-113.04, -113.91],
} as const

export type SheetPerson = keyof typeof crops

export const SheetAvatar = ({ person, className }: { person: SheetPerson; className?: string }) => {
  const [left, top] = crops[person]
  return (
    <span className={clsx('relative block shrink-0 overflow-hidden rounded-full', className)} aria-hidden="true">
      <img
        src={publicAssetUrl('/website/programs/avatars-sheet.jpg')}
        alt=""
        loading="lazy"
        className="absolute max-w-none"
        style={{ width: '434.78%', height: '434.78%', left: `${left}%`, top: `${top}%` }}
      />
    </span>
  )
}
