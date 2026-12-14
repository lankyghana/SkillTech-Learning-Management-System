// Shapes of the admin API (docs/implementation/PHASE_3_ADMIN_BACKEND_API_CONTRACTS.md).
// Money is in minor units (`*_minor`, 100 = 1.00) and is never added across currencies.

export interface Paginated<T> {
  data: T[]
  current_page: number
  per_page: number
  total: number
  last_page: number
  from: number | null
  to: number | null
}

export type EnrollmentStatus = 'pending' | 'active' | 'withdrawn' | 'completed'
export type EnrollmentPaymentStatus = 'pending' | 'paid' | 'failed'

export interface PersonRef {
  id: number
  name: string
  email: string
  status?: string
}

export type CohortStatus = 'draft' | 'active' | 'archived'

export interface Cohort {
  id: string
  code: string
  name: string
  description: string | null
  starts_on: string
  ends_on: string | null
  status: CohortStatus
  archived_at: string | null
  courses_count: number
  enrollments_count: number
}

export interface CohortDetail extends Cohort {
  /** `enrollments_count` here is how many of the cohort's enrolments are for that course. */
  courses: { id: string; title: string; status: string; enrollments_count: number }[]
}

export interface Enrollment {
  id: string
  student: PersonRef | null
  course: { id: string; title: string; status?: string } | null
  cohort?: Pick<Cohort, 'id' | 'code' | 'name' | 'status'> | null
  status: EnrollmentStatus
  payment_status: EnrollmentPaymentStatus
  enrolled_at: string | null
  activated_at: string | null
  withdrawn_at: string | null
  completed_at: string | null
  currency: string
  total_price: number
  total_minor: number
  amount_paid: number
  paid_minor: number
  balance_due: number
  balance_minor: number
  payment_deadline: string | null
  access: { withdrawn: boolean; overdue: boolean; manually_restricted: boolean }
}

export type UserRole = 'admin' | 'instructor' | 'student'

/** An account as the admin screens read it (#29). */
export interface AdminUser {
  id: number
  name: string
  email: string
  role: UserRole
  full_name?: string | null
  phone?: string | null
  bio?: string | null
  avatar_url?: string | null
  /** `active`, `suspended` (set by deactivation) or `pending` (a student with no active enrolment yet). */
  status?: string
  has_active_enrollment?: boolean
  /** A protected administrator address; sent for a single account only. */
  is_protected?: boolean
  created_at: string
}

/** GET /api/admin/users. `counts` ignores the filters. */
export interface AdminUsersPage extends Paginated<AdminUser> {
  counts: Record<'all' | UserRole, number>
}

export interface AccountNotice {
  id: string
  title: string
  body: string
  category: string
  published_at: string | null
  expires_at: string | null
  created_by: { id: number; name: string } | null
}

/** A restriction record that has not been released. */
export interface AccountRestriction {
  id: string
  scope: 'account' | 'enrollment'
  reason: string
  note: string | null
  release_condition: string
  restricted_at: string | null
  /** Empty when the system placed it. */
  restricted_by: { id: number; name: string } | null
  course: { id: string; title: string } | null
}

/** GET /api/admin/users/{id}. */
export interface AdminUserDetail extends AdminUser {
  enrollments: Enrollment[]
  notices: AccountNotice[]
  restrictions: AccountRestriction[]
}

export type PaymentStatus = 'pending' | 'successful' | 'failed'
export type ReviewDecision = 'reviewed' | 'flagged'

export interface PaymentReviewSummary {
  decision: ReviewDecision
  note: string | null
  created_at: string
}

export interface Payment {
  id: string
  reference: string
  student_id: number
  course_id: string
  student: { id: number; name: string; email: string } | null
  course: { id: string; title: string } | null
  amount: number
  amount_minor: number
  currency: string
  status: PaymentStatus
  payment_method: string | null
  gateway: string | null
  payment_type: string | null
  created_at: string
  verified_at: string | null
  latest_review: PaymentReviewSummary | null
  /**
   * The installment(s) a confirmed payment settled, oldest first. Worked out from the schedule
   * and the enrolment's payments, never stored; empty for a payment that is not confirmed.
   */
  installments?: PaymentInstallmentPart[]
}

export interface PaymentInstallmentPart {
  installment_id: string
  sequence: number
  due_on: string
  amount_minor: number
  currency: string
}

