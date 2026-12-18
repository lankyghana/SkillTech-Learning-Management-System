import { useEffect, useMemo, useRef, useState } from 'react'
import { Link, useLocation, useNavigate } from 'react-router-dom'
import { Card } from '@/components/ui/Card'
import { Button } from '@/components/ui/Button'
import { QuoteSummary, type EnrollmentQuote } from '@/components/onboarding/QuoteSummary'
import { useDiscountCode } from '@/components/onboarding/useDiscountCode'
import { useAuthStore } from '@/store/authStore'
import { api } from '@/lib/api'
import { apiErrorMessage } from '@/lib/apiError'
import { durationText } from '@/lib/courseDuration'
import { richTextExcerpt } from '@/lib/richText'
import { formatCurrency } from '@/utils/format'
import { isValidUrl } from '@/utils/validation'
import axios from 'axios'

type EnrollableCourse = {
  id: string
  title: string
  short_description: string | null
  description: string | null
  duration_weeks: number
  duration_value?: number | null
  duration_unit?: string | null
  thumbnail_url: string | null
  price?: number | string | null
  currency?: string | null
  is_free?: boolean | null
}

const discountCodeOf = (err: unknown): { code: string; message: string } | null => {
  if (!axios.isAxiosError(err)) return null
  const data = err.response?.data as { code?: unknown; message?: unknown } | undefined
  return typeof data?.code === 'string' && data.code.startsWith('DISCOUNT_')
    ? { code: data.code, message: typeof data.message === 'string' ? data.message : 'This discount code cannot be used.' }
    : null
}

