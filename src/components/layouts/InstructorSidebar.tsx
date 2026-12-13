import { Link, useLocation, useNavigate } from 'react-router-dom'
import clsx from 'clsx'
import { useEffect, useState } from 'react'
import { useAuthStore } from '@/store/authStore'
import { listMyCourses } from '@/services/instructorCourses'
import { PortalIcon, PortalLogo, type PortalIconName } from '@/components/layouts/portal/PortalAssets'
import { publicAssetUrl } from '@/utils/assets'

// Instructor portal sidebar, from the Figma "Instructor / Dashboard" screen. It follows the
// student sidebar; items whose pages do not exist yet are shown as "Soon" instead of linking to nothing.

type NavItem = {
  label: string
  icon: PortalIconName
  to?: string
  badge?: 'courses'
}

const MENU: NavItem[] = [
  { label: 'Dashboard', icon: 'grid', to: '/instructor' },
  { label: 'My courses', icon: 'book', to: '/instructor/courses', badge: 'courses' },
  { label: 'Assignments', icon: 'clip', to: '/instructor/assignments' },
  { label: 'Quizzes', icon: 'list', to: '/instructor/quizzes' },
  { label: 'Roster', icon: 'users', to: '/instructor/roster' },
  { label: 'Announcements', icon: 'mega', to: '/instructor/announcements' },
  { label: 'Schedule', icon: 'cal' },
  { label: 'Profile', icon: 'user', to: '/instructor/profile' },
]

const GENERAL: NavItem[] = [
  { label: 'Settings', icon: 'settings' },
  { label: 'Help', icon: 'help', to: '/help-center' },
]

const isCurrent = (pathname: string, to: string) =>
  pathname === to || (to !== '/instructor' && pathname.startsWith(`${to}/`))

const itemClasses = 'relative flex w-full items-center gap-3.5 rounded-xl px-2 py-2.5 text-[15px] font-medium'

const SectionLabel = ({ children }: { children: string }) => (
  <p className="mb-2 text-[11px] font-medium uppercase tracking-[0.08em] text-slate-600">{children}</p>
)

const NavRow = ({ item, current, count, onNavigate }: { item: NavItem; current: boolean; count?: number; onNavigate?: () => void }) => {
  if (!item.to) {
    return (
      <span className={clsx(itemClasses, 'cursor-not-allowed text-slate-400')} aria-disabled="true" title={`${item.label} is coming soon`}>
        <PortalIcon name={item.icon} />
        <span className="flex-1">{item.label}</span>
        <span className="rounded-md bg-slate-200 px-1.5 py-0.5 text-[10px] font-semibold text-slate-600">Soon</span>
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
      {count ? (
        <span className="rounded-md bg-blue-950 px-1.5 py-0.5 font-portal-mono text-[10px] font-medium text-white" aria-label={`${count} courses`}>
          {count}
        </span>
      ) : null}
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
      <p className="mt-1.5 text-xs text-white/60">Grade and reply to your class on the go.</p>
      <p className="mt-2.5 w-full rounded-full bg-white/10 py-3 text-center text-sm font-semibold text-white/80">Coming soon</p>
    </div>
  </div>
)

interface Props {
  variant?: 'sidebar' | 'drawer'
  onNavigate?: () => void
}

export const InstructorSidebar = ({ variant = 'sidebar', onNavigate }: Props) => {
  const { pathname } = useLocation()
  const navigate = useNavigate()
  const { user, signOut } = useAuthStore()
  const [courseCount, setCourseCount] = useState(0)

  // Courses taught now (#66); the badge is only a hint, so a failure just hides it.
  useEffect(() => {
    if (!user) return
    const controller = new AbortController()
    listMyCourses(controller.signal)
      .then((courses) => setCourseCount(courses.length))
      .catch(() => {
        if (!controller.signal.aborted) setCourseCount(0)
      })
    return () => controller.abort()
  }, [user])

  const handleLogout = async () => {
    await signOut()
    onNavigate?.()
    navigate('/login')
  }

  return (
    <aside className={clsx('flex flex-col gap-7 font-portal', variant === 'sidebar' && 'h-full w-[236px] rounded-[28px] bg-slate-100 px-5 pb-5 pt-7')}>
      {variant === 'sidebar' ? (
        <Link to="/instructor" aria-label="SkillTech Cohort instructor dashboard" className="self-start">
          <PortalLogo />
        </Link>
      ) : null}

      <nav aria-label="Instructor navigation" className="flex flex-col gap-7">
        <div>
          <SectionLabel>Menu</SectionLabel>
          <div className="flex flex-col gap-0.5">
            {MENU.map((item) => (
              <NavRow
                key={item.label}
                item={item}
                current={!!item.to && isCurrent(pathname, item.to)}
                count={item.badge === 'courses' ? courseCount : undefined}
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
          <AppPromo />
        </>
      ) : null}
    </aside>
  )
}

export default InstructorSidebar
