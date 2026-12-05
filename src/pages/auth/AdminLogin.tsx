import { useState } from 'react'
import { Link, Navigate, useNavigate } from 'react-router-dom'
import { useForm } from 'react-hook-form'

import { Button } from '@/components/ui/Button'
import { Input } from '@/components/ui/Input'
import { Card } from '@/components/ui/Card'
import { useAuthStore } from '@/store/authStore'
import { usePortalRedirect } from '@/hooks/usePortalRedirect'
import { RoleMismatchError } from '@/store/authStore'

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
    <div className="min-h-[calc(100vh-16rem)] flex items-center justify-center py-12">
      <Card className="w-full max-w-md">
        <h1 className="text-2xl font-heading font-bold mb-6 text-center">Admin Sign In</h1>

        {error && (
          <div className="mb-4 p-3 bg-red-50 border border-red-200 rounded-lg text-red-600 text-sm">
            {error}
          </div>
        )}

        <form onSubmit={handleSubmit(onSubmit)} className="space-y-4">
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

          <Input
            label="Password"
            type="password"
            {...register('password', { required: 'Password is required' })}
            error={errors.password?.message}
          />

          <Button type="submit" className="w-full" isLoading={isLoading}>
            Sign In
          </Button>
        </form>

        <p className="mt-6 text-center text-sm text-text-light">
          This is a dedicated admin sign-in.{' '}
          <Link to="/login" className="text-primary hover:underline font-medium">
            Participant login
          </Link>
        </p>

        <p className="mt-2 text-center text-sm text-text-light">
          Admin accounts are created by the platform owner.
        </p>
      </Card>
    </div>
  )
}

export default AdminLogin

