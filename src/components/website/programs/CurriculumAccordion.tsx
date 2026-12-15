import { useId, useState } from 'react'
import clsx from 'clsx'
import { publicAssetUrl } from '@/utils/assets'

// The course outline as "Website / FAQ item" rows: a question line with a round toggle that
// turns navy and rotates into a cross when the row is open.

export type CurriculumRow = { id: string; title: string; body: string | null }

const Row = ({ row, open, onToggle }: { row: CurriculumRow; open: boolean; onToggle: () => void }) => {
  const panelId = useId()
  return (
    <div className="border-t border-slate-200">
      <button
        type="button"
        aria-expanded={open}
        aria-controls={panelId}
        onClick={onToggle}
        className="group flex w-full items-center gap-4 py-6 text-left focus-visible:outline-none"
      >
        <span className="flex-1 font-portal text-[18px] font-medium text-slate-900 transition-colors group-hover:text-blue-700 sm:text-[20px]">{row.title}</span>
        <span
          className={clsx(
            'flex size-[42px] shrink-0 items-center justify-center rounded-full border transition-[background-color,border-color,transform] duration-300 group-focus-visible:ring-2 group-focus-visible:ring-blue-600',
            open ? 'rotate-45 border-[#172554] bg-[#172554]' : 'border-slate-300 bg-white group-hover:border-slate-400'
          )}
        >
          <img src={open ? publicAssetUrl('/website/programs/icon-plus-white.svg') : publicAssetUrl('/website/programs/icon-plus.svg')} alt="" width={18} height={18} />
        </span>
      </button>
      <div id={panelId} className={clsx('grid transition-[grid-template-rows] duration-300 ease-out', open ? 'grid-rows-[1fr]' : 'grid-rows-[0fr]')}>
        <div className="overflow-hidden">
          <p className="pb-6 pr-14 font-portal text-[16px] leading-[25px] text-slate-600">{row.body || 'Details for this module are shared with your cohort.'}</p>
        </div>
      </div>
    </div>
  )
}

export const CurriculumAccordion = ({ rows }: { rows: CurriculumRow[] }) => {
  const [openId, setOpenId] = useState<string | null>(rows[0]?.id ?? null)
  return (
    <div className="flex flex-col">
      {rows.map((row) => (
        <Row key={row.id} row={row} open={openId === row.id} onToggle={() => setOpenId((current) => (current === row.id ? null : row.id))} />
      ))}
    </div>
  )
}
