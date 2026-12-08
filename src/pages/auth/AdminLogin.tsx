import { useState } from 'react'
import { Link, Navigate, useNavigate } from 'react-router-dom'
import { useForm } from 'react-hook-form'

import { AuthError, AuthHeading, AuthLead, AuthShell, authLinkClass } from '@/components/website/AuthShell'
import { AdminArt } from '@/components/website/auth/AuthArt'
import { AuthButton } from '@/components/website/auth/AuthButton'
import { AuthField, PasswordToggle } from '@/components/website/auth/AuthField'
import { useAuthStore } from '@/store/authStore'
import { usePortalRedirect } from '@/hooks/usePortalRedirect'
import { RoleMismatchError } from '@/store/authStore'
import { publicAssetUrl } from '@/utils/assets'

interface LoginForm {
  email: string
  password: string
}

export const AdminLogin = () => {
  const navigate = useNavigate()
  const { destinationAfterSignIn, signedInRedirect } = usePortalRedirect('admin')
  const { initialize } = useAuthStore()
  const [error, setError] = useState<string | null>(null)
  const [isLoading, setIsLoading] = useState(false)
  const [showPassword, setShowPassword] = useState(false)

  const { register, handleSubmit, formState: { errors } } = useForm<LoginForm>()

  const onSubmit = async (data: LoginForm) => {
    try {
      setError(null)
      setIsLoading(true)

      const { signIn } = useAuthStore.getState()
      await signIn({ email: data.email, password: data.password, login_as: 'admin' })
      await initialize()

      navigate(destinationAfterSignIn(), { replace: true })
    } catch (err) {
      if (err instanceof RoleMismatchError) {
        setError(err.message)
        return
      }
      setError(err instanceof Error ? err.message : 'An unexpected error occurred')
    } finally {
      setIsLoading(false)
    }
  }

  // Already signed in: go straight to the portal instead of showing the form again.
  if (signedInRedirect && !isLoading) {
    return <Navigate to={signedInRedirect} replace />
  }

  return (
    <AuthShell
      art={<AdminArt />}
      footer={
        <p className="flex flex-wrap gap-x-1.5">
          This is a dedicated admin sign-in.
          <Link to="/login" className={authLinkClass}>
            Participant login
          </Link>
        </p>
      }
    >
      <span className="inline-flex items-center gap-1.5 rounded-full bg-slate-100 px-3 py-1.5 text-[13px] font-semibold text-slate-900">
        <img src={publicAssetUrl('/website/auth/icon-lock-small.svg')} alt="" width={14} height={14} />
        Restricted
      </span>
      <AuthHeading lead="Admin" accent="sign in" />
      <AuthLead>Admin accounts are created by the platform owner.</AuthLead>

      {error && <AuthError>{error}</AuthError>}

      <form onSubmit={handleSubmit(onSubmit)} className="flex w-full flex-col items-start gap-[18px]">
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

        <AuthField
          label="Password"
          type={showPassword ? 'text' : 'password'}
          autoComplete="current-password"
          {...register('password', { required: 'Password is required' })}
          error={errors.password?.message}
          rightElement={<PasswordToggle shown={showPassword} onToggle={() => setShowPassword((current) => !current)} />}
        />

        <AuthButton type="submit" isLoading={isLoading}>
          Sign In
        </AuthButton>

        <p className="flex w-full items-center gap-2.5 rounded-2xl bg-amber-50 px-4 py-3.5 text-sm font-semibold text-slate-900">
          <img src={publicAssetUrl('/website/auth/icon-shield.svg')} alt="" width={20} height={20} className="shrink-0" />
          Admin actions are recorded in the audit log.
        </p>
      </form>
    </AuthShell>
  )
}

export default AdminLogin

