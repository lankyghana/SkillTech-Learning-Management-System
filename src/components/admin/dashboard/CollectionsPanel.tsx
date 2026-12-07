import { useState } from 'react'
import { AdminErrorNotice } from '@/components/admin/AdminErrorNotice'
import { collectionsSeries, compactMoney, weekPeriods } from '@/components/admin/dashboard/dashboardFigures'
import { useAdminQuery } from '@/hooks/useAdminQuery'
import { formatMinor } from '@/lib/money'
import { getPaymentTotals } from '@/services/adminApi'

const CHART_HEIGHT = 140
const WEEKS = 7

// This week is not over, so unless it is the selected bar it is hatched: it is still growing.
const HATCH = {
  backgroundImage: 'repeating-linear-gradient(135deg, #cbd5e1 0 4px, #e2e8f0 4px 8px)',
}

/** Confirmed money for each of the last seven weeks, in one currency. Pick a bar to read its amount. */
export const CollectionsPanel = () => {
  const [now] = useState(() => new Date())
  const weeks = weekPeriods(now, WEEKS)
  // Nothing is picked until the reader picks a bar: then it is this week, the one they came to see.
  const [picked, setPicked] = useState<number | null>(null)

  const { state, retry } = useAdminQuery(
    async (signal) => collectionsSeries(weeks, await Promise.all(weeks.map((week) => getPaymentTotals(week, signal)))),
    weeks[0].from,
    "We couldn't load the weekly figures. Check your connection and try again."
  )

  const series = state.status === 'ready' ? state.data : null
  const highest = series ? Math.max(...series.weeks.map((week) => week.minor)) : 0
  const selected = picked ?? WEEKS - 1

  return (
    <section aria-label="Collections by week" aria-busy={state.status === 'loading'} className="flex h-full flex-col rounded-[24px] bg-white p-5 sm:p-[22px]">
      <div className="flex items-baseline justify-between gap-3">
        <h2 className="text-lg font-semibold text-text">Collections by week</h2>
        <p className="font-admin-mono text-xs text-text-soft">{series?.currency ? `${series.currency}, confirmed` : 'Confirmed payments'}</p>
      </div>

      {state.status === 'error' && (
        <div className="mt-4">
          <AdminErrorNotice message={state.message} onRetry={retry} />
        </div>
      )}

      {state.status === 'loading' && (
        <div className="mt-8 flex items-end gap-2" style={{ height: CHART_HEIGHT + 20 }}>
          <span className="sr-only">Loading</span>
          {[60, 90, 140, 100, 80, 120, 70].map((height, index) => (
            <div key={index} className="flex-1 animate-pulse rounded-full bg-slate-200" style={{ height }} />
          ))}
        </div>
      )}

      {series && series.currency === null && (
        <p className="mt-6 rounded-2xl bg-admin-panel px-4 py-6 text-sm text-text-soft">No confirmed payments in the last {WEEKS} weeks.</p>
      )}

      {series && series.currency !== null && (
        <>
          <ol className="mt-auto flex items-end gap-2 pt-8" aria-label={`Confirmed payments in ${series.currency}, by week`}>
            {series.weeks.map((week, index) => {
              // Each bar is sized against the biggest week; a week with nothing is a stub, not a gap.
              const height = week.minor > 0 ? Math.max(14, Math.round((week.minor / highest) * CHART_HEIGHT)) : 8
              const isSelected = index === selected
              const top = week.minor > 0 && week.minor === highest

              return (
                <li key={week.from} className="flex min-w-0 flex-1 flex-col items-center gap-2">
                  <div className="relative flex w-full flex-col items-center justify-end" style={{ height: CHART_HEIGHT + 28 }}>
                    <button
                      type="button"
                      onClick={() => setPicked(index)}
                      onMouseEnter={() => setPicked(index)}
                      onFocus={() => setPicked(index)}
                      aria-pressed={isSelected}
                      aria-label={`${week.label}${week.current ? ' (so far)' : ''}: ${formatMinor(week.minor, series.currency!)}`}
                      className={`relative flex w-full justify-center rounded-full pt-2.5 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2 ${
                        isSelected ? 'bg-blue-300' : top ? 'bg-admin-navy' : week.current ? '' : 'bg-primary'
                      }`}
                      style={{ height, ...(week.current && !isSelected && !top ? HATCH : {}) }}
                    >
                      {isSelected && <span aria-hidden="true" className="h-2.5 w-2.5 rounded-full border-[3px] border-primary bg-white" />}
                      {isSelected && (
                        <span
                          aria-hidden="true"
                          className="absolute -top-7 left-1/2 -translate-x-1/2 whitespace-nowrap rounded-md border border-slate-200 bg-white px-1.5 py-0.5 font-admin-mono text-[10px] text-text shadow-sm"
                        >
                          {week.minor > 0 ? compactMoney(week.minor, '').trim() : '0'}
                        </span>
                      )}
                    </button>
                  </div>
                  <span className="font-admin-mono text-[10px] text-text-soft sm:text-xs">{week.label}</span>
                </li>
              )
            })}
          </ol>
          <p className="mt-4 text-xs text-text-soft">
            The last bar is this week, still in progress. Payments are counted by the day they were started.
            {series.otherCurrencies && ' Other currencies are not shown here.'}
          </p>
        </>
      )}
    </section>
  )
}
