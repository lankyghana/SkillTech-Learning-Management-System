import clsx from 'clsx'
import { publicAssetUrl } from '@/utils/assets'

// "Avatar" from the Figma file: one round crop of the shared avatar sheet (/website/avatars.jpg).
// Each person is a fixed offset into the sheet, scaled so any size from 24 to 96px works.

export const AVATAR_PEOPLE = {
  akosua: { name: 'Akosua Mensah', left: -4.35, top: -5.22 },
  kwabena: { name: 'Kwabena Asare', left: -113.04, top: -5.22 },
  kofi: { name: 'Kofi Adjei', left: -330.43, top: -5.22 },
  nana: { name: 'Nana Ama Ofori', left: -4.35, top: -113.91 },
  elikem: { name: 'Elikem Tsikata', left: -113.04, top: -113.91 },
  yaw: { name: 'Yaw Darko', left: -221.74, top: -113.91 },
  abena: { name: 'Abena Owusu', left: -330.43, top: -222.61 },
} as const

export type AvatarPerson = keyof typeof AVATAR_PEOPLE

type Props = { person: AvatarPerson; size?: number; className?: string; decorative?: boolean }

export const Avatar = ({ person, size = 40, className, decorative = true }: Props) => {
  const p = AVATAR_PEOPLE[person]
  return (
    <span
      role={decorative ? undefined : 'img'}
      aria-hidden={decorative || undefined}
      aria-label={decorative ? undefined : p.name}
      className={clsx('relative inline-block shrink-0 overflow-hidden rounded-full bg-blue-100', className)}
      style={{ width: size, height: size }}
    >
      <img src={publicAssetUrl('/website/avatars.jpg')} alt="" className="absolute max-w-none" style={{ width: '434.78%', height: '434.78%', left: `${p.left}%`, top: `${p.top}%` }} />
    </span>
  )
}

export const AvatarStack = ({ people, size = 28 }: { people: AvatarPerson[]; size?: number }) => (
  <span className="flex items-center">
    {people.map((person, i) => (
      <Avatar key={person} person={person} size={size} className={clsx('ring-2 ring-white', i > 0 && '-ml-2')} />
    ))}
  </span>
)
