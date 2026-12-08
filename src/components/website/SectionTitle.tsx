import type { ReactNode } from 'react'
import clsx from 'clsx'

// The website's section heading: a small spaced eyebrow ("PROGRAMS", Nunito SemiBold 12px) over a light 48px title
// whose last words are in blue italic ("Five tracks, one *weekly rhythm*").

export const Eyebrow = ({ children, className }: { children: ReactNode; className?: string }) => (
  <p className={clsx('font-portal text-[12px] font-semibold uppercase tracking-[0.14em] text-slate-600', className)}>{children}</p>
)

export const Accent = ({ children }: { children: ReactNode }) => <em className="font-light italic text-blue-600">{children}</em>

type Props = { eyebrow?: string; children: ReactNode; className?: string; as?: 'h1' | 'h2' }

export const SectionTitle = ({ eyebrow, children, className, as: Tag = 'h2' }: Props) => (
  <div className={clsx('flex flex-col gap-3', className)}>
    {eyebrow && <Eyebrow>{eyebrow}</Eyebrow>}
    <Tag className="font-portal text-[34px] font-light leading-[1.15] tracking-[-0.02em] text-slate-900 sm:text-[42px] lg:text-[48px]">{children}</Tag>
  </div>
)
