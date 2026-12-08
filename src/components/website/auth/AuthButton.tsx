import type { ButtonHTMLAttributes } from 'react'
import clsx from 'clsx'

import { ArrowIcon } from '@/components/website/PillButton'

// "Website / Pill button" as a real <button>: navy pill with a white arrow circle (dark), or white
// with a slate border and a navy circle (light). Shows a spinner in the circle while loading.

interface Props extends ButtonHTMLAttributes<HTMLButtonElement> {
  isLoading?: boolean
  tone?: 'dark' | 'light'
}

export const AuthButton = ({ isLoading, tone = 'dark', disabled, className, children, ...props }: Props) => (
  <button
    disabled={disabled || isLoading}
    aria-busy={isLoading || undefined}
    className={clsx(
      'group inline-flex items-center gap-4 rounded-full py-1.5 pl-6 pr-1.5 text-[15px] font-semibold transition-[transform,box-shadow,opacity] duration-300 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-600 focus-visible:ring-offset-2 enabled:hover:-translate-y-0.5 enabled:active:translate-y-0 disabled:cursor-wait disabled:opacity-80',
      tone === 'dark'
        ? 'bg-[#172554] text-white enabled:hover:shadow-[0_14px_30px_-12px_rgba(23,37,84,0.55)]'
        : 'border border-slate-300 bg-white text-slate-900 enabled:hover:shadow-[0_14px_30px_-14px_rgba(15,23,42,0.35)]',
      className
    )}
    {...props}
  >
    {children}
    <span
      className={clsx(
        'flex size-[42px] items-center justify-center rounded-full transition-transform duration-300 group-enabled:group-hover:translate-x-0.5 group-enabled:group-hover:-rotate-45',
        tone === 'dark' ? 'bg-white text-[#172554]' : 'bg-[#172554] text-white'
      )}
    >
      {isLoading ? (
        <svg aria-hidden="true" className="size-[18px] animate-spin" viewBox="0 0 24 24" fill="none">
          <circle cx="12" cy="12" r="9" stroke="currentColor" strokeOpacity="0.25" strokeWidth="3" />
          <path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" strokeWidth="3" strokeLinecap="round" />
        </svg>
      ) : (
        <ArrowIcon />
      )}
    </span>
  </button>
)
