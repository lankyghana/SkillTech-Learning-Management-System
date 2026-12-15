import { useCallback, useState } from 'react'
import { format } from 'date-fns'
import { Link } from 'react-router-dom'
import { AdminErrorNotice } from '@/components/admin/AdminErrorNotice'
import AdminPageHeader from '@/components/admin/AdminPageHeader'
import { adminButton } from '@/components/admin/adminButtonStyles'
import { DebouncedSearch } from '@/components/admin/DebouncedSearch'
import { FilterTabs } from '@/components/admin/FilterTabs'
import { Pagination } from '@/components/admin/Pagination'
import { LiftDialog, RestrictDialog, type RestrictionTarget } from '@/components/admin/RestrictionDialogs'
import { StatusChip } from '@/components/admin/StatusChip'
import { TableSkeleton } from '@/components/admin/TableSkeleton'
import { useAdminQuery } from '@/hooks/useAdminQuery'
import { useListParams } from '@/hooks/useListParams'
import { listRestrictions } from '@/services/adminApi'
import type { AdminRestriction } from '@/types/adminApi'

// Restrictions (#33): every pause on a student's learning access, current and past. Lifting one
// keeps it here as history. The student can still sign in, see payments, read notices and pay.

const PER_PAGE = 25

const STATUS_OPTIONS = [
  { value: 'active', label: 'In force' },
  { value: 'released', label: 'Lifted' },
  { value: 'all', label: 'All' },
]

const CATEGORY_LABEL: Record<string, string> = {
  manual: 'Placed by an administrator',
  policy: 'Conduct or policy',
  overdue_installment: 'Overdue instalment',
  legacy_flag: 'Carried over from earlier records',
}

const when = (value: string | null) => (value ? format(new Date(value), 'd MMM yyyy, HH:mm') : '—')

const liftedBy = (restriction: AdminRestriction) =>
  restriction.release_type === 'admin_override' ? (restriction.released_by?.name ?? 'An administrator') : 'Lifted itself when the balance was settled'

