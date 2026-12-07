import { Menu } from 'lucide-react'
import { AdminNotifications } from '@/components/admin/AdminNotifications'
import { AdminProfileMenu } from '@/components/admin/AdminProfileMenu'
import { AdminSearch } from '@/components/admin/AdminSearch'
import { useAuth } from '@/hooks/useAuth'

interface AdminHeaderProps {
  menuOpen: boolean
  onMenuClick: () => void
  onSignOut: () => void
}

// The design also has a messages button. Add it when that service exists. The bell shows live alerts
// from the payments API, not stored notifications.
export const AdminHeader = ({ menuOpen, onMenuClick, onSignOut }: AdminHeaderProps) => {
  const { appUser } = useAuth()

  return (
    <header className="flex h-[72px] items-center gap-3 rounded-[24px] bg-admin-panel px-3 font-admin sm:px-4">
      <button
        type="button"
        onClick={onMenuClick}
        aria-label="Open menu"
        aria-expanded={menuOpen}
        aria-controls="admin-mobile-navigation"
        className="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-white text-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary lg:hidden"
      >
        <Menu className="h-5 w-5" aria-hidden="true" />
      </button>

      <AdminSearch />

      <div className="ml-auto flex shrink-0 items-center gap-2 sm:gap-3">
        <AdminNotifications />
        <AdminProfileMenu user={appUser} onSignOut={onSignOut} />
      </div>
    </header>
  )
}
