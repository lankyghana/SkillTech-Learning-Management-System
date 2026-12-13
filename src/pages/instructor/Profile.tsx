import { useEffect, useState, type FormEvent } from 'react'
import { apiErrorMessages } from '@/lib/apiError'
import apiClient from '@/services/apiClient'
import { useAuthStore } from '@/store/authStore'
import type { User } from '@/types'
import { card, cardTitle, field, primaryButton } from '@/pages/instructor/course/styles'

// The instructor's own profile (#77). Students see the name, photo and bio on the courses the
// instructor teaches; the phone number and email are never shown to them. The server accepts only
// full_name, phone, bio and the photo here. Email, role and account status are read-only, and
// course assignments are managed by administrators.

const MIN_PASSWORD_LENGTH = 8
type Notice = { tone: 'success' | 'error'; lines: string[] } | null

const passwordProblem = (current: string, next: string, confirmation: string): string | null => {
  if (!current) return 'Enter your current password.'
  if (next.length < MIN_PASSWORD_LENGTH) return `Your new password must be at least ${MIN_PASSWORD_LENGTH} characters.`
  if (!/[A-Za-z]/.test(next) || !/\d/.test(next)) return 'Your new password must contain a letter and a number.'
  if (next !== confirmation) return 'The new passwords do not match.'
  if (next === current) return 'Choose a new password that is different from your current one.'
  return null
}

const Message = ({ notice }: { notice: Notice }) =>
  notice ? (
    <div role={notice.tone === 'error' ? 'alert' : 'status'} className={notice.tone === 'error' ? 'text-red-700' : 'text-green-700'}>
      {notice.lines.map((line) => <p key={line}>{line}</p>)}
    </div>
  ) : null

