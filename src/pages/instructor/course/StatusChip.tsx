import clsx from 'clsx'

/** The green "Published" or amber "Draft" chip of the instructor course screens (#67, #68). */
export const StatusChip = ({ published }: { published: boolean }) => (
  <span className={clsx('shrink-0 rounded-md px-2 py-0.5 text-[11px] font-semibold', published ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-700')}>
    {published ? 'Published' : 'Draft'}
  </span>
)
