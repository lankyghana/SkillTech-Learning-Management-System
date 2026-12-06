import { ReactNode, useEffect } from 'react'
import { Navigate, useLocation } from 'react-router-dom'
import { useAuth } from '@/hooks/useAuth'
import { Loading } from '@/components/ui/Loading'
import { PORTAL_HOME, PORTAL_LOGIN, portalHomeFor } from '@/lib/portalRouting'

interface AdminRouteProps {
  children: ReactNode
}

export const AdminRoute = ({ children }: AdminRouteProps) => {
  const { user, loading, isAdmin, role, initialized, initialize } = useAuth()
  const location = useLocation()

  useEffect(() => {
    if (!initialized) {
      initialize()
    }
  }, [initialized, initialize])

  if (loading || !initialized) {
    return <Loading fullScreen text="Loading..." />
  }

  if (!user) {
    // Remember the deep link so the admin login can return here.
    return <Navigate to={PORTAL_LOGIN.admin} replace state={{ from: location }} />
  }

  if (!isAdmin) {
    return <Navigate to={portalHomeFor(role) ?? PORTAL_HOME.student} replace />
  }

  return <>{children}</>
}