/** The platform's payment position for one currency (#38). Currencies are never added together. */
export interface PaymentOverviewRow {
  currency: string | null
  collected_minor: number
  collected_count: number
  outstanding_minor: number
  outstanding_enrolments: number
  overdue_installments: number
  overdue_minor: number
}

export interface PaymentOverview {
  as_of: string
  currencies: PaymentOverviewRow[]
  /** True when the overdue figure covers only the first part of a very large list. */
  overdue_truncated: boolean
}

export interface PaymentReview {
  id: string
  decision: ReviewDecision
  note: string | null
  reviewer: { id: number; name: string } | null
  created_at: string
}

export interface PaymentDetail extends Payment {
  reviews: PaymentReview[]
  enrollment: Enrollment | null
}

export interface PaymentTotals {
  currency: string
  successful_count: number
  successful_minor: number
  pending_count: number
  pending_minor: number
  failed_count: number
  failed_minor: number
}

export interface PaymentsPage extends Paginated<Payment> {
  totals: PaymentTotals[]
}

export interface OutstandingTotals {
  currency: string
  enrolments: number
  outstanding_minor: number
  overdue_enrolments: number
  overdue_minor: number
}

export type InstallmentStatus = 'paid' | 'upcoming' | 'due' | 'overdue'

export interface Installment {
  id: string
  sequence: number
  amount_minor: number
  paid_minor: number
  outstanding_minor: number
  currency: string
  due_on: string
  grace_ends_on: string
  status: InstallmentStatus
}

export interface OverdueInstallment extends Installment {
  enrollment_id: string
  days_overdue: number
  student: { id: number; name: string; email: string } | null
  course: { id: string; title: string } | null
}

export interface OverdueInstallmentsPage extends Paginated<OverdueInstallment> {
  totals: { currency: string; installments: number; overdue_minor: number }[]
  truncated: boolean
}

export interface ReconciliationReport {
  stale_hours: number
  verified_at_available: boolean
  enrolment_amount_mismatches: {
    total: number
    items: {
      enrollment_id: string
      student_id: number
      course_id: string
      recorded_paid_minor: number
      payments_total_minor: number
      mixed_currencies: boolean
    }[]
  }
  successful_without_enrolment: { total: number; payments: Payment[] }
  stale_pending: { total: number; payments: Payment[] }
  successful_unverified?: { total: number; payments: Payment[] }
  received_on_withdrawn_enrolment?: { total: number; payments: Payment[] }
  /** Absent on a server that does not record them yet. */
  verification_mismatches?: { total: number; payments: MismatchedPayment[] }
}

/** What the provider reported when it differed from the payment's expected amount or currency. */
export interface VerificationMismatch {
  kind: 'amount_below_expected' | 'amount_above_expected' | 'currency_differs'
  expected_amount_minor: number
  expected_currency: string | null
  provider_amount_minor: number
  provider_currency: string | null
  recorded_at: string | null
}

export type MismatchedPayment = Payment & { mismatches: VerificationMismatch[] }

export interface EnrollmentDetail extends Enrollment {
  payments: Payment[]
  installments: Installment[]
}

export type PlanStatus = 'draft' | 'active' | 'retired'

export interface PlanItem {
  sequence?: number
  amount_minor: number
  due_on: string
  grace_ends_on?: string
  description?: string | null
}

export interface InstallmentPlan {
  id: string
  course: { id: string; title: string; fee_minor: number } | null
  name: string
  currency: string
  total_minor: number
  total: number
  installment_count: number
  grace_days: number
  status: PlanStatus
  version: number
  reconciles: boolean
  issued_count: number
  items: PlanItem[]
  created_at: string
  updated_at: string
}

/** One line of the audit trail (GET /api/admin/audit-logs). Emails are as they were at the time. */
export interface AuditEntry {
  id: number
  event: string
  category: string
  actor: { id: number; email: string } | null
  subject: { id: number; email: string } | null
  target: { type: string; id: string } | null
  reason: string | null
  source: string
  ip_address?: string | null
  /** `before` and `after` hold the changed values; the other keys describe the change. */
  context?: Record<string, unknown> | null
  created_at: string
}

