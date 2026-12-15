import { useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { ChevronRight } from 'lucide-react'
import { AdminErrorNotice } from '@/components/admin/AdminErrorNotice'
import { adminButton } from '@/components/admin/adminButtonStyles'
import { Avatar } from '@/components/admin/Avatar'
import { ReasonDialog } from '@/components/admin/ReasonDialog'
import { SendNotificationDialog } from '@/components/admin/SendNotificationDialog'
import { StatusChip } from '@/components/admin/StatusChip'
import { cardStyles, EnrollmentsCard, NoticesCard, RestrictionsCard } from '@/components/admin/UserAccountCards'
import { UserFormModal } from '@/components/admin/UserFormModal'
import { accountStatus, formatDate } from '@/components/admin/userDisplay'
import { useAdminQuery } from '@/hooks/useAdminQuery'
import { useAuth } from '@/hooks/useAuth'
import { getUser } from '@/services/adminApi'
import apiClient from '@/services/apiClient'
import { apiErrorMessage } from '@/lib/apiError'

const BackToUsers = () => (
  <Link to="/admin/users" className="font-semibold text-primary hover:underline">
    Users
  </Link>
)

export default function UserDetail() {
  const { id } = useParams()
  const navigate = useNavigate()
  const { appUser } = useAuth()
  const { state, retry, reload } = useAdminQuery(
    (signal) => getUser(id!, signal),
    id ?? '',
    "We couldn't load this account. Check your connection and try again."
  )
  const [editing, setEditing] = useState(false)
  const [messaging, setMessaging] = useState(false)
  const [notice, setNotice] = useState('')
  const [deleteError, setDeleteError] = useState('')
  const [lifecycle, setLifecycle] = useState<'deactivate' | 'reactivate' | null>(null)

  if (state.status === 'loading') {
    return (
      <div aria-busy="true" className="font-admin">
        <span className="sr-only">Loading account</span>
        <div aria-hidden="true" className="flex items-center gap-5">
          <div className="h-24 w-24 animate-pulse rounded-full bg-white" />
          <div className="h-10 w-64 animate-pulse rounded bg-white" />
        </div>
      </div>
    )
  }

  if (state.status === 'notFound') {
    return (
      <div className="font-admin">
        <p className="text-sm text-text-soft">
          <BackToUsers />
        </p>
        <h1 className="mt-4 font-admin text-[32px] font-bold sm:text-[44px]">Account not found</h1>
        <p className="mt-1 text-[15px] text-text-soft">This account may have been deleted.</p>
      </div>
    )
  }

  if (state.status === 'error') {
    return (
      <div className="font-admin">
        <p className="mb-4 text-sm text-text-soft">
          <BackToUsers />
        </p>
        <AdminErrorNotice message={state.message} onRetry={retry} />
      </div>
    )
  }

  const user = state.data
  const name = user.full_name || user.name
  const status = accountStatus(user)
  const isSelf = appUser?.id !== undefined && String(appUser.id) === String(user.id)
  // The server decides; these only avoid offering what it would refuse. Reactivation undoes
  // deactivation ("suspended") and no other status.
  const canDeactivate = !isSelf && !user.is_protected && ['active', 'pending'].includes(user.status || 'active')
  const canReactivate = !isSelf && user.status === 'suspended'

  const changeAccount = async (action: 'deactivate' | 'reactivate', reason: string) => {
    await apiClient.post(`/api/users/${user.id}/${action}`, { reason })
    setLifecycle(null)
    setDeleteError('')
    setNotice(
      action === 'deactivate'
        ? `${name} has been deactivated and signed out everywhere. Their records are kept.`
        : `${name} has been reactivated and can sign in again.`
    )
    reload()
  }

  const handleDelete = async () => {
    if (!confirm(`Delete ${name}? This cannot be undone.`)) return

    setDeleteError('')
    try {
      await apiClient.delete(`/api/users/${user.id}`)
      navigate('/admin/users')
    } catch (error) {
      setDeleteError(apiErrorMessage(error, 'Failed to delete user'))
    }
  }

  return (
    <div className="font-admin">
      <nav aria-label="Breadcrumb" className="mb-4 flex items-center gap-2 font-admin-mono text-sm">
        <BackToUsers />
        <ChevronRight className="h-3.5 w-3.5 text-text-soft" aria-hidden="true" />
        <span className="truncate text-text-soft" aria-current="page">
          {name}
        </span>
      </nav>

      <header className="flex flex-wrap items-center justify-between gap-4">
        <div className="flex min-w-0 items-center gap-5">
          <Avatar name={name} src={user.avatar_url} size="lg" />
          <div className="min-w-0">
            <h1 className="truncate font-admin text-[32px] font-bold leading-tight sm:text-[44px]">{name}</h1>
            <div className="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1">
              <span className="font-admin-mono text-sm text-text-soft">{user.email}</span>
              <span className="text-sm capitalize text-text">{user.role}</span>
              <StatusChip tone={status.tone}>{status.label}</StatusChip>
            </div>
          </div>
        </div>

        <div className="flex flex-wrap items-center gap-3">
          <button type="button" onClick={() => setEditing(true)} className={adminButton('outline')}>
            Edit profile
          </button>
          {!isSelf && (
            <button type="button" onClick={() => setMessaging(true)} className={adminButton('outline')}>
              Send notification
            </button>
          )}
          {user.role === 'student' && (
            <Link to={`/admin/notices?student_id=${user.id}&student_name=${encodeURIComponent(name)}&new=1`} className={adminButton('outline')}>
              Place a notice
            </Link>
          )}
          {user.role === 'student' && (
            <Link to={`/admin/restrictions?student_id=${user.id}&student_name=${encodeURIComponent(name)}&status=all`} className={adminButton('outline')}>
              Restrictions
            </Link>
          )}
          {user.role === 'student' && (
            <Link to={`/admin/payments?student_id=${user.id}&student_name=${encodeURIComponent(name)}`} className={adminButton('outline')}>
              Payments
            </Link>
          )}
          {canDeactivate && (
            <button type="button" onClick={() => setLifecycle('deactivate')} className={adminButton('danger')}>
              Deactivate
            </button>
          )}
          {canReactivate && (
            <button type="button" onClick={() => setLifecycle('reactivate')} className={adminButton('primary')}>
              Reactivate
            </button>
          )}
          {!isSelf && (
            <button type="button" onClick={handleDelete} className={adminButton('danger')}>
              Delete user
            </button>
          )}
        </div>
      </header>

      {user.is_protected && !isSelf && (
        <p className="mt-4 text-sm text-text-soft">This is a protected administrator account, so it cannot be deactivated.</p>
      )}

      {notice && (
        <div role="status" className="mt-4 rounded-[20px] bg-blue-50 px-5 py-3 text-sm text-blue-800">
          {notice}
        </div>
      )}
      {deleteError && (
        <div role="alert" className="mt-4 rounded-[20px] border border-red-200 bg-red-50 px-5 py-3 text-sm text-red-800">
          {deleteError}
        </div>
      )}

      <div className="mt-8 grid gap-4 lg:grid-cols-[minmax(0,1.6fr)_minmax(0,1fr)]">
        <div className="space-y-4">
          <EnrollmentsCard user={user} />
          <NoticesCard user={user} />
        </div>

        <div className="space-y-4">
          <RestrictionsCard user={user} />

          <section aria-labelledby="user-profile" className={cardStyles}>
            <h2 id="user-profile" className="font-admin text-2xl font-bold text-text">
              Profile
            </h2>
            <dl className="mt-4 space-y-3 border-t border-slate-100 pt-4 text-sm">
              <div className="flex justify-between gap-4">
                <dt className="text-text-soft">Phone</dt>
                <dd className="text-right text-text">{user.phone || '—'}</dd>
              </div>
              <div className="flex justify-between gap-4">
                <dt className="text-text-soft">Joined</dt>
                <dd className="text-right text-text">{formatDate(user.created_at)}</dd>
              </div>
              {user.bio && (
                <div>
                  <dt className="text-text-soft">Bio</dt>
                  <dd className="mt-1 whitespace-pre-line text-text">{user.bio}</dd>
                </div>
              )}
            </dl>
          </section>
        </div>
      </div>

      {lifecycle && (
        <ReasonDialog
          title={lifecycle === 'deactivate' ? `Deactivate ${name}?` : `Reactivate ${name}?`}
          description={
            lifecycle === 'deactivate'
              ? 'They are signed out and cannot sign in until reactivated. Enrolments, payments and history are kept.'
              : 'They can sign in again with the same role and records.'
          }
          confirmLabel={lifecycle === 'deactivate' ? 'Deactivate account' : 'Reactivate account'}
          tone={lifecycle === 'deactivate' ? 'danger' : 'primary'}
          onClose={() => setLifecycle(null)}
          onConfirm={(reason) => changeAccount(lifecycle, reason)}
        />
      )}

      {messaging && (
        <SendNotificationDialog
          recipient={{ id: user.id, name }}
          onClose={() => setMessaging(false)}
          onSent={() => {
            setMessaging(false)
            setNotice(`Notification sent to ${name}. It is in their notification bell now.`)
          }}
        />
      )}

      {editing && (
        <UserFormModal
          user={user}
          onClose={() => setEditing(false)}
          onSave={(message) => {
            setNotice(message ?? '')
            reload()
          }}
        />
      )}
    </div>
  )
}
