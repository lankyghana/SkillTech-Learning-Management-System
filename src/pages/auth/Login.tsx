import { useState } from 'react'
import { Link, Navigate, useLocation, useNavigate } from 'react-router-dom'
import { useForm } from 'react-hook-form'

import { AuthError, AuthHeading, AuthLead, AuthShell, AuthSwitch, authLinkClass } from '@/components/website/AuthShell'
import { SignInArt } from '@/components/website/auth/AuthArt'
import { AuthButton } from '@/components/website/auth/AuthButton'
import { AuthField, PasswordToggle } from '@/components/website/auth/AuthField'
import { useAuthStore } from '@/store/authStore'
import { usePortalRedirect } from '@/hooks/usePortalRedirect'
import { NextStepError } from '@/store/authStore'
import { RoleMismatchError } from '@/store/authStore'

interface LoginForm {
  email: string
  password: string
}

export const Login = () => {
  const navigate = useNavigate()
  const notice = (useLocation().state as { notice?: string } | null)?.notice
  const { destinationAfterSignIn, signedInRedirect } = usePortalRedirect('student')
  const { signIn, initialize } = useAuthStore()
  const [error, setError] = useState<string | null>(null)
  const [isLoading, setIsLoading] = useState(false)
  const [showPassword, setShowPassword] = useState(false)

  const {
    register,
    handleSubmit,
    formState: { errors },
  } = useForm<LoginForm>()

  const onSubmit = async (data: LoginForm) => {
    try {
      setError(null)
      setIsLoading(true)

      // Use Laravel API for authentication
      await signIn({ email: data.email, password: data.password, login_as: 'student' })

      await initialize()

      navigate(destinationAfterSignIn(), { replace: true })
    } catch (err) {
      if (err instanceof NextStepError && err.next_step === 'select-course') {
        navigate('/select-course')
        return
      }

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
      art={<SignInArt />}
      footer={
        <p className="flex flex-wrap gap-x-1.5">
          Instructor or admin?
          <Link to="/instructor-login" className={authLinkClass}>
            Staff sign-in
          </Link>
        </p>
      }
    >
      <AuthHeading lead="Welcome" accent="back" size="lg" />
      <AuthLead>Sign in with the email you registered with.</AuthLead>

      {notice && !error && (
        <div role="status" className="w-full rounded-2xl border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">
          {notice}
        </div>
      )}

      {error && <AuthError>{error}</AuthError>}

      <form onSubmit={handleSubmit(onSubmit)} className="flex w-full flex-col items-start gap-[18px]">
        <AuthField
          label="Email"
          type="email"
          autoComplete="email"
          aria-label="Email Address"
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
          id="login-password"
          type={showPassword ? 'text' : 'password'}
          autoComplete="current-password"
          aria-label="Password"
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
          Login
        </AuthButton>
      </form>

      <AuthSwitch>
        New here?
        <Link to="/register" className={authLinkClass}>
          Sign up
        </Link>
      </AuthSwitch>
    </AuthShell>
  )
}
