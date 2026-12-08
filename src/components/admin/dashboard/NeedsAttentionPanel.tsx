import { Link } from 'react-router-dom'
import { ClipboardCheck, Wallet, type LucideIcon } from 'lucide-react'
import type { AdminAlert, AdminAlertsState } from '@/hooks/useAdminAlerts'

const LOOK: Record<AdminAlert['id'], { icon: LucideIcon; tile: string }> = {
  'overdue-installments': { icon: Wallet, tile: 'bg-amber-50 text-amber-600' },
  reconciliation: { icon: ClipboardCheck, tile: 'bg-blue-50 text-primary' },
}

/** What needs an administrator now: the same live checks as the bell, each linking to its page. */
export const NeedsAttentionPanel = ({ state, onRetry }: { state: AdminAlertsState; onRetry: () => void }) => {
  const alerts = state.status === 'ready' ? state.alerts : []
  const failed = state.status === 'ready' ? state.failed : 0

  return (
    <section aria-label="Needs attention" aria-busy={state.status === 'loading'} className="h-full rounded-[24px] bg-white p-5 sm:p-[22px]">
      <div className="flex items-center justify-between gap-3">
        <h2 className="text-lg font-semibold text-text">Needs attention</h2>
        <Link
          to="/admin/payments"
          className="inline-flex h-8 items-center rounded-full border border-text px-3.5 text-xs font-semibold text-text hover:bg-admin-panel focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
        >
          View all
        </Link>
      </div>

      {state.status === 'loading' && (
        <div className="mt-4 space-y-3">
          <span className="sr-only">Loading</span>
          {[0, 1].map((row) => (
            <div key={row} className="h-12 animate-pulse rounded-2xl bg-slate-200" />
          ))}
        </div>
      )}

      {state.status === 'ready' && alerts.length === 0 && failed === 0 && (
        <p className="mt-4 rounded-2xl bg-admin-panel px-4 py-4 text-sm text-text-soft">
          Nothing needs attention. Overdue installments and payment records are all clear.
        </p>
      )}

      {alerts.length > 0 && (
        <ul className="mt-3 space-y-1">
          {alerts.map((alert) => {
            const { icon: Icon, tile } = LOOK[alert.id]
            return (
              <li key={alert.id}>
                <Link
                  to={alert.to}
                  className="flex items-center gap-3 rounded-2xl p-2 hover:bg-admin-panel focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                >
                  <span className={`flex h-11 w-11 shrink-0 items-center justify-center rounded-xl ${tile}`}>
                    <Icon className="h-5 w-5" aria-hidden="true" />
                  </span>
                  <span className="min-w-0">
                    <span className="block text-[15px] font-semibold leading-snug text-text">{alert.atLeast ? `At least ${alert.title}` : alert.title}</span>
                    <span className="block text-xs text-text-soft">{alert.detail}</span>
                  </span>
                </Link>
              </li>
            )
          })}
        </ul>
      )}

      {state.status === 'ready' && failed > 0 && (
        <div role="alert" className="mt-3 rounded-2xl bg-red-50 px-4 py-3 text-sm text-red-700">
          {failed === 1 ? "One check couldn't be loaded." : "The checks couldn't be loaded."}{' '}
          <button type="button" onClick={onRetry} className="font-semibold underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
            Try again
          </button>
        </div>
      )}
    </section>
  )
}
