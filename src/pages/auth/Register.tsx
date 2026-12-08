import { useMemo, useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { useForm } from 'react-hook-form'

import { AuthError, AuthHeading, AuthLead, AuthShell, AuthSwitch, authLinkClass } from '@/components/website/AuthShell'
import { RegisterArt } from '@/components/website/auth/AuthArt'
import { AuthButton } from '@/components/website/auth/AuthButton'
import { AuthField, PasswordToggle } from '@/components/website/auth/AuthField'
import { useAuthStore } from '@/store/authStore'

interface RegisterForm {
  email: string
  phone: string
  password: string
  fullName: string
}

export const Register = () => {
  const navigate = useNavigate()
  const { signUp } = useAuthStore()
  const [error, setError] = useState<string | null>(null)
  const [isLoading, setIsLoading] = useState(false)
  const [showPassword, setShowPassword] = useState(false)

  const passwordHelperText = useMemo(
    () => 'At least 8 characters, with a letter and a number.',
    []
  )

  const {
    register,
    handleSubmit,
    formState: { errors },
  } = useForm<RegisterForm>()

  const onSubmit = async (data: RegisterForm) => {
    try {
      setError(null)
      setIsLoading(true)

      // Use Laravel API for registration
      const result = await signUp(data.fullName, data.email, data.phone, data.password)

      // Per onboarding spec: signup creates a pending user and continues to course selection
      navigate('/select-course', { state: { verificationEmailRequested: result?.email_verification === 'requested' } })
    } catch (err) {
      setError(err instanceof Error ? err.message : 'An unexpected error occurred')
    } finally {
      setIsLoading(false)
    }
  }

  return (
    <AuthShell art={<RegisterArt />}>
      <AuthHeading lead="Create your" accent="account" />
      <AuthLead>All confirmations come by email, so use one you check.</AuthLead>

      {error && <AuthError>{error}</AuthError>}

      <form onSubmit={handleSubmit(onSubmit)} className="flex w-full flex-col items-start gap-[18px]">
        <AuthField
          label="Full Name"
          autoComplete="name"
          {...register('fullName', {
            required: 'Full name is required',
          })}
          error={errors.fullName?.message}
        />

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
          label="Phone number"
          type="tel"
          autoComplete="tel"
          placeholder="+233 24 123 4567"
          mono
          {...register('phone', {
            required: 'Phone number is required',
            pattern: {
              value: /^[+()0-9\s-]{7,20}$/,
              message: 'Enter a valid phone number',
            },
          })}
          error={errors.phone?.message}
        />

        <AuthField
          label="Password"
          id="register-password"
          type={showPassword ? 'text' : 'password'}
          autoComplete="new-password"
          {...register('password', {
            required: 'Password is required',
            minLength: {
              value: 8,
              message: 'Password must be at least 8 characters',
            },
            validate: {
              hasLetter: (value) => /[A-Za-z]/.test(value) || 'Password must include a letter',
              hasNumber: (value) => /\d/.test(value) || 'Password must include a number',
            },
          })}
          error={errors.password?.message}
          helperText={passwordHelperText}
          rightElement={<PasswordToggle shown={showPassword} onToggle={() => setShowPassword((current) => !current)} />}
        />

        <AuthButton type="submit" isLoading={isLoading}>
          Sign Up
        </AuthButton>
      </form>

      <AuthSwitch>
        Already have an account?
        <Link to="/login" className={authLinkClass}>
          Login
        </Link>
      </AuthSwitch>
    </AuthShell>
  )
}
