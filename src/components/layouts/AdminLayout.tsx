import { Suspense, useCallback, useEffect, useState } from 'react'
import { Outlet, useLocation, useNavigate } from 'react-router-dom'
import { RouteFallback } from '@/components/layouts/RouteFallback'
import { usePrefetchPages } from '@/hooks/usePrefetchPages'
import { AdminHeader } from '@/components/layouts/AdminHeader'
import { AdminMobileDrawer } from '@/components/layouts/AdminMobileDrawer'
import { AdminSidebar } from '@/components/layouts/AdminSidebar'
import { useAuthStore } from '@/store/authStore'

const ADMIN_FONTS =
  'https://fonts.googleapis.com/css2?family=Geist+Mono:wght@400;500&family=Nunito+Sans:opsz,wght@6..12,400;6..12,600;6..12,700;6..12,800&display=swap'

/** Adds the design's fonts once, and only for people who open the admin portal. */
const useAdminFonts = () => {
  useEffect(() => {
    if (document.getElementById('admin-fonts')) return

    const link = document.createElement('link')
    link.id = 'admin-fonts'
    link.rel = 'stylesheet'
    link.href = ADMIN_FONTS
    document.head.appendChild(link)
  }, [])
}

export const AdminLayout = () => {
  const navigate = useNavigate()
  const { pathname } = useLocation()
  const signOut = useAuthStore((state) => state.signOut)
  const [menuOpen, setMenuOpen] = useState(false)
  usePrefetchPages('admin')
  const closeMenu = useCallback(() => setMenuOpen(false), [])

  useAdminFonts()
  useEffect(closeMenu, [pathname, closeMenu])

  const handleSignOut = async () => {
    await signOut()
    navigate('/login')
  }

  return (
    <div className="min-h-screen bg-white text-text">
      <div className="mx-auto flex max-w-[1600px] items-start gap-4 px-2 sm:px-4">
        <aside className="sticky top-0 hidden h-screen w-[236px] shrink-0 overflow-y-auto py-4 [scrollbar-width:thin] lg:block">
          <AdminSidebar onSignOut={handleSignOut} />
        </aside>

        <div className="flex min-h-screen min-w-0 flex-1 flex-col pb-3 sm:pb-4">
          <div className="sticky top-0 z-30 bg-white py-3 sm:py-4">
            <AdminHeader menuOpen={menuOpen} onMenuClick={() => setMenuOpen(true)} onSignOut={handleSignOut} />
          </div>
          {/* Narrow padding below lg: older admin pages add their own and need the width. */}
          <main className="flex-1 rounded-[28px] bg-admin-panel p-2 sm:p-3 lg:p-7">
            <Suspense fallback={<RouteFallback />}>
              <Outlet />
            </Suspense>
          </main>
        </div>
      </div>

      {menuOpen && (
        <AdminMobileDrawer onClose={closeMenu}>
          <AdminSidebar onSignOut={handleSignOut} onNavigate={closeMenu} />
        </AdminMobileDrawer>
      )}
    </div>
  )
}
