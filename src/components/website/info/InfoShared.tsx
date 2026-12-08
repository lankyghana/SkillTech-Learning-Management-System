import type { ReactNode } from 'react'
import clsx from 'clsx'
import { ArrowIcon } from '@/components/website/PillButton'

// Small building blocks shared by the About, Help center, Privacy policy and 404 pages.

/** The website's page gutter: 1440px max, 20/32/64px side padding. */
export const Container = ({ children, className }: { children: ReactNode; className?: string }) => (
  <div className={clsx('mx-auto w-full max-w-[1440px] px-5 sm:px-8 lg:px-16', className)}>{children}</div>
)

const pillClass = (tone: 'dark' | 'light') =>
  clsx(
    'group inline-flex shrink-0 items-center gap-4 rounded-full py-1.5 pl-6 pr-1.5 font-portal text-[15px] font-semibold transition-[transform,box-shadow] duration-300 hover:-translate-y-0.5 hover:shadow-[0_14px_30px_-12px_rgba(23,37,84,0.55)] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-600 focus-visible:ring-offset-2 motion-reduce:transition-none motion-reduce:hover:translate-y-0',
    tone === 'dark' ? 'bg-[#172554] text-white' : 'border border-slate-300 bg-white text-slate-900'
  )

const PillCircle = ({ tone }: { tone: 'dark' | 'light' }) => (
  <span
    className={clsx(
      'flex size-[42px] items-center justify-center rounded-full transition-transform duration-300 group-hover:translate-x-0.5 group-hover:-rotate-45 motion-reduce:transition-none',
      tone === 'dark' ? 'bg-white text-[#172554]' : 'bg-[#172554] text-white'
    )}
  >
    <ArrowIcon />
  </span>
)

/** Same look as PillButton, for plain links (mailto:) and form buttons. */
export const PillAnchor = ({ href, label, tone = 'light', className }: { href: string; label: string; tone?: 'dark' | 'light'; className?: string }) => (
  <a href={href} className={clsx(pillClass(tone), className)}>
    {label}
    <PillCircle tone={tone} />
  </a>
)

export const PillSubmit = ({ label, tone = 'dark', className }: { label: string; tone?: 'dark' | 'light'; className?: string }) => (
  <button type="submit" className={clsx(pillClass(tone), className)}>
    {label}
    <PillCircle tone={tone} />
  </button>
)

/** Large light page title with negative tracking. */
export const PageTitle = ({ children, className }: { children: ReactNode; className?: string }) => (
  <h1 className={clsx('font-portal text-[42px] font-light leading-[1.12] tracking-[-0.02em] text-slate-900 sm:text-[56px] lg:text-[66px]', className)}>{children}</h1>
)
