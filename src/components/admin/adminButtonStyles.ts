import clsx from 'clsx'

const base =
  'inline-flex h-[47px] items-center justify-center gap-2 whitespace-nowrap rounded-full px-[22px] text-[15px] font-semibold transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-60'

const VARIANTS = {
  primary: 'bg-primary text-white hover:bg-primary-dark',
  navy: 'bg-admin-navy text-white hover:bg-blue-900',
  outline: 'border border-slate-300 bg-white text-text hover:bg-slate-50',
  danger: 'border border-red-300 bg-white text-red-700 hover:bg-red-50',
} as const

/** Flat pill buttons from the admin design. Apply to a button or a link. */
export const adminButton = (variant: keyof typeof VARIANTS = 'primary') => clsx(base, VARIANTS[variant])
