import type { Location } from 'react-router-dom'

/**
 * Portal routing (#5): the one place that decides which portal a role belongs to, where each
 * role lands after signing in, and whether a remembered deep link may be honoured.
 *
 * Route guards and login pages use these helpers instead of hard-coding paths, so the three
 * portals stay consistent with each other and with the server-side role model.
 */

export type PortalRole = 'student' | 'instructor' | 'admin'

/** Where each role lands after signing in. */
export const PORTAL_HOME: Record<PortalRole, string> = {
  student: '/dashboard',
  instructor: '/instructor',
  admin: '/admin',
}

/** The sign-in page for each portal. */
export const PORTAL_LOGIN: Record<PortalRole, string> = {
  student: '/login',
  instructor: '/instructor-login',
  admin: '/admin-login',
}

/** Path prefixes owned by each portal. A path matches a prefix exactly or continues with "/". */
const PORTAL_PREFIXES: Record<PortalRole, string[]> = {
  student: ['/dashboard', '/course-starts-soon', '/pay-balance'],
  instructor: ['/instructor'],
  admin: ['/admin'],
}

/** Pages a signed-in user should never be sent back to after signing in. */
const AUTH_PAGES = new Set([
  ...Object.values(PORTAL_LOGIN),
  '/register',
  '/select-course',
  '/reset-password',
  '/activate-admin',
  '/verify-email',
])

export const isPortalRole = (role: unknown): role is PortalRole =>
  role === 'student' || role === 'instructor' || role === 'admin'

/** The portal home for a role, or null for a role that has no portal. */
export const portalHomeFor = (role: unknown): string | null => (isPortalRole(role) ? PORTAL_HOME[role] : null)

const matchesPrefix = (pathname: string, prefix: string) =>
  pathname === prefix || pathname.startsWith(`${prefix}/`)

/** Which portal owns a path, or null for public pages. */
export const portalForPath = (pathname: string): PortalRole | null => {
  for (const role of Object.keys(PORTAL_PREFIXES) as PortalRole[]) {
    if (PORTAL_PREFIXES[role].some((prefix) => matchesPrefix(pathname, prefix))) return role
  }
  return null
}

/** Whether a role may open a path: public pages are open to all, portal pages only to their role. */
export const canAccessPath = (role: unknown, pathname: string): boolean => {
  const owner = portalForPath(pathname)
  return owner === null || owner === role
}

/** The location a guard remembers when it sends a guest to sign in. */
export interface RedirectState {
  from?: Pick<Location, 'pathname' | 'search' | 'hash'>
}

/**
 * Reads the remembered destination from router state and returns it as a same-site path, or
 * null. Anything that is not a plain in-app path (absolute URLs, protocol-relative "//host",
 * backslash tricks) is rejected so a crafted link cannot bounce a user off-site after login.
 */
export const rememberedPath = (state: unknown): string | null => {
  const from = (state as RedirectState | null | undefined)?.from
  if (!from || typeof from.pathname !== 'string') return null

  const { pathname } = from
  if (!pathname.startsWith('/') || pathname.startsWith('//') || pathname.includes('\\')) return null

  const search = typeof from.search === 'string' ? from.search : ''
  const hash = typeof from.hash === 'string' ? from.hash : ''
  return `${pathname}${search}${hash}`
}

/**
 * Where to send a user who has just signed in: back to the deep link they were heading for when
 * their role may open it, otherwise to their own portal home. `fallbackRole` is the portal whose
 * login page was used, for when the signed-in user's role is not known.
 */
export const resolvePostLoginPath = (role: unknown, state: unknown, fallbackRole: PortalRole): string => {
  const effectiveRole: PortalRole = isPortalRole(role) ? role : fallbackRole
  const home = PORTAL_HOME[effectiveRole]
  const target = rememberedPath(state)
  if (!target) return home

  const targetPath = target.split(/[?#]/, 1)[0]
  if (AUTH_PAGES.has(targetPath)) return home
  return canAccessPath(effectiveRole, targetPath) ? target : home
}
