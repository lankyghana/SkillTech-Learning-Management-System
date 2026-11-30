import { useState } from 'react'
import { useForm } from 'react-hook-form'
import { Button } from '@/components/ui/Button'
import { Input } from '@/components/ui/Input'
import { apiErrorMessage } from '@/lib/apiError'

interface NewPassword {
  password: string
  password_confirmation: string
}

interface NewPasswordFormProps {
  minLength: number
  submitLabel: string
  /** Sends the password to the API. Throws when the API refuses it. */
  onSubmit: (values: NewPassword) => Promise<void>
}

export const NewPasswordForm = ({ minLength, submitLabel, onSubmit }: NewPasswordFormProps) => {
  const [error, setError] = useState<string | null>(null)
  const {
    register,
    handleSubmit,
    getValues,
    formState: { errors, isSubmitting },
  } = useForm<NewPassword>()

  const submit = async (values: NewPassword) => {
    try {
      setError(null)
      await onSubmit(values)
    } catch (err) {
      setError(apiErrorMessage(err))
    }
  }

  return (
    <>
      {error && (
        <div role="alert" className="mb-4 rounded-2xl border border-red-200 bg-red-50/70 p-3 text-sm text-red-600">
          {error}
        </div>
      )}

      <form onSubmit={handleSubmit(submit)} className="space-y-4" noValidate>
        <Input
          label="New password"
          type="password"
          autoComplete="new-password"
          {...register('password', {
            required: 'Password is required',
            minLength: { value: minLength, message: `Use at least ${minLength} characters` },
          })}
          error={errors.password?.message}
        />
        <Input
          label="Confirm password"
          type="password"
          autoComplete="new-password"
          {...register('password_confirmation', {
            required: 'Confirm the password',
            validate: (value) => value === getValues('password') || 'The passwords do not match',
          })}
          error={errors.password_confirmation?.message}
        />

        <Button type="submit" className="w-full" isLoading={isSubmitting}>
          {submitLabel}
        </Button>
      </form>
    </>
  )
}
