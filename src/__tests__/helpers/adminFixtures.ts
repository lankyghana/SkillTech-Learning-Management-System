import type { Enrollment, EnrollmentDetail, InstallmentPlan, Paginated, Payment, PaymentDetail } from '@/types/adminApi'

export const page = <T,>(data: T[], extra: Partial<Paginated<T>> = {}): Paginated<T> => ({
  data,
  current_page: 1,
  per_page: 25,
  total: data.length,
  last_page: 1,
  from: data.length ? 1 : null,
  to: data.length || null,
  ...extra,
})

export const enrollment = (overrides: Partial<Enrollment> = {}): Enrollment => ({
  id: 'e1',
  student: { id: 12, name: 'Ama Mensah', email: 'ama@example.com', status: 'active' },
  course: { id: 'c1', title: 'Data Analysis', status: 'published' },
  status: 'active',
  payment_status: 'pending',
  enrolled_at: '2026-11-01T10:00:00+00:00',
  activated_at: '2026-11-01T10:00:00+00:00',
  withdrawn_at: null,
  completed_at: null,
  currency: 'GHS',
  total_price: 1000,
  total_minor: 100000,
  amount_paid: 400,
  paid_minor: 40000,
  balance_due: 600,
  balance_minor: 60000,
  payment_deadline: '2026-12-31',
  access: { withdrawn: false, overdue: false, manually_restricted: false },
  ...overrides,
})

export const payment = (overrides: Partial<Payment> = {}): Payment => ({
  id: 'p1',
  reference: 'ref-0001',
  student_id: 12,
  course_id: 'c1',
  student: { id: 12, name: 'Ama Mensah', email: 'ama@example.com' },
  course: { id: 'c1', title: 'Data Analysis' },
  amount: 400,
  amount_minor: 40000,
  currency: 'GHS',
  status: 'successful',
  payment_method: 'paystack',
  gateway: 'paystack',
  payment_type: 'full',
  created_at: '2026-11-02T09:00:00+00:00',
  verified_at: '2026-11-02T09:01:00+00:00',
  latest_review: null,
  ...overrides,
})

export const enrollmentDetail = (overrides: Partial<EnrollmentDetail> = {}): EnrollmentDetail => ({
  ...enrollment(),
  payments: [payment()],
  installments: [],
  ...overrides,
})

export const paymentDetail = (overrides: Partial<PaymentDetail> = {}): PaymentDetail => ({
  ...payment(),
  reviews: [],
  enrollment: enrollment(),
  ...overrides,
})

export const plan = (overrides: Partial<InstallmentPlan> = {}): InstallmentPlan => ({
  id: 'pl1',
  course: { id: 'c1', title: 'Data Analysis', fee_minor: 100000 },
  name: 'Three part plan',
  currency: 'GHS',
  total_minor: 100000,
  total: 1000,
  installment_count: 3,
  grace_days: 5,
  status: 'draft',
  version: 1,
  reconciles: true,
  issued_count: 0,
  items: [
    { sequence: 1, amount_minor: 40000, due_on: '2026-12-31' },
    { sequence: 2, amount_minor: 30000, due_on: '2027-01-31' },
    { sequence: 3, amount_minor: 30000, due_on: '2027-02-28' },
  ],
  created_at: '2026-11-01T10:00:00+00:00',
  updated_at: '2026-11-01T10:00:00+00:00',
  ...overrides,
})

/** An error shaped like the one Axios throws for an API refusal. */
export const apiFailure = (status: number, body: Record<string, unknown>) =>
  Object.assign(new Error('Request failed'), { isAxiosError: true, response: { status, data: body } })
