import { useEffect, useMemo, useState, type FormEvent, type ReactNode } from 'react'
import axios from 'axios'
import { Link } from 'react-router-dom'
import clsx from 'clsx'
import { format } from 'date-fns'
import { Camera, Lock } from 'lucide-react'
import { Button } from '@/components/ui/Button'
import { useAuthStore } from '@/store/authStore'
import type { User as AppUser } from '@/types'
import apiClient from '@/services/apiClient'
import { apiErrorMessage } from '@/lib/apiError'

// Student profile (issue #64), laid out after the Figma "Student / Profile" screen.
//
// What a student may change is decided by the server (UserProfileController@update accepts only
// full_name, phone, bio and the avatar). Email, role, account status and enrolment are shown
// read-only here and are never sent.
//
// Password changes call POST /api/user/password with current_password, password and
// password_confirmation. Items the platform does not store yet (preferred name, student ID,
// cohort, notification preferences) are shown as "coming soon".

type Notice = { tone: 'success' | 'error'; text: string } | null

const PASSWORD_ENDPOINT = '/api/user/password'
const MIN_PASSWORD_LENGTH = 8

const statusLabel = (status?: string) => {
  if (!status) return '—'
  return status.charAt(0).toUpperCase() + status.slice(1)
}

const joinedLabel = (createdAt?: string) => {
  if (!createdAt) return '—'
  const date = new Date(createdAt)
  return Number.isNaN(date.getTime()) ? '—' : format(date, 'd MMM yyyy')
}

const passwordProblem = (current: string, next: string, confirmation: string): string | null => {
  if (!current) return 'Enter your current password.'
  if (next.length < MIN_PASSWORD_LENGTH) return `Your new password must be at least ${MIN_PASSWORD_LENGTH} characters.`
  if (!/[A-Za-z]/.test(next) || !/\d/.test(next)) return 'Your new password must contain a letter and a number.'
  if (next !== confirmation) return 'The new passwords do not match.'
  if (next === current) return 'Choose a new password that is different from your current one.'
  return null
}

const SectionCard = ({ title, aside, children }: { title: string; aside?: ReactNode; children: ReactNode }) => (
  <section className="rounded-3xl bg-white px-6 py-[22px]" aria-label={title}>
    <div className="mb-4 flex items-center gap-3">
      <h2 className="text-lg font-bold text-slate-900">{title}</h2>
      <div className="flex-1" />
      {aside}
    </div>
    {children}
  </section>
)

const ComingSoon = () => (
  <span className="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-700">Coming soon</span>
)

const fieldClasses =
  'w-full rounded-[14px] border border-slate-300 bg-slate-50 px-3.5 py-3 text-[15px] text-slate-900 placeholder:text-slate-500 focus:border-primary focus:bg-white focus:outline-none focus:ring-4 focus:ring-primary/10 disabled:cursor-not-allowed disabled:bg-slate-100 disabled:text-slate-500'

const Field = ({ id, label, hint, children }: { id: string; label: string; hint?: ReactNode; children: ReactNode }) => (
  <div className="flex min-w-0 flex-1 flex-col gap-2">
    <label htmlFor={id} className="text-[13px] font-semibold text-slate-900">
      {label}
    </label>
    {children}
    {hint ? <p className="text-xs text-slate-600">{hint}</p> : null}
  </div>
)

const DetailRow = ({ label, children }: { label: string; children: ReactNode }) => (
  <div className="flex items-center gap-3 border-t border-slate-200 py-[11px] text-[13px]">
    <span className="text-slate-600">{label}</span>
    <span className="flex-1" />
    <span className="text-right font-semibold text-slate-900">{children}</span>
  </div>
)

const NoticeText = ({ notice }: { notice: Notice }) =>
  notice ? (
    <p
      role={notice.tone === 'error' ? 'alert' : 'status'}
      className={clsx('text-sm', notice.tone === 'error' ? 'text-red-700' : 'text-emerald-700')}
    >
      {notice.text}
    </p>
  ) : null

const NOTIFICATION_OPTIONS = [
  { title: 'Assignment reminders', detail: 'A day before anything is due' },
  { title: 'Payment reminders', detail: '7 days and 1 day before an installment' },
  { title: 'Grades and feedback', detail: 'When an instructor releases marks' },
  { title: 'Weekly summary', detail: 'Every Monday, 08:00' },
]

