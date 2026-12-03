import { Link, useNavigate } from 'react-router-dom'
import { Menu } from 'lucide-react'
import { useState } from 'react'
import { useAuthStore } from '@/store/authStore'
import { PortalAvatar, PortalIcon, PortalLogo } from '@/components/layouts/portal/PortalAssets'

// Student portal top bar, from the Figma "Student / Dashboard" and "Student / Profile" screens.
// Search and messages are not built yet, so they are shown disabled.

interface Props {
  onMenuClick?: () => void
}

const roundButton =
  'relative inline-flex h-12 w-12 shrink-0 items-center justify-center rounded-full bg-white text-slate-900 transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary'

const popover = 'absolute right-0 top-full z-50 mt-2 rounded-2xl border border-slate-200 bg-white p-3 text-sm shadow-xl'

export const DashboardHeader = ({ onMenuClick }: Props) => {
  const navigate = useNavigate()
  const { user, appUser, signOut } = useAuthStore()
  const [open, setOpen] = useState<'notifications' | 'account' | null>(null)

  const name = appUser?.full_name || appUser?.name || 'Student'
  const email = appUser?.email || user?.email || ''

  const toggle = (menu: 'notifications' | 'account') => setOpen((current) => (current === menu ? null : menu))

  const handleSignOut = async () => {
    setOpen(null)
    await signOut()
    navigate('/login')
  }

  return (
    <header className="flex items-center gap-3 rounded-3xl bg-slate-100 px-3 py-3 font-portal sm:px-4">
      {onMenuClick ? (
        <button type="button" onClick={onMenuClick} className={`${roundButton} lg:hidden`} aria-label="Open navigation">
          <Menu className="h-5 w-5" aria-hidden="true" />
        </button>
      ) : null}

      <Link to="/dashboard" className="hidden sm:block lg:hidden" aria-label="SkillTech Cohort dashboard">
        <PortalLogo />
      </Link>

      <div
        className="hidden w-[340px] items-center gap-2.5 rounded-full bg-white py-2.5 pl-4 pr-2.5 text-slate-600 lg:flex"
        title="Search is coming soon"
      >
        <PortalIcon name="search" size={18} />
        <input
          type="search"
          disabled
          placeholder="Search lessons"
          aria-label="Search lessons (coming soon)"
          className="min-w-0 flex-1 cursor-not-allowed bg-transparent text-sm text-slate-600 placeholder:text-slate-600 focus:outline-none"
        />
        <kbd className="rounded-lg bg-slate-100 px-[7px] py-[3px] font-portal-mono text-[11px] font-medium text-slate-600">Ctrl K</kbd>
      </div>

      <div className="flex-1" />

      <button type="button" disabled className={`${roundButton} hidden cursor-not-allowed sm:inline-flex`} aria-label="Messages (coming soon)" title="Messages are coming soon">
        <PortalIcon name="mail" />
      </button>

      <div className="relative">
        <button
          type="button"
          onClick={() => toggle('notifications')}
          className={`${roundButton} hover:bg-slate-50`}
          aria-label="Notifications"
          aria-expanded={open === 'notifications'}
          aria-controls="student-notifications-menu"
        >
          <PortalIcon name="bell" />
        </button>
        {open === 'notifications' ? (
          <div id="student-notifications-menu" role="dialog" aria-label="Notifications" className={`${popover} w-72`}>
            <p className="px-1 text-[11px] font-medium uppercase tracking-[0.08em] text-slate-600">Notifications</p>
            <div className="mt-2 rounded-xl bg-slate-50 px-3 py-3">
              <p className="font-semibold text-slate-900">No notifications yet</p>
              <p className="mt-1 text-xs text-slate-600">Updates about your cohort will appear here.</p>
            </div>
          </div>
        ) : null}
      </div>

      <div className="relative">
        <button
          type="button"
          onClick={() => toggle('account')}
          className="flex items-center gap-3 rounded-full py-1 pl-1 pr-2 text-left transition hover:bg-white/70 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary sm:pl-2"
          aria-label="Account menu"
          aria-expanded={open === 'account'}
          aria-haspopup="menu"
        >
          <PortalAvatar name={name} src={appUser?.avatar_url} />
          <span className="hidden min-w-0 flex-col sm:flex">
            <span className="max-w-[180px] truncate text-[15px] font-semibold text-slate-900">{name}</span>
            <span className="max-w-[180px] truncate text-xs text-slate-600">{email}</span>
          </span>
        </button>
        {open === 'account' ? (
          <div role="menu" aria-label="Account" className={`${popover} w-56`}>
            <Link role="menuitem" to="/dashboard/profile" onClick={() => setOpen(null)} className="block rounded-xl px-3 py-2 text-slate-900 hover:bg-slate-50">
              Profile
            </Link>
            <Link role="menuitem" to="/dashboard/certificates" onClick={() => setOpen(null)} className="block rounded-xl px-3 py-2 text-slate-900 hover:bg-slate-50">
              Certificates
            </Link>
            <button role="menuitem" type="button" onClick={handleSignOut} className="mt-1 block w-full rounded-xl px-3 py-2 text-left text-red-600 hover:bg-red-50">
              Log out
            </button>
          </div>
        ) : null}
      </div>
    </header>
  )
}
