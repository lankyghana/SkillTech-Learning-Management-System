// Course information and learning materials an instructor manages (#67). The server only allows
// this on courses the instructor is assigned to, and refuses administrator-only course fields.
import apiClient from '@/services/apiClient'

export interface CourseMaterial {
  id: string
  course_id: string
  title: string
  description: string | null
  type: 'file' | 'link' | 'video'
  /** Students only see published materials. New ones start as drafts. */
  published: boolean
  position: number
  file_name: string | null
  file_extension: string | null
  size_bytes: number | null
  /** A short-lived signed link for stored files, or the address of a link. */
  url: string | null
  updated_at: string | null
}

/** The fields an instructor may change. Price, currency, dates and publication are for administrators. */
export interface CourseDetailsInput {
  title: string
  short_description: string
  description: string
}

export type NewMaterial = {
  title: string
  description?: string
  published: boolean
} & ({ file: File; url?: never } | { url: string; file?: never })

/** What the shared upload rules accept for course material (backend UploadRules::COURSE_MATERIAL). */
export const MATERIAL_EXTENSIONS = ['pdf', 'doc', 'docx', 'ppt', 'pptx', 'xls', 'xlsx', 'zip', 'png', 'jpg', 'jpeg', 'webp', 'mp4']
export const MATERIAL_MAX_BYTES = 10 * 1024 * 1024

const multipart = { headers: { 'Content-Type': 'multipart/form-data' } }

const base = (courseId: string) => `/api/courses/${courseId}/materials`

export const updateCourseDetails = async (courseId: string, input: CourseDetailsInput) => {
  await apiClient.put(`/api/courses/${courseId}`, input)
}

export const listMaterials = async (courseId: string, signal?: AbortSignal) =>
  (await apiClient.get<{ data: CourseMaterial[] }>(base(courseId), { signal })).data.data

export const addMaterial = async (courseId: string, material: NewMaterial) => {
  const form = new FormData()
  form.append('title', material.title)
  if (material.description) form.append('description', material.description)
  form.append('published', material.published ? '1' : '0')
  if (material.file) form.append('file', material.file)
  else form.append('url', material.url)
  return (await apiClient.post<{ data: CourseMaterial }>(base(courseId), form, multipart)).data.data
}

export const updateMaterial = async (courseId: string, id: string, changes: Partial<Pick<CourseMaterial, 'title' | 'description' | 'published'>>) =>
  (await apiClient.put<{ data: CourseMaterial }>(`${base(courseId)}/${id}`, changes)).data.data

export const replaceMaterialFile = async (courseId: string, id: string, file: File) => {
  const form = new FormData()
  form.append('file', file)
  return (await apiClient.post<{ data: CourseMaterial }>(`${base(courseId)}/${id}/file`, form, multipart)).data.data
}

export const removeMaterial = async (courseId: string, id: string) => {
  await apiClient.delete(`${base(courseId)}/${id}`)
}

export const reorderMaterials = async (courseId: string, ids: string[]) =>
  (await apiClient.put<{ data: CourseMaterial[] }>(`${base(courseId)}/order`, { ids })).data.data

/** Checks the browser can make before sending, matching the server's rules. */
export const fileProblem = (file: File): string | null => {
  const extension = file.name.split('.').pop()?.toLowerCase() ?? ''
  if (!MATERIAL_EXTENSIONS.includes(extension)) {
    return `This type of file is not accepted. Allowed types: ${MATERIAL_EXTENSIONS.join(', ')}.`
  }
  if (file.size > MATERIAL_MAX_BYTES) return 'The file may be at most 10 MB.'
  return null
}

export const fileSize = (bytes: number | null) => {
  if (bytes === null) return ''
  if (bytes < 1024) return `${bytes} B`
  if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} KB`
  return `${(bytes / (1024 * 1024)).toFixed(1)} MB`
}
