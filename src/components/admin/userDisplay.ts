import type { ChipTone } from '@/components/admin/StatusChip'
import type { AdminUser } from '@/types/adminApi'

const ACCOUNT_STATUSES: Record<string, { label: string; tone: ChipTone }> = {
  active: { label: 'Active', tone: 'green' },
  pending: { label: 'Pending', tone: 'amber' },
  suspended: { label: 'Suspended', tone: 'red' },
}

/** The label and colour for an account's stored status. */
export const accountStatus = (user: Pick<AdminUser, 'status'>) => {
  // The server treats an account with no status as active.
  const key = user.status || 'active'
  return ACCOUNT_STATUSES[key] ?? { label: key.charAt(0).toUpperCase() + key.slice(1), tone: 'grey' as ChipTone }
}

/** An enrolment's payment status as the API stores it (`paid`, `pending` means a balance is owed, `failed`). */
export const enrollmentPayment = (status: string): { label: string; tone: ChipTone } => {
  switch (status) {
    case 'paid':
      return { label: 'Paid in full', tone: 'green' }
    case 'pending':
      return { label: 'Balance due', tone: 'amber' }
    case 'failed':
      return { label: 'Failed', tone: 'red' }
    default:
      return { label: status ? status.charAt(0).toUpperCase() + status.slice(1) : 'Unknown', tone: 'grey' }
  }
}

export const formatDate = (value: string) => {
  const date = new Date(value)
  return Number.isNaN(date.getTime())
    ? '—'
    : new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }).format(date)
}
