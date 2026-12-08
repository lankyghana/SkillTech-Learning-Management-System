import type { ChipTone } from '@/components/admin/StatusChip'
import type { CohortStatus, EnrollmentPaymentStatus, EnrollmentStatus, InstallmentStatus, PaymentStatus, PlanStatus } from '@/types/adminApi'

type Label = { label: string; tone: ChipTone }

/** Words and colours for each status. An unknown value from the API is shown as it is, in grey. */
const pick = <K extends string>(table: Record<K, Label>, value: string): Label => table[value as K] ?? { label: value, tone: 'grey' }

export const enrollmentStatus = (value: EnrollmentStatus) =>
  pick<EnrollmentStatus>(
    {
      pending: { label: 'Pending', tone: 'amber' },
      active: { label: 'Active', tone: 'green' },
      withdrawn: { label: 'Withdrawn', tone: 'grey' },
      completed: { label: 'Completed', tone: 'blue' },
    },
    value
  )

export const enrollmentPaymentStatus = (value: EnrollmentPaymentStatus) =>
  pick<EnrollmentPaymentStatus>(
    { pending: { label: 'Unpaid', tone: 'amber' }, paid: { label: 'Paid', tone: 'green' }, failed: { label: 'Failed', tone: 'red' } },
    value
  )

export const paymentStatus = (value: PaymentStatus) =>
  pick<PaymentStatus>(
    { successful: { label: 'Successful', tone: 'green' }, pending: { label: 'Pending', tone: 'amber' }, failed: { label: 'Failed', tone: 'red' } },
    value
  )

export const installmentStatus = (value: InstallmentStatus) =>
  pick<InstallmentStatus>(
    {
      paid: { label: 'Paid', tone: 'green' },
      upcoming: { label: 'Upcoming', tone: 'grey' },
      due: { label: 'Due', tone: 'amber' },
      overdue: { label: 'Overdue', tone: 'red' },
    },
    value
  )

export const cohortStatus = (value: CohortStatus) =>
  pick<CohortStatus>({ draft: { label: 'Draft', tone: 'amber' }, active: { label: 'Active', tone: 'green' }, archived: { label: 'Archived', tone: 'grey' } }, value)

/** "11 Jan 2027 – 30 Apr 2027", or "from 11 Jan 2027" while no end date is set. */
export const cohortPeriod = (cohort: { starts_on: string; ends_on: string | null }) =>
  cohort.ends_on ? `${shortDate(cohort.starts_on)} – ${shortDate(cohort.ends_on)}` : `from ${shortDate(cohort.starts_on)}`

export const planStatus = (value: PlanStatus) =>
  pick<PlanStatus>({ draft: { label: 'Draft', tone: 'amber' }, active: { label: 'Active', tone: 'green' }, retired: { label: 'Retired', tone: 'grey' } }, value)

/** A date from the API ("2026-12-31" or a full timestamp) as "31 Dec 2026"; a dash when there is none. */
export const shortDate = (value: string | null | undefined): string => {
  if (!value) return '—'
  const date = new Date(value.length === 10 ? `${value}T00:00:00` : value)
  return Number.isNaN(date.getTime()) ? '—' : date.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' })
}
