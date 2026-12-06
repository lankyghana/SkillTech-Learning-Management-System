import { ReactNode, useEffect } from 'react'
import { Navigate, useLocation } from 'react-router-dom'
import { useAuth } from '@/hooks/useAuth'
import { Loading } from '@/components/ui/Loading'
import { PORTAL_HOME, PORTAL_LOGIN, portalHomeFor } from '@/lib/portalRouting'

interface Props { children: ReactNode }

export const ProtectedInstructorRoute = ({ children }: Props) => {
  const { user, loading, initialized, initialize, isInstructor, role } = useAuth()
  const location = useLocation()

  useEffect(() => {
    if (!initialized) initialize()
  }, [initialized, initialize])

  if (loading || !initialized) return <Loading fullScreen text="Loading..." />
  // Remember the deep link so the instructor login can return here.
  if (!user) return <Navigate to={PORTAL_LOGIN.instructor} replace state={{ from: location }} />
  if (!isInstructor) return <Navigate to={portalHomeFor(role) ?? PORTAL_HOME.student} replace />
  return <>{children}</>
}

export default ProtectedInstructorRoute
