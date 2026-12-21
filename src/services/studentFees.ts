// What a student owes and has paid (#61). Four read-only endpoints the server already protects
// (permission financial.read.self, never paused by a restriction), composed per enrolment:
//   GET /api/student/enrollments                           the enrolments and their course titles
//   GET /api/student/enrollments/{id}/installments         fee, paid, balance and the schedule (#43)
//   GET /api/courses/{courseId}/balance-summary            payment deadline and whether access is paused
//   GET /api/student/payments                              every payment: status, reference, installment settled (#50)
// Nothing is recalculated here: amounts, dates, statuses and the balance are shown as the server sent them.
import apiClient from '@/services/apiClient'

export type InstallmentStatus = 'paid' | 'upcoming' | 'due' | 'overdue'

export interface FeeInstallment {
  id: string
  sequence: number
  /** Minor units (pesewas). */
  amount_minor: number
  paid_minor: number
  outstanding_minor: number
  currency: string
  /** YYYY-MM-DD */
  due_on: string
  /** YYYY-MM-DD, the last day an unpaid installment is not yet overdue. */
  grace_ends_on: string
  status: InstallmentStatus
}

export interface FeeSchedule {
  enrollment_id: string
  course: { id: string; title: string }
  currency: string
  total_minor: number
  paid_minor: number
  /** The enrolment's authoritative balance. */
  balance_minor: number
  installments: FeeInstallment[]
}

export interface BalanceSummary {
  payment_deadline: string | null
  /** The course's learning access is paused (overdue balance or an administrator's hold). */
  access_locked: boolean
  manually_restricted: boolean
}

/** The part of a payment that went to one installment (#50). */
export interface FeePaymentInstallment {
  sequence: number
  /** YYYY-MM-DD */
  due_on: string
  /** Minor units. */
  amount_minor: number
  currency: string
}

export interface FeePayment {
  id: string
  course_id: string
  course_title?: string | null
  /** Major units. */
  amount: number | string
  amount_minor?: number
  currency: string
  status: 'pending' | 'successful' | 'failed' | string
  payment_type: string | null
  /** The provider reference the student can quote (#50). */
  reference?: string | null
  created_at: string
  /** When the provider confirmed it; null until then. */
  verified_at?: string | null
  /** Refunded so far, minor units (#44). */
  refunded_minor?: number
  /** The installment(s) this payment settled, oldest first (#50). */
  installments?: FeePaymentInstallment[]
}

interface EnrollmentRow {
  id: string
  course_id: string
  course_title: string
}

export interface CourseFees {
  enrollmentId: string
  courseId: string
  courseTitle: string
  schedule: FeeSchedule | null
  summary: BalanceSummary | null
  /** Set when this course's figures could not be loaded; the rest of the screen still shows. */
  failed: boolean
}

export interface Fees {
  courses: CourseFees[]
  payments: FeePayment[]
  paymentsFailed: boolean
}

const loadCourse = async (row: EnrollmentRow, signal?: AbortSignal): Promise<CourseFees> => {
  const [schedule, summary] = await Promise.allSettled([
    apiClient.get<{ data: FeeSchedule }>(`/api/student/enrollments/${row.id}/installments`, { signal }),
    apiClient.get<BalanceSummary>(`/api/courses/${row.course_id}/balance-summary`, { signal }),
  ])

  return {
    enrollmentId: row.id,
    courseId: row.course_id,
    courseTitle: row.course_title,
    schedule: schedule.status === 'fulfilled' ? schedule.value.data.data : null,
    // The deadline and the paused state are extras: the schedule alone is enough to show what is owed.
    summary: summary.status === 'fulfilled' ? summary.value.data : null,
    failed: schedule.status === 'rejected',
  }
}

export const loadFees = async (signal?: AbortSignal): Promise<Fees> => {
  const [enrollments, payments] = await Promise.allSettled([
    apiClient.get<EnrollmentRow[]>('/api/student/enrollments', { signal }),
    apiClient.get<FeePayment[]>('/api/student/payments', { signal }),
  ])

  // Without the enrolments there is nothing to show: let the screen say so and offer a retry.
  if (enrollments.status === 'rejected') throw enrollments.reason

  const courses = await Promise.all(enrollments.value.data.map((row) => loadCourse(row, signal)))

  return {
    courses,
    payments: payments.status === 'fulfilled' && Array.isArray(payments.value.data) ? payments.value.data : [],
    paymentsFailed: payments.status === 'rejected',
  }
}
