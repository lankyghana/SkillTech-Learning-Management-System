import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { AdminErrorNotice } from '@/components/admin/AdminErrorNotice'
import AdminPageHeader from '@/components/admin/AdminPageHeader'
import { adminButton } from '@/components/admin/adminButtonStyles'
import { Avatar } from '@/components/admin/Avatar'
import { DebouncedSearch } from '@/components/admin/DebouncedSearch'
import { FilterTabs } from '@/components/admin/FilterTabs'
import { Pagination } from '@/components/admin/Pagination'
import { StatusChip } from '@/components/admin/StatusChip'
import { TableSkeleton } from '@/components/admin/TableSkeleton'
import { UserFormModal } from '@/components/admin/UserFormModal'
import { accountStatus, formatDate } from '@/components/admin/userDisplay'
import { useAdminQuery } from '@/hooks/useAdminQuery'
import { useListParams } from '@/hooks/useListParams'
import { listUsers } from '@/services/adminApi'

const PER_PAGE = 10
const ROLES = ['student', 'instructor', 'admin']
const STATUSES = ['active', 'pending', 'suspended']

const NotApplicable = () => <span className="text-slate-300">Not applicable</span>

export default function UserManagement() {
  // Filters live in the address, so a filtered list can be linked to: the admin top bar uses
  // ?search= and the dashboard's "Add user" button uses ?add=user.
  const { get, set: setFilter, reset, page } = useListParams()
  const [showForm, setShowForm] = useState(false)
  const [notice, setNotice] = useState('')

  const search = get('search')
  // A value typed into the address that the server would refuse is ignored.
  const role = ROLES.includes(get('role')) ? get('role') : ''
  const status = STATUSES.includes(get('status')) ? get('status') : ''
  const addRequested = get('add') === 'user'

  const setSearch = useCallback((value: string) => setFilter('search', value), [setFilter])

  useEffect(() => {
    if (!addRequested) return
    setShowForm(true)
    // Removed once used, so reloading the page does not reopen the form.
    setFilter('add', '')
  }, [addRequested, setFilter])

  const { state, retry, reload } = useAdminQuery(
    (signal) => listUsers({ search, role, status, page, per_page: PER_PAGE }, signal),
    JSON.stringify([search, role, status, page]),
    "We couldn't load the users. Check your connection and try again."
  )

  const result = state.status === 'ready' ? state.data : null
  const filtering = Boolean(search || role || status)

  // The page asked for can be past the end, after a deletion or from an old link.
  const pastTheEnd = result !== null && result.data.length === 0 && result.total > 0 && page > result.last_page
  const lastPage = result?.last_page
  useEffect(() => {
    if (pastTheEnd) setFilter('page', String(lastPage))
  }, [pastTheEnd, lastPage, setFilter])

  return (
    <div className="font-admin">
      <AdminPageHeader
        title="Users"
        subtitle={result ? `${result.counts.all.toLocaleString('en-GB')} accounts across every role.` : 'Accounts across every role.'}
        actions={
          <button type="button" onClick={() => setShowForm(true)} className={adminButton('primary')}>
            Add user
          </button>
        }
      />

      {notice && (
        <div role="status" className="mb-4 rounded-[20px] bg-blue-50 px-5 py-3 text-sm text-blue-800">
          {notice}
        </div>
      )}

      <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
        <FilterTabs
          label="Filter by role"
          value={role}
          onChange={(value) => setFilter('role', value)}
          options={[
            { value: '', label: 'All', count: result?.counts.all },
            { value: 'student', label: 'Students', count: result?.counts.student },
            { value: 'instructor', label: 'Instructors', count: result?.counts.instructor },
            { value: 'admin', label: 'Admins', count: result?.counts.admin },
          ]}
        />

        <div className="flex w-full min-w-0 flex-1 flex-wrap items-center gap-3 sm:w-auto sm:justify-end">
          <DebouncedSearch label="Filter users by name or email" placeholder="Search by name or email..." value={search} onChange={setSearch} />
          <select
            aria-label="Account status"
            value={status}
            onChange={(event) => setFilter('status', event.target.value)}
            className="h-10 rounded-full border border-slate-200 bg-white px-4 text-sm text-text focus:outline-none focus:ring-2 focus:ring-primary"
          >
            <option value="">Status: any</option>
            <option value="active">Status: active</option>
            <option value="pending">Status: pending</option>
            <option value="suspended">Status: suspended</option>
          </select>
        </div>
      </div>

      {state.status === 'error' ? (
        <AdminErrorNotice message={state.message} onRetry={retry} />
      ) : (
        <section aria-label="Users" aria-busy={state.status !== 'ready' || state.refreshing} className="rounded-[28px] bg-white p-4 sm:p-6">
          {!result || pastTheEnd ? (
            <TableSkeleton label="Loading users" />
          ) : result.data.length === 0 ? (
            <div className="py-10 text-center text-sm text-text-soft">
              {filtering ? (
                <>
                  <p>No users match these filters.</p>
                  <button type="button" onClick={() => reset({})} className="mt-3 font-semibold text-primary hover:underline">
                    Clear filters
                  </button>
                </>
              ) : (
                <p>There are no accounts yet.</p>
              )}
            </div>
          ) : (
            <>
              <div className="overflow-x-auto">
                <table className="w-full min-w-[720px] text-left text-sm">
                  <thead>
                    <tr className="border-b border-slate-100 text-text-soft">
                      <th scope="col" className="py-3 pr-4 font-normal">Name</th>
                      <th scope="col" className="py-3 pr-4 font-normal">Role</th>
                      <th scope="col" className="py-3 pr-4 font-normal">Enrolment</th>
                      <th scope="col" className="py-3 pr-4 font-normal">Joined</th>
                      <th scope="col" className="py-3 pr-4 font-normal">Account</th>
                      <th scope="col" className="py-3 font-normal"><span className="sr-only">Actions</span></th>
                    </tr>
                  </thead>
                  <tbody>
                    {result.data.map((user) => {
                      const name = user.full_name || user.name
                      const account = accountStatus(user)
                      return (
                        <tr key={user.id} className="border-b border-slate-100 last:border-0">
                          <td className="py-3 pr-4">
                            <div className="flex items-center gap-3">
                              <Avatar name={name} src={user.avatar_url} />
                              <div className="min-w-0">
                                <p className="truncate text-[15px] font-semibold text-text">{name}</p>
                                <p className="truncate font-admin-mono text-xs text-text-soft">{user.email}</p>
                              </div>
                            </div>
                          </td>
                          <td className="py-3 pr-4 capitalize text-text">{user.role}</td>
                          <td className="py-3 pr-4">
                            {user.role === 'student' ? (
                              user.has_active_enrollment ? (
                                <StatusChip tone="green">Active</StatusChip>
                              ) : (
                                <StatusChip tone="grey">Not active</StatusChip>
                              )
                            ) : (
                              <NotApplicable />
                            )}
                          </td>
                          <td className="whitespace-nowrap py-3 pr-4 text-text-soft">{formatDate(user.created_at)}</td>
                          <td className="py-3 pr-4">
                            <StatusChip tone={account.tone}>{account.label}</StatusChip>
                          </td>
                          <td className="py-3 text-right">
                            <Link
                              to={`/admin/users/${user.id}`}
                              aria-label={`Manage ${name}`}
                              className="rounded font-semibold text-primary hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                            >
                              Manage
                            </Link>
                          </td>
                        </tr>
                      )
                    })}
                  </tbody>
                </table>
              </div>
              <Pagination page={result.current_page} pageSize={result.per_page} total={result.total} onPageChange={(next) => setFilter('page', String(next))} />
            </>
          )}
        </section>
      )}

      {showForm && (
        <UserFormModal
          user={null}
          onClose={() => setShowForm(false)}
          onSave={(message) => {
            setNotice(message ?? '')
            reload()
          }}
        />
      )}
    </div>
  )
}
