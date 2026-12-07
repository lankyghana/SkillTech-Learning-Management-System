import { Link } from 'react-router-dom'
import clsx from 'clsx'
import { ArrowDown, ArrowUp, ArrowUpRight } from 'lucide-react'

/** A figure is a real number, or says why there is none. It never falls back to zero. */
export type Figure =
  | { status: 'loading' }
  | { status: 'ready'; value: number; hint: string }
  /** Money in one or more currencies, never added together. The first line is the biggest. */
  | { status: 'money'; lines: { currency: string; compact: string; exact: string }[]; hint: string; tone?: 'alert'; trend?: 'up' | 'down' }
  | { status: 'error' }
  | { status: 'unavailable'; reason: string }

interface StatCardProps {
  title: string
  figure: Figure
  /** The blue card that leads the row in the design. */
  featured?: boolean
  link?: { to: string; label: string }
}

export const StatCard = ({ title, figure, featured = false, link }: StatCardProps) => {
  const headingId = `stat-${title.toLowerCase()}`
  const soft = featured ? 'text-white/85' : 'text-text-soft'

  return (
    <article
      aria-labelledby={headingId}
      aria-busy={figure.status === 'loading'}
      className={clsx(
        'relative flex min-h-[172px] flex-col overflow-hidden rounded-[24px] p-[22px]',
        featured ? 'bg-primary text-white' : 'bg-white text-text'
      )}
    >
      {featured && (
        <svg className="pointer-events-none absolute inset-0 h-full w-full text-white/10" aria-hidden="true">
          {[60, 100, 140, 180, 220].map((radius) => (
            <circle key={radius} cx="100%" cy="100%" r={radius} fill="none" stroke="currentColor" />
          ))}
        </svg>
      )}

      <div className="relative flex min-h-[40px] items-start justify-between gap-3">
        <h2 id={headingId} className={clsx('pt-2 font-admin text-base font-semibold', featured ? 'text-white' : 'text-text')}>
          {title}
        </h2>
        {link && (
          <Link
            to={link.to}
            aria-label={link.label}
            className={clsx(
              'flex h-10 w-10 shrink-0 items-center justify-center rounded-full focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2',
              featured
                ? 'bg-white text-primary focus-visible:ring-white focus-visible:ring-offset-primary'
                : 'border border-text text-text hover:bg-admin-panel focus-visible:ring-primary'
            )}
          >
            <ArrowUpRight className="h-4 w-4" aria-hidden="true" />
          </Link>
        )}
      </div>

      <div className="relative mt-auto pt-3">
        {figure.status === 'loading' && (
          <div className="space-y-3">
            <span className="sr-only">Loading</span>
            <div className={clsx('h-11 w-24 animate-pulse rounded-xl', featured ? 'bg-white/30' : 'bg-slate-200')} />
            <div className={clsx('h-3 w-36 animate-pulse rounded', featured ? 'bg-white/30' : 'bg-slate-200')} />
          </div>
        )}

        {figure.status === 'ready' && (
          <>
            <p className="text-[52px] font-bold leading-none tracking-tight">{figure.value.toLocaleString('en-GB')}</p>
            <p className={clsx('mt-3 text-xs', featured ? 'text-white/85' : 'text-primary')}>{figure.hint}</p>
          </>
        )}

        {figure.status === 'money' && (
          <>
            {figure.lines.map((line, index) => (
              <p
                key={line.currency}
                className={clsx(index === 0 ? 'text-[36px] font-bold leading-none tracking-tight xl:text-[40px]' : 'mt-1.5 text-lg font-semibold leading-tight')}
              >
                <span aria-hidden="true">{line.compact}</span>
                <span className="sr-only">{line.exact}</span>
              </p>
            ))}
            <p className={clsx('mt-3 flex items-center gap-2 text-xs', featured ? 'text-white/85' : figure.tone === 'alert' ? 'text-red-600' : 'text-primary')}>
              {figure.trend && (
                <span aria-hidden="true" className="flex h-[18px] w-[18px] shrink-0 items-center justify-center rounded-[5px] border border-current">
                  {figure.trend === 'up' ? <ArrowUp className="h-3 w-3" /> : <ArrowDown className="h-3 w-3" />}
                </span>
              )}
              {figure.hint}
            </p>
          </>
        )}

        {figure.status === 'error' && (
          <>
            <p className="text-[52px] font-bold leading-none" aria-hidden="true">
              —
            </p>
            <p className={clsx('mt-3 text-xs', soft)}>Couldn&apos;t load this figure</p>
          </>
        )}

        {figure.status === 'unavailable' && (
          <>
            <p className="text-2xl font-bold leading-tight">Not available yet</p>
            <p className={clsx('mt-2 text-xs', soft)}>{figure.reason}</p>
          </>
        )}
      </div>
    </article>
  )
}
