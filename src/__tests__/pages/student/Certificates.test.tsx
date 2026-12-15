import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import apiClient from '@/services/apiClient'
import { Certificates } from '@/pages/student/Certificates'
import { downloadCertificate } from '@/services/certificates'

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn() } }))
vi.mock('@/services/certificates', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/certificates')>()),
  downloadCertificate: vi.fn(),
}))
vi.mock('@/store/authStore', () => ({ useAuthStore: () => ({ user: { id: 1 } }) }))

const get = vi.mocked(apiClient.get)
const download = vi.mocked(downloadCertificate)

const cert = { id: 'c1', course_id: 'k1', course_title: 'Inbox Mastery', issued_at: '2026-12-01T00:00:00Z', certificate_url: 'http://x/api/student/certificates/c1/pdf' }

describe('student certificates page', () => {
  beforeEach(() => {
    get.mockReset()
    download.mockReset()
  })

  it('says so when there are none', async () => {
    get.mockResolvedValue({ data: [] })
    render(<Certificates />)
    expect(await screen.findByText('You have no certificates yet.')).toBeInTheDocument()
  })

  it('downloads through the authenticated helper, not a bare link', async () => {
    get.mockResolvedValue({ data: [cert] })
    download.mockResolvedValue()
    render(<Certificates />)

    const button = await screen.findByRole('button', { name: 'Download' })
    expect(screen.queryByRole('link', { name: 'Download' })).not.toBeInTheDocument()

    fireEvent.click(button)

    await waitFor(() => expect(download).toHaveBeenCalledWith(cert.certificate_url))
  })

  it('shows an error when the download fails', async () => {
    get.mockResolvedValue({ data: [cert] })
    download.mockRejectedValue(new Error('nope'))
    render(<Certificates />)

    fireEvent.click(await screen.findByRole('button', { name: 'Download' }))

    expect(await screen.findByRole('alert')).toHaveTextContent(/could not be downloaded/i)
  })
})
