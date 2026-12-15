// Calls to the admin API for enrolments, payments and installment plans.
// Each function sends only what the contract allows. Totals, balances, statuses and currencies are
// never sent: the server works them out (contracts section 0).
import apiClient from '@/services/apiClient'
import type {
  AdminAnnouncement,
  AdminDashboardData,
  AdminNotice,
  PlatformSettings,
  PlatformSettingsInput,
  AdminRestriction,
  NoticeCategory,
  AdminUserDetail,
  AdminUsersPage,
  AnnouncementAudience,
  AuditEntry,
  Cohort,
  CohortDetail,
  Enrollment,
  EnrollmentDetail,
  EnrollmentStatus,
  Installment,
  InstallmentPlan,
  OutstandingTotals,
  OverdueInstallmentsPage,
  Paginated,
  PaymentDetail,
  PaymentOverview,
  PaymentsPage,
  PaymentReview,
  PlanItem,
  PlanStatus,
  ReconciliationReport,
  ReviewDecision,
} from '@/types/adminApi'

/** Query values that are empty are left out, so "any" filters are not sent as empty strings. */
export type Query = Record<string, string | number | undefined | null>

const clean = (params: Query): Record<string, string | number> =>
  Object.fromEntries(Object.entries(params).filter(([, value]) => value !== undefined && value !== null && value !== '')) as Record<string, string | number>

// ---- Dashboard -----------------------------------------------------------------------------

/** `today` is the viewer's date: the server works the month and week periods out from it. */
export const getDashboard = async (today: string, signal?: AbortSignal) =>
  (await apiClient.get<AdminDashboardData>('/api/admin/metrics', { params: { today }, signal })).data

// ---- Users ---------------------------------------------------------------------------------

export const listUsers = async (params: Query, signal?: AbortSignal) => {
  const { data } = await apiClient.get<AdminUsersPage>('/api/admin/users', { params: clean(params), signal })
  // A web server's HTML error page arrives as a 200 string; it is not an empty list.
  if (!Array.isArray(data?.data)) throw new Error('Unexpected response')
  return data
}

export const getUser = async (id: string, signal?: AbortSignal) => {
  const { data } = await apiClient.get<{ data: AdminUserDetail }>(`/api/admin/users/${id}`, { signal })
  if (typeof data?.data?.id !== 'number') throw new Error('Unexpected response')
  return data.data
}

// ---- Enrolments ----------------------------------------------------------------------------

export const listEnrollments = async (params: Query, signal?: AbortSignal) =>
  (await apiClient.get<Paginated<Enrollment>>('/api/enrollments', { params: clean(params), signal })).data

export const getEnrollment = async (id: string, signal?: AbortSignal) =>
  (await apiClient.get<{ data: EnrollmentDetail }>(`/api/enrollments/${id}`, { signal })).data.data

export const createEnrollment = async (body: { student_id: number; course_id: string; payment_deadline?: string; reason: string }) =>
  (await apiClient.post<{ data: Enrollment }>('/api/enrollments', body)).data.data

export const changeEnrollmentStatus = async (id: string, status: Exclude<EnrollmentStatus, 'pending'>, reason: string) =>
  (await apiClient.put<{ data: Enrollment }>(`/api/enrollments/${id}`, { status, reason })).data.data

/**
 * Removes an enrolment made by mistake. The server refuses (409 `ENROLLMENT_HAS_RECORDS`) once it has
 * a payment, money, submitted work, a certificate, a schedule or any history; withdraw it instead.
 */
export const deleteEnrollment = async (id: string) => (await apiClient.delete<{ message: string }>(`/api/enrollments/${id}`)).data

export const issueInstallments = async (enrollmentId: string, planId: string, reason: string) =>
  (await apiClient.post<{ data: Installment[] }>(`/api/enrollments/${enrollmentId}/installments`, { plan_id: planId, reason })).data.data

// ---- Cohorts -------------------------------------------------------------------------------

export const listCohorts = async (params: Query, signal?: AbortSignal) =>
  (await apiClient.get<Paginated<Cohort>>('/api/admin/cohorts', { params: clean(params), signal })).data

export const getCohort = async (id: string, signal?: AbortSignal) =>
  (await apiClient.get<{ data: CohortDetail }>(`/api/admin/cohorts/${id}`, { signal })).data.data

export interface CohortInput {
  code: string
  name: string
  description: string | null
  starts_on: string
  ends_on: string | null
}

export const createCohort = async (body: CohortInput) =>
  (await apiClient.post<{ data: CohortDetail }>('/api/admin/cohorts', body)).data.data