export const Profile = () => {
  const { user, setUser } = useAuthStore()
  const [fullName, setFullName] = useState(user?.full_name || user?.name || '')
  const [phone, setPhone] = useState(user?.phone ?? '')
  const [bio, setBio] = useState(user?.bio ?? '')
  const [photo, setPhoto] = useState<File | null>(null)
  const [preview, setPreview] = useState<string | null>(user?.avatar_url ?? null)
  const [removePhoto, setRemovePhoto] = useState(false)
  const [saving, setSaving] = useState(false)
  const [profileNotice, setProfileNotice] = useState<Notice>(null)

  const [current, setCurrent] = useState('')
  const [next, setNext] = useState('')
  const [confirmation, setConfirmation] = useState('')
  const [changing, setChanging] = useState(false)
  const [passwordNotice, setPasswordNotice] = useState<Notice>(null)

  useEffect(() => {
    setFullName(user?.full_name || user?.name || '')
    setPhone(user?.phone ?? '')
    setBio(user?.bio ?? '')
    setPreview(user?.avatar_url ?? null)
  }, [user])

  // Release the temporary preview of a picked photo.
  useEffect(() => {
    if (!preview?.startsWith('blob:')) return
    return () => URL.revokeObjectURL(preview)
  }, [preview])

  const saveProfile = async (event: FormEvent) => {
    event.preventDefault()
    setSaving(true)
    setProfileNotice(null)
    try {
      const body = new FormData()
      body.append('full_name', fullName.trim())
      body.append('phone', phone.trim())
      body.append('bio', bio)
      if (removePhoto) body.append('remove_avatar', 'true')
      else if (photo) body.append('avatar', photo)

      const { data } = await apiClient.post('/api/user/profile', body, { headers: { 'Content-Type': 'multipart/form-data' } })
      if (data) setUser(data as User)
      setPhoto(null)
      setRemovePhoto(false)
      setProfileNotice({ tone: 'success', lines: ['Your profile has been saved.'] })
    } catch (failure) {
      setProfileNotice({ tone: 'error', lines: apiErrorMessages(failure, 'We couldn’t save your profile.') })
    } finally {
      setSaving(false)
    }
  }

  const changePassword = async (event: FormEvent) => {
    event.preventDefault()
    const problem = passwordProblem(current, next, confirmation)
    if (problem) {
      setPasswordNotice({ tone: 'error', lines: [problem] })
      return
    }

    setChanging(true)
    setPasswordNotice(null)
    try {
      await apiClient.post('/api/user/password', { current_password: current, password: next, password_confirmation: confirmation })
      setCurrent('')
      setNext('')
      setConfirmation('')
      setPasswordNotice({ tone: 'success', lines: ['Your password has been changed.'] })
    } catch (failure) {
      setPasswordNotice({ tone: 'error', lines: apiErrorMessages(failure, 'We couldn’t change your password.') })
    } finally {
      setChanging(false)
    }
  }

  return (
    <div className="max-w-3xl space-y-6 p-6">
      <h2 className="text-2xl font-bold">Profile</h2>

      <form onSubmit={saveProfile} className={`${card} space-y-4`} aria-label="Your details">
        <h3 className={cardTitle}>Your details</h3>
        <p className="text-sm text-slate-600">Students see your name, photo and bio on the courses you teach. Your phone number and email are not shown to them.</p>

        <div className="flex items-center gap-4">
          {preview ? <img src={preview} alt="Your photo" className="h-16 w-16 rounded-full object-cover" /> : <div className="h-16 w-16 rounded-full bg-slate-200" aria-hidden="true" />}
          <div className="space-y-1">
            <label htmlFor="instructor-photo" className="block text-sm font-medium">Photo</label>
            <input id="instructor-photo" type="file" accept="image/png,image/jpeg,image/webp" onChange={(event) => {
              const file = event.target.files?.[0]
              if (!file) return
              setPhoto(file)
              setRemovePhoto(false)
              setPreview(URL.createObjectURL(file))
            }} />
            {preview && <button type="button" className="text-sm text-primary" onClick={() => { setPhoto(null); setPreview(null); setRemovePhoto(true) }}>Remove photo</button>}
          </div>
        </div>

        <div>
          <label htmlFor="instructor-name" className="mb-1 block text-sm font-medium">Full name</label>
          <input id="instructor-name" className={field} value={fullName} onChange={(event) => setFullName(event.target.value)} required maxLength={255} />
        </div>
        <div>
          <label htmlFor="instructor-phone" className="mb-1 block text-sm font-medium">Phone</label>
          <input id="instructor-phone" className={field} value={phone} onChange={(event) => setPhone(event.target.value)} maxLength={30} />
        </div>
        <div>
          <label htmlFor="instructor-bio" className="mb-1 block text-sm font-medium">Bio shown to students</label>
          <textarea id="instructor-bio" className={field} rows={4} value={bio} onChange={(event) => setBio(event.target.value)} maxLength={2000} />
        </div>
        <dl className="grid gap-2 text-sm sm:grid-cols-3">
          <div><dt className="text-slate-600">Email</dt><dd className="font-medium">{user?.email ?? '—'}</dd></div>
          <div><dt className="text-slate-600">Role</dt><dd className="font-medium capitalize">{user?.role ?? '—'}</dd></div>
          <div><dt className="text-slate-600">Account</dt><dd className="font-medium capitalize">{user?.status ?? '—'}</dd></div>
        </dl>
        <p className="text-xs text-slate-600">Email, role and course assignments are set by an administrator.</p>

        <Message notice={profileNotice} />
        <button type="submit" className={primaryButton} disabled={saving || fullName.trim() === ''}>Save profile</button>
      </form>

      <form onSubmit={changePassword} className={`${card} space-y-4`} aria-label="Change password">
        <h3 className={cardTitle}>Change password</h3>
        <div>
          <label htmlFor="instructor-current-password" className="mb-1 block text-sm font-medium">Current password</label>
          <input id="instructor-current-password" type="password" autoComplete="current-password" className={field} value={current} onChange={(event) => setCurrent(event.target.value)} />
        </div>
        <div>
          <label htmlFor="instructor-new-password" className="mb-1 block text-sm font-medium">New password</label>
          <input id="instructor-new-password" type="password" autoComplete="new-password" className={field} value={next} onChange={(event) => setNext(event.target.value)} />
        </div>
        <div>
          <label htmlFor="instructor-confirm-password" className="mb-1 block text-sm font-medium">Confirm new password</label>
          <input id="instructor-confirm-password" type="password" autoComplete="new-password" className={field} value={confirmation} onChange={(event) => setConfirmation(event.target.value)} />
        </div>
        <Message notice={passwordNotice} />
        <button type="submit" className={primaryButton} disabled={changing}>Change password</button>
      </form>
    </div>
  )
}

export default Profile
