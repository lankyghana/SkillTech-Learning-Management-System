import type { ReactNode } from 'react'

export interface TotalsCard {
  currency: string
  /** The headline line, already formatted in this currency. */
  headline: string
  /** Smaller lines under it, already formatted. */
  details: string[]
}

interface CurrencyTotalsProps {
  label: string
  title: string
  cards: TotalsCard[]
  empty: ReactNode
}

/**
 * One card per currency. Amounts in different currencies are never added together, so each
 * currency gets its own card, whatever the number of currencies.
 */
export const CurrencyTotals = ({ label, title, cards, empty }: CurrencyTotalsProps) => (
  <section aria-label={label} className="mb-4">
    {cards.length === 0 ? (
      <p className="rounded-[20px] bg-white px-5 py-4 text-sm text-text-soft">{empty}</p>
    ) : (
      <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
        {cards.map((card) => (
          <div key={card.currency} className="rounded-[20px] bg-white px-5 py-4">
            <p className="font-admin-mono text-xs uppercase tracking-wide text-text-soft">
              {title} · {card.currency}
            </p>
            <p className="mt-1 text-2xl font-bold text-text">{card.headline}</p>
            {card.details.map((line) => (
              <p key={line} className="text-xs text-text-soft">
                {line}
              </p>
            ))}
          </div>
        ))}
      </div>
    )}
  </section>
)
