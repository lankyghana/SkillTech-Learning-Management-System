import { ReactNode, useEffect } from 'react'
import { Navigate, useLocation } from 'react-router-dom'
import { useAuth } from '@/hooks/useAuth'
import { Loading } from '@/components/ui/Loading'
import { PORTAL_LOGIN, portalHomeFor } from '@/lib/portalRouting'

interface ProtectedRouteProps {
  children: ReactNode
}

export const ProtectedRoute = ({ children }: ProtectedRouteProps) => {
  const { user, loading, initialized, initialize, isStudent, role, isPendingEnrollment } = useAuth()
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
    if (isPendingEnrollment) {
      return <Navigate to="/select-course" replace />
    }
    // Remember the deep link so the login page can return the student here.
    return <Navigate to={PORTAL_LOGIN.student} replace state={{ from: location }} />
  }

  // Ensure only student-role users access student routes
  if (!isStudent) {
    // Send other roles to their own portal; a role with no portal goes to the login.
    return <Navigate to={portalHomeFor(role) ?? PORTAL_LOGIN.student} replace />
  }

  return <>{children}</>
}
