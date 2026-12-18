import { useEffect, useState } from 'react'
import { useNavigate, useParams } from 'react-router-dom'
import { useAuthStore } from '@/store/authStore';
import apiClient from '@/services/apiClient';
// Database types intentionally not used here; admin UI uses pragmatic casts to avoid typing friction
import AdminPageHeader from '@/components/admin/AdminPageHeader'
import { Card } from '@/components/ui/Card'
import { Input } from '@/components/ui/Input'
import { Button } from '@/components/ui/Button'
import { RichTextEditor } from '@/components/ui/RichTextEditor'
import { isRichTextEmpty } from '@/lib/richText'
import axios from 'axios'
import { usePlatformStore } from '@/store/platformStore'




const formatError = (err: unknown) => {
  if (axios.isAxiosError(err)) {
    const data = err.response?.data as unknown

    if (data && typeof data === 'object') {
      const maybeErrors = (data as { errors?: unknown }).errors
      if (maybeErrors && typeof maybeErrors === 'object') {
        const errorsObj = maybeErrors as Record<string, unknown>
        const firstKey = Object.keys(errorsObj)[0]
        const firstVal = firstKey ? errorsObj[firstKey] : undefined
        if (Array.isArray(firstVal) && typeof firstVal[0] === 'string') return firstVal[0]
        if (typeof firstVal === 'string') return firstVal
      }

      const maybeMessage = (data as { message?: unknown }).message
      if (typeof maybeMessage === 'string' && maybeMessage.trim().length > 0) {
        return maybeMessage
      }
    }

    return err.message
  }

  if (err && typeof err === 'object') {
    const withMessage = err as { message?: unknown }
    if (typeof withMessage.message === 'string' && withMessage.message.trim().length > 0) {
      return withMessage.message
    }
    try {
      return JSON.stringify(err)
    } catch (jsonErr) {
      console.error('Failed to stringify error', jsonErr)
    }
  }
  return typeof err === 'string' ? err : String(err ?? 'Unknown error')
}

const toDatetimeLocalValue = (iso: string | null | undefined): string => {
  if (!iso) return ''
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) return ''
  const pad = (n: number) => String(n).padStart(2, '0')
  const yyyy = d.getFullYear()
  const mm = pad(d.getMonth() + 1)
  const dd = pad(d.getDate())
  const hh = pad(d.getHours())
  const min = pad(d.getMinutes())
  return `${yyyy}-${mm}-${dd}T${hh}:${min}`
}