const NotificationsCard = () => (
  <SectionCard title="Notifications" aside={<ComingSoon />}>
    <ul>
      {NOTIFICATION_OPTIONS.map((option) => (
        <li key={option.title} className="flex items-center gap-3 border-t border-slate-200 py-3">
          <div className="min-w-0 flex-1">
            <p className="text-sm font-semibold text-slate-900">{option.title}</p>
            <p className="text-xs text-slate-600">{option.detail}</p>
          </div>
          <button
            type="button"
            role="switch"
            aria-checked={false}
            aria-label={`${option.title} (coming soon)`}
            disabled
            className="relative h-[26px] w-11 shrink-0 cursor-not-allowed rounded-full bg-slate-300 opacity-70"
          >
            <span className="absolute left-[3px] top-[3px] h-5 w-5 rounded-full bg-white shadow" />
          </button>
        </li>
      ))}
    </ul>
  </SectionCard>
)

type ProfileSummaryCardProps = {
  user: AppUser | null
  displayName: string
  avatarPreview: string | null
  programmes: string | null
  onPickAvatar: (file?: File) => void
  onRemoveAvatar: () => void
}

const ProfileSummaryCard = ({ user, displayName, avatarPreview, programmes, onPickAvatar, onRemoveAvatar }: ProfileSummaryCardProps) => {
  const initials = useMemo(
    () =>
      displayName
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part.charAt(0).toUpperCase())
        .join('') || 'S',
    [displayName]
  )

  return (
    <section aria-label="Profile summary" className="flex flex-col items-center gap-2 rounded-3xl bg-white px-6 py-7">
      <div className="relative">
        <div className="h-28 w-28 overflow-hidden rounded-full bg-sky-200">
          {avatarPreview ? (
            <img src={avatarPreview} alt="Your profile photo" className="h-full w-full object-cover" />
          ) : (
            <div className="flex h-full w-full items-center justify-center text-3xl font-bold text-blue-950" aria-hidden="true">
              {initials}
            </div>
          )}
        </div>
        <label
          htmlFor="profile-avatar"
          className="absolute left-[78px] top-[78px] flex h-9 w-9 cursor-pointer items-center justify-center rounded-full border-[3px] border-white bg-blue-950 text-white transition hover:bg-blue-900 focus-within:ring-4 focus-within:ring-primary/30"
          title="Change photo"
        >
          <Camera className="h-4 w-4" aria-hidden="true" />
          <span className="sr-only">Change photo</span>
          <input
            id="profile-avatar"
            name="avatar"
            type="file"
            accept="image/png,image/jpeg,image/webp"
            className="sr-only"
            onChange={(e) => onPickAvatar(e.target.files?.[0])}
          />
        </label>
      </div>
      {avatarPreview ? (
        <button type="button" onClick={onRemoveAvatar} className="text-xs font-medium text-red-600 hover:underline">
          Remove photo
        </button>
      ) : null}

      <p className="mt-1.5 text-center text-2xl font-bold tracking-tight text-slate-900">{displayName}</p>
      <p className="break-all text-center text-[13px] text-slate-600">{user?.email}</p>

      <div className="flex flex-wrap justify-center gap-1.5 pt-1.5">
        <span className="rounded-full bg-blue-50 px-2.5 py-1 text-xs font-medium text-primary">Student</span>
        <span className="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-500" title="Cohorts are coming soon">
          Cohort · coming soon
        </span>
      </div>

      <div className="w-full pt-3.5">
        <DetailRow label="Student ID">
          <span className="font-medium text-slate-500">Coming soon</span>
        </DetailRow>
        <DetailRow label="Programme">{programmes ?? '…'}</DetailRow>
        <DetailRow label="Joined">{joinedLabel(user?.created_at)}</DetailRow>
        <DetailRow label="Account">{statusLabel(user?.status)}</DetailRow>
      </div>
    </section>
  )
}

