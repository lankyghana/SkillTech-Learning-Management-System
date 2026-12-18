import { Outlet, useLocation } from 'react-router-dom'
import { Suspense, useCallback, useEffect, useState } from 'react'
import { RouteFallback } from '@/components/layouts/RouteFallback'
import { usePrefetchPages } from '@/hooks/usePrefetchPages'
import { DashboardHeader } from '@/components/layouts/DashboardHeader'
import { DashboardSidebar } from '@/components/layouts/DashboardSidebar'
import { PortalLogo } from '@/components/layouts/portal/PortalAssets'
import { AccessPausedBanner } from '@/components/student/AccessPausedBanner'
import { NoticesBanner } from '@/components/student/NoticesBanner'
import { useAuthStore } from '@/store/authStore'
import { useNoticeStore, useNoticeWatcher } from '@/store/noticeStore'
import { useRestrictionStore, useRestrictionWatcher } from '@/store/restrictionStore'

// Student portal frame from the Figma redesign: a grey sidebar on the left, and a column with
// the top bar above a grey rounded panel that holds the page.

export const DashboardLayout = () => {
  const [sidebarOpen, setSidebarOpen] = useState(false)
  usePrefetchPages('student')
  const openSidebar = useCallback(() => setSidebarOpen(true), [])
  const closeSidebar = useCallback(() => setSidebarOpen(false), [])
  const { pathname } = useLocation()
  const studentId = useAuthStore((state) => (state.user?.role === 'student' ? String(state.user.id) : null))
  const isStudent = studentId !== null
  const restrictions = useRestrictionStore((state) => state.restrictions)

  // Paused courses (#63): checked on load, on focus and every minute, so release shows at once.
  useRestrictionWatcher(isStudent)
  // Notices on the account (#62), checked the same way.
  useNoticeWatcher(studentId)
  const notices = useNoticeStore((state) => state.notices)

  // Close the mobile menu whenever the page changes.
  useEffect(() => {
    setSidebarOpen(false)
  }, [pathname])

  return (
    <div className="flex min-h-screen gap-4 bg-white p-2 font-portal text-slate-900 sm:p-4">
      <div className="sticky top-4 hidden h-[calc(100vh-2rem)] shrink-0 overflow-y-auto lg:block">
        <DashboardSidebar />
      </div>

      <div className="flex min-w-0 flex-1 flex-col gap-4">
        <DashboardHeader onMenuClick={openSidebar} />
        <main className="flex flex-1 flex-col gap-5 rounded-[28px] bg-slate-100 p-4 sm:p-7">
          {pathname !== '/dashboard/access' ? <AccessPausedBanner restrictions={restrictions} /> : null}
          {pathname !== '/dashboard/notices' ? <NoticesBanner notices={notices} /> : null}
          <div className="min-w-0">
            <Suspense fallback={<RouteFallback />}>
              <Outlet />
            </Suspense>
          </div>
        </main>
      </div>

      {/* Mobile menu (side drawer) */}
      {sidebarOpen ? (
        <div className="fixed inset-0 z-50 lg:hidden">
          <button type="button" aria-label="Close navigation" className="absolute inset-0 bg-slate-900/40" onClick={closeSidebar} />
          <div
            role="dialog"
            aria-modal="true"
            aria-label="Navigation"
            className="absolute left-0 top-0 flex h-full w-[18rem] max-w-[85vw] flex-col gap-6 overflow-y-auto rounded-r-[28px] bg-slate-100 px-5 py-6"
          >
            <div className="flex items-center justify-between">
              <PortalLogo />
              <button
                type="button"
                onClick={closeSidebar}
                className="inline-flex h-10 w-10 items-center justify-center rounded-full bg-white text-slate-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                aria-label="Close menu"
              >
                <span aria-hidden="true" className="text-xl leading-none">
                  ×
                </span>
              </button>
            </div>
            <DashboardSidebar variant="drawer" onNavigate={closeSidebar} />
          </div>
        </div>
      ) : null}
    </div>
  )
}