/** GET /api/admin/metrics: the whole dashboard. A part the server could not read is null. */
export type CollectedTotals = Pick<PaymentTotals, 'currency' | 'successful_minor'>

export interface CollectionPeriod {
  from: string
  to: string
  totals: CollectedTotals[]
}

export interface AdminDashboardData {
  counts: {
    users: { total: number; student: number; instructor: number; admin: number }
    courses: { total: number; published: number; draft: number; archived: number }
    cohorts: { total: number; draft: number; active: number; archived: number } | null
    /** Every enrolment except failed and withdrawn ones, so part-paid ones are included. */
    enrollments: number
  }
  collections: { this_month: CollectionPeriod; last_month: CollectionPeriod; weeks: CollectionPeriod[] } | null
  outstanding: OutstandingTotals[] | null
  attention: {
    overdue_installments: { total: number; truncated: boolean } | null
    reconciliation: { total: number } | null
  }
  recent_activity: AuditEntry[] | null
}

// ---- Announcements (#40) -------------------------------------------------------------------

export type AnnouncementAudience = 'platform' | 'students' | 'instructors' | 'course' | 'cohort'

/** What recipients would experience now; `status` is what an administrator decided. */
export type AnnouncementPhase = 'draft' | 'scheduled' | 'live' | 'expired' | 'unpublished' | 'archived'

export interface AdminAnnouncement {
  id: string
  title: string
  content: string
  audience: AnnouncementAudience
  course: { id: string; title: string } | null
  cohort: { id: string; code: string; name: string } | null
  status: 'draft' | 'published' | 'unpublished' | 'archived'
  /** Once true, only the title, message and expiry can be changed. */
  was_live: boolean
  phase: AnnouncementPhase
  publish_at: string | null
  expires_at: string | null
}

// ---- Account notices (#32) ---------------------------------------------------------------

export type NoticePhase = 'draft' | 'scheduled' | 'live' | 'expired' | 'unpublished' | 'resolved' | 'archived'
export type NoticeCategory = 'informational' | 'academic' | 'payment' | 'account'

export interface AdminNotice {
  id: string
  title: string
  /** Plain text. */
  body: string
  category: NoticeCategory
  audience: 'student' | 'course' | 'all_students'
  student: { id: number; name: string; email: string } | null
  course: { id: string; title: string } | null
  status: 'draft' | 'published' | 'unpublished' | 'resolved' | 'archived'
  phase: NoticePhase
  publish_at: string | null
  expires_at: string | null
  published_at: string | null
  unpublished_at: string | null
  resolved_at: string | null
  /** Kept for the record: it can be archived but never deleted. */
  protected: boolean
  created_at: string
}

// ---- Platform settings (#185) ----------------------------------------------------------

/** GET and PUT /api/admin/settings: the allow-listed settings an administrator may change here. */
export interface PlatformSettings {
  general: { platform_name: string | null; support_email: string | null; support_phone: string | null }
  payment: { default_installment_grace_days: number }
  /** Changed on the payment gateway page instead; never holds a secret. */
  read_only: {
    payment: { platform_currency: string | null; active_gateway: string | null; paystack_public_key_set: boolean; paystack_secret_key_set: boolean }
    enrollment: { enrollment_fee: number }
  }
}

export interface PlatformSettingsInput {
  platform_name?: string | null
  support_email?: string | null
  support_phone?: string | null
  default_installment_grace_days?: number | null
}

// ---- Restrictions (#33) ------------------------------------------------------------------

export type RestrictionCategory = 'manual' | 'policy' | 'overdue_installment' | 'legacy_flag'

export interface AdminRestriction {
  id: string
  status: 'active' | 'released'
  scope: 'account' | 'enrollment'
  category: RestrictionCategory
  /** The reason the administrator typed when placing it. */
  note: string | null
  release_condition: 'overdue_settled' | 'fully_settled' | 'admin_only'
  student: { id: number; name: string; email: string } | null
  enrollment_id: string | null
  course: { id: string; title: string } | null
  restricted_at: string | null
  /** Empty when the system placed it. */
  restricted_by: { id: number; name: string } | null
  released_at: string | null
  release_type: 'condition_met' | 'admin_override' | null
  release_note: string | null
  released_by: { id: number; name: string } | null
  /** False for an account-wide restriction (reactivate the account) and for one already lifted. */
  can_release: boolean
}
