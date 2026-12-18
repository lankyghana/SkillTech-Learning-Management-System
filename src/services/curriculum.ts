// Modules and lessons of a course, as its instructors build them (#68).
// Every change returns the whole outline, drafts included, so the editor always shows what the
// server saved. Students only ever see lessons where both the lesson and its module are published.
import apiClient from '@/services/apiClient'

export interface CurriculumLesson {
  id: string
  module_id: string
  title: string
  description: string | null
  content: string | null
  /** One YouTube video per lesson, in the canonical https://www.youtube.com/watch?v=ID form. */
  video_url: string | null
  video_title: string | null
  published: boolean
  /** True only when the lesson and its module are both published. */
  visible_to_students: boolean
  position: number
  updated_at: string | null
}

export interface CurriculumModule {
  id: string
  title: string
  description: string | null
  published: boolean
  position: number
  lessons: CurriculumLesson[]
}

export interface CurriculumOutline {
  course_id: string
  modules: CurriculumModule[]
}

export type LessonChanges = Partial<Pick<CurriculumLesson, 'title' | 'description' | 'content' | 'video_url' | 'video_title' | 'published'>>

type Reply = { data: CurriculumOutline }

const base = (courseId: string) => `/api/courses/${courseId}`

const outline = (reply: Reply): CurriculumOutline => ({
  course_id: reply?.data?.course_id ?? '',
  modules: Array.isArray(reply?.data?.modules) ? reply.data.modules : [],
})

export const getCurriculum = async (courseId: string, signal?: AbortSignal) =>
  outline((await apiClient.get<Reply>(`${base(courseId)}/modules`, { signal })).data)

export const addModule = async (courseId: string, title: string) =>
  outline((await apiClient.post<Reply>(`${base(courseId)}/modules`, { title })).data)

export const updateModule = async (courseId: string, moduleId: string, changes: Partial<Pick<CurriculumModule, 'title' | 'description' | 'published'>>) =>
  outline((await apiClient.put<Reply>(`${base(courseId)}/modules/${moduleId}`, changes)).data)

export const removeModule = async (courseId: string, moduleId: string) =>
  outline((await apiClient.delete<Reply>(`${base(courseId)}/modules/${moduleId}`)).data)

export const reorderModules = async (courseId: string, ids: string[]) =>
  outline((await apiClient.put<Reply>(`${base(courseId)}/modules/order`, { ids })).data)

export const addLesson = async (courseId: string, moduleId: string, title: string) =>
  outline((await apiClient.post<Reply>(`${base(courseId)}/modules/${moduleId}/lessons`, { title })).data)

export const updateLesson = async (courseId: string, lessonId: string, changes: LessonChanges) =>
  outline((await apiClient.put<Reply>(`${base(courseId)}/lessons/${lessonId}`, changes)).data)

export const removeLesson = async (courseId: string, lessonId: string) =>
  outline((await apiClient.delete<Reply>(`${base(courseId)}/lessons/${lessonId}`)).data)

export const reorderLessons = async (courseId: string, moduleId: string, ids: string[]) =>
  outline((await apiClient.put<Reply>(`${base(courseId)}/modules/${moduleId}/lessons/order`, { ids })).data)

/** Moves the item at `index` one place up (-1) or down (+1); returns the ids in their new order. */
export const moved = (ids: string[], index: number, step: -1 | 1) => {
  const target = index + step
  if (target < 0 || target >= ids.length) return ids
  const next = [...ids]
  ;[next[index], next[target]] = [next[target], next[index]]
  return next
}
