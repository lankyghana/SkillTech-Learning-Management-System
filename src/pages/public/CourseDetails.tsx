import { useEffect, useState, type ReactNode } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import clsx from 'clsx'
import { formatCurrency } from '@/utils/format'
import { RichText } from '@/components/ui/RichText'
import { isRichTextEmpty, richTextExcerpt } from '@/lib/richText'
import { useAuthStore } from '@/store/authStore'
import apiClient from '@/services/apiClient'
import { ArrowIcon } from '@/components/website/PillButton'
import { Reveal } from '@/components/website/Reveal'
import { Accent } from '@/components/website/SectionTitle'
import { CurriculumAccordion, type CurriculumRow } from '@/components/website/programs/CurriculumAccordion'
import { SheetAvatar } from '@/components/website/programs/SheetAvatar'
import {
  formatDayMonth,
  formatDuration,
  formatShortDate,
  numberWord,
  priceText,
  programImage,
  resolvePrice,
  type ProgramCourse,
} from '@/components/website/programs/programData'
import { publicAssetUrl } from '@/utils/assets'

// "Website / Course detail" (Figma 159:382): hero with the enrol card, a preview panel, the
// curriculum as an accordion and the four-part payment plan.

interface Lesson {
  id: string
  title: string
}

interface Module {
  id: string
  title: string
  description: string | null
  order_index?: number
  lessons?: Lesson[]
}

const shell = 'mx-auto w-full max-w-[1440px] px-5 sm:px-8 lg:px-16'

const perks = ['Live classes with your cohort', 'Recordings within 24 hours', 'Weekly mentor check-in', 'Certificate when you finish']

const Fact = ({ icon, label, value }: { icon: string; label: string; value: string }) => (
  <div className="flex items-center gap-2.5">
    <span className="flex size-11 shrink-0 items-center justify-center rounded-full bg-slate-50">
      <img src={publicAssetUrl(`/website/programs/${icon}.svg`)} alt="" width={20} height={20} />
    </span>
    <span className="flex flex-col gap-px">
      <span className="font-portal text-[12px] text-slate-600">{label}</span>
      <span className="font-portal text-[15px] font-semibold text-slate-900">{value}</span>
    </span>
  </div>
)

/** The full description, as formatted by whoever wrote it. */
const AboutCourse = ({ description }: { description: string | null | undefined }) => {
  if (isRichTextEmpty(description)) return null
  return (
    <section className={clsx(shell, 'pb-16')} aria-labelledby="course-about-heading">
      <Reveal className="max-w-[760px]">
        <h2 id="course-about-heading" className="mb-5 font-portal text-[28px] font-light leading-tight tracking-[-0.02em] text-slate-900 sm:text-[36px]">
          About this course
        </h2>
        <RichText value={description} className="text-[16px] leading-[1.7] text-slate-600" />
      </Reveal>
    </section>
  )
}

const Widget = ({ children, className }: { children: ReactNode; className?: string }) => (
  <div className={clsx('absolute rounded-[22px] bg-white/95 px-[18px] py-4 shadow-[0_18px_40px_-20px_rgba(15,23,42,0.5)] backdrop-blur transition-transform duration-300 hover:-translate-y-1', className)}>
    {children}
  </div>
)

