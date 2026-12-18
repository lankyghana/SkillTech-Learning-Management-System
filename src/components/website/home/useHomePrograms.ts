import { useEffect, useState } from 'react'
import apiClient from '@/services/apiClient'
import { formatDuration, isPublished, priceText, type ProgramCourse } from '../programs/programData'
import { publicAssetUrl } from '@/utils/assets'

// The tracks on the home page are the published courses, so a course an administrator adds shows up
// without a release. The five original tracks are only a fallback for when the list cannot be loaded.

export type HomeProgram = {
  key: string
  name: string
  price: string
  duration: string | null
  image: string
  to: string
}

const FALLBACK_PROGRAMS: HomeProgram[] = [
  {
    name: 'Web Development',
    price: 'GHS 600',
    duration: '2 months',
    image: publicAssetUrl('/website/program-web-development.jpg'),
  },
  {
    name: 'UI/UX Design',
    price: 'GHS 500',
    duration: '2 months',
    image: publicAssetUrl('/website/program-uiux-design.jpg'),
  },
  {
    name: 'Python Programming',
    price: 'GHS 500',
    duration: '2 months',
    image: publicAssetUrl('/website/program-python.jpg'),
  },
  {
    name: 'Backend Development',
    price: 'GHS 500',
    duration: '7 weeks',
    image: publicAssetUrl('/website/program-backend.jpg'),
  },
  {
    name: 'Virtual Assistant',
    price: 'GHS 200',
    duration: '2 months',
    image: publicAssetUrl('/website/program-virtual-assistant.jpg'),
  },
].map((p) => ({
  ...p,
  key: p.name,
  to: `/courses?search=${encodeURIComponent(p.name)}`,
}))

/** The home page's own artwork for a course that has no picture of its own. */
const fallbackImage = (title: string): string => {
  const t = title.toLowerCase()
  if (/ui|ux|design/.test(t)) return publicAssetUrl('/website/program-uiux-design.jpg')
  if (/python|data/.test(t)) return publicAssetUrl('/website/program-python.jpg')
  if (/back-?end|api|server/.test(t)) return publicAssetUrl('/website/program-backend.jpg')
  if (/assistant|admin|marketing|business/.test(t)) return publicAssetUrl('/website/program-virtual-assistant.jpg')
  return publicAssetUrl('/website/program-web-development.jpg')
}

const toHomeProgram = (course: ProgramCourse): HomeProgram => {
  const duration = formatDuration(course)
  return {
    key: course.id,
    name: course.title,
    price: priceText(course),
    duration: duration === '—' ? null : duration,
    image: course.thumbnail_url || fallbackImage(course.title),
    to: course.slug ? `/courses/${course.slug}` : `/courses?search=${encodeURIComponent(course.title)}`,
  }
}

/** Newest courses first, as the server sends them; twelve is plenty for one scrolling row. */
export const useHomePrograms = (): {
  programs: HomeProgram[]
  loading: boolean
} => {
  const [state, setState] = useState<{
    programs: HomeProgram[]
    loading: boolean
  }>({ programs: [], loading: true })

  useEffect(() => {
    let live = true
    apiClient
      .get<unknown>('/api/courses', {
        params: { page: 1, pageSize: 12, enrollable: true },
      })
      .then((response) => {
        const raw = response.data as unknown
        const list = Array.isArray(raw) ? (raw as ProgramCourse[]) : ((raw as { data?: ProgramCourse[] })?.data ?? [])
        const open = list.filter((c) => isPublished(c) && c.title)
        if (live) setState({ programs: open.map(toHomeProgram), loading: false })
      })
      .catch(() => {
        if (live) setState({ programs: FALLBACK_PROGRAMS, loading: false })
      })
    return () => {
      live = false
    }
  }, [])

  return state
}
