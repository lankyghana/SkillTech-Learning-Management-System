// The file types and sizes the API accepts for each kind of upload. This mirrors
// backend/app/Support/UploadRules.php: change both together. The server is the authority and
// checks every file again; this copy only lets a form explain the limits before anything is sent.

export type UploadKind = 'course_material' | 'submission' | 'public_image'

const LIMITS: Record<UploadKind, { extensions: string[]; maxBytes: number }> = {
  course_material: { extensions: ['pdf', 'doc', 'docx', 'ppt', 'pptx', 'xls', 'xlsx', 'zip', 'png', 'jpg', 'jpeg', 'webp', 'mp4'], maxBytes: 10 * 1024 * 1024 },
  submission: { extensions: ['pdf', 'doc', 'docx', 'ppt', 'pptx', 'xls', 'xlsx', 'zip', 'txt', 'png', 'jpg', 'jpeg', 'webp'], maxBytes: 10 * 1024 * 1024 },
  public_image: { extensions: ['png', 'jpg', 'jpeg', 'webp'], maxBytes: 5 * 1024 * 1024 },
}

/** The most files one assignment submission may hold (UploadRules::MAX_FILES_PER_SUBMISSION). */
export const MAX_FILES_PER_SUBMISSION = 10

export const uploadExtensions = (kind: UploadKind) => LIMITS[kind].extensions

export const uploadMaxBytes = (kind: UploadKind) => LIMITS[kind].maxBytes

/** For an <input type="file" accept>. */
export const uploadAccept = (kind: UploadKind) => LIMITS[kind].extensions.map((ext) => `.${ext}`).join(',')

/** One line to show under a file picker, e.g. "PDF, DOCX or PNG, up to 10 MB." */
export const uploadHint = (kind: UploadKind) => {
  const names = LIMITS[kind].extensions.filter((ext) => ext !== 'jpeg').map((ext) => ext.toUpperCase())
  const list = names.length > 1 ? `${names.slice(0, -1).join(', ')} or ${names[names.length - 1]}` : names[0]
  return `${list}, up to ${LIMITS[kind].maxBytes / (1024 * 1024)} MB.`
}

/** Why the server would refuse this file, in its own words, or null when it looks acceptable. */
export const uploadProblem = (kind: UploadKind, file: File): string | null => {
  const { extensions, maxBytes } = LIMITS[kind]
  const extension = file.name.includes('.') ? file.name.split('.').pop()!.toLowerCase() : ''

  if (!extensions.includes(extension)) return `This type of file is not accepted. Allowed types: ${extensions.join(', ')}.`
  if (file.size > maxBytes) return `The file may be at most ${maxBytes / (1024 * 1024)} MB.`
  return null
}
