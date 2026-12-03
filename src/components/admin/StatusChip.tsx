import clsx from 'clsx'

const TONES = {
  green: 'bg-green-50 text-green-700',
  amber: 'bg-amber-50 text-amber-700',
  red: 'bg-red-50 text-red-700',
  blue: 'bg-blue-50 text-blue-700',
  grey: 'bg-slate-100 text-slate-600',
} as const

export type ChipTone = keyof typeof TONES

/** A small status label. The words carry the meaning; colour only reinforces it. */
export const StatusChip = ({ tone, children }: { tone: ChipTone; children: string }) => (
  <span className={clsx('inline-flex items-center whitespace-nowrap rounded-full px-3 py-1 text-xs font-semibold', TONES[tone])}>
    {children}
  </span>
)