export const SelectCourse = () => {
  const navigate = useNavigate()
  const { token, enrollmentIntentId, setEnrollmentIntentId } = useAuthStore()
  const verificationEmailRequested = Boolean(
    (useLocation().state as { verificationEmailRequested?: boolean } | null)?.verificationEmailRequested
  )

  const selectedCardRef = useRef<HTMLDivElement | null>(null)
  // Set once a free enrolment succeeds, so clearing the intent is not mistaken for a lost one.
  const enrolledRef = useRef(false)

  const [courses, setCourses] = useState<EnrollableCourse[]>([])
  const [selectedCourseId, setSelectedCourseId] = useState<string | null>(null)
  const [quote, setQuote] = useState<EnrollmentQuote | null>(null)
  const [loading, setLoading] = useState(false)
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [pendingPaymentUrl, setPendingPaymentUrl] = useState<string | null>(null)
  const [pendingPaymentMessage, setPendingPaymentMessage] = useState<string | null>(null)
  const discount = useDiscountCode()
  const appliedCode = discount.applied

  const canContinue = useMemo(
    () => Boolean(selectedCourseId) && Boolean(enrollmentIntentId),
    [selectedCourseId, enrollmentIntentId]
  )

  const visibleCourses = useMemo(() => {
    if (!selectedCourseId) return courses
    return courses.filter((c) => c.id === selectedCourseId)
  }, [courses, selectedCourseId])

  const selectedCourse = useMemo(() => {
    if (!selectedCourseId) return null
    return courses.find((c) => c.id === selectedCourseId) || null
  }, [courses, selectedCourseId])

  useEffect(() => {
    if (token) {
      navigate('/dashboard', { replace: true })
      return
    }

    if (!enrollmentIntentId) {
      if (!enrolledRef.current) navigate('/register', { replace: true })
      return
    }

    let isMounted = true

    const load = async () => {
      try {
        setLoading(true)
        setError(null)

        const response = await api.get<unknown>(`/courses?enrollable=true`)
        const raw = response.data as unknown
        const list = Array.isArray(raw)
          ? (raw as EnrollableCourse[])
          : ((raw as { data?: unknown }).data as EnrollableCourse[] | undefined) ?? []

        if (isMounted) {
          setCourses(list)
        }
      } catch (err) {
        const msg = err instanceof Error ? err.message : String(err)
        if (isMounted) setError(msg || 'Failed to load courses')
      } finally {
        if (isMounted) setLoading(false)
      }
    }

    load()

    return () => {
      isMounted = false
    }
  }, [navigate, enrollmentIntentId, token])

  useEffect(() => {
    if (!selectedCourseId || !enrollmentIntentId) {
      setQuote(null)
      return
    }

    let isMounted = true

    const loadQuote = async () => {
      try {
        setError(null)
        const response = await api.post<EnrollmentQuote>(`/enrollment/quote`, {
          course_id: selectedCourseId,
          enrollment_intent_id: enrollmentIntentId,
          ...(appliedCode ? { discount_code: appliedCode } : {}),
        })
        if (isMounted) setQuote(response.data)
      } catch (err) {
        const refused = discountCodeOf(err)
        if (refused && appliedCode) {
          // The code is no longer good: show why and go back to the price without it.
          if (isMounted) discount.refuse(refused.message)
          return
        }
        if (isMounted) {
          const msg = err instanceof Error ? err.message : String(err)
          setError(msg || 'Failed to load pricing')
          setQuote(null)
        }
      }
    }

    loadQuote()

    return () => {
      isMounted = false
    }
    // `discount` is a new object each render; only its refuse() is read, when the quote is refused.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [selectedCourseId, enrollmentIntentId, appliedCode])

  useEffect(() => {
    if (!selectedCourseId) return
    const el = selectedCardRef.current
    if (!el) return
    el.scrollIntoView({ behavior: 'smooth', block: 'center' })
  }, [selectedCourseId])

  const selectCourse = (courseId: string) => {
    if (submitting) return
    if (selectedCourseId) return
    setSelectedCourseId(courseId)
  }

  const resetSelection = () => {
    if (submitting) return
    setSelectedCourseId(null)
    setQuote(null)
    setError(null)
    setPendingPaymentUrl(null)
    setPendingPaymentMessage(null)
    discount.reset()
  }

  const startPayment = async (courseId: string, paymentType: 'enrollment_fee' | 'full') => {
    if (!enrollmentIntentId) return
    if (!courseId) return

    try {
      setSubmitting(true)
      setError(null)
      setPendingPaymentUrl(null)
      setPendingPaymentMessage(null)

      const response = await api.post<{ authorization_url?: string; payment_url?: string }>(`/payments/initiate`, {
        course_id: courseId,
        enrollment_intent_id: enrollmentIntentId,
        payment_type: paymentType,
        // A code works on a full payment only; the server checks it again and works out the amount.
        ...(appliedCode && paymentType === 'full' ? { discount_code: appliedCode } : {}),
      })

      const url = response.data.authorization_url || response.data.payment_url
      if (!url || !isValidUrl(url)) throw new Error('Payment URL was not returned')

      window.location.href = url
    } catch (err) {
      const refused = discountCodeOf(err)
      if (refused) {
        discount.refuse(refused.message)
        return
      }

      if (axios.isAxiosError(err)) {
        const status = err.response?.status
        const data = err.response?.data as unknown

        if (
          status === 409 &&
          data &&
          typeof data === 'object' &&
          (data as { code?: unknown }).code === 'PENDING_PAYMENT_EXISTS'
        ) {
          const url =
            (data as { payment_url?: unknown }).payment_url ||
            (data as { authorization_url?: unknown }).authorization_url

          const message =
            (data as { message?: unknown }).message && typeof (data as { message?: unknown }).message === 'string'
              ? ((data as { message?: unknown }).message as string)
              : 'You already have a pending payment for this course.'

          setPendingPaymentMessage(message)

          if (typeof url === 'string' && isValidUrl(url)) {
            setPendingPaymentUrl(url)
            // Optional: auto-resume after a short delay.
            window.setTimeout(() => {
              window.location.href = url
            }, 1500)
          }

          return
        }
      }

      // The server's own explanation (a refusal, or the first invalid field), else what the browser said.
      setError(apiErrorMessage(err, err instanceof Error && err.message.trim() ? err.message : 'Unable to start payment'))
    } finally {
      setSubmitting(false)
    }
  }

  // A free course has no payment step: the server enrols the student directly.
  const enrolFree = async (courseId: string) => {
    if (!enrollmentIntentId || !courseId) return

    try {
      setSubmitting(true)
      setError(null)

      await api.post(`/enrollment/free`, {
        course_id: courseId,
        enrollment_intent_id: enrollmentIntentId,
        ...(appliedCode ? { discount_code: appliedCode } : {}),
      })

      // No session is created by enrolling (only a confirmed payment does that), and this student
      // has none yet. They are enrolled, so signing in now takes them straight to the course.
      enrolledRef.current = true
      navigate('/login', {
        replace: true,
        state: { notice: 'You are enrolled. Sign in to start learning.' },
      })
      setEnrollmentIntentId(null)
    } catch (err) {
      const refused = discountCodeOf(err)
      if (refused) {
        discount.refuse(refused.message)
        return
      }
      const data = axios.isAxiosError(err) ? (err.response?.data as { message?: unknown } | undefined) : undefined
      const message = typeof data?.message === 'string' && data.message.trim() ? data.message : null
      setError(message || (err instanceof Error && err.message) || 'Unable to enrol in this course')
    } finally {
      setSubmitting(false)
    }
  }

  return (
    <div className="container-custom space-y-4 py-4 md:space-y-10 md:py-12">
      <div className="rounded-[24px] border border-white/60 bg-white/90 px-4 py-4 shadow-shell md:rounded-[32px] md:px-8 md:py-10">
        <p className="pill bg-primary/10 text-primary">Enrollment</p>
        <h1 className="mt-2 text-2xl font-heading font-semibold text-text md:mt-4 md:text-4xl">Choose your course</h1>
        <p className="mt-1 text-sm text-text-soft md:mt-2 md:text-base">Select exactly one course to continue. Paid courses go to payment; free courses enrol straight away.</p>

        {verificationEmailRequested && (
          <p className="mt-2 text-sm text-text-soft">
            Look out for an email asking you to verify your address. You can pay first and verify later.{' '}
            <Link to="/verify-email" className="font-semibold text-primary hover:underline">
              Send it again
            </Link>
          </p>
        )}

        {selectedCourseId && (
          <button
            type="button"
            onClick={resetSelection}
            disabled={submitting}
            className="mt-4 inline-flex text-sm font-semibold text-primary hover:underline disabled:cursor-not-allowed disabled:opacity-60"
          >
            Change course
          </button>
        )}
      </div>

      {error && (
        <div className="rounded-2xl border border-red-200 bg-red-50/70 p-3 text-sm text-red-600">{error}</div>
      )}

      {pendingPaymentMessage && (
        <Card className="space-y-3 p-4">
          <div className="text-sm text-text">
            <div className="font-semibold">You have a pending payment for this course.</div>
            <div className="mt-1 text-text-soft">
              {pendingPaymentMessage}
            </div>
          </div>

          {pendingPaymentUrl ? (
            <Button className="w-full" onClick={() => (window.location.href = pendingPaymentUrl)}>
              Resume payment
            </Button>
          ) : (
            <Button
              className="w-full"
              onClick={() => {
                if (!selectedCourseId) return
                startPayment(selectedCourseId, 'enrollment_fee')
              }}
              isLoading={submitting}
              disabled={!selectedCourseId || submitting}
            >
              Try again
            </Button>
          )}

          <p className="text-xs text-text-soft">
            We won’t create a duplicate charge. This simply continues your existing checkout.
          </p>
        </Card>
      )}

      {loading ? (
        <div className="py-12 text-center">Loading courses...</div>
      ) : courses.length === 0 ? (
        <div className="py-12 text-center text-text-soft">No enrollable courses available right now.</div>
      ) : (
        <div
          className={`grid grid-cols-1 gap-3 transition-all duration-300 md:gap-6 md:grid-cols-2 lg:grid-cols-3 ${
            selectedCourseId ? 'lg:grid-cols-1' : ''
          }`}
        >
          {visibleCourses.map((course) => {
            const selected = course.id === selectedCourseId
            return (
              <div
                key={course.id}
                ref={selected ? selectedCardRef : undefined}
                className={`transition-all duration-300 ${selected ? 'scale-[1.01]' : ''}`}
              >
                <Card
                  className={`h-full p-3 md:p-5 ${
                    selected
                      ? '!border-primary shadow-shell'
                      : 'hover:shadow-shell'
                  }`}
                  onClick={() => selectCourse(course.id)}
                >
                  <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0">
                      <h3 className="text-base font-semibold text-text md:text-xl">{course.title}</h3>

                      <p className="mt-0.5 hidden text-sm text-text-soft md:block line-clamp-1">
                        {course.short_description || richTextExcerpt(course.description)}
                      </p>

                      <div className="mt-1 flex items-center gap-3 text-xs text-text-soft md:mt-2 md:text-sm">
                        <span>{durationText(course.duration_value, course.duration_unit, course.duration_weeks) ?? 'Length to be confirmed'}</span>
                          {course.is_free ? (
                            <span className="font-medium text-green-700">Free</span>
                          ) : course.price === null || course.price === undefined ? (
                            <span>Pricing shown at checkout</span>
                          ) : (
                            <span className="font-medium text-text">
                              {formatCurrency(Number(course.price), course.currency ?? undefined)}
                            </span>
                          )}
                      </div>
                    </div>

                    <div className="flex-shrink-0">
                      {selected ? (
                        <Button type="button" size="sm" disabled>
                          Selected
                        </Button>
                      ) : (
                        <Button
                          type="button"
                          size="sm"
                          onClick={(e) => {
                            e.stopPropagation()
                            selectCourse(course.id)
                          }}
                          disabled={Boolean(selectedCourseId) || submitting}
                        >
                          Select
                        </Button>
                      )}
                    </div>
                  </div>
                </Card>
              </div>
            )
          })}
        </div>
      )}

      {selectedCourse && (
        <div className="sticky bottom-0 z-10 -mx-4 px-4 pb-4 md:static md:mx-0 md:px-0 md:pb-0">
          <Card className="space-y-3 p-4">
            {quote?.is_free ? (
              <>
                <p className="text-sm text-text-soft">
                  This course is free. You will not be asked to pay.
                </p>
                <Button
                  className="w-full"
                  onClick={() => enrolFree(selectedCourse.id)}
                  disabled={!canContinue}
                  isLoading={submitting}
                >
                  Enrol for free
                </Button>
              </>
            ) : quote ? (
              <>
                <QuoteSummary
                  quote={quote}
                  code={{ input: discount.input, onInput: discount.setInput, onApply: discount.apply, onRemove: discount.remove, error: discount.error, disabled: submitting }}
                />

                {quote.discount?.covers_total ? (
                  <Button className="w-full" onClick={() => enrolFree(selectedCourse.id)} disabled={!canContinue} isLoading={submitting}>
                    Enrol now, nothing to pay
                  </Button>
                ) : (
                  <div className="flex flex-col gap-3">
                    {quote.discount ? (
                      <p className="text-xs text-text-soft">A discount code applies when you pay the full amount.</p>
                    ) : (
                      <Button
                        className="w-full"
                        onClick={() => startPayment(selectedCourse.id, 'enrollment_fee')}
                        disabled={!canContinue}
                        isLoading={submitting}
                      >
                        Pay enrollment fee
                      </Button>
                    )}
                    <Button
                      className="w-full"
                      variant="secondary"
                      onClick={() => startPayment(selectedCourse.id, 'full')}
                      disabled={!canContinue}
                      isLoading={submitting}
                    >
                      Pay full amount
                    </Button>
                  </div>
                )}
              </>
            ) : (
              <div className="flex items-center justify-between">
                <div className="text-sm text-text-soft">Fetching pricing…</div>
                <Button disabled isLoading className="w-auto">
                  Loading
                </Button>
              </div>
            )}
          </Card>
        </div>
      )}
    </div>
  )
}
