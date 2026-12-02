import { beforeEach, describe, expect, it, vi } from 'vitest'
import apiClient from '@/services/apiClient'
import * as api from '@/services/adminApi'

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn() } }))

const get = vi.mocked(apiClient.get)
const post = vi.mocked(apiClient.post)
const put = vi.mocked(apiClient.put)

// What the API refuses outright if the client sends it (contracts, sections 1 to 3).
const NEVER_SENT = ['total_price', 'amount_paid', 'balance_due', 'payment_status', 'status', 'access_locked', 'amount', 'amount_minor', 'currency', 'reference', 'verified_at', 'total_minor', 'outcome', 'verified']

describe('admin API calls', () => {
  beforeEach(() => {
    get.mockReset().mockResolvedValue({ data: { data: {} } } as never)
    post.mockReset().mockResolvedValue({ data: { data: {} } } as never)
    put.mockReset().mockResolvedValue({ data: { data: {} } } as never)
  })

  it('leaves empty filters out of the query', async () => {
    await api.listEnrollments({ search: '', status: 'active', balance: undefined, course_id: null, page: 2 })

    expect(get.mock.calls[0][0]).toBe('/api/enrollments')
    expect(get.mock.calls[0][1]).toMatchObject({ params: { status: 'active', page: 2 } })
    expect(Object.keys((get.mock.calls[0][1] as { params: object }).params)).toEqual(['status', 'page'])
  })

  it('enrols with only the student, course, deadline and reason', async () => {
    await api.createEnrollment({ student_id: 12, course_id: 'c1', payment_deadline: '2027-01-01', reason: 'Paid by cheque' })

    expect(post).toHaveBeenCalledWith('/api/enrollments', { student_id: 12, course_id: 'c1', payment_deadline: '2027-01-01', reason: 'Paid by cheque' })
  })

  it('changes an enrolment with only the new status and the reason', async () => {
    await api.changeEnrollmentStatus('e1', 'withdrawn', 'Left the cohort')

    expect(put).toHaveBeenCalledWith('/api/enrollments/e1', { status: 'withdrawn', reason: 'Left the cohort' })
  })

  it('issues a plan with only the plan id and the reason', async () => {
    await api.issueInstallments('e1', 'pl1', 'Agreed with the student')

    expect(post).toHaveBeenCalledWith('/api/enrollments/e1/installments', { plan_id: 'pl1', reason: 'Agreed with the student' })
  })

  it('asks the provider again with only a reason, and never says what the answer is', async () => {
    post.mockResolvedValue({ data: { outcome: 'pending', message: 'Not yet' } } as never)

    const answer = await api.reverifyPayment('p1', 'Student says they paid')

    expect(post).toHaveBeenCalledWith('/api/admin/payments/p1/reverify', { reason: 'Student says they paid' })
    expect(answer).toEqual({ outcome: 'pending', message: 'Not yet' })
  })

  it('reviews with a decision and, only when there is one, a note', async () => {
    await api.reviewPayment('p1', 'reviewed', '   ')
    await api.reviewPayment('p1', 'flagged', ' Amount looks wrong ')

    expect(post.mock.calls[0][1]).toEqual({ decision: 'reviewed' })
    expect(post.mock.calls[1][1]).toEqual({ decision: 'flagged', note: 'Amount looks wrong' })
  })

  it('creates and updates a plan without a currency, total or status', async () => {
    const items = [{ amount_minor: 40000, due_on: '2026-12-01' }, { amount_minor: 60000, due_on: '2027-01-01' }]
    await api.createPlan({ course_id: 'c1', name: 'Plan', grace_days: 5, items })
    await api.updatePlan('pl1', { name: 'Plan', items })

    expect(post).toHaveBeenCalledWith('/api/admin/installment-plans', { course_id: 'c1', name: 'Plan', grace_days: 5, items })
    expect(put).toHaveBeenCalledWith('/api/admin/installment-plans/pl1', { name: 'Plan', items })
  })

  it('activates and retires through their own endpoints', async () => {
    await api.setPlanState('pl1', 'active')
    await api.setPlanState('pl1', 'retired')

    expect(post.mock.calls.map((call) => call[0])).toEqual(['/api/admin/installment-plans/pl1/activate', '/api/admin/installment-plans/pl1/deactivate'])
  })

  it('never puts a forbidden field in any request body', async () => {
    await api.createEnrollment({ student_id: 1, course_id: 'c', reason: 'because' })
    await api.changeEnrollmentStatus('e', 'completed', 'because')
    await api.issueInstallments('e', 'p', 'because')
    await api.reviewPayment('p', 'flagged', 'because')
    await api.reverifyPayment('p', 'because')
    await api.createPlan({ course_id: 'c', name: 'Plan', items: [{ amount_minor: 1, due_on: '2027-01-01' }] })
    await api.updatePlan('pl', { name: 'Plan', items: [] })

    const bodies = [...post.mock.calls, ...put.mock.calls].map((call) => call[1] as Record<string, unknown>).filter(Boolean)
    for (const body of bodies) {
      for (const field of NEVER_SENT) {
        // `status` is the one allowed exception: the new enrolment status, in the single status-change call.
        if (field === 'status' && 'reason' in body && Object.keys(body).length === 2) continue
        expect(Object.keys(body), `${field} in ${JSON.stringify(body)}`).not.toContain(field)
      }
    }
  })
})
