// Certificate PDFs are private: the API only serves them to a signed-in caller, who proves it with a
// bearer token. A plain <a href> cannot send that header, so the browser would arrive unauthenticated.
// The file is fetched through apiClient (which adds the token) and handed to the browser as a download.
import axios from 'axios'
import apiClient from './apiClient'

const FALLBACK_NAME = 'certificate.pdf'

/** The path (and query) of a link the API gave us, so the request goes to this site's own API. */
const toApiPath = (link: string): string => {
  try {
    const url = new URL(link, window.location.origin)
    return `${url.pathname}${url.search}`
  } catch {
    return link
  }
}

/** The file name the server suggested in Content-Disposition, if it sent a usable one. */
export const fileNameFrom = (disposition: unknown): string => {
  if (typeof disposition !== 'string') return FALLBACK_NAME

  const encoded = /filename\*=UTF-8''([^;]+)/i.exec(disposition)?.[1]
  if (encoded) {
    try {
      return decodeURIComponent(encoded)
    } catch {
      // Fall through to the plain form.
    }
  }

  const plain = /filename="?([^";]+)"?/i.exec(disposition)?.[1]?.trim()
  return plain || FALLBACK_NAME
}

export interface IssuedCertificate {
  id: string
  course_id: string
  student_id: string
  issued_at: string | null
  certificate_url: string
}

/**
 * POST /api/admin/certificates/issue. The server refuses (422) unless the student has a paid
 * enrolment in the course, and answers the same certificate again if one was already issued.
 */
export const issueCertificate = async (studentId: number, courseId: string): Promise<IssuedCertificate> =>
  (await apiClient.post<IssuedCertificate>('/api/admin/certificates/issue', { student_id: studentId, course_id: courseId })).data

/** What to tell the person when the PDF could not be fetched. */
export const certificateErrorMessage = (error: unknown): string => {
  if (axios.isAxiosError(error)) {
    const status = error.response?.status
    if (status === 401) return 'Your session has ended. Please sign in again to download your certificate.'
    if (status === 403 || status === 404) return 'This certificate is not available to you.'
  }

  return 'The certificate could not be downloaded. Please try again.'
}

/** Fetches a certificate PDF with the caller's credentials and saves it through the browser. */
export const downloadCertificate = async (certificateUrl: string): Promise<void> => {
  const response = await apiClient.get<Blob>(toApiPath(certificateUrl), {
    responseType: 'blob',
    headers: { Accept: 'application/pdf' },
  })

  const objectUrl = window.URL.createObjectURL(new Blob([response.data], { type: 'application/pdf' }))
  const link = document.createElement('a')

  link.href = objectUrl
  link.download = fileNameFrom(response.headers?.['content-disposition'])
  document.body.appendChild(link)
  link.click()
  link.remove()

  // Give the browser a moment to start the download before releasing the file.
  window.setTimeout(() => window.URL.revokeObjectURL(objectUrl), 10_000)
}
