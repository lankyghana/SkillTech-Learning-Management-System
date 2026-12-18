import { Button } from '@/components/ui/Button'
import { formatCurrency } from '@/utils/format'

/** What the server quoted for a course. Every amount is the server's; nothing is worked out here. */
export type EnrollmentQuote = {
  course_id: string
  currency: string
  total_price: number
  enrollment_fee: number
  balance_due: number
  start_date?: string | null
  is_free?: boolean
  /** The price before a discount code. */
  original_total?: number
  discount?: { code: string; amount: number; covers_total: boolean } | null
  payable_now?: number
}

const Row = ({ label, value, tone }: { label: string; value: string; tone?: string }) => (
  <div className="flex items-center justify-between text-sm">
    <span className="text-text-soft">{label}</span>
    <span className={`font-semibold ${tone ?? 'text-text'}`}>{value}</span>
  </div>
)

interface CodeProps {
  input: string
  onInput: (value: string) => void
  onApply: () => void
  onRemove: () => void
  error: string | null
  disabled: boolean
}

/** The prices, with or without a discount code, and the box to apply or remove one. */
export const QuoteSummary = ({ quote, code }: { quote: EnrollmentQuote; code: CodeProps }) => {
  const money = (amount: number) => formatCurrency(Number(amount), quote.currency)

  return (
    <>
      <div className="space-y-2">
        {quote.discount ? (
          <>
            <Row label="Original price" value={money(Number(quote.original_total))} />
            <Row label={`Discount (${quote.discount.code})`} value={`−${money(quote.discount.amount)}`} tone="text-green-700" />
            <Row label="You pay" value={money(quote.payable_now ?? quote.total_price)} />
          </>
        ) : (
          <>
            <Row label="Course total" value={money(quote.total_price)} />
            <Row label="Enrollment fee today" value={money(quote.enrollment_fee)} />
            <Row label="Balance due later" value={money(quote.balance_due)} />
          </>
        )}
      </div>

      <div className="space-y-1">
        {quote.discount ? (
          <div className="flex items-center justify-between text-sm">
            <span className="text-text-soft">Code {quote.discount.code} applied</span>
            <button type="button" onClick={code.onRemove} disabled={code.disabled} className="font-semibold text-primary hover:underline disabled:opacity-50">
              Remove
            </button>
          </div>
        ) : (
          <form
            className="flex gap-2"
            onSubmit={(event) => {
              event.preventDefault()
              code.onApply()
            }}
          >
            <input
              type="text"
              aria-label="Discount code"
              placeholder="Discount code"
              value={code.input}
              maxLength={60}
              onChange={(event) => code.onInput(event.target.value)}
              className="h-11 min-w-0 flex-1 rounded-full border border-slate-300 bg-white px-4 text-sm uppercase text-text focus:outline-none focus:ring-2 focus:ring-primary"
            />
            <Button type="submit" variant="secondary" disabled={!code.input.trim() || code.disabled}>
              Apply
            </Button>
          </form>
        )}
        {code.error && (
          <p role="alert" className="text-sm text-red-700">
            {code.error}
          </p>
        )}
      </div>
    </>
  )
}
