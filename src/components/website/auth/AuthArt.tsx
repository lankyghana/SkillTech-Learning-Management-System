import type { CSSProperties, ReactNode } from 'react'
import clsx from 'clsx'

import { useEntered } from '@/components/website/AuthShell'
import { publicAssetUrl } from '@/utils/assets'

// Art panels for the auth screens. Positions come from the 792 x 928 Figma frames and are kept as
// percentages so the cards stay in place when the panel is shorter or narrower than the design.

const at = (left: number, top: number): CSSProperties => ({ left: `${(left / 792) * 100}%`, top: `${(top / 928) * 100}%` })

type PanelProps = {
  image: string
  /** Opacity of the navy wash over the photo (0 to 1). */
  wash?: number
  title: ReactNode
  /** Width of the title block, in px. */
  titleWidth?: number
  titleSize?: number
  children?: ReactNode
}

const ArtPanel = ({ image, wash = 0, title, titleWidth = 600, titleSize = 56, children }: PanelProps) => {
  const entered = useEntered()

  return (
    <div className="absolute inset-0 overflow-hidden rounded-[32px]">
      <img
        src={image}
        alt=""
        className={clsx(
          'absolute inset-0 size-full object-cover motion-safe:transition-transform motion-safe:duration-[1800ms] motion-safe:ease-out',
          !entered && 'motion-safe:scale-[1.05]'
        )}
      />
      {wash > 0 && <div className="absolute inset-0 bg-[#172554]" style={{ opacity: wash }} />}
      {title && (
      <p
        className="absolute left-12 right-12 top-12 font-light leading-[normal] text-white"
        style={{ maxWidth: titleWidth, fontSize: `clamp(36px, 3.9vw, ${titleSize}px)`, letterSpacing: '-0.02em' }}
      >
        {title}
      </p>
      )}
      <div
        className={clsx(
          'motion-safe:transition-[opacity,transform] motion-safe:delay-300 motion-safe:duration-700 motion-safe:ease-[cubic-bezier(0.2,0.9,0.2,1)]',
          !entered && 'motion-safe:translate-y-4 motion-safe:opacity-0'
        )}
      >
        {children}
      </div>
    </div>
  )
}

const Widget = ({ style, className, children }: { style: CSSProperties; className?: string; children: ReactNode }) => (
  <div className={clsx('absolute rounded-[22px] bg-white/95 px-[18px] py-4 shadow-[0_18px_40px_-20px_rgba(15,23,42,0.45)]', className)} style={style}>
    {children}
  </div>
)

const Accent = ({ children }: { children: ReactNode }) => <span className="italic text-blue-100">{children}</span>

// The avatar sheet is a 4 x 4 grid of 3D portraits; offsets come from the Figma Avatar component.
const AVATAR_OFFSETS = {
  akosua: ['-4.35%', '-5.22%'],
  kofi: ['-330.43%', '-5.22%'],
  nana: ['-4.35%', '-113.91%'],
  elikem: ['-113.04%', '-113.91%'],
  kwabena: ['-113.04%', '-5.22%'],
} as const

const Avatar = ({ person, size, className }: { person: keyof typeof AVATAR_OFFSETS; size: number; className?: string }) => {
  const [left, top] = AVATAR_OFFSETS[person]
  return (
    <span className={clsx('relative block shrink-0 overflow-hidden rounded-full', className)} style={{ width: size, height: size }}>
      <img src={publicAssetUrl('/website/auth/avatars.jpg')} alt="" className="absolute size-[434.78%] max-w-none" style={{ left, top }} />
    </span>
  )
}

export const SignInArt = () => (
  <ArtPanel
    image={publicAssetUrl('/website/auth/art-signin.jpg')}
    wash={0.3}
    title={
      <>
        Your cohort is <Accent>waiting</Accent>
      </>
    }
  >
    <Widget style={at(48, 700)} className="flex w-[250px] flex-col gap-1.5">
      <span className="text-xs font-semibold text-slate-600">Live tonight</span>
      <span className="text-xl font-bold text-slate-900">CSS Grid in practice</span>
      <span className="text-[13px] text-slate-600">18:00 with Kwabena</span>
    </Widget>
    <Widget style={at(520, 600)} className="flex w-[200px] flex-col gap-1.5">
      <span className="flex">
        <Avatar person="akosua" size={30} className="-mr-2" />
        <Avatar person="kofi" size={30} className="-mr-2" />
        <Avatar person="nana" size={30} className="-mr-2" />
        <Avatar person="elikem" size={30} />
      </span>
      <span className="text-xs text-slate-600">38 classmates online</span>
    </Widget>
  </ArtPanel>
)

