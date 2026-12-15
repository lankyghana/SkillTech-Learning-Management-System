import { useCallback, useEffect, useState } from 'react'
import { Card } from '@/components/ui/Card'
import { Button } from '@/components/ui/Button'
import AdminPageHeader from '@/components/admin/AdminPageHeader'
import apiClient from '@/services/apiClient'
import { certificateErrorMessage, downloadCertificate, type IssuedCertificate } from '@/services/certificates'
import { Award } from 'lucide-react'
import { IssueCertificateDialog } from '@/components/admin/IssueCertificateDialog'

type CertificateRow = {
  id: string
  student_name: string | null
  student_email: string | null
  course_title: string | null
  issued_at: string | null
  certificate_url: string
}

export const CertificateManagement = () => {
  const [items, setItems] = useState<CertificateRow[]>([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)
  const [busyId, setBusyId] = useState<string | null>(null)
  const [issuing, setIssuing] = useState(false)
  const [notice, setNotice] = useState<string | null>(null)

  const load = useCallback(async () => {
    setLoading(true)
    setError(null)

    try {
      const { data } = await apiClient.get<CertificateRow[]>('/api/admin/certificates')
      const rows = Array.isArray(data) ? data : []
      setItems(rows)
      return rows
    } catch (e) {
      const apiError = e as { response?: { data?: { message?: string } } }
      setError(apiError.response?.data?.message || 'Failed to load certificates')
      setItems([])
      return null
    } finally {
      setLoading(false)
    }
  }, [])

  useEffect(() => {
    void load()
  }, [load])

  // Asking for one already issued answers the same certificate, so say so instead of "issued".
  const issued = async (certificate: IssuedCertificate) => {
    const before = new Set(items.map((item) => item.id))
    setIssuing(false)
    const rows = await load()
    const row = rows?.find((item) => item.id === certificate.id)
    setNotice(
      before.has(certificate.id)
        ? `${row?.student_name ?? 'The student'} already had a certificate for ${row?.course_title ?? 'this course'}. Nothing changed.`
        : `Certificate issued to ${row?.student_name ?? 'the student'} for ${row?.course_title ?? 'the course'}.`
    )
  }

  const download = async (item: CertificateRow) => {
    setBusyId(item.id)
    setError(null)

    try {
      await downloadCertificate(item.certificate_url)
    } catch (e) {
      setError(certificateErrorMessage(e))
    } finally {
      setBusyId(null)
    }
  }

  return (
    <div>
      <AdminPageHeader
        title="Certificate Management"
        subtitle="Issue a certificate to a student who has paid for a course, and download the PDFs."
        actions={<Button type="button" className="gap-2" onClick={() => { setNotice(null); setIssuing(true) }}><Award size={16} /> Issue certificate</Button>}
      />

      {notice && (
        <div role="status" className="mt-4 rounded-2xl border border-emerald-200 bg-emerald-50/70 p-3 text-sm text-emerald-800">{notice}</div>
      )}

      {error && (
        <div className="mt-4 rounded-2xl border border-red-200 bg-red-50/70 p-3 text-sm text-red-600">{error}</div>
      )}

      <Card className="mt-6">
        <div className="flex items-center justify-between">
          <h2 className="text-lg font-semibold text-slate-900">Issued certificates</h2>
        </div>
        <div className="mt-4 space-y-4">
          {loading ? (
            <div className="py-10 text-center text-text-soft">Loading certificates…</div>
          ) : items.length === 0 ? (
            <div className="py-10 text-center text-text-soft">No certificates issued yet.</div>
          ) : (
            items.map((item) => (
              <div key={item.id} className="flex flex-col gap-2 rounded-2xl border border-slate-100 p-4 md:flex-row md:items-center md:justify-between">
                <div>
                  <p className="text-sm uppercase tracking-[0.3em] text-text-light">{item.course_title || 'Course'}</p>
                  <h3 className="text-lg font-semibold text-slate-900">{item.student_name || 'Student'}</h3>
                  {item.student_email && <p className="text-sm text-text-light">{item.student_email}</p>}
                </div>
                <p className="text-sm text-text-light">
                  Issued {item.issued_at ? new Date(item.issued_at).toLocaleDateString() : '—'}
                </p>
                <div className="flex gap-2">
                  <Button type="button" size="sm" onClick={() => download(item)} disabled={busyId === item.id}>
                    {busyId === item.id ? 'Preparing…' : 'Download PDF'}
                  </Button>
                </div>
              </div>
            ))
          )}
        </div>
      </Card>

      {issuing && <IssueCertificateDialog onClose={() => setIssuing(false)} onIssued={issued} />}
    </div>
  )
}


