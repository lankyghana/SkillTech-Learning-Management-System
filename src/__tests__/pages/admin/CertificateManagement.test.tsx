import { beforeEach, describe, expect, it, vi } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { CertificateManagement } from '@/pages/admin/CertificateManagement'
import apiClient from '@/services/apiClient'
import * as adminApi from '@/services/adminApi'
import * as certificates from '@/services/certificates'
import { page } from '../../helpers/adminFixtures'

// Issue #185: an administrator can issue a certificate to a student for a course, and sees the server's
// refusal when the student has no paid enrolment.

vi.mock('@/services/apiClient', () => ({ default: { get: vi.fn(), post: vi.fn() } }))
vi.mock('@/services/adminApi', () => ({ listUsers: vi.fn() }))
vi.mock('@/services/certificates', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/certificates')>()),
  issueCertificate: vi.fn(),
  downloadCertificate: vi.fn(),
}))

const row = (id: string, student: string, course: string) => ({ id, student_name: student, student_email: `${id}@example.com`, course_title: course, issued_at: '2026-12-01T09:00:00Z', certificate_url: `/api/admin/certificates/${id}/pdf` })

let listed: ReturnType<typeof row>[] = []

const student = { id: 7, name: 'Ama Owusu', full_name: 'Ama Owusu', email: 'ama@example.com', role: 'student' as const, created_at: '' }

const chooseStudentAndCourse = async () => {
  await userEvent.click(await screen.findByRole('button', { name: /issue certificate/i }))
  const dialog = screen.getByRole('dialog')
  await userEvent.type(within(dialog).getByLabelText('Student'), 'Ama')
  await userEvent.click(await within(dialog).findByRole('option', { name: /Ama Owusu/ }))
  await userEvent.selectOptions(await within(dialog).findByLabelText('Course'), 'c1')
  return dialog
}

describe('Certificate management', () => {
  beforeEach(() => {
    listed = [row('k1', 'Kofi Mensah', 'Web Development')]
    vi.mocked(apiClient.get).mockReset().mockImplementation(async (url: string) => {
      if (url === '/api/admin/certificates') return { data: listed } as never
      if (url === '/api/admin/courses') return { data: { data: [{ id: 'c1', title: 'Web Development', price: 100, currency: 'GHS', status: 'published' }] } } as never
      throw new Error(`unexpected ${url}`)
    })
    vi.mocked(adminApi.listUsers).mockReset().mockResolvedValue({ ...page([student]), total: 1 } as never)
    vi.mocked(certificates.issueCertificate).mockReset()
  })

  it('lists issued certificates and no longer offers a template button that does nothing', async () => {
    render(<CertificateManagement />)

    expect(await screen.findByText('Kofi Mensah')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /new template/i })).not.toBeInTheDocument()
  })

  it('issues a certificate to the chosen student for the chosen course, then lists it', async () => {
    vi.mocked(certificates.issueCertificate).mockImplementation(async () => {
      listed = [row('n1', 'Ama Owusu', 'Web Development'), ...listed]
      return { id: 'n1', course_id: 'c1', student_id: '7', issued_at: '2026-12-14T09:00:00Z', certificate_url: '/api/admin/certificates/n1/pdf' }
    })
    render(<CertificateManagement />)

    const dialog = await chooseStudentAndCourse()
    expect(certificates.issueCertificate).not.toHaveBeenCalled()
    await userEvent.click(within(dialog).getByRole('button', { name: 'Issue certificate' }))

    expect(certificates.issueCertificate).toHaveBeenCalledWith(7, 'c1')
    expect(await screen.findByRole('status')).toHaveTextContent('Certificate issued to Ama Owusu for Web Development.')
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    expect(screen.getByText('Ama Owusu')).toBeInTheDocument()
  })

  it('says so when the student already had that certificate', async () => {
    listed = [row('n1', 'Ama Owusu', 'Web Development')]
    vi.mocked(certificates.issueCertificate).mockResolvedValue({ id: 'n1', course_id: 'c1', student_id: '7', issued_at: '2026-12-01T09:00:00Z', certificate_url: '/api/admin/certificates/n1/pdf' })
    render(<CertificateManagement />)

    await screen.findByText('Ama Owusu')
    const dialog = await chooseStudentAndCourse()
    await userEvent.click(within(dialog).getByRole('button', { name: 'Issue certificate' }))

    expect(await screen.findByRole('status')).toHaveTextContent('already had a certificate for Web Development. Nothing changed.')
  })

  it('shows the server’s message when the student has no paid enrolment, and keeps the dialog open', async () => {
    vi.mocked(certificates.issueCertificate).mockRejectedValue({ isAxiosError: true, response: { status: 422, data: { message: 'Student is not enrolled (paid) for this course.' } } })
    render(<CertificateManagement />)

    const dialog = await chooseStudentAndCourse()
    await userEvent.click(within(dialog).getByRole('button', { name: 'Issue certificate' }))

    expect(await within(dialog).findByRole('alert')).toHaveTextContent('Student is not enrolled (paid) for this course.')
    expect(screen.getByRole('dialog')).toBeInTheDocument()
    expect(screen.queryByRole('status')).not.toBeInTheDocument()
  })

  it('will not submit until a student and a course are chosen', async () => {
    render(<CertificateManagement />)

    await userEvent.click(await screen.findByRole('button', { name: /issue certificate/i }))

    expect(within(screen.getByRole('dialog')).getByRole('button', { name: 'Issue certificate' })).toBeDisabled()
  })
})
