import apiClient from './apiClient'
import { apiErrorMessage } from '@/lib/apiError'
import { uploadProblem } from '@/lib/uploadLimits'

// Public images only (for example a picture placed in a rich-text editor). Course documents go
// through the course materials endpoints, and assignment files are sent with the submission
// itself, so both stay private.
export async function uploadFile(file: File): Promise<{ error?: Error; data?: { url: string; path: string } }> {
  const problem = uploadProblem('public_image', file)
  if (problem) return { error: new Error(problem) }

  try {
    const form = new FormData()
    form.append('file', file)
    const { data } = await apiClient.post('/api/uploads', form, { headers: { 'Content-Type': 'multipart/form-data' } })
    return { data }
  } catch (err: unknown) {
    return { error: new Error(apiErrorMessage(err, 'The upload failed. Please try again.')) }
  }
}

export default { uploadFile }