export const Restrictions = () => {
  const { get, set, reset, page } = useListParams()
  // In force unless the address says otherwise.
  const status = get('status') || 'active'
  const search = get('search')
  const studentId = get('student_id')
  const studentName = get('student_name')
  const setSearch = useCallback((value: string) => set('search', value), [set])
  // `?new=1` opens the dialog straight away; `enrollment_id` aims it at one enrolment, otherwise at `student_id`.
  const enrollmentId = get('enrollment_id')
  const preset: RestrictionTarget | undefined = enrollmentId
    ? { kind: 'enrollment', id: enrollmentId, label: get('course_title') || 'This enrolment' }
    : studentId && /^\d+$/.test(studentId)
      ? { kind: 'student', id: Number(studentId), name: studentName || 'This student' }
      : undefined
  const [applying, setApplying] = useState(get('new') !== '')
  const [lifting, setLifting] = useState<AdminRestriction | null>(null)
  const [notice, setNotice] = useState('')

  const { state, retry, reload } = useAdminQuery(
    (signal) => listRestrictions({ status: status === 'all' ? '' : status, search, student_id: studentId, enrollment_id: enrollmentId, page, per_page: PER_PAGE }, signal),
    JSON.stringify([status, search, studentId, enrollmentId, page]),
    "We couldn't load the restrictions. Check your connection and try again."
  )
  const result = state.status === 'ready' ? state.data : null

  const closeApply = () => {
    setApplying(false)
    set('new', '')
  }

  return (
    <div className="font-admin">
      <AdminPageHeader
        title="Restrictions"
        subtitle="Pauses on a student’s learning access. They can still sign in, see their payments, read notices and pay. Lifting one keeps it here as history."
        actions={
          <button type="button" onClick={() => setApplying(true)} className={adminButton('primary')}>
            Restrict access
          </button>
        }
      />

      {notice && (
        <p role="status" className="mb-3 rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900">
          {notice}
        </p>
      )}

      {(studentId || enrollmentId) && (
        <p className="mb-3 flex flex-wrap items-center gap-3 text-sm text-text">
          Showing restrictions for <span className="font-semibold">{enrollmentId ? 'one enrolment' : (studentName || 'one student')}</span>
          <button type="button" onClick={() => reset(status === 'active' ? {} : { status })} className="font-semibold text-primary underline">
            Show everyone
          </button>
        </p>
      )}

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <DebouncedSearch label="Search restrictions" placeholder="Student or course" value={search} onChange={setSearch} />
        <FilterTabs label="Restriction state" options={STATUS_OPTIONS} value={status} onChange={(value) => set('status', value === 'active' ? '' : value)} />
      </div>

      {state.status === 'error' ? (
        <AdminErrorNotice message={state.message} onRetry={retry} />
      ) : (
        <section aria-label="Restrictions" aria-busy={state.status === 'loading' || (state.status === 'ready' && state.refreshing)} className="rounded-[28px] bg-white p-4 sm:p-6">
          {!result ? (
            <TableSkeleton label="Loading restrictions" />
          ) : result.data.length === 0 ? (
            <p className="py-10 text-center text-sm text-text-soft">{search || studentId || enrollmentId || status !== 'active' ? 'No restriction matches these filters.' : 'No restriction is in force.'}</p>
          ) : (
            <>
              <div className="overflow-x-auto">
                <table className="w-full min-w-[860px] text-left text-sm">
                  <thead>
                    <tr className="border-b border-slate-100 text-text-soft">
                      <th scope="col" className="py-3 pr-4 font-normal">Student</th>
                      <th scope="col" className="py-3 pr-4 font-normal">Applies to</th>
                      <th scope="col" className="py-3 pr-4 font-normal">Why</th>
                      <th scope="col" className="py-3 pr-4 font-normal">State</th>
                      <th scope="col" className="py-3 font-normal">Actions</th>
                    </tr>
                  </thead>
                  <tbody>
                    {result.data.map((restriction) => (
                      <tr key={restriction.id} className="border-b border-slate-100 align-top last:border-0">
                        <td className="py-4 pr-4">
                          {restriction.student ? (
                            <Link to={`/admin/users/${restriction.student.id}`} className="font-semibold text-primary hover:underline">
                              {restriction.student.name}
                            </Link>
                          ) : (
                            'Unknown student'
                          )}
                          {restriction.student && <p className="text-xs text-text-soft">{restriction.student.email}</p>}
                        </td>
                        <td className="py-4 pr-4 text-text">{restriction.scope === 'account' ? 'Whole account' : (restriction.course?.title ?? 'One enrolment')}</td>
                        <td className="max-w-[300px] py-4 pr-4">
                          <p className="text-text">{CATEGORY_LABEL[restriction.category] ?? restriction.category}</p>
                          {restriction.note && <p className="whitespace-pre-line text-text-soft">{restriction.note}</p>}
                          <p className="font-admin-mono text-xs text-text-soft">
                            {when(restriction.restricted_at)} · {restriction.restricted_by?.name ?? 'the system'}
                          </p>
                        </td>
                        <td className="py-4 pr-4">
                          {restriction.status === 'active' ? (
                            <StatusChip tone="red">In force</StatusChip>
                          ) : (
                            <>
                              <StatusChip tone="grey">Lifted</StatusChip>
                              <p className="mt-1 text-xs text-text-soft">
                                {when(restriction.released_at)} · {liftedBy(restriction)}
                              </p>
                              {restriction.release_note && <p className="whitespace-pre-line text-xs text-text-soft">{restriction.release_note}</p>}
                            </>
                          )}
                        </td>
                        <td className="py-4">
                          {restriction.can_release ? (
                            <button type="button" onClick={() => setLifting(restriction)} aria-label={`Lift restriction for ${restriction.student?.name ?? 'student'}`} className={adminButton('outline')}>
                              Lift
                            </button>
                          ) : (
                            restriction.status === 'active' && <span className="text-xs text-text-soft">Reactivate the account to lift this.</span>
                          )}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              <Pagination page={result.current_page} pageSize={result.per_page} total={result.total} onPageChange={(next) => set('page', next === 1 ? '' : String(next))} />
            </>
          )}
        </section>
      )}

      {applying && (
        <RestrictDialog
          target={preset}
          onClose={closeApply}
          onDone={(count) => {
            closeApply()
            setNotice(count === 1 ? 'Access restricted on 1 enrolment.' : `Access restricted on ${count} enrolments.`)
            reload()
          }}
        />
      )}
      {lifting && (
        <LiftDialog
          restriction={lifting}
          onClose={() => setLifting(null)}
          onDone={() => {
            setLifting(null)
            setNotice('Restriction lifted. The record is kept as history.')
            reload()
          }}
        />
      )}
    </div>
  )
}

export default Restrictions
