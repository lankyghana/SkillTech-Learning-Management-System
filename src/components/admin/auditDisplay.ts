// How an audit entry reads, shared by the audit log page and the dashboard's recent activity.
import type { ChipTone } from '@/components/admin/StatusChip'
import type { AuditEntry } from '@/types/adminApi'

export const EVENT_TONES: Record<string, ChipTone> = {
  payment: 'green',
  notice: 'blue',
  announcement: 'blue',
  user: 'amber',
  admin: 'amber',
  auth: 'amber',
  restriction: 'amber',
}

/** "payment.reviewed" becomes "Payment reviewed". */
export const describeEvent = (event: string) => {
  const text = event.replace(/[._]+/g, ' ').trim()
  return text.charAt(0).toUpperCase() + text.slice(1)
}

/** A refusal with no actor came from someone who was not signed in, not from the system. */
export const actorName = (entry: AuditEntry) =>
  entry.actor?.email ??
  (entry.event === 'admin.access_refused' || entry.event === 'admin.activation_refused' ? 'Not signed in' : 'System')
