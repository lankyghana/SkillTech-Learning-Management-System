import { useEffect, useState } from 'react'
import { getStudentAnnouncements, type StudentAnnouncement } from '@/services/studentAnnouncements'

export type AnnouncementsFeed = {
  items: StudentAnnouncement[] | null
  failed: boolean
  reload: () => void
}

/**
 * The student's announcements, loaded on their own so a failure here never hides the rest of the
 * dashboard (#40). Call it from the page, not from the card: the card only mounts once the page's
 * other data is in, and a request that waits for that is a second wait on top of the first.
 */
export const useAnnouncementsFeed = (): AnnouncementsFeed => {
  const [items, setItems] = useState<StudentAnnouncement[] | null>(null)
  const [failed, setFailed] = useState(false)
  const [attempt, setAttempt] = useState(0)

  useEffect(() => {
    let current = true
    setFailed(false)
    getStudentAnnouncements()
      .then((result) => current && setItems(result))
      .catch(() => current && setFailed(true))
    return () => {
      current = false
    }
  }, [attempt])

  return { items, failed, reload: () => setAttempt((value) => value + 1) }
}