export const ProfileSettings = () => {
  const { user: appUser, setUser: setAppUser } = useAuthStore()

  // Older accounts only have `name`; the server keeps both in sync once the profile is saved.
  const [fullName, setFullName] = useState(appUser?.full_name || appUser?.name || '')
  const [phone, setPhone] = useState(appUser?.phone ?? '')
  const [bio, setBio] = useState(appUser?.bio ?? '')
  const [avatarFile, setAvatarFile] = useState<File | null>(null)
  const [avatarPreview, setAvatarPreview] = useState<string | null>(appUser?.avatar_url ?? null)
  const [removeAvatar, setRemoveAvatar] = useState(false)
  const [saving, setSaving] = useState(false)
  const [profileNotice, setProfileNotice] = useState<Notice>(null)

  const [currentPassword, setCurrentPassword] = useState('')
  const [newPassword, setNewPassword] = useState('')
  const [confirmPassword, setConfirmPassword] = useState('')
  const [changingPassword, setChangingPassword] = useState(false)
  const [passwordNotice, setPasswordNotice] = useState<Notice>(null)

  const [programmes, setProgrammes] = useState<string | null>(null)

  useEffect(() => {
    setFullName(appUser?.full_name || appUser?.name || '')
    setPhone(appUser?.phone ?? '')
    setBio(appUser?.bio ?? '')
    setAvatarPreview(appUser?.avatar_url ?? null)
  }, [appUser])

  // The programme row lists the courses the student is enrolled in.
  useEffect(() => {
    if (!appUser) return
    let cancelled = false
    apiClient
      .get<{ title: string }[]>('/api/student/courses')
      .then(({ data }) => {
        if (!cancelled) setProgrammes(data.length ? data.map((c) => c.title).join(', ') : 'Not enrolled yet')
      })
      .catch(() => {
        if (!cancelled) setProgrammes('—')
      })
    return () => {
      cancelled = true
    }
  }, [appUser])

  // Release the temporary preview URL of a picked photo.
  useEffect(() => {
    if (!avatarPreview?.startsWith('blob:')) return
    return () => URL.revokeObjectURL(avatarPreview)
  }, [avatarPreview])

  const displayName = appUser?.full_name || appUser?.name || 'Student'

  const saveProfile = async () => {
    setSaving(true)
    setProfileNotice(null)
    try {
      const formData = new FormData()
      formData.append('full_name', fullName.trim())
      formData.append('phone', phone.trim())
      formData.append('bio', bio)
      if (removeAvatar) {
        formData.append('remove_avatar', 'true')
      } else if (avatarFile) {
        formData.append('avatar', avatarFile)
      }

      const { data: updated } = await apiClient.post('/api/user/profile', formData, {
        headers: { 'Content-Type': 'multipart/form-data' },
      })

      if (updated) setAppUser(updated as AppUser)
      setAvatarFile(null)
      setRemoveAvatar(false)
      setProfileNotice({ tone: 'success', text: 'Your profile has been saved.' })
    } catch (err) {
      setProfileNotice({ tone: 'error', text: apiErrorMessage(err, 'We couldn’t save your profile. Please try again.') })
    } finally {
      setSaving(false)
    }
  }

  const changePassword = async (event: FormEvent) => {
    event.preventDefault()
    const problem = passwordProblem(currentPassword, newPassword, confirmPassword)
    if (problem) {
      setPasswordNotice({ tone: 'error', text: problem })
      return
    }

    setChangingPassword(true)
    setPasswordNotice(null)
    try {
      await apiClient.post(PASSWORD_ENDPOINT, {
        current_password: currentPassword,
        password: newPassword,
        password_confirmation: confirmPassword,
      })
      setCurrentPassword('')
      setNewPassword('')
      setConfirmPassword('')
      setPasswordNotice({ tone: 'success', text: 'Your password has been changed.' })
    } catch (err) {
      const status = axios.isAxiosError(err) ? err.response?.status : undefined
      const text =
        status === 404 || status === 405
          ? 'Password changes aren’t available yet. Please try again later.'
          : apiErrorMessage(err, 'We couldn’t change your password. Please try again.')
      setPasswordNotice({ tone: 'error', text })
    } finally {
      setChangingPassword(false)
    }
  }

  const pickAvatar = (file?: File) => {
    if (!file) return
    setAvatarFile(file)
    setRemoveAvatar(false)
    setAvatarPreview(URL.createObjectURL(file))
  }

  const clearAvatar = () => {
    setAvatarFile(null)
    setAvatarPreview(null)
    setRemoveAvatar(true)
  }

  return (
    <div>
      <div className="mb-6 flex flex-col gap-4 sm:flex-row sm:items-center">
        <div className="flex-1">
          <h1 className="text-4xl font-bold tracking-tight text-slate-900 sm:text-[44px] sm:leading-none">Profile</h1>
          <p className="mt-1.5 text-[15px] text-slate-600">Your details, password and notification settings.</p>
        </div>
        <div className="flex flex-col items-start gap-2 sm:items-end">
          <Button
            type="button"
            onClick={saveProfile}
            isLoading={saving}
            className="!h-auto !rounded-full !bg-blue-950 !px-[22px] !py-[13px] !text-[15px] !shadow-none hover:!translate-y-0 hover:!bg-blue-900"
          >
            {saving ? 'Saving…' : 'Save changes'}
          </Button>
          <NoticeText notice={profileNotice} />
        </div>
      </div>

      <div className="grid gap-4 lg:grid-cols-[330px_minmax(0,1fr)] lg:items-start">
        <ProfileSummaryCard
          user={appUser}
          displayName={displayName}
          avatarPreview={avatarPreview}
          programmes={programmes}
          onPickAvatar={pickAvatar}
          onRemoveAvatar={clearAvatar}
        />

        <div className="flex min-w-0 flex-col gap-4">
          {/* Personal details */}
          <SectionCard title="Personal details">
            <div className="flex flex-col gap-4">
              <div className="flex flex-col gap-4 sm:flex-row">
                <Field id="profile-full-name" label="Full name">
                  <input
                    id="profile-full-name"
                    name="full_name"
                    autoComplete="name"
                    className={fieldClasses}
                    value={fullName}
                    onChange={(e) => setFullName(e.target.value)}
                  />
                </Field>
                <Field id="profile-preferred-name" label="Preferred name" hint="Coming soon.">
                  <input id="profile-preferred-name" className={fieldClasses} disabled placeholder="Not available yet" />
                </Field>
              </div>

              <div className="flex flex-col gap-4 sm:flex-row">
                <Field
                  id="profile-email"
                  label="Email"
                  hint={
                    <>
                      Ask the admin team to change your email.
                      {appUser?.email_verified_at && ' This address is verified.'}
                      {appUser?.email_verified_at === null && (
                        <>
                          {' '}
                          This address is not verified yet.{' '}
                          <Link to="/verify-email" className="font-semibold text-primary hover:underline">
                            Verify it
                          </Link>
                        </>
                      )}
                    </>
                  }
                >
                  <div className="relative">
                    <input
                      id="profile-email"
                      type="email"
                      className={clsx(fieldClasses, 'pr-10')}
                      value={appUser?.email ?? ''}
                      readOnly
                      disabled
                    />
                    <Lock className="pointer-events-none absolute right-3.5 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-500" aria-hidden="true" />
                  </div>
                </Field>
                <Field id="profile-phone" label="Phone">
                  <input
                    id="profile-phone"
                    name="phone"
                    type="tel"
                    autoComplete="tel"
                    className={clsx(fieldClasses, 'font-mono')}
                    value={phone}
                    onChange={(e) => setPhone(e.target.value)}
                    placeholder="+233 24 000 0000"
                    maxLength={30}
                  />
                </Field>
              </div>

              <Field id="profile-bio" label="Bio">
                <textarea
                  id="profile-bio"
                  name="bio"
                  rows={3}
                  className={fieldClasses}
                  value={bio}
                  onChange={(e) => setBio(e.target.value)}
                  maxLength={2000}
                  placeholder="A line or two your instructors will see."
                />
              </Field>
            </div>
          </SectionCard>

          {/* Password */}
          <SectionCard title="Password">
            <form onSubmit={changePassword} noValidate className="flex flex-col gap-4">
              <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3 [&>*:first-child]:sm:col-span-2 [&>*:first-child]:xl:col-span-1">
                <Field id="profile-current-password" label="Current password">
                  <input
                    id="profile-current-password"
                    type="password"
                    autoComplete="current-password"
                    className={fieldClasses}
                    value={currentPassword}
                    onChange={(e) => setCurrentPassword(e.target.value)}
                  />
                </Field>
                <Field id="profile-new-password" label="New password">
                  <input
                    id="profile-new-password"
                    type="password"
                    autoComplete="new-password"
                    className={fieldClasses}
                    value={newPassword}
                    onChange={(e) => setNewPassword(e.target.value)}
                    placeholder={`At least ${MIN_PASSWORD_LENGTH} characters`}
                  />
                </Field>
                <Field id="profile-confirm-password" label="Confirm new password">
                  <input
                    id="profile-confirm-password"
                    type="password"
                    autoComplete="new-password"
                    className={fieldClasses}
                    value={confirmPassword}
                    onChange={(e) => setConfirmPassword(e.target.value)}
                    placeholder="Repeat new password"
                  />
                </Field>
              </div>
              <div className="flex flex-wrap items-center gap-3">
                <Button
                  type="submit"
                  variant="outline"
                  isLoading={changingPassword}
                  className="!h-auto !rounded-full !border-slate-300 !px-[22px] !py-[13px] !text-[15px] !text-slate-900 hover:!translate-y-0 hover:!bg-slate-50"
                >
                  Change password
                </Button>
                <p className="text-xs text-slate-600">Use a letter and a number. You will stay signed in on this device.</p>
              </div>
              <NoticeText notice={passwordNotice} />
            </form>
          </SectionCard>

          <NotificationsCard />
        </div>
      </div>
    </div>
  )
}