/** The course picture, with the lessons of the week and the instructor's name laid over it. */
const CoursePreview = ({
  image,
  thisWeek,
  instructor,
}: {
  image: string
  thisWeek: { id: string | number; title: string }[]
  instructor?: { name?: string | null; avatar_url?: string | null } | null
}) => {
  const name = instructor?.name?.trim()
  return (
    <Reveal className="group relative h-[240px] overflow-hidden rounded-[32px] bg-[#172554] sm:h-[300px] lg:h-[340px]">
      <img src={image} alt="" className="absolute inset-0 size-full object-cover transition-transform duration-[1200ms] ease-out group-hover:scale-105" />
      <span className="absolute inset-0 bg-[#172554] opacity-35" aria-hidden="true" />
      <span
        className="absolute left-1/2 top-1/2 flex size-16 -translate-x-1/2 -translate-y-1/2 items-center justify-center rounded-full bg-white shadow-[0_18px_40px_-16px_rgba(15,23,42,0.6)] transition-transform duration-300 group-hover:scale-110 sm:size-[84px]"
        aria-hidden="true"
      >
        <img src={publicAssetUrl('/website/programs/icon-play.svg')} alt="" width={32} height={32} />
      </span>
      {thisWeek.length > 0 && (
        <Widget className="bottom-6 left-6 hidden w-[280px] md:block lg:bottom-8 lg:left-10">
          <p className="text-[12px] font-semibold text-slate-600">This week</p>
          <ul className="mt-2 flex flex-col gap-2">
            {thisWeek.map((lesson, i) => (
              <li key={lesson.id} className="flex items-center gap-2 text-[14px] font-semibold text-slate-900">
                {i === 0 ? (
                  <span className="flex size-5 shrink-0 items-center justify-center rounded-full bg-green-600">
                    <img src={publicAssetUrl('/website/programs/icon-check-white.svg')} alt="" width={12} height={12} />
                  </span>
                ) : (
                  <span className="size-5 shrink-0 rounded-full bg-slate-50" />
                )}
                <span className="truncate">{lesson.title}</span>
              </li>
            ))}
          </ul>
        </Widget>
      )}
      {name && (
        <Widget className="right-4 top-4 w-auto max-w-[calc(100%-2rem)] sm:right-6 sm:top-6 lg:right-[42px] lg:top-10 lg:w-[260px]">
          <div className="flex items-center gap-2.5">
            {instructor?.avatar_url ? (
              <img src={instructor.avatar_url} alt="" className="size-11 shrink-0 rounded-full object-cover" />
            ) : (
              <SheetAvatar person="kwabena" className="size-11" />
            )}
            <span className="flex min-w-0 flex-col gap-px">
              <span className="truncate text-[14px] font-semibold text-slate-900">{name}</span>
              <span className="text-[12px] text-slate-600">Your instructor</span>
            </span>
          </div>
        </Widget>
      )}
    </Reveal>
  )
}

const StatusPage = ({ children }: { children: ReactNode }) => (
  <div className={clsx(shell, 'flex min-h-[50vh] flex-col items-start justify-center gap-4 py-16 font-portal')}>{children}</div>
)

/** Splits the title so its last word can take the blue italic accent from the design. */
const splitTitle = (title: string): [string, string] => {
  const trimmed = title.trim()
  const at = trimmed.lastIndexOf(' ')
  return at === -1 ? ['', trimmed] : [trimmed.slice(0, at + 1), trimmed.slice(at + 1)]
}

