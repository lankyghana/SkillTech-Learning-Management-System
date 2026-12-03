import clsx from 'clsx'

export interface FilterTabOption {
  value: string
  label: string
  /** Shown beside the label. Leave undefined while the figure is still loading. */
  count?: number
}

interface FilterTabsProps {
  label: string
  options: FilterTabOption[]
  value: string
  onChange: (value: string) => void
}

/** Pill-shaped filter buttons. They narrow one list, so they are toggle buttons, not page tabs. */
export const FilterTabs = ({ label, options, value, onChange }: FilterTabsProps) => (
  <div role="group" aria-label={label} className="inline-flex max-w-full flex-wrap gap-1 rounded-full border border-slate-200 bg-white p-1">
    {options.map((option) => {
      const selected = option.value === value
      return (
        <button
          key={option.value}
          type="button"
          aria-pressed={selected}
          onClick={() => onChange(option.value)}
          className={clsx(
            'h-9 rounded-full px-4 text-sm font-semibold transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary',
            selected ? 'bg-admin-navy text-white' : 'text-text-soft hover:text-text'
          )}
        >
          {option.label}
          {option.count !== undefined && <span className="ml-1.5 font-normal">{option.count.toLocaleString('en-GB')}</span>}
        </button>
      )
    })}
  </div>
)
