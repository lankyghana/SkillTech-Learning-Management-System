import { useState, type FormEvent, type ReactNode } from 'react'
import { Link, useLocation } from 'react-router-dom'
import { Button } from '@/components/ui/Button'
import { Card } from '@/components/ui/Card'
import { Input } from '@/components/ui/Input'
import { api } from '@/lib/api'
import { apiErrorMessage } from '@/lib/apiError'
import { portalHomeFor } from '@/lib/portalRouting'
import { useAuthStore } from '@/store/authStore'

// Email verification (#3). Verifying is optional: no page or payment depends on it.
//   POST /api/email/verify                     { email, token }
//   POST /api/email/verification-notification  signed in: no body; signed out: { email }

const Shell = ({ title, children }: { title: string; children: ReactNode }) => {
  const user = useAuthStore((state) => state.user)
  const home = user ? portalHomeFor(user.role) : null

  return (
    <div className="app-shell min-h-screen flex items-center justify-center py-16">
      <Card className="glass-panel !border-white/40 !bg-white/95 w-full max-w-md p-8">
        <div className="mb-6 text-center">
          <p className="text-sm uppercase tracking-[0.3em] text-primary">Email verification</p>
          <h1 className="mt-3 text-3xl font-heading font-semibold text-text">{title}</h1>
        </div>
        {children}
        <p className="mt-6 text-center text-sm text-text-soft">
          <Link to={home ?? '/login'} className="font-semibold text-primary hover:underline">
            {home ? 'Back to your portal' : 'Back to login'}
          </Link>
        </p>
      </Card>
    </div>
  )
}

const VerifyEmailScreen = ({ hash }: { hash: string }) => {
  // The emailed link carries its values after "#", which is not sent to any server.
  const link = new URLSearchParams(hash.slice(1))
  const token = link.get('token')
  const linkEmail = link.get('email')

  const { user, setUser } = useAuthStore()
  const [typedEmail, setTypedEmail] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [result, setResult] = useState<{ title: string; message: string } | null>(null)

  const markVerified = (email: string) => {
    if (user && !user.email_verified_at && user.email.toLowerCase() === email.toLowerCase()) {
      setUser({ ...user, email_verified_at: new Date().toISOString() })
    }
  }

  const run = async (action: () => Promise<void>) => {
    if (busy) return
    setBusy(true)
    setError('')
    try {
      await action()
    } catch (err) {
      setError(apiErrorMessage(err))
    } finally {
      setBusy(false)
    }
  }

  // A button, not a request on page load: mail scanners open links, and the link works once.
  const verify = () =>
    run(async () => {
      const { data } = await api.post('/email/verify', { email: linkEmail, token })
      markVerified(linkEmail ?? '')
      setResult({ title: 'Email verified', message: data.message })
    })

  const requestLink = (event?: FormEvent) => {
    event?.preventDefault()
    return run(async () => {
      const { data } = await api.post('/email/verification-notification', user ? {} : { email: typedEmail.trim() })
      if (data.code === 'ALREADY_VERIFIED') {
        markVerified(user?.email ?? '')
        setResult({ title: 'Already verified', message: data.message })
      } else {
        setResult({ title: 'Check your email', message: data.message })
      }
    })
  }

  const alert = error && (
    <div role="alert" className="mb-4 rounded-2xl border border-red-200 bg-red-50/70 p-3 text-sm text-red-600">
      {error}
    </div>
  )

  if (result) {
    return (
      <Shell title={result.title}>
        <p role="status" className="text-center text-text-soft">
          {result.message}
        </p>
      </Shell>
    )
  }

  if (token && linkEmail) {
    return (
      <Shell title="Confirm your address">
        {alert}
        <p className="mb-4 text-center text-sm text-text-soft">For {linkEmail}</p>
        <Button type="button" className="w-full" onClick={verify} isLoading={busy}>
          Verify email
        </Button>
        <p className="mt-4 text-center text-sm text-text-soft">
          Link not working?{' '}
          <Link to="/verify-email" className="font-semibold text-primary hover:underline">
            Request a new one
          </Link>
        </p>
      </Shell>
    )
  }

  if (user?.email_verified_at) {
    return (
      <Shell title="Already verified">
        <p className="text-center text-text-soft">Your email address is verified. There is nothing to do.</p>
      </Shell>
    )
  }

  return (
    <Shell title="Verify your email">
      {alert}
      {user ? (
        <>
          <p className="mb-4 text-center text-sm text-text-soft">We will send a link to {user.email}.</p>
          <Button type="button" className="w-full" onClick={() => requestLink()} isLoading={busy}>
            Send verification link
          </Button>
        </>
      ) : (
        <form onSubmit={requestLink} className="space-y-4">
          <Input label="Email" type="email" required value={typedEmail} onChange={(event) => setTypedEmail(event.target.value)} />
          <Button type="submit" className="w-full" isLoading={busy}>
            Send verification link
          </Button>
        </form>
      )}
    </Shell>
  )
}

export const VerifyEmail = () => {
  const { hash } = useLocation()
  // Keyed on the link, so asking for a new one starts from a clean screen.
  return <VerifyEmailScreen key={hash} hash={hash} />
}
