import { useState } from 'react'
import { Link, Navigate, useNavigate } from 'react-router-dom'
import { useForm } from 'react-hook-form'

import { AuthError, AuthHeading, AuthLead, AuthShell, authLinkClass } from '@/components/website/AuthShell'
import { InstructorArt } from '@/components/website/auth/AuthArt'
import { AuthButton } from '@/components/website/auth/AuthButton'
import { AuthField, PasswordToggle } from '@/components/website/auth/AuthField'
import { useAuthStore } from '@/store/authStore'
import { usePortalRedirect } from '@/hooks/usePortalRedirect'
import { RoleMismatchError } from '@/store/authStore'

interface LoginForm {
  email: string
  password: string
}

export const InstructorLogin = () => {
  const navigate = useNavigate()
  const { destinationAfterSignIn, signedInRedirect } = usePortalRedirect('instructor')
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
      await signIn({ email: data.email, password: data.password, login_as: 'instructor' })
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
      art={<InstructorArt />}
      footer={
        <p className="flex flex-wrap gap-x-1.5">
          Use an instructor account to sign in.
          <Link to="/login" className={authLinkClass}>
            Participant login
          </Link>
        </p>
      }
    >
      <span className="rounded-full bg-blue-50 px-3 py-1.5 text-[13px] font-semibold text-blue-600">Staff</span>
      <AuthHeading lead="Instructor" accent="sign in" />
      <AuthLead>Use the instructor account the admin team set up for you.</AuthLead>

      {error && <AuthError>{error}</AuthError>}

      <form onSubmit={handleSubmit(onSubmit)} className="flex w-full flex-col items-start gap-[18px]">
        <AuthField label="Email" type="email" autoComplete="email" {...register('email', { required: 'Email is required' })} error={errors.email?.message} />

        <AuthField
          label="Password"
          type={showPassword ? 'text' : 'password'}
          autoComplete="current-password"
          labelAside={
            <Link to="/reset-password" className={authLinkClass}>
              Forgot password?
            </Link>
          }
          {...register('password', { required: 'Password is required' })}
          error={errors.password?.message}
          rightElement={<PasswordToggle shown={showPassword} onToggle={() => setShowPassword((current) => !current)} />}
        />

        <AuthButton type="submit" isLoading={isLoading}>
          Sign In
        </AuthButton>
      </form>
    </AuthShell>
  )
}

export default InstructorLogin

