import { useId, type ReactNode } from 'react'
import clsx from 'clsx'
import { publicAssetUrl } from '@/utils/assets'

// "Website / FAQ item": a question row with a round toggle. The + turns into an × and the
// answer slides open (grid-rows 0fr -> 1fr), so the height animates without measuring.

type Props = {
  question: string
  answer: ReactNode
  open: boolean
  onToggle: () => void
  /** "large" is the Top questions list; "compact" is the rows inside a topic card. */
  size?: 'large' | 'compact'
}

export const AccordionItem = ({ question, answer, open, onToggle, size = 'large' }: Props) => {
  const id = useId()
  const buttonId = `${id}-q`
  const panelId = `${id}-a`
  const large = size === 'large'

  return (
    <div className={clsx('border-t border-slate-200', large ? 'py-6' : 'py-3')}>
      <h3 className="font-portal m-0">
        <button
          id={buttonId}
          type="button"
          aria-expanded={open}
          aria-controls={panelId}
          onClick={onToggle}
          className="group flex w-full items-center gap-4 rounded-lg text-left font-portal focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-600 focus-visible:ring-offset-4"
        >
          <span className={clsx('flex-1 font-medium text-slate-900', large ? 'text-[18px] sm:text-[20px]' : 'text-[16px]')}>{question}</span>
          {large ? (
            <span
              aria-hidden="true"
              className={clsx(
                'flex size-[42px] shrink-0 items-center justify-center rounded-full border transition-colors duration-300 motion-reduce:transition-none',
                open ? 'border-[#172554] bg-[#172554]' : 'border-slate-300 bg-white group-hover:border-slate-400'
              )}
            >
              <img
                src={publicAssetUrl('/website/info/icon-plus.svg')}
                alt=""
                width={18}
                height={18}
                className={clsx('transition-[transform,filter] duration-300 motion-reduce:transition-none', open && 'rotate-45 brightness-0 invert')}
              />
            </span>
          ) : (
            <img
              src={publicAssetUrl('/website/info/topic-arrow.svg')}
              alt=""
              aria-hidden="true"
              width={18}
              height={18}
              className={clsx('shrink-0 transition-transform duration-300 motion-reduce:transition-none', open ? 'rotate-90' : 'group-hover:translate-x-0.5')}
            />
          )}
        </button>
      </h3>
      <div
        id={panelId}
        role="region"
        aria-labelledby={buttonId}
        className={clsx(
          'grid transition-[grid-template-rows,opacity] duration-300 ease-out motion-reduce:transition-none',
          open ? 'grid-rows-[1fr] opacity-100' : 'grid-rows-[0fr] opacity-0'
        )}
      >
        <div className={clsx('overflow-hidden transition-[visibility] duration-300 motion-reduce:transition-none', !open && 'invisible')}>
          <div className={clsx('font-portal text-slate-600', large ? 'pt-3 text-[16px] leading-[25px]' : 'pt-2 text-[15px] leading-[1.55]')}>{answer}</div>
        </div>
      </div>
    </div>
  )
}
