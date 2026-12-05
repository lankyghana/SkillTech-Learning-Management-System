import { useCallback } from 'react'
import { useLocation } from 'react-router-dom'
import { useAuthStore } from '@/store/authStore'
import { isPortalRole, resolvePostLoginPath, type PortalRole } from '@/lib/portalRouting'

/**
 * Post-authentication routing for a login page (#5).
 *
 * - `destinationAfterSignIn()` is called once sign-in has succeeded and returns the deep link the
 *   user was heading for (when their role may open it) or their own portal home.
 * - `signedInRedirect` is set when someone who is already signed in opens a login page, so they
 *   are taken to their portal instead of being asked to sign in again.
 *
 * `portal` is the portal this login page belongs to; it is only used when the signed-in user's
 * role is not known.
 */
export const usePortalRedirect = (portal: PortalRole) => {
  const location = useLocation()
  const user = useAuthStore((state) => state.user)
  const initialized = useAuthStore((state) => state.initialized)

  const destinationAfterSignIn = useCallback(
    () => resolvePostLoginPath(useAuthStore.getState().user?.role, location.state, portal),
    [location.state, portal]
  )

  const signedInRedirect =
    initialized && user && isPortalRole(user.role)
      ? resolvePostLoginPath(user.role, location.state, portal)
      : null

  return { destinationAfterSignIn, signedInRedirect }
}