export const updateCohort = async (id: string, body: CohortInput) =>
  (await apiClient.put<{ data: CohortDetail }>(`/api/admin/cohorts/${id}`, body)).data.data

export const activateCohort = async (id: string) =>
  (await apiClient.post<{ data: CohortDetail }>(`/api/admin/cohorts/${id}/activate`)).data.data

export const archiveCohort = async (id: string, reason: string) =>
  (await apiClient.post<{ data: CohortDetail }>(`/api/admin/cohorts/${id}/archive`, { reason })).data.data

export const addCohortCourse = async (id: string, courseId: string) =>
  (await apiClient.post<{ data: CohortDetail }>(`/api/admin/cohorts/${id}/courses`, { course_id: courseId })).data.data

export const removeCohortCourse = async (id: string, courseId: string) =>
  (await apiClient.delete<{ data: CohortDetail }>(`/api/admin/cohorts/${id}/courses/${courseId}`)).data.data

export const addCohortEnrollments = async (id: string, enrollmentIds: string[], reason: string) =>
  (await apiClient.post<{ added: number }>(`/api/admin/cohorts/${id}/enrollments`, { enrollment_ids: enrollmentIds, reason })).data

export const removeCohortEnrollment = async (id: string, enrollmentId: string, reason: string) => {
  await apiClient.post(`/api/admin/cohorts/${id}/enrollments/${enrollmentId}/remove`, { reason })
}

// ---- Payments ------------------------------------------------------------------------------

export const listPayments = async (params: Query, signal?: AbortSignal) =>
  (await apiClient.get<PaymentsPage>('/api/admin/payments', { params: clean(params), signal })).data

/** One student's payments, every transaction with its reference, status and the installment it settled. */
export const listStudentPayments = async (studentId: number, params: Query, signal?: AbortSignal) =>
  (await apiClient.get<PaymentsPage>(`/api/users/${studentId}/payments`, { params: clean(params), signal })).data

export const getPaymentOverview = async (signal?: AbortSignal) =>
  (await apiClient.get<{ data: PaymentOverview }>('/api/admin/payments/overview', { signal })).data.data

export const getPayment = async (id: string, signal?: AbortSignal) =>
  (await apiClient.get<{ data: PaymentDetail }>(`/api/admin/payments/${id}`, { signal })).data.data

export const getOutstanding = async (params: Query, signal?: AbortSignal) =>
  (await apiClient.get<{ data: OutstandingTotals[] }>('/api/admin/payments/outstanding', { params: clean(params), signal })).data.data

export const listOverdueInstallments = async (params: Query, signal?: AbortSignal) =>
  (await apiClient.get<OverdueInstallmentsPage>('/api/admin/payments/overdue-installments', { params: clean(params), signal })).data

export const getReconciliation = async (staleHours: number, signal?: AbortSignal) =>
  (await apiClient.get<{ data: ReconciliationReport }>('/api/admin/payments/reconciliation', { params: { stale_hours: staleHours }, signal })).data.data

export const reviewPayment = async (id: string, decision: ReviewDecision, note: string) =>
  (await apiClient.post<{ data: PaymentReview }>(`/api/admin/payments/${id}/review`, { decision, ...(note.trim() ? { note: note.trim() } : {}) })).data.data

export type ReverifyOutcome = 'successful' | 'pending' | 'failed' | 'amount_mismatch' | 'currency_mismatch'

export const reverifyPayment = async (id: string, reason: string) =>
  (await apiClient.post<{ outcome: ReverifyOutcome; message: string }>(`/api/admin/payments/${id}/reverify`, { reason })).data

// ---- Installment plans ---------------------------------------------------------------------

export const listPlans = async (params: Query, signal?: AbortSignal) =>
  (await apiClient.get<Paginated<InstallmentPlan>>('/api/admin/installment-plans', { params: clean(params), signal })).data

export const getPlan = async (id: string, signal?: AbortSignal) =>
  (await apiClient.get<{ data: InstallmentPlan }>(`/api/admin/installment-plans/${id}`, { signal })).data.data

export interface PlanInput {
  name: string
  /** Left out, the platform default is used (new plans only). */
  grace_days?: number
  items: Pick<PlanItem, 'amount_minor' | 'due_on'>[]
}

export const createPlan = async (body: PlanInput & { course_id: string }) =>
  (await apiClient.post<{ data: InstallmentPlan }>('/api/admin/installment-plans', body)).data.data

export const updatePlan = async (id: string, body: PlanInput) =>
  (await apiClient.put<{ data: InstallmentPlan }>(`/api/admin/installment-plans/${id}`, body)).data.data

