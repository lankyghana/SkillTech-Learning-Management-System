import { describe, it, expect } from 'vitest'
import {
  canAccessPath,
  portalForPath,
  portalHomeFor,
  rememberedPath,
  resolvePostLoginPath,
} from '@/lib/portalRouting'

const from = (pathname: string, search = '', hash = '') => ({ from: { pathname, search, hash } })

describe('portalHomeFor', () => {
  it('gives each role its own dashboard', () => {
    expect(portalHomeFor('student')).toBe('/dashboard')
    expect(portalHomeFor('instructor')).toBe('/instructor')
    expect(portalHomeFor('admin')).toBe('/admin')
  })

  it('gives no portal to an unknown or missing role', () => {
    expect(portalHomeFor('guest')).toBeNull()
    expect(portalHomeFor(undefined)).toBeNull()
  })
})

describe('portalForPath', () => {
  it.each([
    ['/dashboard', 'student'],
    ['/dashboard/courses/42', 'student'],
    ['/pay-balance/7', 'student'],
    ['/course-starts-soon/7', 'student'],
    ['/instructor', 'instructor'],
    ['/instructor/assignments/3', 'instructor'],
    ['/admin', 'admin'],
    ['/admin/users/9', 'admin'],
  ])('%s belongs to the %s portal', (path, role) => {
    expect(portalForPath(path)).toBe(role)
  })

  it.each(['/', '/courses', '/courses/web-dev', '/admin-login', '/instructor-login', '/administrator', '/dashboards'])(
    '%s is not a portal page',
    (path) => {
      expect(portalForPath(path)).toBeNull()
    }
  )
})

describe('canAccessPath', () => {
  it('lets each role open its own portal and public pages only', () => {
    expect(canAccessPath('student', '/dashboard/courses')).toBe(true)
    expect(canAccessPath('student', '/admin')).toBe(false)
    expect(canAccessPath('student', '/instructor/courses')).toBe(false)
    expect(canAccessPath('instructor', '/instructor/courses')).toBe(true)
    expect(canAccessPath('instructor', '/admin/users')).toBe(false)
    expect(canAccessPath('admin', '/admin/users')).toBe(true)
    expect(canAccessPath('admin', '/dashboard')).toBe(false)
    expect(canAccessPath('admin', '/courses')).toBe(true)
  })
})

describe('rememberedPath', () => {
  it('keeps the path, query and hash of an in-app location', () => {
    expect(rememberedPath(from('/dashboard/assignments/5', '?tab=files', '#brief'))).toBe(
      '/dashboard/assignments/5?tab=files#brief'
    )
  })

  it.each([
    ['no state', null],
    ['no from', {}],
    ['an absolute URL', from('https://evil.example/phish')],
    ['a protocol-relative URL', from('//evil.example/phish')],
    ['a backslash trick', from('/\\evil.example')],
    ['a relative path', from('dashboard')],
  ])('ignores %s', (_label, state) => {
    expect(rememberedPath(state)).toBeNull()
  })
})

describe('resolvePostLoginPath', () => {
  it('sends each role to its own dashboard when there is no deep link', () => {
    expect(resolvePostLoginPath('student', null, 'student')).toBe('/dashboard')
    expect(resolvePostLoginPath('instructor', null, 'instructor')).toBe('/instructor')
    expect(resolvePostLoginPath('admin', null, 'admin')).toBe('/admin')
  })

  it('returns the user to a deep link their role may open', () => {
    expect(resolvePostLoginPath('student', from('/dashboard/courses/42', '?week=3'), 'student')).toBe(
      '/dashboard/courses/42?week=3'
    )
    expect(resolvePostLoginPath('admin', from('/admin/payments/8'), 'admin')).toBe('/admin/payments/8')
  })

  it("ignores a deep link into another role's portal and goes home", () => {
    expect(resolvePostLoginPath('student', from('/admin/users'), 'student')).toBe('/dashboard')
    expect(resolvePostLoginPath('instructor', from('/dashboard'), 'instructor')).toBe('/instructor')
  })

  it('never sends a signed-in user back to a sign-in page', () => {
    expect(resolvePostLoginPath('student', from('/login'), 'student')).toBe('/dashboard')
    expect(resolvePostLoginPath('admin', from('/admin-login'), 'admin')).toBe('/admin')
  })

  it("uses the login page's portal when the role is unknown", () => {
    expect(resolvePostLoginPath(undefined, null, 'instructor')).toBe('/instructor')
  })

  it('ignores an off-site destination', () => {
    expect(resolvePostLoginPath('student', from('//evil.example'), 'student')).toBe('/dashboard')
  })
})
