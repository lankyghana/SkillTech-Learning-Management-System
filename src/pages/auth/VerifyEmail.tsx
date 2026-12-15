import { useState, type FormEvent, type ReactNode } from 'react'
import { Link, useLocation } from 'react-router-dom'
import { AuthError, AuthIconTile, AuthLead, AuthShell, AuthSwitch, AuthTitle, authLinkClass } from '@/components/website/AuthShell'
import { VerifyArt } from '@/components/website/auth/AuthArt'
import { AuthButton } from '@/components/website/auth/AuthButton'
import { AuthField } from '@/components/website/auth/AuthField'
import { api } from '@/lib/api'
import { apiErrorMessage } from '@/lib/apiError'
import { portalHomeFor } from '@/lib/portalRouting'
import { useAuthStore } from '@/store/authStore'
import { publicAssetUrl } from '@/utils/assets'

// Email verification (#3). Verifying is optional: no page or payment depends on it.
//   POST /api/email/verify                     { email, token }
//   POST /api/email/verification-notification  signed in: no body; signed out: { email }

const Shell = ({ title, children }: { title: string; children: ReactNode }) => {
  const user = useAuthStore((state) => state.user)
  const home = user ? portalHomeFor(user.role) : null

  return (
    <AuthShell art={<VerifyArt />}>
      <AuthIconTile src={publicAssetUrl('/website/auth/icon-mail.svg')} />
      <AuthTitle title={title} />
      {children}
      <AuthSwitch>
        <Link to={home ?? '/login'} className={authLinkClass}>
          {home ? 'Back to your portal' : 'Back to login'}
        </Link>
      </AuthSwitch>
    </AuthShell>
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

  const alert = error && <AuthError role="alert">{error}</AuthError>

  if (result) {
    return (
      <Shell title={result.title}>
        <p role="status" className="text-base leading-[1.55] text-slate-600">
          {result.message}
        </p>
      </Shell>
    )
  }

  if (token && linkEmail) {
    return (
      <Shell title="Confirm your address">
        {alert}
        <AuthLead>For {linkEmail}</AuthLead>
        <AuthButton type="button" onClick={verify} isLoading={busy}>
          Verify email
        </AuthButton>
        <AuthSwitch>
          Link not working?
          <Link to="/verify-email" className={authLinkClass}>
            Request a new one
          </Link>
        </AuthSwitch>
      </Shell>
    )
  }

  if (user?.email_verified_at) {
    return (
      <Shell title="Already verified">
        <AuthLead>Your email address is verified. There is nothing to do.</AuthLead>
      </Shell>
    )
  }

  return (
    <Shell title="Verify your email">
      {alert}
      {user ? (
        <>
          <AuthLead>We will send a link to {user.email}.</AuthLead>
          <AuthButton type="button" onClick={() => requestLink()} isLoading={busy}>
            Send verification link
          </AuthButton>
        </>
      ) : (
        <form onSubmit={requestLink} className="flex w-full flex-col items-start gap-[18px]">
          <AuthLead>Enter the email you signed up with and we will send a fresh verification link.</AuthLead>
          <AuthField label="Email" type="email" autoComplete="email" required value={typedEmail} onChange={(event) => setTypedEmail(event.target.value)} />
          <AuthButton type="submit" isLoading={busy}>
            Send verification link
          </AuthButton>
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
