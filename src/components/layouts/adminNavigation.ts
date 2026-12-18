import {
  Award,
  Calendar,
  CalendarClock,
  Clipboard,
  CreditCard,
  FileText,
  GraduationCap,
  LayoutGrid,
  Lock,
  Megaphone,
  Settings,
  Shield,
  Tag,
  Users,
  UsersRound,
  Wallet,
  type LucideIcon,
} from 'lucide-react'

export interface AdminNavItem {
  label: string
  icon: LucideIcon
  /** Left out while the page does not exist: the item is then shown as unavailable, not linked. */
  path?: string
  /** Highlight only on this exact path, not on pages below it. */
  end?: boolean
  /** Other sections that belong to this item: it is highlighted on them and below them. */
  also?: string[]
}

export interface AdminNavGroup {
  title: string
  items: AdminNavItem[]
}

/** The one list behind the admin sidebar, on desktop and in the mobile drawer. */
export const adminNavigation: AdminNavGroup[] = [
  {
    title: 'Menu',
    items: [
      { label: 'Dashboard', icon: LayoutGrid, path: '/admin', end: true },
      { label: 'Users', icon: Users, path: '/admin/users' },
      { label: 'Cohorts & courses', icon: GraduationCap, path: '/admin/courses', also: ['/admin/cohorts'] },
      { label: 'Enrolments', icon: Clipboard, path: '/admin/enrollments' },
      { label: 'Payments', icon: Wallet, path: '/admin/payments' },
      { label: 'Installment plans', icon: Calendar, path: '/admin/installment-plans' },
      { label: 'Discount codes', icon: Tag, path: '/admin/discount-codes' },
      { label: 'Notices', icon: FileText, path: '/admin/notices' },
      { label: 'Restrictions', icon: Lock, path: '/admin/restrictions' },
      { label: 'Announcements', icon: Megaphone, path: '/admin/announcements' },
      { label: 'Audit log', icon: Shield, path: '/admin/audit-logs' },
    ],
  },
  {
    // Working pages that the new design does not list.
    title: 'Manage',
    items: [
      { label: 'Students', icon: UsersRound, path: '/admin/students' },
      { label: 'Schedule', icon: CalendarClock, path: '/admin/schedule' },
      { label: 'Certificates', icon: Award, path: '/admin/certificates' },
      { label: 'Payment gateway', icon: CreditCard, path: '/admin/payment-gateway' },
    ],
  },
  {
    title: 'General',
    items: [
      { label: 'Settings', icon: Settings, path: '/admin/settings' },
    ],
  },
]
