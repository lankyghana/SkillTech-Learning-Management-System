// Discount codes, for administrators. Codes are created, switched on and off and reported on here;
// they are never deleted. The server works out every discount and total: nothing here sends an amount
// a student pays, only what a code is worth.
//   GET  /api/admin/discount-codes              the list
//   GET  /api/admin/discount-codes/suggest      a fresh code for the form (stores nothing)
//   POST /api/admin/discount-codes              create (a blank code is generated)
//   GET  /api/admin/discount-codes/{id}         one code, with usage totals per currency
//   PUT  /api/admin/discount-codes/{id}         edit (what a used code takes off cannot change)
//   POST /api/admin/discount-codes/{id}/activate and /deactivate
//   GET  /api/admin/discount-codes/{id}/redemptions
import apiClient from '@/services/apiClient'
import type { Paginated } from '@/types/adminApi'

export type DiscountType = 'percent' | 'fixed'

export interface DiscountCode {
  id: string
  code: string
  description: string | null
  type: DiscountType
  /** 12.5 means 12.5%. */
  percent: number | null
  amount_minor: number | null
  currency: string | null
  all_courses: boolean
  courses: { id: string; title: string }[]
  starts_at: string | null
  expires_at: string | null
  expired: boolean
  max_uses: number | null
  active: boolean
  redeemed_count: number
  reserved_count: number
  remaining: number | null
  created_at: string | null
  totals?: DiscountTotals[]
}

export interface DiscountTotals {
  currency: string
  uses: number
  original_minor: number
  discount_minor: number
  final_minor: number
}

export interface DiscountRedemptionRow {
  id: string
  status: 'reserved' | 'redeemed' | 'released'
  student: { id: number; name: string; email: string } | null
  course: { id: string; title: string } | null
  currency: string
  original_total_minor: number
  discount_minor: number
  final_total_minor: number
  redeemed_at: string | null
  created_at: string | null
}

export interface DiscountCodeInput {
  /** Left out or blank, the server generates one. Not editable after creation. */
  code?: string
  prefix?: string
  description?: string | null
  type: DiscountType
  percent?: number
  amount_minor?: number
  currency?: string
  all_courses: boolean
  course_ids?: string[]
  starts_at?: string | null
  expires_at?: string | null
  max_uses?: number | null
  active?: boolean
}

type Query = Record<string, string | number | undefined | null>

const clean = (params: Query): Record<string, string | number> =>
  Object.fromEntries(Object.entries(params).filter(([, value]) => value !== undefined && value !== null && value !== '')) as Record<string, string | number>

export const listDiscountCodes = async (params: Query, signal?: AbortSignal) =>
  (await apiClient.get<Paginated<DiscountCode>>('/api/admin/discount-codes', { params: clean(params), signal })).data

export const suggestDiscountCode = async (prefix?: string) =>
  (await apiClient.get<{ code: string }>('/api/admin/discount-codes/suggest', { params: clean({ prefix }) })).data.code

export const getDiscountCode = async (id: string, signal?: AbortSignal) =>
  (await apiClient.get<DiscountCode>(`/api/admin/discount-codes/${id}`, { signal })).data

export const createDiscountCode = async (body: DiscountCodeInput) =>
  (await apiClient.post<DiscountCode>('/api/admin/discount-codes', body)).data

export const updateDiscountCode = async (id: string, body: Partial<Omit<DiscountCodeInput, 'code' | 'prefix'>>) =>
  (await apiClient.put<DiscountCode>(`/api/admin/discount-codes/${id}`, body)).data

export const setDiscountCodeActive = async (id: string, active: boolean) =>
  (await apiClient.post<DiscountCode>(`/api/admin/discount-codes/${id}/${active ? 'activate' : 'deactivate'}`)).data

export const listDiscountRedemptions = async (id: string, params: Query, signal?: AbortSignal) =>
  (await apiClient.get<Paginated<DiscountRedemptionRow>>(`/api/admin/discount-codes/${id}/redemptions`, { params: clean(params), signal })).data
