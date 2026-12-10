import { useEffect, useState } from 'react'
import { Card } from '@/components/ui/Card'
import { Button } from '@/components/ui/Button'
import { useAuthStore } from '@/store/authStore'
import apiClient from '@/services/apiClient'
import { certificateErrorMessage, downloadCertificate } from '@/services/certificates'

type Cert = {
  id: string
  certificate_url: string
  course_id: string
  course_title?: string | null
  issued_at: string
}

export const Certificates = () => {
  const { user } = useAuthStore()
  const [certs, setCerts] = useState<Cert[]>([])
  const [loaded, setLoaded] = useState(false)
  const [busyId, setBusyId] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    if (!user) return

    const fetch = async () => {
      try {
        const response = await apiClient.get<Cert[]>('/api/student/certificates')
        setCerts(Array.isArray(response.data) ? response.data : [])
      } catch (err) {
        setCerts([])
      } finally {
        setLoaded(true)
      }
    }

    fetch()
  }, [user])

  const download = async (cert: Cert) => {
    setBusyId(cert.id)
    setError(null)

    try {
      await downloadCertificate(cert.certificate_url)
    } catch (err) {
      setError(certificateErrorMessage(err))
    } finally {
      setBusyId(null)
    }
  }

  return (
    <div>
      <h1 className="text-3xl font-heading font-bold mb-6">Certificates</h1>

      {error && (
        <div role="alert" className="mb-4 rounded-2xl border border-red-200 bg-red-50/70 p-3 text-sm text-red-600">
          {error}
        </div>
      )}

      {loaded && certs.length === 0 && <p className="text-text-light">You have no certificates yet.</p>}

      <div className="grid grid-cols-1 gap-3">
        {certs.map((c) => (
          <Card key={c.id}>
            <div className="flex items-center justify-between">
              <div>
                <div className="font-medium">Certificate for {c.course_title || `course ${c.course_id}`}</div>
                <div className="text-text-light text-sm">Issued: {new Date(c.issued_at).toLocaleDateString()}</div>
              </div>
              <div>
                <Button type="button" onClick={() => download(c)} disabled={busyId === c.id}>
                  {busyId === c.id ? 'Preparing…' : 'Download'}
                </Button>
              </div>
            </div>
          </Card>
        ))}
      </div>
    </div>
  )
}
