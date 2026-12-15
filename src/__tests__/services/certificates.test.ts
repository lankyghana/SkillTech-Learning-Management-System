import apiClient from '@/services/apiClient'
import { certificateErrorMessage, downloadCertificate, fileNameFrom } from '@/services/certificates'

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn() } }))

const get = vi.mocked(apiClient.get)

describe('certificate downloads', () => {
  beforeEach(() => {
    get.mockReset()
    window.URL.createObjectURL = vi.fn(() => 'blob:certificate')
    window.URL.revokeObjectURL = vi.fn()
  })

  afterEach(() => {
    vi.restoreAllMocks()
  })

  it('fetches the PDF through the API client so the bearer token is sent', async () => {
    get.mockResolvedValue({ data: new Blob(['%PDF']), headers: { 'content-disposition': 'attachment; filename="certificate-x.pdf"' } })
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})

    await downloadCertificate('https://api.example.com/api/student/certificates/abc/pdf')

    expect(get).toHaveBeenCalledWith(
      '/api/student/certificates/abc/pdf',
      expect.objectContaining({ responseType: 'blob' }),
    )
    expect(click).toHaveBeenCalledTimes(1)
    expect(window.URL.createObjectURL).toHaveBeenCalledTimes(1)
  })

  it('lets a failed request reach the caller', async () => {
    get.mockRejectedValue(new Error('network'))

    await expect(downloadCertificate('/api/student/certificates/abc/pdf')).rejects.toThrow('network')
  })

  it('takes the file name from the server and falls back when there is none', () => {
    expect(fileNameFrom('attachment; filename="certificate-intro-1.pdf"')).toBe('certificate-intro-1.pdf')
    expect(fileNameFrom("attachment; filename*=UTF-8''my%20certificate.pdf")).toBe('my certificate.pdf')
    expect(fileNameFrom(undefined)).toBe('certificate.pdf')
    expect(fileNameFrom('attachment')).toBe('certificate.pdf')
  })

  it('explains a failure in plain words', () => {
    expect(certificateErrorMessage(new Error('boom'))).toMatch(/could not be downloaded/i)
  })
})
