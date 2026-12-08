import type { ChipTone } from '@/components/admin/StatusChip'
import type { AdminAnnouncement, AnnouncementPhase } from '@/types/adminApi'

export const audienceLabel = (announcement: AdminAnnouncement): string => {
  switch (announcement.audience) {
    case 'platform':
      return 'Everyone'
    case 'students':
      return 'All students'
    case 'instructors':
      return 'All instructors'
    case 'cohort':
      return `Cohort: ${announcement.cohort?.name ?? 'unknown'}`
    case 'course':
      return `Course: ${announcement.course?.title ?? 'unknown'}`
  }
}

export const announcementPhase: Record<AnnouncementPhase, { label: string; tone: ChipTone }> = {
  draft: { label: 'Draft', tone: 'grey' },
  scheduled: { label: 'Scheduled', tone: 'blue' },
  live: { label: 'Live', tone: 'green' },
  expired: { label: 'Expired', tone: 'amber' },
  unpublished: { label: 'Withdrawn', tone: 'amber' },
  archived: { label: 'Archived', tone: 'grey' },
}
