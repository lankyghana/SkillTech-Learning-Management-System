import { Link } from 'react-router-dom'
import { Bell } from 'lucide-react'
import { NotificationBell } from '@/components/notifications/NotificationBell'
import { useAdminAlerts } from '@/hooks/useAdminAlerts'

/**
 * The bell in the admin top bar: the shared notification list (#7), under what needs attention right
 * now (overdue installments and payment records that disagree), each linking to the page where it can
 * be dealt with.
 */
export const AdminNotifications = () => {
  const { state, refresh } = useAdminAlerts()
  const alerts = state.status === 'ready' ? state.alerts : []
  const failed = state.status === 'ready' ? state.failed : 0
  const total = alerts.length

  return (
    <NotificationBell
      id="admin-notifications"
      buttonClassName="relative flex h-11 w-11 items-center justify-center rounded-full bg-white text-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
      icon={<Bell className="h-5 w-5" aria-hidden="true" />}
      emptyHint="Notifications addressed to you will appear here."
      onOpen={refresh}
      extraCount={total}
      extraLabel={`${total} ${total === 1 ? 'item needs' : 'items need'} attention`}
      extra={(close) => (
        <div aria-busy={state.status === 'loading'} className="mb-1 border-b border-slate-200 pb-2">
          <p className="px-3 pb-1 pt-2 text-[11px] font-semibold uppercase tracking-[0.08em] text-text-soft">Needs attention</p>

          {state.status === 'loading' && <p className="px-3 py-3 text-text-soft">Checking…</p>}

          {state.status === 'ready' && alerts.length === 0 && failed === 0 && (
            <div className="px-3 py-3">
              <p className="font-semibold text-text">Nothing needs attention</p>
              <p className="mt-1 text-xs text-text-soft">Overdue installments and payment records are all clear.</p>
            </div>
          )}

          {alerts.length > 0 && (
            <ul>
              {alerts.map((alert) => (
                <li key={alert.id}>
                  <Link
                    to={alert.to}
                    onClick={close}
                    className="block rounded-xl px-3 py-2.5 hover:bg-admin-panel focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                  >
                    <span className="block font-semibold text-text">
                      {alert.atLeast ? `At least ${alert.title}` : alert.title}
                    </span>
                    <span className="mt-0.5 block text-xs text-text-soft">{alert.detail}</span>
                  </Link>
                </li>
              ))}
            </ul>
          )}

          {state.status === 'ready' && failed > 0 && (
            <div role="alert" className="mx-1 mt-1 rounded-xl bg-red-50 px-3 py-2.5 text-xs text-red-700">
              {failed === 1 ? "One check couldn't be loaded." : "The checks couldn't be loaded."}{' '}
              <button type="button" onClick={refresh} className="font-semibold underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
                Try again
              </button>
            </div>
          )}
        </div>
      )}
    />
  )
}
