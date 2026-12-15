import { FormEvent, useState } from 'react'
import { Link } from 'react-router-dom'
import { AdminErrorNotice } from '@/components/admin/AdminErrorNotice'
import AdminPageHeader from '@/components/admin/AdminPageHeader'
import { adminButton } from '@/components/admin/adminButtonStyles'
import { useAdminQuery } from '@/hooks/useAdminQuery'
import { apiErrorMessages } from '@/lib/apiError'
import { getPlatformSettings, updatePlatformSettings } from '@/services/adminApi'
import type { PlatformSettings as Settings, PlatformSettingsInput } from '@/types/adminApi'

// Platform settings (#185): the few settings the server lets an administrator change from the
// dashboard (an allow-list: name, support contacts, the default grace period for a new installment
// plan). Payment credentials, the currency and the enrolment fee are not here; they stay on the
// payment gateway page, and this page only shows where they stand.

const inputStyles = 'h-11 w-full rounded-full border border-slate-300 bg-white px-4 text-sm text-text focus:outline-none focus:ring-2 focus:ring-primary'
const cardStyles = 'rounded-[28px] bg-white p-6'

const SettingsForm = ({ settings, onSaved }: { settings: Settings; onSaved: (message: string) => void }) => {
  const [name, setName] = useState(settings.general.platform_name ?? '')
  const [email, setEmail] = useState(settings.general.support_email ?? '')
  const [phone, setPhone] = useState(settings.general.support_phone ?? '')
  const [grace, setGrace] = useState(String(settings.payment.default_installment_grace_days))
  const [busy, setBusy] = useState(false)
  const [errors, setErrors] = useState<string[]>([])

  const save = async (event: FormEvent) => {
    event.preventDefault()
    if (busy) return

    // Only what changed is sent; an emptied field is sent as null, which clears it.
    const changes: PlatformSettingsInput = {}
    if (name.trim() !== (settings.general.platform_name ?? '')) changes.platform_name = name.trim() || null
    if (email.trim() !== (settings.general.support_email ?? '')) changes.support_email = email.trim() || null
    if (phone.trim() !== (settings.general.support_phone ?? '')) changes.support_phone = phone.trim() || null
    if (grace.trim() !== String(settings.payment.default_installment_grace_days)) changes.default_installment_grace_days = grace.trim() === '' ? null : Number(grace)

    if (Object.keys(changes).length === 0) {
      setErrors(['Nothing has changed.'])
      return
    }

    setBusy(true)
    setErrors([])
    try {
      await updatePlatformSettings(changes)
      onSaved('Settings saved.')
    } catch (error) {
      setErrors(apiErrorMessages(error, 'The settings were not saved.'))
      setBusy(false)
    }
  }

  return (
    <form onSubmit={save} noValidate className={`${cardStyles} space-y-5`} aria-label="Platform settings">
      <div>
        <h2 className="font-admin text-2xl font-bold text-text">General</h2>
        <p className="mt-1 text-sm text-text-soft">Saved on the platform and recorded in the audit log. The site does not show the name or support contacts to students yet.</p>
      </div>
      <div className="grid gap-4 sm:grid-cols-2">
        <div className="sm:col-span-2">
          <label htmlFor="setting-name" className="block text-sm font-semibold text-text">
            Platform name
          </label>
          <input id="setting-name" maxLength={100} value={name} onChange={(event) => setName(event.target.value)} className={`mt-1 ${inputStyles}`} />
        </div>
        <div>
          <label htmlFor="setting-email" className="block text-sm font-semibold text-text">
            Support email
          </label>
          <input id="setting-email" type="email" maxLength={191} value={email} onChange={(event) => setEmail(event.target.value)} className={`mt-1 ${inputStyles}`} />
        </div>
        <div>
          <label htmlFor="setting-phone" className="block text-sm font-semibold text-text">
            Support phone
          </label>
          <input id="setting-phone" maxLength={30} value={phone} onChange={(event) => setPhone(event.target.value)} className={`mt-1 ${inputStyles}`} />
        </div>
      </div>

      <div className="border-t border-slate-100 pt-5">
        <h2 className="font-admin text-2xl font-bold text-text">Payment</h2>
        <label htmlFor="setting-grace" className="mt-3 block text-sm font-semibold text-text">
          Default installment grace days
        </label>
        <p className="text-xs text-text-soft">Used for a new installment plan that does not set its own. An installment is overdue the day after its grace period ends. 0 to 90.</p>
        <input id="setting-grace" type="number" min={0} max={90} step={1} value={grace} onChange={(event) => setGrace(event.target.value)} className={`mt-1 max-w-[10rem] ${inputStyles}`} />
      </div>

      {errors.length > 0 && (
        <div role="alert" className="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
          {errors.map((message) => (
            <p key={message}>{message}</p>
          ))}
        </div>
      )}

      <div className="flex justify-end">
        <button type="submit" disabled={busy} className={adminButton('primary')}>
          {busy ? 'Saving…' : 'Save settings'}
        </button>
      </div>
    </form>
  )
}

const Row = ({ label, value }: { label: string; value: string }) => (
  <div className="flex justify-between gap-4">
    <dt className="text-text-soft">{label}</dt>
    <dd className="text-right font-semibold text-text">{value}</dd>
  </div>
)

export const PlatformSettings = () => {
  const [saved, setSaved] = useState('')
  const { state, retry, reload } = useAdminQuery((signal) => getPlatformSettings(signal), 'settings', "We couldn't load the settings. Check your connection and try again.")

  return (
    <div className="font-admin">
      <AdminPageHeader title="Settings" subtitle="Platform details an administrator may change. Payment keys, currency and the enrolment fee are on the payment gateway page." />

      {saved && (
        <div role="status" className="mb-4 rounded-[20px] bg-blue-50 px-5 py-3 text-sm text-blue-800">
          {saved}
        </div>
      )}

      {state.status === 'error' ? (
        <AdminErrorNotice message={state.message} onRetry={retry} />
      ) : state.status !== 'ready' ? (
        <p aria-busy="true" className="py-10 text-center text-sm text-text-soft">
          Loading settings…
        </p>
      ) : (
        <div className="grid gap-4 lg:grid-cols-[minmax(0,1.6fr)_minmax(0,1fr)]">
          {/* Keyed by what was last saved, so the form starts from the server's values again after a save. */}
          <SettingsForm
            key={JSON.stringify(state.data.general) + state.data.payment.default_installment_grace_days}
            settings={state.data}
            onSaved={(message) => {
              setSaved(message)
              reload()
            }}
          />

          <section aria-labelledby="settings-elsewhere" className={cardStyles}>
            <h2 id="settings-elsewhere" className="font-admin text-2xl font-bold text-text">
              Changed elsewhere
            </h2>
            <dl className="mt-4 space-y-3 border-t border-slate-100 pt-4 text-sm">
              <Row label="Currency" value={state.data.read_only.payment.platform_currency ?? 'Not set'} />
              <Row label="Payment gateway" value={state.data.read_only.payment.active_gateway ?? 'Not set'} />
              <Row label="Gateway keys" value={state.data.read_only.payment.paystack_public_key_set && state.data.read_only.payment.paystack_secret_key_set ? 'Set' : 'Not set'} />
              <Row label="Enrolment fee" value={String(state.data.read_only.enrollment.enrollment_fee)} />
            </dl>
            <Link to="/admin/payment-gateway" className={`mt-4 ${adminButton('outline')}`}>
              Open payment gateway settings
            </Link>
          </section>
        </div>
      )}
    </div>
  )
}

export default PlatformSettings
