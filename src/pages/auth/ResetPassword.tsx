import { useState, type ReactNode } from 'react'
import { useForm } from 'react-hook-form'
import { Link, useLocation } from 'react-router-dom'
import { NewPasswordForm } from '@/components/auth/NewPasswordForm'
import { AuthError, AuthIconTile, AuthLead, AuthShell, AuthSwitch, AuthTitle, authLinkClass } from '@/components/website/AuthShell'
import { ResetArt } from '@/components/website/auth/AuthArt'
import { AuthButton } from '@/components/website/auth/AuthButton'
import { AuthField } from '@/components/website/auth/AuthField'
import { api } from '@/lib/api'
import { apiErrorMessage } from '@/lib/apiError'
import { publicAssetUrl } from '@/utils/assets'

interface ResetPasswordForm {
  email: string
}

const Shell = ({ title, children }: { title: string; children: ReactNode }) => (
  <AuthShell art={<ResetArt />}>
    <AuthIconTile src={publicAssetUrl('/website/auth/icon-key.svg')} />
    <AuthTitle title={title} />
    {children}
  </AuthShell>
)

const BackToLogin = ({ lead }: { lead?: string }) => (
  <AuthSwitch>
    {lead}
    <Link to="/login" className={authLinkClass}>
      Back to login
    </Link>
  </AuthSwitch>
)

export const ResetPassword = () => {
  // The emailed link carries its values after "#", which is not sent to any server.
  const link = new URLSearchParams(useLocation().hash.slice(1))
  const token = link.get('token')
  const email = link.get('email')

  const [error, setError] = useState<string | null>(null)
  const [message, setMessage] = useState<string | null>(null)
  const [isLoading, setIsLoading] = useState(false)

  const {
    register,
    handleSubmit,
    formState: { errors },
  } = useForm<ResetPasswordForm>()

  const requestLink = async (data: ResetPasswordForm) => {
    try {
      setError(null)
      setIsLoading(true)

      const response = await api.post('/password/reset-request', { email: data.email })
      setMessage(response.data.message)
    } catch (err) {
      setError(apiErrorMessage(err))
    } finally {
      setIsLoading(false)
    }
  }

  if (message) {
    return (
      <Shell title={token ? 'Password changed' : 'Check your email'}>
        <p role="status" className="text-base leading-[1.55] text-slate-600">
          {message}
        </p>
        <BackToLogin />
      </Shell>
    )
  }

  if (token && email) {
    return (
      <Shell title="Choose a new password">
        <AuthLead>For {email}</AuthLead>
        <div className="w-full">
          <NewPasswordForm
            minLength={8}
            submitLabel="Change password"
            onSubmit={async (values) => {
              const response = await api.post('/password/reset', { email, token, ...values })
              setMessage(response.data.message)
            }}
          />
        </div>
        <AuthSwitch>
          Link not working?
          <Link to="/reset-password" className={authLinkClass}>
            Request a new one
          </Link>
        </AuthSwitch>
        <BackToLogin />
      </Shell>
    )
  }

  return (
    <Shell title="Reset your password">
      <AuthLead>Enter your email and we will send a fresh link. It works for 60 minutes.</AuthLead>

      {error && <AuthError role="alert">{error}</AuthError>}

      <form onSubmit={handleSubmit(requestLink)} className="flex w-full flex-col items-start gap-[18px]">
        <AuthField
          label="Email"
          type="email"
          autoComplete="email"
          {...register('email', {
            required: 'Email is required',
            pattern: {
              value: /^[^\s@]+@[^\s@]+\.[^\s@]+$/,
              message: 'Invalid email address',
            },
          })}
          error={errors.email?.message}
        />

        <AuthButton type="submit" isLoading={isLoading}>
          Send reset link
        </AuthButton>
      </form>

      <BackToLogin lead="Remember it?" />
    </Shell>
  )
}
