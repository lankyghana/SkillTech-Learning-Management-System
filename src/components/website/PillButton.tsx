import { Link } from 'react-router-dom'
import clsx from 'clsx'

// "Website / Pill button": a label with a round arrow on the right. Dark is navy with a white
// circle; light is white with a navy circle (used on the blue call-to-action panels).

type Props = {
  to: string
  label: string
  tone?: 'dark' | 'light'
  className?: string
  onClick?: () => void
}

export const ArrowIcon = ({ className }: { className?: string }) => (
  <svg aria-hidden="true" viewBox="0 0 19 19" width="19" height="19" fill="none" className={className}>
    <path d="M3.958 9.5h11.084M10.292 14.25 15.042 9.5l-4.75-4.75" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" />
  </svg>
)

export const PillButton = ({ to, label, tone = 'dark', className, onClick }: Props) => (
  <Link
    to={to}
    onClick={onClick}
    className={clsx(
      'group inline-flex items-center gap-4 rounded-full py-1.5 pl-6 pr-1.5 font-portal text-[15px] font-semibold transition-[transform,box-shadow] duration-300 hover:-translate-y-0.5 hover:shadow-[0_14px_30px_-12px_rgba(23,37,84,0.55)] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-600 focus-visible:ring-offset-2',
      tone === 'dark' ? 'bg-[#172554] text-white' : 'bg-white text-slate-900',
      className
    )}
  >
    {label}
    <span
      className={clsx(
        'flex size-[42px] items-center justify-center rounded-full transition-transform duration-300 group-hover:translate-x-0.5 group-hover:-rotate-45',
        tone === 'dark' ? 'bg-white text-[#172554]' : 'bg-[#172554] text-white'
      )}
    >
      <ArrowIcon />
    </span>
  </Link>
)
