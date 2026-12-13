import { Link } from 'react-router-dom'
import { AdminErrorNotice } from '@/components/admin/AdminErrorNotice'
import { useAdminQuery } from '@/hooks/useAdminQuery'
import { formatMinor } from '@/lib/money'
import { getPaymentOverview } from '@/services/adminApi'

const count = (value: number) => value.toLocaleString('en-GB')

const linkStyles = 'mt-1 inline-block rounded text-xs font-semibold text-primary hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary'

/**
 * The platform's payment position at a glance, one card per currency (currencies are never added
 * together). Every figure links to the records behind it: collected to the successful
 * transactions, outstanding to the balances, overdue to the installments past due date plus grace.
 */
export const PaymentOverviewPanel = () => {
  const { state, retry } = useAdminQuery((signal) => getPaymentOverview(signal), 'payment-overview', "We couldn't load the payment overview. Check your connection and try again.")

  if (state.status === 'error') return <AdminErrorNotice message={state.message} onRetry={retry} />
  if (state.status !== 'ready') {
    return <div aria-busy="true" aria-label="Loading the payment overview" className="mb-4 h-28 animate-pulse rounded-[20px] bg-white" />
  }

  const { currencies, overdue_truncated: truncated } = state.data
  if (currencies.length === 0) {
    return <p className="mb-4 rounded-[20px] bg-white px-5 py-4 text-sm text-text-soft">No payments, balances or installments yet.</p>
  }

  return (
    <section aria-label="Payment overview" className="mb-4">
      <div className="grid gap-3 xl:grid-cols-2">
        {currencies.map((row) => {
          const code = row.currency ?? ''
          const collectedQuery = new URLSearchParams({ status: 'successful', ...(code ? { currency: code } : {}) }).toString()
          return (
            <div key={code || 'default'} aria-label={`Position in ${code || 'the platform currency'}`} role="group" className="rounded-[20px] bg-white px-5 py-4">
              <p className="font-admin-mono text-xs uppercase tracking-wide text-text-soft">{code || 'Platform currency'}</p>
              <div className="mt-2 grid gap-4 sm:grid-cols-3">
                <div>
                  <p className="text-xs text-text-soft">Collected</p>
                  <p className="text-2xl font-bold text-text">{formatMinor(row.collected_minor, code)}</p>
                  <p className="text-xs text-text-soft">{count(row.collected_count)} successful {row.collected_count === 1 ? 'payment' : 'payments'}</p>
                  <Link to={`/admin/payments?${collectedQuery}`} className={linkStyles}>
                    See the transactions
                  </Link>
                </div>
                <div>
                  <p className="text-xs text-text-soft">Outstanding</p>
                  <p className="text-2xl font-bold text-text">{formatMinor(row.outstanding_minor, code)}</p>
                  <p className="text-xs text-text-soft">
                    {count(row.outstanding_enrolments)} {row.outstanding_enrolments === 1 ? 'enrolment owes' : 'enrolments owe'} this
                  </p>
                  <Link to="/admin/payments?view=outstanding" className={linkStyles}>
                    See the balances
                  </Link>
                </div>
                <div>
                  <p className="text-xs text-text-soft">Overdue installments</p>
                  <p className="text-2xl font-bold text-text">{count(row.overdue_installments)}</p>
                  <p className="text-xs text-text-soft">{formatMinor(row.overdue_minor, code)} unpaid past due date and grace</p>
                  <Link to="/admin/payments?view=overdue" className={linkStyles}>
                    See the installments
                  </Link>
                </div>
              </div>
            </div>
          )
        })}
      </div>
      <p className="mt-2 text-xs text-text-soft">
        Collected adds up the successful payments only. Outstanding leaves out withdrawn enrolments. An installment is overdue once its due date plus grace has passed.
        {truncated && ' The overdue figure covers only the first 2,000 enrolments examined, so it may be low.'}
      </p>
    </section>
  )
}
