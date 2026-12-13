import AdminPageHeader from '@/components/admin/AdminPageHeader'
import { FilterTabs } from '@/components/admin/FilterTabs'
import { PaymentOverviewPanel } from '@/components/admin/PaymentOverviewPanel'
import { useListParams } from '@/hooks/useListParams'
import { AllPaymentsView } from '@/pages/admin/payments/AllPaymentsView'
import { OutstandingView } from '@/pages/admin/payments/OutstandingView'
import { OverdueInstallmentsView } from '@/pages/admin/payments/OverdueInstallmentsView'
import { ReconciliationView } from '@/pages/admin/payments/ReconciliationView'

const VIEWS = [
  { value: 'payments', label: 'All payments' },
  { value: 'outstanding', label: 'Outstanding balances' },
  { value: 'overdue', label: 'Overdue installments' },
  { value: 'reconciliation', label: 'Reconciliation' },
]

const SUBTITLES: Record<string, string> = {
  payments: 'Every payment, with confirmed totals in each currency. Payments cannot be edited or marked paid here.',
  outstanding: 'What students still owe on open enrolments.',
  overdue: 'Installments that are unpaid and past their due date plus grace.',
  reconciliation: 'Places where the records disagree. Nothing is changed from this page.',
}

/** Payments for administrators: the list, what is owed, what is late, and where records disagree. */
export const PaymentManagement = () => {
  const { get, reset } = useListParams()
  const view = VIEWS.some((option) => option.value === get('view')) ? get('view') : 'payments'

  return (
    <div className="font-admin">
      <AdminPageHeader title="Payments" subtitle={SUBTITLES[view]} />

      <PaymentOverviewPanel />

      <div className="mb-4">
        {/* Each view has its own filters, so moving between them starts clean. */}
        <FilterTabs label="Payment views" options={VIEWS} value={view} onChange={(value) => reset(value === 'payments' ? {} : { view: value })} />
      </div>

      {view === 'payments' && <AllPaymentsView />}
      {view === 'outstanding' && <OutstandingView />}
      {view === 'overdue' && <OverdueInstallmentsView />}
      {view === 'reconciliation' && <ReconciliationView />}
    </div>
  )
}
