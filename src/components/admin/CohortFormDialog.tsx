import { FormEvent, useState } from 'react'
import { AdminDialog } from '@/components/admin/AdminDialog'
import { adminButton } from '@/components/admin/adminButtonStyles'
import { apiErrorMessages } from '@/lib/apiError'
import { createCohort, updateCohort } from '@/services/adminApi'
import type { Cohort } from '@/types/adminApi'

interface CohortFormDialogProps {
  /** The cohort being edited; left out to create one. */
  cohort?: Cohort
  onClose: () => void
  onSaved: (id: string) => void
}

const inputStyles = 'h-11 w-full rounded-full border border-slate-300 bg-white px-4 text-sm text-text focus:outline-none focus:ring-2 focus:ring-primary'

/** Create or edit a cohort. A new one starts as a draft; its state changes from its own page. */
export const CohortFormDialog = ({ cohort, onClose, onSaved }: CohortFormDialogProps) => {
  const [code, setCode] = useState(cohort?.code ?? '')
  const [name, setName] = useState(cohort?.name ?? '')
  const [startsOn, setStartsOn] = useState(cohort?.starts_on ?? '')
  const [endsOn, setEndsOn] = useState(cohort?.ends_on ?? '')
  const [description, setDescription] = useState(cohort?.description ?? '')
  const [busy, setBusy] = useState(false)
  const [errors, setErrors] = useState<string[]>([])

  const endsBeforeStart = startsOn !== '' && endsOn !== '' && endsOn < startsOn
  const valid = code.trim() !== '' && name.trim() !== '' && startsOn !== '' && !endsBeforeStart

  const submit = async (event: FormEvent) => {
    event.preventDefault()
    if (!valid || busy) return

    setBusy(true)
    setErrors([])
    const body = { code: code.trim(), name: name.trim(), starts_on: startsOn, ends_on: endsOn || null, description: description.trim() || null }
    try {
      const saved = cohort ? await updateCohort(cohort.id, body) : await createCohort(body)
      onSaved(saved.id)
    } catch (error) {
      setErrors(apiErrorMessages(error, 'The cohort was not saved.'))
      setBusy(false)
    }
  }

  return (
    <AdminDialog title={cohort ? 'Edit cohort' : 'New cohort'} description={cohort ? undefined : 'It starts as a draft. Add courses and enrolments from its page.'} onClose={onClose} wide>
      <form onSubmit={submit} noValidate className="space-y-4">
        <div className="grid gap-4 sm:grid-cols-2">
          <div>
            <label htmlFor="cohort-code" className="block text-sm font-semibold text-text">
              Code
            </label>
            <p id="cohort-code-help" className="text-xs text-text-soft">Unique, for example 2027-JAN-WEB.</p>
            <input id="cohort-code" maxLength={32} value={code} onChange={(event) => setCode(event.target.value.toUpperCase())} aria-describedby="cohort-code-help" className={`mt-1 font-admin-mono ${inputStyles}`} />
          </div>
          <div>
            <label htmlFor="cohort-name" className="block text-sm font-semibold text-text">
              Name
            </label>
            <p className="text-xs text-text-soft">What people call this intake.</p>
            <input id="cohort-name" maxLength={255} value={name} onChange={(event) => setName(event.target.value)} className={`mt-1 ${inputStyles}`} />
          </div>
          <div>
            <label htmlFor="cohort-starts" className="block text-sm font-semibold text-text">
              Starts on
            </label>
            <input id="cohort-starts" type="date" value={startsOn} onChange={(event) => setStartsOn(event.target.value)} className={`mt-1 ${inputStyles}`} />
          </div>
          <div>
            <label htmlFor="cohort-ends" className="block text-sm font-semibold text-text">
              Ends on <span className="font-normal text-text-soft">(optional)</span>
            </label>
            <input id="cohort-ends" type="date" min={startsOn || undefined} value={endsOn} onChange={(event) => setEndsOn(event.target.value)} aria-invalid={endsBeforeStart} className={`mt-1 ${inputStyles}`} />
            {endsBeforeStart && <p className="mt-1 text-xs text-red-700">The end date must be on or after the start date.</p>}
          </div>
        </div>
        <div>
          <label htmlFor="cohort-description" className="block text-sm font-semibold text-text">
            Description <span className="font-normal text-text-soft">(optional)</span>
          </label>
          <textarea id="cohort-description" rows={3} maxLength={5000} value={description} onChange={(event) => setDescription(event.target.value)} className="mt-1 w-full rounded-2xl border border-slate-300 px-4 py-3 text-sm focus:outline-none focus:ring-2 focus:ring-primary" />
        </div>

        {errors.length > 0 && (
          <div role="alert" className="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
            {errors.map((message) => (
              <p key={message}>{message}</p>
            ))}
          </div>
        )}

        <div className="flex flex-wrap justify-end gap-3 pt-2">
          <button type="button" data-dismiss onClick={onClose} className={adminButton('outline')}>
            Cancel
          </button>
          <button type="submit" disabled={!valid || busy} className={adminButton('primary')}>
            {busy ? 'Saving…' : cohort ? 'Save changes' : 'Create cohort'}
          </button>
        </div>
      </form>
    </AdminDialog>
  )
}