export const setPlanState = async (id: string, to: Extract<PlanStatus, 'active' | 'retired'>) =>
  (await apiClient.post<{ data: InstallmentPlan }>(`/api/admin/installment-plans/${id}/${to === 'active' ? 'activate' : 'deactivate'}`)).data.data

// ---- Audit log -----------------------------------------------------------------------------

export const listAuditLogs = async (params: Query, signal?: AbortSignal) =>
  (await apiClient.get<Paginated<AuditEntry>>('/api/admin/audit-logs', { params: clean(params), signal })).data

export const listAuditEvents = async (signal?: AbortSignal) =>
  (await apiClient.get<{ data: string[] }>('/api/admin/audit-logs/events', { signal })).data.data

// ---- Announcements (#40) -------------------------------------------------------------------

export interface AnnouncementInput {
  title?: string
  content?: string
  audience?: AnnouncementAudience
  cohort_id?: string | null
  publish_at?: string | null
  expires_at?: string | null
}

export const listAnnouncements = async (params: Query, signal?: AbortSignal) =>
  (await apiClient.get<Paginated<AdminAnnouncement>>('/api/admin/announcements', { params: clean(params), signal })).data

export const createAnnouncement = async (body: AnnouncementInput) =>
  (await apiClient.post<{ data: AdminAnnouncement }>('/api/admin/announcements', body)).data.data

export const updateAnnouncement = async (id: string, body: AnnouncementInput) =>
  (await apiClient.put<{ data: AdminAnnouncement }>(`/api/admin/announcements/${id}`, body)).data.data

export const changeAnnouncement = async (id: string, action: 'publish' | 'unpublish' | 'archive') =>
  (await apiClient.post<{ data: AdminAnnouncement }>(`/api/admin/announcements/${id}/${action}`)).data.data

// ---- Account notices (#32) -----------------------------------------------------------------

export interface NoticeInput {
  title?: string
  body?: string
  category?: NoticeCategory
  audience?: 'student'
  user_id?: number
  expires_at?: string | null
  publish_at?: string | null
}

export const listNotices = async (params: Query, signal?: AbortSignal) =>
  (await apiClient.get<Paginated<AdminNotice>>('/api/admin/notices', { params: clean(params), signal })).data

export const createNotice = async (body: NoticeInput) => (await apiClient.post<{ data: AdminNotice }>('/api/admin/notices', body)).data.data

export const updateNotice = async (id: string, body: NoticeInput) =>
  (await apiClient.put<{ data: AdminNotice }>(`/api/admin/notices/${id}`, body)).data.data

export const getPlatformSettings = async (signal?: AbortSignal) => (await apiClient.get<{ data: PlatformSettings }>('/api/admin/settings', { signal })).data.data

/** Only the settings sent change; null clears one. The server refuses any setting that is not on its allow-list. */
export const updatePlatformSettings = async (body: PlatformSettingsInput) => (await apiClient.put<{ data: PlatformSettings }>('/api/admin/settings', body)).data.data

export interface NotificationInput {
  user_id: number
  title: string
  body?: string
  /** A path inside the application, such as `/dashboard/payments`. */
  link?: string
}

/** POST /api/admin/notifications: one message to one account's notification bell (#7). */
export const sendNotification = async (body: NotificationInput) => (await apiClient.post<{ data: { id: string } }>('/api/admin/notifications', body)).data.data

/** Only a notice that was never published, and is not about payment or the account, can be deleted. */
export const deleteNotice = async (id: string) => (await apiClient.delete<{ message: string }>(`/api/admin/notices/${id}`)).data

export const changeNotice = async (id: string, action: 'publish' | 'unpublish' | 'resolve' | 'archive', reason?: string) =>
  (await apiClient.post<{ data: AdminNotice }>(`/api/admin/notices/${id}/${action}`, reason ? { reason } : undefined)).data.data

// ---- Restrictions (#33) --------------------------------------------------------------------

export interface RestrictionInput {
  /** One enrolment, or every live enrolment of one student; never both. */
  enrollment_id?: string
  student_id?: number
  reason: string
  category?: 'manual' | 'policy'
}

export const listRestrictions = async (params: Query, signal?: AbortSignal) =>
  (await apiClient.get<Paginated<AdminRestriction>>('/api/admin/restrictions', { params: clean(params), signal })).data

export const applyRestriction = async (body: RestrictionInput) =>
  (await apiClient.post<{ data: AdminRestriction[] }>('/api/admin/restrictions', body)).data.data

export const releaseRestriction = async (id: string, reason: string) =>
  (await apiClient.post<{ data: AdminRestriction }>(`/api/admin/restrictions/${id}/release`, { reason })).data.data