const STEPS = [
  { icon: 'icon-step-user.svg', title: 'Create your account', body: 'About two minutes', left: 48, top: 360 },
  { icon: 'icon-step-book.svg', title: 'Pick a program', body: 'Five tracks, new cohorts monthly', left: 138, top: 490 },
  { icon: 'icon-step-wallet.svg', title: 'Pay the first part', body: 'MoMo, card or bank transfer', left: 228, top: 620 },
]

export const RegisterArt = () => (
  <ArtPanel image={publicAssetUrl('/website/auth/art-register.jpg')} wash={0.25} title="Three steps to your first class" titleWidth={560} titleSize={52}>
    {STEPS.map((step) => (
      <Widget key={step.title} style={at(step.left, step.top)} className="flex w-[360px] items-center gap-3.5">
        <span className="flex size-12 shrink-0 items-center justify-center rounded-full bg-blue-50">
          <img src={publicAssetUrl(`/website/auth/${step.icon}`)} alt="" width={22} height={22} />
        </span>
        <span className="flex flex-col gap-px">
          <span className="text-base font-semibold text-slate-900">{step.title}</span>
          <span className="text-[13px] text-slate-600">{step.body}</span>
        </span>
      </Widget>
    ))}
  </ArtPanel>
)

export const InstructorArt = () => (
  <ArtPanel image={publicAssetUrl('/website/auth/art-instructor.jpg')} title="Your classes, marks and messages in one place" titleSize={50}>
    <Widget style={at(48, 560)} className="flex w-[300px] items-center gap-2.5">
      <Avatar person="kwabena" size={48} />
      <span className="flex flex-col gap-px">
        <span className="text-[15px] font-semibold text-slate-900">Kwabena Asare</span>
        <span className="text-xs text-slate-600">WEB 101, 42 students</span>
      </span>
    </Widget>
    <Widget style={at(400, 680)} className="flex w-[220px] flex-col gap-1.5">
      <span className="text-xs font-semibold text-slate-600">Waiting to grade</span>
      <span className="text-5xl font-light leading-none tracking-[-1.44px] text-slate-900">14</span>
    </Widget>
  </ArtPanel>
)

export const AdminArt = () => (
  <ArtPanel
    image={publicAssetUrl('/website/auth/art-instructor.jpg')}
    wash={0.35}
    title={
      <>
        Restricted <Accent>area</Accent>
      </>
    }
  >
    <div className="absolute left-1/2 top-1/2 flex size-[200px] -translate-x-1/2 -translate-y-1/2 items-center justify-center rounded-full bg-white/[0.12]">
      <span className="flex size-[130px] items-center justify-center rounded-full bg-white">
        <img src={publicAssetUrl('/website/auth/icon-lock.svg')} alt="" width={56} height={56} />
      </span>
    </div>
  </ArtPanel>
)

export const ResetArt = () => (
  <ArtPanel image={publicAssetUrl('/website/auth/art-register.jpg')} wash={0.1} title="Happens to everyone" titleWidth={560}>
    <Widget style={at(48, 700)} className="flex w-[300px] items-center gap-2.5">
      <span className="flex size-10 shrink-0 items-center justify-center rounded-full bg-green-50">
        <img src={publicAssetUrl('/website/auth/icon-mail-green.svg')} alt="" width={20} height={20} />
      </span>
      <span className="flex flex-col gap-px">
        <span className="text-[15px] font-semibold text-slate-900">Reset link sent</span>
        <span className="text-xs text-slate-600">Check your inbox</span>
      </span>
    </Widget>
  </ArtPanel>
)

export const VerifyArt = () => (
  <ArtPanel image={publicAssetUrl('/website/auth/art-verify.jpg')} wash={0.15} title={null}>
    <Widget style={at(48, 720)} className="flex w-[260px] flex-col gap-1.5">
      <span className="text-xs font-semibold text-slate-600">Next up</span>
      <span className="text-xl font-bold text-slate-900">Pick your program</span>
    </Widget>
  </ArtPanel>
)
