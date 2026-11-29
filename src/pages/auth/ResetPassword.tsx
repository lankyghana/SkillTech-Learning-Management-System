import { useState, type ReactNode } from 'react'
import { useForm } from 'react-hook-form'
import { Button } from '@/components/ui/Button'
import { Input } from '@/components/ui/Input'
import { Card } from '@/components/ui/Card'
import { NewPasswordForm } from '@/components/auth/NewPasswordForm'
import { Link, useLocation } from 'react-router-dom'
import { api } from '@/lib/api'
import { apiErrorMessage } from '@/lib/apiError'

interface ResetPasswordForm {
  email: string
}

const Shell = ({ eyebrow, title, children }: { eyebrow: string; title: string; children: ReactNode }) => (
  <div className="app-shell min-h-screen flex items-center justify-center py-16">
    <Card className="glass-panel !border-white/40 !bg-white/95 w-full max-w-md p-8">
      <div className="mb-6 text-center">
        <p className="text-sm uppercase tracking-[0.3em] text-primary">{eyebrow}</p>
        <h1 className="mt-3 text-3xl font-heading font-semibold text-text">{title}</h1>
      </div>
      {children}
    </Card>
  </div>
)

const BackToLogin = () => (
  <p className="mt-6 text-center text-sm text-text-soft">
    <Link to="/login" className="font-semibold text-primary hover:underline">
      Back to login
    </Link>
  </p>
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
      <Shell eyebrow="Reset password" title={token ? 'Password changed' : 'Check your email'}>
        <p role="status" className="text-center text-text-soft">{message}</p>
        <BackToLogin />
      </Shell>
    )
  }

  if (token && email) {
    return (
      <Shell eyebrow="Reset password" title="Choose a new password">
        <p className="mb-4 text-center text-sm text-text-soft">For {email}</p>
        <NewPasswordForm
          minLength={8}
          submitLabel="Change password"
          onSubmit={async (values) => {
            const response = await api.post('/password/reset', { email, token, ...values })
            setMessage(response.data.message)
          }}
        />
        <p className="mt-4 text-center text-sm text-text-soft">
          Link not working?{' '}
          <Link to="/reset-password" className="font-semibold text-primary hover:underline">
            Request a new one
          </Link>
        </p>
        <BackToLogin />
      </Shell>
    )
  }

  return (
    <Shell eyebrow="Reset password" title="Get a fresh link">
      {error && (
        <div role="alert" className="mb-4 rounded-2xl border border-red-200 bg-red-50/70 p-3 text-sm text-red-600">
          {error}
        </div>
      )}

      <form onSubmit={handleSubmit(requestLink)} className="space-y-4">
        <Input
          label="Email"
          type="email"
          {...register('email', {
            required: 'Email is required',
            pattern: {
              value: /^[^\s@]+@[^\s@]+\.[^\s@]+$/,
              message: 'Invalid email address',
            },
          })}
          error={errors.email?.message}
        />

        <Button type="submit" className="w-full" isLoading={isLoading}>
          Send reset link
        </Button>
      </form>

      <BackToLogin />
    </Shell>
  )
}
