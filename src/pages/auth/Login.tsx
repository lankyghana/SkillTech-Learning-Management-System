import { useState } from 'react'
import { Link, Navigate, useNavigate } from 'react-router-dom'
import { useForm } from 'react-hook-form'
import { Eye, EyeOff } from 'lucide-react'

import { Button } from '@/components/ui/Button'
import { Input } from '@/components/ui/Input'
import { Card } from '@/components/ui/Card'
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
    <div className="app-shell min-h-screen py-16">
      <div className="container-custom grid items-center gap-12 lg:justify-items-center">
        <Card className="glass-panel w-full max-w-lg !border-white/40 !bg-white/95 p-8">
          <div className="mb-6 text-center">
            <p className="text-sm uppercase tracking-[0.3em] text-primary">Welcome back</p>
            <h2 className="mt-3 text-3xl font-heading font-semibold text-text">Sign in to your account</h2>
            <p className="text-sm text-text-soft">Use the same email you registered with</p>
          </div>

          {error && (
            <div className="mb-4 rounded-2xl border border-red-200 bg-red-50/70 p-3 text-sm text-red-600">
              {error}
            </div>
          )}

          <form onSubmit={handleSubmit(onSubmit)} className="space-y-4">
            <Input
              label="Email"
              type="email"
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
            <Input
              label="Password"
              id="login-password"
              type={showPassword ? 'text' : 'password'}
              aria-label="Password"
              {...register('password', { required: 'Password is required' })}
              error={errors.password?.message}
              rightElement={
                <button
                  type="button"
                  className="inline-flex h-11 w-11 items-center justify-center rounded-xl text-text-soft hover:text-text focus:outline-none focus:ring-4 focus:ring-primary/10"
                  aria-label={showPassword ? 'Hide password' : 'Show password'}
                  aria-pressed={showPassword}
                  onClick={() => setShowPassword((current) => !current)}
                >
                  {showPassword ? <Eye className="h-5 w-5" /> : <EyeOff className="h-5 w-5" />}
                </button>
              }
            />

            <div className="flex items-center justify-between text-sm">
              <Link to="/reset-password" className="font-semibold text-primary hover:underline">
                Forgot password?
              </Link>
            </div>

            <Button type="submit" className="w-full" isLoading={isLoading}>
              Login
            </Button>
          </form>

          <p className="mt-6 text-center text-sm text-text-soft">
            Don't have an account?{' '}
            <Link to="/register" className="font-semibold text-primary hover:underline">
              Sign up
            </Link>
          </p>
        </Card>
      </div>
    </div>
  )
}


