import { Link, useLocation, useNavigate } from 'react-router-dom'
import clsx from 'clsx'
import { useEffect, useState } from 'react'
import { useAuthStore } from '@/store/authStore'
import { useNoticeStore } from '@/store/noticeStore'
import apiClient from '@/services/apiClient'
import { payableRestriction, useRestrictionStore } from '@/store/restrictionStore'
import { formatCurrency } from '@/utils/format'
import type { StudentRestriction } from '@/services/studentRestrictions'
import { PortalIcon, PortalLogo, type PortalIconName } from '@/components/layouts/portal/PortalAssets'
import { publicAssetUrl } from '@/utils/assets'

// Student portal sidebar, from the Figma "Student / Dashboard" and "Student / Profile" screens.
// Items whose pages do not exist yet are shown as "Soon" instead of linking to nothing.

type NavItem = {
  label: string
  icon: PortalIconName
  to?: string
  badge?: 'courses' | 'notices'
}

const MENU: NavItem[] = [
  { label: 'Dashboard', icon: 'grid', to: '/dashboard' },
  { label: 'My courses', icon: 'book', to: '/dashboard/courses', badge: 'courses' },
  { label: 'Assignments', icon: 'clip', to: '/dashboard/assignments' },
  { label: 'Quizzes', icon: 'list', to: '/dashboard/quizzes' },
  { label: 'Grades', icon: 'chart', to: '/dashboard/results' },
  { label: 'Payments', icon: 'wallet', to: '/dashboard/payments' },
  { label: 'Notices', icon: 'note', to: '/dashboard/notices', badge: 'notices' },
  { label: 'Profile', icon: 'user', to: '/dashboard/profile' },
]

const GENERAL: NavItem[] = [
  { label: 'Settings', icon: 'settings' },
  { label: 'Help', icon: 'help', to: '/help-center' },
]

const isCurrent = (pathname: string, to: string) =>
  pathname === to || (to !== '/dashboard' && pathname.startsWith(`${to}/`))

const itemClasses = 'relative flex w-full items-center gap-3.5 rounded-xl px-2 py-2.5 text-[15px] font-medium'

const SectionLabel = ({ children }: { children: string }) => (
  <p className="mb-2 text-[11px] font-medium uppercase tracking-[0.08em] text-slate-600">{children}</p>
)

const CountBadge = ({ value }: { value: number }) => (
  <span className="rounded-md bg-blue-950 px-1.5 py-0.5 font-portal-mono text-[10px] font-medium text-white">{value}</span>
)

const SoonBadge = () => (
  <span className="rounded-md bg-slate-200 px-1.5 py-0.5 text-[10px] font-semibold text-slate-600">Soon</span>
)

const NavRow = ({ item, current, count, onNavigate }: { item: NavItem; current: boolean; count?: number; onNavigate?: () => void }) => {
  if (!item.to) {
    return (
      <span className={clsx(itemClasses, 'cursor-not-allowed text-slate-400')} aria-disabled="true" title={`${item.label} is coming soon`}>
        <PortalIcon name={item.icon} />
        <span className="flex-1">{item.label}</span>
        <SoonBadge />
      </span>
    )
  }

  return (
    <Link
      to={item.to}
      onClick={() => onNavigate?.()}
      aria-current={current ? 'page' : undefined}
      className={clsx(
        itemClasses,
        'transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary',
        current ? 'font-semibold text-slate-900' : 'text-slate-600 hover:bg-white/70 hover:text-slate-900'
      )}
    >
      {current ? <span aria-hidden="true" className="absolute -left-5 top-1.5 h-[30px] w-1 rounded-r bg-primary" /> : null}
      <PortalIcon name={item.icon} className={current ? 'text-primary' : undefined} />
      <span className="flex-1">{item.label}</span>
      {count ? <CountBadge value={count} /> : null}
    </Link>
  )
}

const AppPromo = () => (
  <div className="relative overflow-hidden rounded-[20px] bg-blue-950 px-4 pb-4 pt-[18px] text-white">
    <img src={publicAssetUrl('/portal/texture-contour.svg')} alt="" aria-hidden="true" className="pointer-events-none absolute -left-1 -top-[30px] h-[220px] w-[240px] max-w-none" />
    <div className="relative">
      <img src={publicAssetUrl('/portal/app-icon.svg')} alt="" aria-hidden="true" className="h-9 w-9" />
      <p className="mt-3 text-xl font-semibold leading-[1.12] tracking-[-0.02em]">
        Download our
        <br />
        mobile app
      </p>
      <p className="mt-1.5 text-xs text-white/60">Learn anywhere, even offline.</p>
      <p className="mt-2.5 w-full rounded-full bg-white/10 py-3 text-center text-sm font-semibold text-white/80">Coming soon</p>
    </div>
  </div>
)

