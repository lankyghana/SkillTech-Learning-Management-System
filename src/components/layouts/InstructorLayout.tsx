import { Outlet, useLocation } from 'react-router-dom'
import { Suspense, useCallback, useEffect, useState } from 'react'
import { RouteFallback } from '@/components/layouts/RouteFallback'
import { usePrefetchPages } from '@/hooks/usePrefetchPages'
import { InstructorHeader } from '@/components/layouts/InstructorHeader'
import { InstructorSidebar } from '@/components/layouts/InstructorSidebar'
import { PortalLogo } from '@/components/layouts/portal/PortalAssets'

// Instructor portal frame from the Figma "Instructor / Dashboard" screen, the same frame as the
// student portal: a grey sidebar on the left, and a column with the top bar above a grey rounded
// panel that holds the page.

export const InstructorLayout = () => {
  const [sidebarOpen, setSidebarOpen] = useState(false)
  usePrefetchPages('instructor')
  const openSidebar = useCallback(() => setSidebarOpen(true), [])
  const closeSidebar = useCallback(() => setSidebarOpen(false), [])
  const { pathname } = useLocation()

  // Close the mobile menu whenever the page changes.
  useEffect(() => {
    setSidebarOpen(false)
  }, [pathname])

  return (
    <div className="flex min-h-screen gap-4 bg-white p-2 font-portal text-slate-900 sm:p-4">
      <div className="sticky top-4 hidden h-[calc(100vh-2rem)] shrink-0 overflow-y-auto lg:block">
        <InstructorSidebar />
      </div>

      <div className="flex min-w-0 flex-1 flex-col gap-4">
        <InstructorHeader onMenuClick={openSidebar} />
        <main className="flex-1 rounded-[28px] bg-slate-100 p-4 sm:p-7">
          <Suspense fallback={<RouteFallback />}>
            <Outlet />
          </Suspense>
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
            <InstructorSidebar variant="drawer" onNavigate={closeSidebar} />
          </div>
        </div>
      ) : null}
    </div>
  )
}

export default InstructorLayout
