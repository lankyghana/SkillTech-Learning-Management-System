import { ReactNode } from 'react'
import clsx from 'clsx'

interface AdminPageHeaderProps {
  title: string
  subtitle?: string
  actions?: ReactNode
  className?: string
}

/** The page heading used across the admin portal: large title, one line of context, actions on the right. */
export const AdminPageHeader = ({ title, subtitle, actions, className }: AdminPageHeaderProps) => {
  return (
    <header className={clsx('mb-6 flex flex-wrap items-end justify-between gap-4 font-admin', className)}>
      <div className="min-w-0">
        <h1 className="font-admin text-[32px] font-bold leading-tight sm:text-[44px]">{title}</h1>
        {subtitle && <p className="mt-1 text-[15px] text-text-soft">{subtitle}</p>}
      </div>
      {actions && <div className="flex flex-wrap items-center gap-3">{actions}</div>}
    </header>
  )
}

export default AdminPageHeader
