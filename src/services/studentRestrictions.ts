// Which of the student's courses are paused, and why (#63): GET /api/student/restrictions.
// A restriction belongs to one enrolment, so the rest of the portal keeps working.
import apiClient from '@/services/apiClient'

/** overdue_balance: paying the balance releases it. admin_hold: only an administrator can. */
export type RestrictionCause = 'overdue_balance' | 'admin_hold'

export interface StudentRestriction {
  course_id: string
  course_title: string
  cause: RestrictionCause
  overdue: boolean
  admin_hold: boolean
  can_pay_to_release: boolean
  currency: string | null
  total_price: number
  amount_paid: number
  balance_due: number
  payment_deadline: string | null
  paused_since: string | null
  days_overdue: number
}

export interface StudentRestrictions {
  restricted: boolean
  restrictions: StudentRestriction[]
}

export const getStudentRestrictions = async (signal?: AbortSignal): Promise<StudentRestrictions> => {
  const { data } = await apiClient.get<{ data?: Partial<StudentRestrictions> }>('/api/student/restrictions', { signal })
  const restrictions = Array.isArray(data?.data?.restrictions) ? data.data.restrictions : []
  return { restricted: restrictions.length > 0, restrictions }
}
