import { useEffect } from 'react'
import { Outlet, useLocation } from 'react-router-dom'
import { WebsiteNav } from '@/components/website/WebsiteNav'
import { WebsiteFooter } from '@/components/website/WebsiteFooter'
import { SiteIntro } from '@/components/website/SiteIntro'

// The public website frame from the Figma "10 Website" page: Nav v3, the page, Footer v3, and
// the welcome screen that plays once per visit.

export const PublicLayout = () => {
  const { pathname, hash } = useLocation()

  // A new page starts at the top; a link with a #section scrolls to it.
  useEffect(() => {
    if (hash) {
      const target = document.getElementById(hash.slice(1))
      if (target) {
        target.scrollIntoView({ behavior: 'smooth', block: 'start' })
        return
      }
    }
    // The page can scroll on <body> (index.css sets overflow-x there) rather than the window.
    window.scrollTo({ top: 0 })
    document.body.scrollTo?.({ top: 0 })
  }, [pathname, hash])

  return (
    <div className="flex min-h-screen flex-col bg-white font-portal text-slate-900">
      <SiteIntro />
      <WebsiteNav />
      <main className="flex-1">
        <Outlet />
      </main>
      <WebsiteFooter />
    </div>
  )
}