export const CreateEditCourse = () => {
  const { id } = useParams()
  const navigate = useNavigate()
  const { user } = useAuthStore()
  const platformCurrency = usePlatformStore((s) => s.currency)
  const supportedCurrencies = usePlatformStore((s) => s.supportedCurrencies)
  const currencyOptions = supportedCurrencies.length ? supportedCurrencies : (platformCurrency ? [platformCurrency] : [])
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [title, setTitle] = useState('')
  const [shortDescription, setShortDescription] = useState('')
  const [description, setDescription] = useState('')
  const [price, setPrice] = useState<number>(0)
  const [isFree, setIsFree] = useState(false)
  const [currency, setCurrency] = useState('')
  const [maxStudents, setMaxStudents] = useState<number | ''>('')
  const [status, setStatus] = useState<'draft'|'published'|'archived'>('draft')
  const [startDate, setStartDate] = useState('')
  const [thumbnailFile, setThumbnailFile] = useState<File | null>(null)

  useEffect(() => {
    if (!user) {
      navigate('/login')
    }
  }, [user, navigate])

  useEffect(() => {
    let mounted = true
    if (id) {
      setLoading(true)
      ;(async () => {
        try {
          const { data } = await apiClient.get(`/api/admin/courses/${id}`)
          if (!mounted) return
          const course = data
          setTitle(course.title || '')
          setShortDescription(course.short_description || '')
          setDescription(course.description || '')
          setPrice(Number(course.price || 0))
          setIsFree(Boolean(course.is_free))
          setCurrency(String(course.currency || '').toUpperCase().trim() || platformCurrency)
          setMaxStudents(course.max_students ?? '')
          setStatus(course.status || 'draft')
          setStartDate(toDatetimeLocalValue(course.start_date))
        } catch (e: unknown) {
          console.error('Failed to load course', e)
          setError(formatError(e))
        } finally {
          setLoading(false)
        }
      })()
    }
    return () => { mounted = false }
  }, [id, platformCurrency])

  useEffect(() => {
    if (!id) {
      if (platformCurrency) setCurrency(platformCurrency)
    }
  }, [id, platformCurrency])

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault()
    setLoading(true)
    setError(null)

    if (!user) {
      setError('Please sign in to manage courses.')
      navigate('/login')
      setLoading(false)
      return
    }

    if (isRichTextEmpty(description)) {
      setError('Add a description before saving.')
      setLoading(false)
      return
    }

    try {
      const formData = new FormData()
      formData.append('title', title)
      formData.append('description', description)
      formData.append('short_description', shortDescription || '')
      formData.append('instructor_id', user.id)
      formData.append('price', isFree ? '0' : String(price || 0))
      formData.append('is_free', isFree ? '1' : '0')
      if (currency) {
        formData.append('currency', currency)
      }
      formData.append('status', status)
      if (startDate) {
        formData.append('start_date', new Date(startDate).toISOString())
      }
      if (maxStudents) {
        formData.append('max_students', String(maxStudents))
      }
      if (thumbnailFile) {
        formData.append('thumbnail', thumbnailFile)
      }

      if (id) {
        // Use POST with method spoofing for file uploads on update
        formData.append('_method', 'PUT')
        await apiClient.post(`/api/courses/${id}`, formData, {
          headers: { 'Content-Type': 'multipart/form-data' },
        })
      } else {
        await apiClient.post('/api/courses', formData, {
          headers: { 'Content-Type': 'multipart/form-data' },
        })
      }
      navigate('/admin/courses')
    } catch (e: unknown) {
      console.error('Failed to save course', e)
      setError(formatError(e))
    } finally {
      setLoading(false)
    }
  }

  return (
    <div>
      <AdminPageHeader
        title={id ? 'Update course' : 'Launch new course'}
        subtitle="Share cohort details, pricing, and visuals in one pass."
        actions={(
          <Button variant="ghost" onClick={() => navigate(-1)}>Back</Button>
        )}
      />

      {error && <Card className="mb-4 border-red-200 text-red-600">{error}</Card>}

      <Card className="max-w-3xl p-6">
        <form onSubmit={handleSubmit} className="space-y-6">
          <div className="grid gap-4 md:grid-cols-2">
            <Input label="Title" value={title} onChange={(e) => setTitle(e.target.value)} required />
            <Input label="Short description" value={shortDescription} onChange={(e) => setShortDescription(e.target.value)} />
          </div>
          <div>
            <span id="course-description-label" className="block text-sm font-medium text-text mb-1">Description</span>
            <RichTextEditor id="course-description" label="Description" value={description} onChange={setDescription} />
          </div>
          <div className="grid gap-4 md:grid-cols-3">
            <div className="space-y-2">
              <Input
                label="Price"
                type="number"
                value={isFree ? 0 : price}
                onChange={(e) => setPrice(Number(e.target.value))}
                disabled={isFree}
              />
              <label className="flex items-start gap-2 text-sm text-text">
                <input
                  type="checkbox"
                  name="is_free"
                  checked={isFree}
                  onChange={(e) => {
                    setIsFree(e.target.checked)
                    if (e.target.checked) setPrice(0)
                  }}
                  className="mt-1"
                />
                <span>
                  Free course
                  <span className="block text-xs text-text-soft">
                    Students enrol without a payment page. A price of 0 alone does not make a course free.
                  </span>
                </span>
              </label>
            </div>
            <Input
              label="Start date"
              type="datetime-local"
              value={startDate}
              onChange={(e) => setStartDate(e.target.value)}
              required
              helperText="Required. Saved as UTC; students will be blocked until start."
            />
            <div>
              <label htmlFor="course-currency" className="block text-sm font-medium text-text mb-1">Currency</label>
              <select
                id="course-currency"
                name="currency"
                value={currency}
                onChange={(e) => setCurrency(e.target.value)}
                className="w-full rounded-2xl border border-slate-200 bg-white/70 px-4 py-2 text-sm text-text focus:border-primary focus:outline-none"
              >
                {currencyOptions.map((code) => {
                  const label = typeof Intl !== 'undefined' && 'DisplayNames' in Intl
                    ? (new (Intl as unknown as { DisplayNames: typeof Intl.DisplayNames }).DisplayNames([navigator.language], { type: 'currency' }).of(code) || code)
                    : code
                  return (
                    <option key={code} value={code}>
                      {label} ({code})
                    </option>
                  )
                })}
              </select>
            </div>
          </div>
          <div className="grid gap-4 md:grid-cols-2">
            <Input
              label="Max students (optional)"
              type="number"
              value={maxStudents === '' ? '' : String(maxStudents)}
              onChange={(e) => setMaxStudents(e.target.value ? Number(e.target.value) : '')}
            />
          </div>
          <div className="grid gap-4 md:grid-cols-2">
            <div>
              <label htmlFor="course-status" className="block text-sm font-medium text-text mb-1">Status</label>
              <select
                id="course-status"
                name="status"
                value={status}
                onChange={(e) => setStatus(e.target.value as 'draft'|'published'|'archived')}
                className="w-full rounded-2xl border border-slate-200 bg-white/70 px-4 py-2 text-sm text-text focus:border-primary focus:outline-none"
              >
                <option value="draft">Draft</option>
                <option value="published">Published</option>
                <option value="archived">Archived</option>
              </select>
            </div>
            <div>
              <label htmlFor="course-thumbnail" className="block text-sm font-medium text-text mb-1">Thumbnail</label>
              <input
                id="course-thumbnail"
                name="thumbnail"
                type="file"
                accept="image/*"
                onChange={(e) => setThumbnailFile(e.target.files ? e.target.files[0] : null)}
                className="block w-full rounded-2xl border border-dashed border-slate-300 bg-white/70 px-4 py-3 text-sm"
              />
              <p className="mt-1 text-xs text-text-light">Use 1200x600px JPG or PNG.</p>
            </div>
          </div>

          <div className="flex flex-wrap gap-3">
            <Button type="submit" isLoading={loading}>{loading ? 'Saving…' : 'Save course'}</Button>
            <Button type="button" variant="ghost" onClick={() => navigate('/admin')}>Cancel</Button>
          </div>
        </form>
      </Card>
    </div>
  )
}


