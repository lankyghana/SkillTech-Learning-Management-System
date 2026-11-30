import { useState } from 'react'
import { Card } from '@/components/ui/Card'
import { NewPasswordForm } from '@/components/auth/NewPasswordForm'
import { Link, useLocation } from 'react-router-dom'
import { api } from '@/lib/api'

/** Where an invited administrator proves they received the email and sets a password. */
export const ActivateAdmin = () => {
  // The emailed link carries its token after "#", which is not sent to any server.
  const token = new URLSearchParams(useLocation().hash.slice(1)).get('token')
  const [message, setMessage] = useState<string | null>(null)

  return (
    <div className="app-shell min-h-screen flex items-center justify-center py-16">
      <Card className="glass-panel !border-white/40 !bg-white/95 w-full max-w-md p-8">
        <div className="mb-6 text-center">
          <p className="text-sm uppercase tracking-[0.3em] text-primary">Administrator invitation</p>
          <h1 className="mt-3 text-3xl font-heading font-semibold text-text">
            {message ? 'Account activated' : 'Activate your account'}
          </h1>
        </div>

        {message ? (
          <p role="status" className="text-center text-text-soft">{message}</p>
        ) : token ? (
          <>
            <p className="mb-4 text-center text-sm text-text-soft">
              Choose a new password of at least 12 characters that you do not use anywhere else.
            </p>
            <NewPasswordForm
              minLength={12}
              submitLabel="Activate account"
              onSubmit={async (values) => {
                const response = await api.post('/admin-invitations/accept', { token, ...values })
                setMessage(response.data.message)
              }}
            />
          </>
        ) : (
          <p role="alert" className="text-center text-text-soft">
            This link is incomplete. Open the link in your invitation email, or ask an administrator for a new one.
          </p>
        )}

        <p className="mt-6 text-center text-sm text-text-soft">
          <Link to="/admin-login" className="font-semibold text-primary hover:underline">
            Administrator sign in
          </Link>
        </p>
      </Card>
    </div>
  )
}
