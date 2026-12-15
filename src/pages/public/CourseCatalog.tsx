import { useEffect, useMemo, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { FlipHint } from '@/components/website/FlipHint'
import clsx from 'clsx'
import apiClient from '@/services/apiClient'
import { Reveal } from '@/components/website/Reveal'
import { Accent } from '@/components/website/SectionTitle'
import { AdvisorBanner } from '@/components/website/programs/AdvisorBanner'
import { FeaturedProgram } from '@/components/website/programs/FeaturedProgram'
import { ProgramCard, ProgramCardSkeleton } from '@/components/website/programs/ProgramCard'
import {
  PROGRAM_CATEGORIES,
  isPublished,
  matchesCategory,
  numberWord,
  type ProgramCategory,
  type ProgramCourse,
} from '@/components/website/programs/programData'
import { publicAssetUrl } from '@/utils/assets'

// "Website / Programs" (Figma 159:213): hero with search and category chips, the most popular
// course, every program as a flip card, and the admissions call to action.

type PaginatedResponse<T> = {
  data: T[]
  current_page: number
  last_page: number
  per_page: number
  total: number
  from: number | null
  to: number | null
}

const shell = 'mx-auto w-full max-w-[1440px] px-5 sm:px-8 lg:px-16'

const outlineButton =
  'inline-flex items-center justify-center rounded-full border border-slate-300 bg-white px-5 py-2.5 font-portal text-[14px] font-semibold text-slate-900 transition-colors hover:border-slate-400 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50'

const useDebouncedValue = <T,>(value: T, delayMs: number) => {
  const [debounced, setDebounced] = useState(value)

  useEffect(() => {
    const id = window.setTimeout(() => setDebounced(value), delayMs)
    return () => window.clearTimeout(id)
  }, [delayMs, value])

  return debounced
}

const SearchBar = ({ value, onChange }: { value: string; onChange: (next: string) => void }) => (
  <div className="flex w-full items-center gap-3 rounded-full border border-slate-300 bg-white px-5 py-4 transition-[border-color,box-shadow] duration-300 focus-within:border-blue-600 focus-within:shadow-[0_0_0_4px_rgba(37,99,235,0.12)]">
    <img src={publicAssetUrl('/website/programs/icon-search.svg')} alt="" width={20} height={20} className="shrink-0" />
    <label className="sr-only" htmlFor="course-search">
      Search courses
    </label>
    <input
      id="course-search"
      type="search"
      placeholder="Search by title or keyword"
      value={value}
      aria-label="Search courses"
      onChange={(e) => onChange(e.target.value)}
      className="w-full min-w-0 bg-transparent font-portal text-[15px] text-slate-900 placeholder:text-slate-600 focus:outline-none"
    />
  </div>
)

const EmptyState = ({ filtered, onReset }: { filtered: boolean; onReset: () => void }) => (
  <div className="rounded-[28px] bg-white px-6 py-12 text-center">
    <p className="font-portal text-[22px] font-light text-slate-900">{filtered ? 'No programs match that search' : 'No courses available'}</p>
    <p className="mt-2 font-portal text-[15px] text-slate-600">
      {filtered ? 'Try another keyword or category.' : 'New cohorts are added regularly. Please check back soon.'}
    </p>
    <div className="mt-6 flex justify-center">
      {filtered ? (
        <button type="button" className={outlineButton} onClick={onReset}>
          Clear filters
        </button>
      ) : (
        <Link to="/" className={outlineButton}>
          Back to home
        </Link>
      )}
    </div>
  </div>
)

const Pagination = ({
  page,
  lastPage,
  total,
  from,
  to,
  onPrev,
  onNext,
  disabled,
}: {
  page: number
  lastPage: number
  total: number
  from: number | null
  to: number | null
  onPrev: () => void
  onNext: () => void
  disabled?: boolean
}) => (
  <nav aria-label="Course pagination" className="mt-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
    <p className="font-portal text-[14px] text-slate-600">
      {total > 0 ? (
        <>
          Showing <span className="font-semibold text-slate-900">{from ?? 0}</span>–<span className="font-semibold text-slate-900">{to ?? 0}</span> of{' '}
          <span className="font-semibold text-slate-900">{total}</span>
        </>
      ) : (
        <>Page {page}</>
      )}
    </p>
    <div className="flex items-center gap-3">
      <span className="font-portal text-[14px] text-slate-600">
        Page {page} of {lastPage}
      </span>
      <button type="button" className={outlineButton} onClick={onPrev} disabled={disabled || page <= 1} aria-label="Previous page">
        Previous
      </button>
      <button type="button" className={outlineButton} onClick={onNext} disabled={disabled || page >= lastPage} aria-label="Next page">
        Next
      </button>
    </div>
  </nav>
)

export const CourseCatalog = () => {
  const [searchParams] = useSearchParams()
  const [searchQuery, setSearchQuery] = useState(() => searchParams.get('search') ?? '')
  const debouncedSearchQuery = useDebouncedValue(searchQuery.trim(), 400)
  const [category, setCategory] = useState<ProgramCategory>('All')

  const [courses, setCourses] = useState<ProgramCourse[]>([])
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState<string | null>(null)

  const [page, setPage] = useState(1)
  const pageSize = 12
  const [lastPage, setLastPage] = useState(1)
  const [total, setTotal] = useState(0)
  const [range, setRange] = useState<{ from: number | null; to: number | null }>({ from: null, to: null })
  const [reloadKey, setReloadKey] = useState(0)

  // The nav's track links change ?search= while this page is open.
  const urlSearch = searchParams.get('search')
  useEffect(() => {
    if (urlSearch !== null) setSearchQuery(urlSearch)
  }, [urlSearch])

  useEffect(() => {
    setPage(1)
  }, [debouncedSearchQuery])

  useEffect(() => {
    let isMounted = true

    const fetchCourses = async () => {
      try {
        setLoading(true)
        setError(null)

        const response = await apiClient.get<unknown>('/api/courses', {
          params: {
            page,
            pageSize,
            enrollable: true,
            search: debouncedSearchQuery || undefined,
          },
        })

        const raw = response.data as unknown
        const paginated = raw as Partial<PaginatedResponse<ProgramCourse>>

        const list = Array.isArray(raw) ? (raw as ProgramCourse[]) : Array.isArray(paginated.data) ? paginated.data : []

        const onlyPublished = list.filter((c) => {
          const status = c.status
          return c.published === true || status === 'published' || status == null
        })

        if (isMounted) {
          setCourses(onlyPublished)
          setLastPage(typeof paginated.last_page === 'number' ? paginated.last_page : Math.max(1, page))
          setTotal(typeof paginated.total === 'number' ? paginated.total : onlyPublished.length)
          setRange({
            from: typeof paginated.from === 'number' ? paginated.from : null,
            to: typeof paginated.to === 'number' ? paginated.to : null,
          })
        }
      } catch (err) {
        const msg = err instanceof Error ? err.message : String(err)
        if (isMounted) setError(msg || 'Failed to load courses')
      } finally {
        if (isMounted) setLoading(false)
      }
    }

    fetchCourses()

    return () => {
      isMounted = false
    }
  }, [debouncedSearchQuery, page, reloadKey])

  const visible = useMemo(() => courses.filter((c) => matchesCategory(c, category)), [courses, category])
  const filtered = category !== 'All' || debouncedSearchQuery !== ''

  // The most enrolled open course leads the page, as long as the visitor is not searching.
  const featured = useMemo(() => {
    if (filtered || page !== 1) return null
    const open = courses.filter((c) => isPublished(c) && c.slug)
    if (open.length === 0) return null
    return open.reduce((best, c) => ((c.enrollment_count ?? 0) > (best.enrollment_count ?? 0) ? c : best), open[0])
  }, [courses, filtered, page])

  const resetFilters = () => {
    setSearchQuery('')
    setCategory('All')
  }

  return (
    <div className="bg-white font-portal">
      {/* Hero */}
      <section className={clsx(shell, 'flex flex-col gap-8 py-10 lg:flex-row lg:items-end lg:gap-10')}>
        <Reveal className="flex min-w-0 flex-1 flex-col gap-4">
          <p className="font-portal text-[12px] font-semibold uppercase tracking-[0.14em] text-slate-600">Programs</p>
          <h1 className="font-portal text-[44px] font-light leading-[1.12] tracking-[-0.02em] text-slate-900 sm:text-[56px] lg:text-[66px]">
            Pick a track,
            <br />
            find your <Accent>rhythm</Accent>
          </h1>
        </Reveal>

        <Reveal delay={120} className="flex w-full flex-col gap-3.5 lg:w-[440px] lg:shrink-0">
          <SearchBar value={searchQuery} onChange={setSearchQuery} />
          <div className="flex flex-wrap gap-2" role="group" aria-label="Filter by category">
            {PROGRAM_CATEGORIES.map((c) => (
              <button
                key={c}
                type="button"
                aria-pressed={category === c}
                onClick={() => setCategory(c)}
                className={clsx(
                  'rounded-full px-4 py-[9px] font-portal text-[14px] font-semibold transition-colors duration-200 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-600',
                  category === c ? 'bg-[#172554] text-white' : 'bg-slate-50 text-slate-900 hover:bg-blue-50 hover:text-blue-700'
                )}
              >
                {c}
              </button>
            ))}
          </div>
        </Reveal>
      </section>

      {/* Featured */}
      {featured && !error && (
        <section className={clsx(shell, 'pb-10')}>
          <FeaturedProgram course={featured} />
        </section>
      )}

      {/* All programs */}
      <section className="bg-slate-50">
        <div className={clsx(shell, 'flex flex-col gap-6 pb-24 pt-10')}>
          <Reveal className="flex items-center pt-8">
            <h2 className="font-portal text-[34px] font-light tracking-[-0.02em] text-slate-900 sm:text-[40px]">
              {filtered ? (
                <>
                  {category === 'All' ? 'Search' : category} <Accent>results</Accent>
                </>
              ) : (
                <>
                  All <Accent>{loading && courses.length === 0 ? 'programs' : numberWord(total)}</Accent>
                </>
              )}
            </h2>
            <span className="flex-1" />
            <FlipHint className="hidden sm:block" />
          </Reveal>

          {error ? (
            <div className="rounded-[28px] bg-white px-6 py-12 text-center">
              <p className="font-portal text-[22px] font-light text-slate-900">Something went wrong</p>
              <p className="mt-2 font-portal text-[15px] text-slate-600">{error}</p>
              <div className="mt-6 flex justify-center">
                <button type="button" className={outlineButton} onClick={() => setReloadKey((k) => k + 1)}>
                  Retry
                </button>
              </div>
            </div>
          ) : (
            <>
              <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5" aria-busy={loading} aria-live="polite">
                {loading
                  ? Array.from({ length: 5 }).map((_, idx) => <ProgramCardSkeleton key={idx} />)
                  : visible.map((course, idx) => (
                      <Reveal key={course.id} delay={idx * 80}>
                        <ProgramCard course={course} />
                      </Reveal>
                    ))}
              </div>

              {!loading && visible.length === 0 ? <EmptyState filtered={filtered} onReset={resetFilters} /> : null}

              {lastPage > 1 && (
                <Pagination
                  page={page}
                  lastPage={lastPage}
                  total={total}
                  from={range.from}
                  to={range.to}
                  disabled={loading}
                  onPrev={() => setPage((p) => Math.max(1, p - 1))}
                  onNext={() => setPage((p) => Math.min(lastPage, p + 1))}
                />
              )}
            </>
          )}
        </div>
      </section>

      {/* Advisor */}
      <section className={clsx(shell, 'py-24')}>
        <AdvisorBanner />
      </section>
    </div>
  )
}