export const CourseDetails = () => {
  const { slug } = useParams<{ slug: string }>()
  const navigate = useNavigate()
  const { user } = useAuthStore()
  const [course, setCourse] = useState<ProgramCourse | null>(null)
  const [modules, setModules] = useState<Module[]>([])
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [enrolling, setEnrolling] = useState(false)
  const [enrolError, setEnrolError] = useState<string | null>(null)

  useEffect(() => {
    let isMounted = true

    const fetchDetails = async () => {
      if (!slug || slug === 'null' || slug === 'undefined') return
      try {
        setLoading(true)
        setError(null)
        const { data } = await apiClient.get(`/api/courses/${slug}`)
        if (!isMounted) return

        // Backend returns the course object directly.
        setCourse(data as ProgramCourse)
        setModules([])
      } catch (e: unknown) {
        if (!isMounted) return
        const error = e as Error
        setError(error.message)
      } finally {
        if (isMounted) setLoading(false)
      }
    }
    fetchDetails()

    return () => {
      isMounted = false
    }
  }, [slug])

  // The outline is public; it is optional, so a failure just leaves the section without rows.
  const courseId = course?.id
  useEffect(() => {
    if (!courseId) return
    let isMounted = true
    apiClient
      .get(`/api/courses/${courseId}/curriculum`)
      .then(({ data }) => {
        const list = (data as { modules?: Module[] } | null)?.modules
        if (isMounted && Array.isArray(list)) {
          setModules([...list].sort((a, b) => (a.order_index ?? 0) - (b.order_index ?? 0)))
        }
      })
      .catch(() => undefined)
    return () => {
      isMounted = false
    }
  }, [courseId])

  const handleEnroll = async () => {
    if (!course) return

    // Enrollment/payments must be server-authoritative.
    // This page routes users into the standard onboarding flow.
    setEnrolling(true)
    setEnrolError(null)
    try {
      if (!user) {
        navigate('/register')
        return
      }

      const { data: enrollmentStatus } = await apiClient.get(`/api/enrollment-status/${course.id}`)
      if (enrollmentStatus?.isEnrolled) {
        navigate(`/dashboard/courses/${course.id}`)
        return
      }

      navigate('/select-course')
    } catch (err) {
      const msg = err instanceof Error ? err.message : 'An unexpected error occurred during enrollment.'
      setEnrolError(msg)
    } finally {
      setEnrolling(false)
    }
  }

  if (loading) {
    return (
      <StatusPage>
        <div className="h-4 w-40 animate-pulse rounded bg-slate-200/70" />
        <div className="h-14 w-3/4 max-w-[640px] animate-pulse rounded-2xl bg-slate-200/70" />
        <p className="text-[15px] text-slate-600">Loading course...</p>
      </StatusPage>
    )
  }

  if (error) {
    return (
      <StatusPage>
        <p className="text-[32px] font-light tracking-[-0.02em] text-slate-900">Something went wrong</p>
        <p className="text-[15px] text-red-600">{error}</p>
        <Link to="/courses" className="font-semibold text-blue-600 hover:underline">
          Back to programs
        </Link>
      </StatusPage>
    )
  }

  if (!course) {
    return (
      <StatusPage>
        <p className="text-[32px] font-light tracking-[-0.02em] text-slate-900">Course not found</p>
        <Link to="/courses" className="font-semibold text-blue-600 hover:underline">
          Back to programs
        </Link>
      </StatusPage>
    )
  }

  const price = resolvePrice(course)
  const priceLabel = priceText(course)
  const part = price && price.amount > 0 ? Math.round((price.amount / 4) * 100) / 100 : null
  const partLabel = part !== null ? formatCurrency(part, price?.currency) : null
  const start = formatShortDate(course.start_date)
  const startDate = course.start_date ? new Date(course.start_date) : null
  const hasStart = startDate !== null && !Number.isNaN(startDate.getTime())
  const learners = course.enrollment_count ?? 0
  const [titleHead, titleTail] = splitTitle(course.title)
  const preview = course.banner_url || programImage(course)
  const thisWeek = (modules.find((m) => (m.lessons?.length ?? 0) > 0)?.lessons ?? []).slice(0, 2)

  const rows: CurriculumRow[] = modules.map((m) => ({
    id: m.id,
    title: m.title,
    body: m.description?.trim() || (m.lessons?.length ? m.lessons.map((l) => l.title).join(', ') + '.' : null),
  }))

  const instalments = part !== null
    ? Array.from({ length: 4 }, (_, i) => ({
        amount: partLabel as string,
        when: hasStart ? formatDayMonth(new Date((startDate as Date).getTime() + i * 28 * 86_400_000)) : `Part ${i + 1}`,
      }))
    : []

  return (
    <div className="bg-white font-portal">
      {/* Hero */}
      <section className={clsx(shell, 'flex flex-col gap-10 pb-12 pt-8 lg:flex-row lg:items-start lg:gap-14')}>
        <Reveal className="flex min-w-0 flex-1 flex-col gap-5">
          <nav aria-label="Breadcrumb" className="flex flex-wrap items-center gap-2 text-[14px]">
            <Link to="/courses" className="font-semibold text-blue-600 hover:underline">
              Programs
            </Link>
            <span className="text-slate-300">/</span>
            <span className="font-semibold text-slate-600">{course.title}</span>
          </nav>
          <div className="flex flex-wrap gap-2">
            <span className="rounded-full bg-[#172554] px-3.5 py-[7px] text-[13px] font-semibold text-white">Live cohort</span>
            {learners > 0 && (
              <span className="rounded-full bg-blue-50 px-3.5 py-[7px] text-[13px] font-semibold text-blue-600">
                {learners} {learners === 1 ? 'learner' : 'learners'} enrolled
              </span>
            )}
          </div>
          {/* The course picture leads, before its name. */}
          <CoursePreview image={preview} thisWeek={thisWeek} instructor={course.instructor} />
          <h1 className="font-portal text-[44px] font-light leading-none tracking-[-0.03em] text-slate-900 sm:text-[60px] lg:text-[76px]">
            {titleHead}
            <Accent>{titleTail}</Accent>
          </h1>
          {(course.short_description || !isRichTextEmpty(course.description)) && (
            <p className="max-w-[600px] text-[17px] leading-[1.55] text-slate-600 sm:text-[18px]">{course.short_description || richTextExcerpt(course.description)}</p>
          )}
          <div className="flex flex-wrap gap-x-7 gap-y-4 pt-2">
            <Fact icon="icon-calendar" label="Starts" value={start ?? 'To be announced'} />
            <Fact icon="icon-clock" label="Length" value={formatDuration(course)} />
            <Fact icon="icon-video" label="Classes" value="Live online" />
            <Fact icon="icon-award" label="Finish with" value="A certificate" />
          </div>
        </Reveal>

        <Reveal delay={120} className="w-full lg:w-[400px] lg:shrink-0">
          <div className="flex flex-col gap-4 rounded-[32px] border border-slate-200 bg-white p-6 transition-shadow duration-300 hover:shadow-[0_24px_60px_-30px_rgba(15,23,42,0.35)] sm:p-[30px]">
            <p className="text-[13px] font-semibold text-slate-600">Course price</p>
            <p className="text-[48px] font-light leading-none tracking-[-0.03em] text-slate-900 sm:text-[56px]">{priceLabel}</p>
            {partLabel && (
              <div className="flex items-center gap-2.5 rounded-2xl bg-blue-50 px-3.5 py-3">
                <img src={publicAssetUrl('/website/programs/icon-wallet.svg')} alt="" width={20} height={20} />
                <span className="text-[15px] font-semibold text-blue-600">Or 4 payments of {partLabel}</span>
              </div>
            )}
            <button
              type="button"
              onClick={handleEnroll}
              disabled={enrolling}
              className="group inline-flex items-center gap-4 self-start rounded-full bg-[#172554] py-1.5 pl-6 pr-1.5 text-[15px] font-semibold text-white transition-[transform,box-shadow] duration-300 hover:-translate-y-0.5 hover:shadow-[0_14px_30px_-12px_rgba(23,37,84,0.55)] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-600 focus-visible:ring-offset-2 disabled:cursor-wait disabled:opacity-70"
            >
              {enrolling ? 'Checking...' : 'Enroll now'}
              <span className="flex size-[42px] items-center justify-center rounded-full bg-white text-[#172554] transition-transform duration-300 group-hover:translate-x-0.5 group-hover:-rotate-45">
                <ArrowIcon />
              </span>
            </button>
            {enrolError && <p className="text-[14px] text-red-600">{enrolError}</p>}
            <ul className="flex flex-col gap-2.5 border-t border-slate-200 pt-3.5">
              {perks.map((perk) => (
                <li key={perk} className="flex items-center gap-2.5 text-[15px] text-slate-900">
                  <span className="flex size-[22px] shrink-0 items-center justify-center rounded-full bg-green-50">
                    <img src={publicAssetUrl('/website/programs/icon-check-green.svg')} alt="" width={13} height={13} />
                  </span>
                  {perk}
                </li>
              ))}
            </ul>
          </div>
        </Reveal>
      </section>

      <AboutCourse description={course.description} />

      {/* Curriculum */}
      <section className="bg-slate-50">
        <div className={clsx(shell, 'flex flex-col gap-10 py-20 lg:flex-row lg:gap-20 lg:py-24')}>
          <Reveal className="flex flex-col gap-3 lg:w-[420px] lg:shrink-0">
            <p className="text-[12px] font-semibold tracking-[0.14em] text-slate-600">CURRICULUM</p>
            <h2 className="text-[38px] font-light leading-[1.1] tracking-[-0.02em] text-slate-900 sm:text-[48px]">
              What you will <Accent>build</Accent>
            </h2>
            <p className="max-w-[380px] text-[16px] leading-[1.55] text-slate-600">
              {rows.length > 0
                ? `${numberWord(rows.length).replace(/^./, (c) => c.toUpperCase())} ${rows.length === 1 ? 'module' : 'modules'}. Each ends with a project for your portfolio.`
                : 'The full module outline is shared with your cohort before the first class.'}
            </p>
          </Reveal>
          <Reveal delay={120} className="min-w-0 flex-1">
            {rows.length > 0 ? (
              <CurriculumAccordion key={rows.length} rows={rows} />
            ) : (
              <div className="border-t border-slate-200 pt-6 text-[16px] leading-[25px] text-slate-600">
                {course.short_description || richTextExcerpt(course.description) || 'Live classes, real projects and a mentor who checks in every week.'}
              </div>
            )}
          </Reveal>
        </div>
      </section>

      {/* The people teaching it (#77): what they chose to show, nothing else. */}
      {(course.instructors ?? []).length > 0 && (
        <section className={clsx(shell, 'py-16')} aria-label="Your instructors">
          <h2 className="mb-6 text-[28px] font-light tracking-[-0.02em] text-slate-900">Your {(course.instructors ?? []).length === 1 ? 'instructor' : 'instructors'}</h2>
          <ul className="grid gap-6 md:grid-cols-2">
            {(course.instructors ?? []).map((person) => (
              <li key={person.id} className="flex gap-4">
                {person.avatar_url ? (
                  <img src={person.avatar_url} alt="" className="size-14 shrink-0 rounded-full object-cover" />
                ) : (
                  <span aria-hidden="true" className="size-14 shrink-0 rounded-full bg-slate-200" />
                )}
                <div className="min-w-0">
                  <p className="text-[16px] font-semibold text-slate-900">{person.name}</p>
                  {person.bio && <p className="mt-1 whitespace-pre-wrap text-[14px] leading-[1.55] text-slate-600">{person.bio}</p>}
                </div>
              </li>
            ))}
          </ul>
        </section>
      )}

      {/* Payment plan */}
      {instalments.length > 0 && (
        <section className={clsx(shell, 'py-24')}>
          <Reveal className="relative flex flex-col gap-8 overflow-hidden rounded-[36px] px-6 py-10 sm:px-10 lg:flex-row lg:items-center lg:gap-10 lg:px-14 lg:py-12">
            <img src={publicAssetUrl('/website/programs/advisor-bg.jpg')} alt="" loading="lazy" className="pointer-events-none absolute inset-0 size-full object-cover" />
            <div className="relative flex flex-col gap-2.5 lg:w-[420px] lg:shrink-0">
              <h2 className="text-[36px] font-light tracking-[-0.02em] text-white sm:text-[44px]">Pay in four parts</h2>
              <p className="max-w-[400px] text-[16px] leading-[1.55] text-white/80">
                Miss a date and you get 7 days of grace before course access pauses. Your work is never deleted.
              </p>
            </div>
            <div className="relative grid flex-1 grid-cols-2 gap-3 md:grid-cols-4">
              {instalments.map((item, i) => (
                <div
                  key={i}
                  className={clsx(
                    'flex min-w-0 flex-col gap-1 rounded-[22px] p-[18px] transition-transform duration-300 hover:-translate-y-1',
                    i === 0 ? 'bg-white/95' : 'bg-white/[0.12] backdrop-blur-sm'
                  )}
                >
                  <span className={clsx('truncate text-[20px] font-bold sm:text-[22px]', i === 0 ? 'text-slate-900' : 'text-white')}>{item.amount}</span>
                  <span className={clsx('font-portal-mono text-[12px] font-medium', i === 0 ? 'text-slate-600' : 'text-blue-100')}>{item.when}</span>
                </div>
              ))}
            </div>
          </Reveal>
        </section>
      )}
    </div>
  )
}
