import { AlertTriangle, RefreshCw } from 'lucide-react'

interface AdminErrorNoticeProps {
  message: string
  onRetry: () => void
}

/** A failed request on an admin screen, with a way to try again. */
export const AdminErrorNotice = ({ message, onRetry }: AdminErrorNoticeProps) => (
  <div role="alert" className="flex flex-wrap items-center gap-3 rounded-[20px] border border-red-200 bg-red-50 px-5 py-3">
    <AlertTriangle className="h-5 w-5 shrink-0 text-red-600" aria-hidden="true" />
    <p className="min-w-0 flex-1 text-sm text-red-800">{message}</p>
    <button
      type="button"
      onClick={onRetry}
      className="inline-flex h-11 items-center gap-2 rounded-full border border-red-300 bg-white px-5 text-sm font-semibold text-red-700 hover:bg-red-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
    >
      <RefreshCw className="h-4 w-4" aria-hidden="true" />
      Try again
    </button>
  </div>
)
