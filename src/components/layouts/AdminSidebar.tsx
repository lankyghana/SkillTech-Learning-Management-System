import { Link, NavLink, useLocation } from 'react-router-dom'
import clsx from 'clsx'
import { LogOut } from 'lucide-react'
import logo from '@/assets/skilltech-cohort-logo.png'
import { adminNavigation, type AdminNavItem } from '@/components/layouts/adminNavigation'

interface AdminSidebarProps {
  onSignOut: () => void
  /** Called when a link is followed, so the mobile drawer can close. */
  onNavigate?: () => void
}

const itemStyles = 'relative flex h-11 w-full items-center gap-4 pl-7 pr-3 text-[15px]'

const interactiveStyles =
  'transition-colors hover:text-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary'

const SidebarItem = ({ item, onNavigate }: { item: AdminNavItem; onNavigate?: () => void }) => {
  const Icon = item.icon
  const { pathname } = useLocation()
  const inOtherSection = item.also?.some((path) => pathname === path || pathname.startsWith(`${path}/`)) ?? false

  if (!item.path) {
    return (
      <span className={clsx(itemStyles, 'cursor-default text-slate-400')} aria-disabled="true" title="Not available yet">
        <Icon className="h-[18px] w-[18px] shrink-0" aria-hidden="true" />
        <span className="min-w-0 flex-1 truncate">{item.label}</span>
        <span className="-ml-2.5 text-[10px] font-semibold" aria-hidden="true">
          Soon
        </span>
        <span className="sr-only">(not available yet)</span>
      </span>
    )
  }

  const styles = (isActive: boolean) => clsx(itemStyles, interactiveStyles, isActive ? 'font-bold text-text' : 'text-text-soft')
  const content = (isActive: boolean) => (
    <>
      {isActive && <span className="absolute left-0 top-1.5 h-8 w-1 rounded-r-full bg-primary" aria-hidden="true" />}
      <Icon className={clsx('h-[18px] w-[18px] shrink-0', isActive && 'text-primary')} aria-hidden="true" />
      <span className="truncate">{item.label}</span>
    </>
  )

  // NavLink only knows its own path, so another section of the same item is marked by hand.
  if (inOtherSection) {
    return (
      <Link to={item.path} aria-current="page" onClick={onNavigate} className={styles(true)}>
        {content(true)}
      </Link>
    )
  }

  return (
    <NavLink to={item.path} end={item.end} onClick={onNavigate} className={({ isActive }) => styles(isActive)}>
      {({ isActive }) => content(isActive)}
    </NavLink>
  )
}

export const AdminSidebar = ({ onSignOut, onNavigate }: AdminSidebarProps) => (
  <div className="flex min-h-full flex-col rounded-[24px] bg-admin-panel pb-4 pt-6 font-admin">
    <Link
      to="/admin"
      onClick={onNavigate}
      className="mx-4 block w-fit rounded-lg focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
    >
      {/* The logo is a JPEG-style image on white; multiply lets the panel colour show through. */}
      <img src={logo} alt="Skilltech Cohort" width={572} height={163} className="h-auto w-[176px] mix-blend-multiply" />
    </Link>

    <nav aria-label="Admin navigation" className="mt-4">
      {adminNavigation.map((group) => (
        <div key={group.title} className="mt-4">
          <p
            id={`admin-nav-${group.title.toLowerCase()}`}
            className="px-5 pb-2 text-[11px] font-semibold uppercase tracking-wider text-slate-500"
          >
            {group.title}
          </p>
          <ul aria-labelledby={`admin-nav-${group.title.toLowerCase()}`}>
            {group.items.map((item) => (
              <li key={item.label}>
                <SidebarItem item={item} onNavigate={onNavigate} />
              </li>
            ))}
          </ul>
        </div>
      ))}
    </nav>

    <button type="button" onClick={onSignOut} className={clsx(itemStyles, interactiveStyles, 'text-text-soft')}>
      <LogOut className="h-[18px] w-[18px] shrink-0" aria-hidden="true" />
      Log out
    </button>
  </div>
)