// While a course is paused for an overdue balance, the promo space offers the payment instead (#63).
const PayPromo = ({ restriction }: { restriction: StudentRestriction }) => {
  const amount = formatCurrency(restriction.balance_due, restriction.currency ?? undefined)
  return (
    <div className="relative overflow-hidden rounded-[20px] bg-blue-950 px-4 pb-4 pt-[18px] text-white">
      <img src={publicAssetUrl('/portal/texture-contour.svg')} alt="" aria-hidden="true" className="pointer-events-none absolute -left-1 -top-[30px] h-[220px] w-[240px] max-w-none" />
      <div className="relative">
        <p className="text-xl font-semibold leading-[1.12] tracking-[-0.02em]">Pay {amount} to restore access</p>
        <p className="mt-1.5 text-xs text-white/60">{restriction.course_title} opens again once the payment is confirmed.</p>
        <Link
          to={`/pay-balance/${restriction.course_id}`}
          onClick={() => sessionStorage.setItem('balance_next', `/dashboard/courses/${restriction.course_id}`)}
          className="mt-2.5 block w-full rounded-full bg-white py-3 text-center text-sm font-semibold text-blue-950 transition hover:bg-blue-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white"
        >
          Pay now
        </Link>
      </div>
    </div>
  )
}

interface Props {
  variant?: 'sidebar' | 'drawer'
  onNavigate?: () => void
}

export const DashboardSidebar = ({ variant = 'sidebar', onNavigate }: Props) => {
  const { pathname } = useLocation()
  const navigate = useNavigate()
  const { user, signOut } = useAuthStore()
  const [courseCount, setCourseCount] = useState(0)
  const payable = useRestrictionStore((state) => payableRestriction(state.restrictions))
  const noticeCount = useNoticeStore((state) => state.notices.length)

  useEffect(() => {
    if (!user) return
    let cancelled = false
    apiClient
      .get<unknown[]>('/api/student/courses')
      .then(({ data }) => {
        if (!cancelled) setCourseCount(Array.isArray(data) ? data.length : 0)
      })
      .catch(() => {
        if (!cancelled) setCourseCount(0)
      })
    return () => {
      cancelled = true
    }
  }, [user])

  const handleLogout = async () => {
    await signOut()
    onNavigate?.()
    navigate('/login')
  }

  const counts = { courses: courseCount, notices: noticeCount }

  return (
    <aside
      className={clsx(
        'flex flex-col gap-7 font-portal',
        variant === 'sidebar' && 'h-full w-[236px] rounded-[28px] bg-slate-100 px-5 pb-5 pt-7'
      )}
    >
      {variant === 'sidebar' ? (
        <Link to="/dashboard" aria-label="SkillTech Cohort dashboard" className="self-start">
          <PortalLogo />
        </Link>
      ) : null}

      <nav aria-label="Student navigation" className="flex flex-col gap-7">
        <div>
          <SectionLabel>Menu</SectionLabel>
          <div className="flex flex-col gap-0.5">
            {MENU.map((item) => (
              <NavRow
                key={item.label}
                item={item}
                current={!!item.to && isCurrent(pathname, item.to)}
                count={item.badge ? counts[item.badge] : undefined}
                onNavigate={onNavigate}
              />
            ))}
          </div>
        </div>

        <div>
          <SectionLabel>General</SectionLabel>
          <div className="flex flex-col gap-0.5">
            {GENERAL.map((item) => (
              <NavRow key={item.label} item={item} current={!!item.to && isCurrent(pathname, item.to)} onNavigate={onNavigate} />
            ))}
            <button
              type="button"
              onClick={handleLogout}
              className={clsx(itemClasses, 'text-left text-slate-600 transition-colors hover:bg-white/70 hover:text-slate-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary')}
            >
              <PortalIcon name="logout" />
              <span className="flex-1">Log out</span>
            </button>
          </div>
        </div>
      </nav>

      {variant === 'sidebar' ? (
        <>
          <div className="flex-1" />
          {payable ? <PayPromo restriction={payable} /> : <AppPromo />}
        </>
      ) : null}
    </aside>
  )
}
