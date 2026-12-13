import type { ChipTone } from '@/components/admin/StatusChip'
import type { AdminNotice, NoticeCategory, NoticePhase } from '@/types/adminApi'

export const noticePhase: Record<NoticePhase, { label: string; tone: ChipTone }> = {
  draft: { label: 'Draft', tone: 'grey' },
  scheduled: { label: 'Scheduled', tone: 'blue' },
  live: { label: 'Active', tone: 'green' },
  expired: { label: 'Expired', tone: 'amber' },
  unpublished: { label: 'Withdrawn', tone: 'amber' },
  resolved: { label: 'Resolved', tone: 'blue' },
  archived: { label: 'Archived', tone: 'grey' },
}

export const categoryLabel: Record<NoticeCategory, string> = {
  informational: 'Information',
  academic: 'Academic',
  payment: 'Payment',
  account: 'Account',
}

export const recipientLabel = (notice: AdminNotice): string => {
  if (notice.audience === 'student') return notice.student ? notice.student.name : 'Unknown student'
  if (notice.audience === 'course') return `Course: ${notice.course?.title ?? 'unknown'}`
  return 'All students'
}

/** Whether the student could ever have seen it (the server's rule): after that only the expiry can change. */
export const wasSeen = (notice: AdminNotice): boolean => {
  if (!notice.published_at) return false
  const startedAt = new Date(notice.publish_at ?? notice.published_at).getTime()
  const endedAt = notice.unpublished_at ? new Date(notice.unpublished_at).getTime() : Date.now()
  return startedAt <= endedAt
}

export type NoticeAction = 'publish' | 'unpublish' | 'resolve' | 'archive'

export const NOTICE_ACTIONS: Record<NoticeAction, { label: string; explains: string }> = {
  publish: { label: 'Publish', explains: 'The student sees it in their portal. With a future “show from” date, that happens then.' },
  unpublish: { label: 'Withdraw', explains: 'It disappears from the student’s notices. You can publish it again.' },
  resolve: { label: 'Resolve', explains: 'The matter is dealt with. It stops counting as active and stays in the student’s history.' },
  archive: { label: 'Archive', explains: 'The student no longer sees it and it cannot be edited or published again. It is kept on record.' },
}

/** The moves that make sense for a notice in its current state. */
export const actionsFor = (notice: AdminNotice): NoticeAction[] => {
  switch (notice.status) {
    case 'draft':
      return ['publish', 'archive']
    case 'published':
      return notice.phase === 'scheduled' ? ['unpublish', 'archive'] : ['resolve', 'unpublish', 'archive']
    case 'unpublished':
      return ['publish', 'archive']
    case 'resolved':
      // Publishing again is "reopen".
      return ['publish', 'archive']
    default:
      return []
  }
}
