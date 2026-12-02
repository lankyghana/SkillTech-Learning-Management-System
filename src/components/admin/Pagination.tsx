import clsx from 'clsx'
import { ChevronLeft, ChevronRight } from 'lucide-react'

interface PaginationProps {
  page: number
  pageSize: number
  total: number
  onPageChange: (page: number) => void
}

/** Page numbers with the first and last page and the neighbours of the current one. */
const visiblePages = (page: number, pages: number): (number | 'gap')[] => {
  const wanted = new Set([1, pages, page - 1, page, page + 1].filter((value) => value >= 1 && value <= pages))
  const sorted = [...wanted].sort((a, b) => a - b)
  const result: (number | 'gap')[] = []
  sorted.forEach((value, index) => {
    if (index > 0 && value - sorted[index - 1] > 1) result.push('gap')
    result.push(value)
  })
  return result
}

const buttonStyles =
  'flex h-9 min-w-9 items-center justify-center rounded-lg px-2 text-sm font-semibold focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary'

export const Pagination = ({ page, pageSize, total, onPageChange }: PaginationProps) => {
  const pages = Math.max(1, Math.ceil(total / pageSize))
  const first = total === 0 ? 0 : (page - 1) * pageSize + 1
  const last = Math.min(page * pageSize, total)

  return (
    <div className="flex flex-wrap items-center justify-between gap-3 px-1 pt-4">
      <p className="font-admin-mono text-xs text-text-soft">
        Showing {first.toLocaleString('en-GB')} to {last.toLocaleString('en-GB')} of {total.toLocaleString('en-GB')}
      </p>

      {pages > 1 && (
        <nav aria-label="Pagination" className="flex items-center gap-1">
          <button
            type="button"
            aria-label="Previous page"
            disabled={page === 1}
            onClick={() => onPageChange(page - 1)}
            className={clsx(buttonStyles, 'text-text hover:bg-slate-100 disabled:opacity-40')}
          >
            <ChevronLeft className="h-4 w-4" aria-hidden="true" />
          </button>

          {visiblePages(page, pages).map((entry, index) =>
            entry === 'gap' ? (
              <span key={`gap-${index}`} className="px-1 text-text-soft" aria-hidden="true">
                …
              </span>
            ) : (
              <button
                key={entry}
                type="button"
                aria-label={`Page ${entry}`}
                aria-current={entry === page ? 'page' : undefined}
                onClick={() => onPageChange(entry)}
                className={clsx(buttonStyles, entry === page ? 'bg-admin-navy text-white' : 'border border-slate-200 bg-white text-text hover:bg-slate-50')}
              >
                {entry}
              </button>
            )
          )}

          <button
            type="button"
            aria-label="Next page"
            disabled={page === pages}
            onClick={() => onPageChange(page + 1)}
            className={clsx(buttonStyles, 'text-text hover:bg-slate-100 disabled:opacity-40')}
          >
            <ChevronRight className="h-4 w-4" aria-hidden="true" />
          </button>
        </nav>
      )}
    </div>
  )
}
