import { useEffect, useMemo, useState } from 'react'
import { Link, useLocation, useSearchParams } from 'react-router-dom'
import { Search } from 'lucide-react'
import { AdminErrorNotice } from '@/components/admin/AdminErrorNotice'
import AdminPageHeader from '@/components/admin/AdminPageHeader'
import { adminButton } from '@/components/admin/adminButtonStyles'
import { Avatar } from '@/components/admin/Avatar'
import { FilterTabs } from '@/components/admin/FilterTabs'
import { Pagination } from '@/components/admin/Pagination'
import { StatusChip } from '@/components/admin/StatusChip'
import { UserFormModal } from '@/components/admin/UserFormModal'
import { accountStatus, formatDate } from '@/components/admin/userDisplay'
import { useAdminUsers, type ManagedUser } from '@/hooks/useAdminUsers'

const PAGE_SIZE = 10

const matches = (user: ManagedUser, term: string) => {
  const needle = term.trim().toLowerCase()
  if (!needle) return true
  return [user.name, user.full_name, user.email].some((value) => value?.toLowerCase().includes(needle))
}

const NotApplicable = () => <span className="text-slate-300">Not applicable</span>

const SkeletonRows = () => (
  <div aria-busy="true" className="space-y-4 py-2">
    <span className="sr-only">Loading users</span>
    {[0, 1, 2, 3, 4].map((row) => (
      <div key={row} className="flex items-center gap-4" aria-hidden="true">
        <div className="h-11 w-11 animate-pulse rounded-full bg-slate-100" />
        <div className="h-4 flex-1 animate-pulse rounded bg-slate-100" />
      </div>
    ))}
  </div>
)

export default function UserManagement() {
  const { state, retry, reload } = useAdminUsers()
  const [searchTerm, setSearchTerm] = useState('')
  const [roleFilter, setRoleFilter] = useState('all')
  const [statusFilter, setStatusFilter] = useState('all')
  const [page, setPage] = useState(1)
  const [showForm, setShowForm] = useState(false)
  const [notice, setNotice] = useState('')

  // Links from the admin top bar (?search=) and the dashboard's "Add user" button (?add=user).
  const { key: locationKey } = useLocation()
  const [searchParams, setSearchParams] = useSearchParams()
  const requestedSearch = searchParams.get('search')
  const addRequested = searchParams.get('add') === 'user'

  useEffect(() => {
    if (requestedSearch === null) return
    setSearchTerm(requestedSearch)
    setRoleFilter('all')
    setStatusFilter('all')
    setPage(1)
  }, [requestedSearch, locationKey])

  useEffect(() => {
    if (!addRequested) return
    setShowForm(true)
    // Removed once used, so reloading the page does not reopen the form.
    setSearchParams({}, { replace: true })
  }, [addRequested, setSearchParams])

  const users = useMemo(() => (state.status === 'ready' ? state.users : []), [state])

  const counts = useMemo(
    () => ({
      all: users.length,
      student: users.filter((user) => user.role === 'student').length,
      instructor: users.filter((user) => user.role === 'instructor').length,
      admin: users.filter((user) => user.role === 'admin').length,
    }),
    [users]
  )

  const filtered = useMemo(
    () =>
      users.filter(
        (user) =>
          (roleFilter === 'all' || user.role === roleFilter) &&
          (statusFilter === 'all' || (user.status || 'active') === statusFilter) &&
          matches(user, searchTerm)
      ),
    [users, roleFilter, statusFilter, searchTerm]
  )

  const pages = Math.max(1, Math.ceil(filtered.length / PAGE_SIZE))
  const currentPage = Math.min(page, pages)
  const visible = filtered.slice((currentPage - 1) * PAGE_SIZE, currentPage * PAGE_SIZE)
  const ready = state.status === 'ready'
  const filtering = roleFilter !== 'all' || statusFilter !== 'all' || searchTerm.trim() !== ''

  const changeFilter = (apply: () => void) => {
    apply()
    setPage(1)
  }

  const clearFilters = () => {
    setSearchTerm('')
    setRoleFilter('all')
    setStatusFilter('all')
    setPage(1)
  }

  return (
    <div className="font-admin">
      <AdminPageHeader
        title="Users"
        subtitle={ready ? `${counts.all.toLocaleString('en-GB')} accounts across every role.` : 'Accounts across every role.'}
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
          value={roleFilter}
          onChange={(value) => changeFilter(() => setRoleFilter(value))}
          options={[
            { value: 'all', label: 'All', count: ready ? counts.all : undefined },
            { value: 'student', label: 'Students', count: ready ? counts.student : undefined },
            { value: 'instructor', label: 'Instructors', count: ready ? counts.instructor : undefined },
            { value: 'admin', label: 'Admins', count: ready ? counts.admin : undefined },
          ]}
        />

        <div className="flex w-full min-w-0 flex-1 flex-wrap items-center gap-3 sm:w-auto sm:justify-end">
          <div className="relative min-w-[200px] flex-1 sm:max-w-[320px]">
            <Search className="pointer-events-none absolute left-3.5 top-1/2 h-4 w-4 -translate-y-1/2 text-text-soft" aria-hidden="true" />
            <input
              type="text"
              aria-label="Filter users by name or email"
              placeholder="Search by name or email..."
              value={searchTerm}
              onChange={(event) => changeFilter(() => setSearchTerm(event.target.value))}
              className="h-10 w-full rounded-full border border-slate-200 bg-white pl-10 pr-4 text-sm text-text placeholder:text-text-soft focus:outline-none focus:ring-2 focus:ring-primary"
            />
          </div>
          <select
            aria-label="Account status"
            value={statusFilter}
            onChange={(event) => changeFilter(() => setStatusFilter(event.target.value))}
            className="h-10 rounded-full border border-slate-200 bg-white px-4 text-sm text-text focus:outline-none focus:ring-2 focus:ring-primary"
          >
            <option value="all">Status: any</option>
            <option value="active">Status: active</option>
            <option value="pending">Status: pending</option>
            <option value="suspended">Status: suspended</option>
          </select>
        </div>
      </div>

      {state.status === 'error' ? (
        <AdminErrorNotice message={state.message} onRetry={retry} />
      ) : (
        <section aria-label="Users" className="rounded-[28px] bg-white p-4 sm:p-6">
          {state.status === 'loading' ? (
            <SkeletonRows />
          ) : filtered.length === 0 ? (
            <div className="py-10 text-center text-sm text-text-soft">
              {users.length === 0 ? (
                <p>There are no accounts yet.</p>
              ) : (
                <>
                  <p>No users match these filters.</p>
                  {filtering && (
                    <button type="button" onClick={clearFilters} className="mt-3 font-semibold text-primary hover:underline">
                      Clear filters
                    </button>
                  )}
                </>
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
                    {visible.map((user) => {
                      const name = user.full_name || user.name
                      const status = accountStatus(user)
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
                            <StatusChip tone={status.tone}>{status.label}</StatusChip>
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
              <Pagination page={currentPage} pageSize={PAGE_SIZE} total={filtered.length} onPageChange={setPage} />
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
