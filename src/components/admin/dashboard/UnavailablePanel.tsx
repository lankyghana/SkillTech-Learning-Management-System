import clsx from 'clsx'

interface UnavailablePanelProps {
  title: string
  /** The panel's headline in the design, said as what is true today. */
  heading: string
  /** Why there is nothing to show. */
  reason: string
  /** The dark panel from the design (the reminder run). */
  navy?: boolean
}

/**
 * A panel the design has but nothing behind it yet. It says so, in the design's shape, and shows
 * no number, chart or button that would suggest otherwise.
 */
export const UnavailablePanel = ({ title, heading, reason, navy = false }: UnavailablePanelProps) => (
  <section
    aria-label={title}
    className={clsx('relative flex h-full min-h-[220px] flex-col overflow-hidden rounded-[24px] p-5 sm:p-[22px]', navy ? 'bg-admin-navy text-white' : 'bg-white text-text')}
  >
    {navy && (
      <svg className="pointer-events-none absolute inset-0 h-full w-full text-white/10" aria-hidden="true">
        {[80, 120, 160, 200, 240, 280].map((radius) => (
          <circle key={radius} cx="100%" cy="100%" r={radius} fill="none" stroke="currentColor" />
        ))}
      </svg>
    )}
    <h2 className={clsx('relative text-lg font-semibold', navy ? 'text-white' : 'text-text')}>{title}</h2>
    <div className="relative mt-auto pt-6">
      <p className={clsx('text-2xl font-bold leading-tight', navy ? 'text-white' : 'text-text')}>{heading}</p>
      <p className={clsx('mt-2 text-sm', navy ? 'text-white/80' : 'text-text-soft')}>{reason}</p>
    </div>
  </section>
)
