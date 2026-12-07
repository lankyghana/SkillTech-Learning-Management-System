import { useCallback, useEffect, useRef, useState, type FormEvent } from 'react'
import clsx from 'clsx'
import { apiErrorMessage } from '@/lib/apiError'
import {
  addMaterial,
  fileProblem,
  fileSize,
  listMaterials,
  MATERIAL_EXTENSIONS,
  removeMaterial,
  reorderMaterials,
  replaceMaterialFile,
  updateMaterial,
  type CourseMaterial,
} from '@/services/courseMaterials'
import { card, cardTitle, field, primaryButton, secondaryButton } from '@/pages/instructor/course/styles'

// Learning materials (#67), after the attachment list of the Figma "Instructor / Course content
// editor": one row per material with its type and size, a draft or published chip, and a dashed
// "Add file or link" box. Students only see published materials, in this order.

const ACCEPT = MATERIAL_EXTENSIONS.map((ext) => `.${ext}`).join(',')

const linkHost = (url: string | null) => {
  try {
    return url ? new URL(url).host : ''
  } catch {
    return url ?? ''
  }
}

const describe = (material: CourseMaterial) =>
  material.type === 'link'
    ? `Link, ${linkHost(material.url)}`
    : [material.file_name, material.file_extension?.toUpperCase(), fileSize(material.size_bytes)].filter(Boolean).join(', ')

const smallButton =
  'rounded-full px-3 py-1.5 text-xs font-semibold transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary disabled:cursor-not-allowed disabled:opacity-50'

const Chip = ({ published }: { published: boolean }) => (
  <span className={clsx('rounded-md px-2 py-0.5 text-[11px] font-semibold', published ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-700')}>
    {published ? 'Published' : 'Draft'}
  </span>
)

type RowProps = {
  material: CourseMaterial
  first: boolean
  last: boolean
  busy: boolean
  onMove: (direction: -1 | 1) => void
  onTogglePublished: () => void
  onReplace: (file: File) => void
  onRemove: () => void
}

const MaterialRow = ({ material, first, last, busy, onMove, onTogglePublished, onReplace, onRemove }: RowProps) => {
  const [confirming, setConfirming] = useState(false)
  const input = useRef<HTMLInputElement>(null)

  return (
    <li aria-label={material.title} className="flex flex-col gap-3 rounded-2xl border border-slate-200 px-4 py-3 sm:flex-row sm:items-center">
      <div className="flex shrink-0 gap-1">
        <button
          type="button"
          aria-label={`Move ${material.title} up`}
          disabled={first || busy}
          onClick={() => onMove(-1)}
          className={clsx(smallButton, 'bg-slate-100 text-slate-700 hover:bg-slate-200')}
        >
          ↑
        </button>
        <button
          type="button"
          aria-label={`Move ${material.title} down`}
          disabled={last || busy}
          onClick={() => onMove(1)}
          className={clsx(smallButton, 'bg-slate-100 text-slate-700 hover:bg-slate-200')}
        >
          ↓
        </button>
      </div>

      <div className="min-w-0 flex-1">
        <div className="flex flex-wrap items-center gap-2">
          {material.url ? (
            <a
              href={material.url}
              target="_blank"
              rel="noreferrer noopener"
              className="truncate font-portal-mono text-sm font-medium text-slate-900 underline-offset-2 hover:underline"
            >
              {material.title}
            </a>
          ) : (
            <span className="truncate font-portal-mono text-sm font-medium text-slate-900">{material.title}</span>
          )}
          <Chip published={material.published} />
        </div>
        <p className="mt-0.5 truncate text-xs text-slate-500">{describe(material)}</p>
      </div>

      {confirming ? (
        <div className="flex items-center gap-2 text-xs">
          <span className="text-slate-600">Remove for everyone?</span>
          <button type="button" onClick={onRemove} disabled={busy} className={clsx(smallButton, 'bg-red-600 text-white hover:bg-red-700')}>
            Remove
          </button>
          <button type="button" onClick={() => setConfirming(false)} className={clsx(smallButton, 'text-slate-700 hover:bg-slate-100')}>
            Keep
          </button>
        </div>
      ) : (
        <div className="flex flex-wrap items-center gap-1">
          <button type="button" onClick={onTogglePublished} disabled={busy} className={clsx(smallButton, 'text-primary hover:bg-blue-50')}>
            {material.published ? 'Unpublish' : 'Publish'}
          </button>
          {material.type !== 'link' ? (
            <>
              <button type="button" onClick={() => input.current?.click()} disabled={busy} className={clsx(smallButton, 'text-slate-700 hover:bg-slate-100')}>
                Replace
              </button>
              <input
                ref={input}
                type="file"
                accept={ACCEPT}
                className="sr-only"
                aria-label={`Replacement file for ${material.title}`}
                tabIndex={-1}
                onChange={(event) => {
                  const file = event.target.files?.[0]
                  event.target.value = ''
                  if (file) onReplace(file)
                }}
              />
            </>
          ) : null}
          <button type="button" onClick={() => setConfirming(true)} disabled={busy} className={clsx(smallButton, 'text-red-600 hover:bg-red-50')}>
            Remove
          </button>
        </div>
      )}
    </li>
  )
}

type Draft = {
  kind: 'file' | 'link'
  title: string
  description: string
  url: string
  file: File | null
  published: boolean
}

const emptyDraft: Draft = {
  kind: 'file',
  title: '',
  description: '',
  url: '',
  file: null,
  published: false,
}

const AddMaterialForm = ({ courseId, onAdded, onCancel }: { courseId: string; onAdded: (material: CourseMaterial) => void; onCancel: () => void }) => {
  const [draft, setDraft] = useState<Draft>(emptyDraft)
  const [error, setError] = useState('')
  const [saving, setSaving] = useState(false)

  const submit = async (event: FormEvent) => {
    event.preventDefault()
    const title = draft.title.trim()
    if (!title) return setError('Give the material a title students will recognise.')
    if (draft.kind === 'file') {
      if (!draft.file) return setError('Choose a file to upload.')
      const problem = fileProblem(draft.file)
      if (problem) return setError(problem)
    } else if (!/^https?:\/\/\S+$/i.test(draft.url.trim())) {
      return setError('Enter a full web address, starting with https://')
    }

    setError('')
    setSaving(true)
    try {
      const common = {
        title,
        description: draft.description.trim() || undefined,
        published: draft.published,
      }
      const added =
        draft.kind === 'file' && draft.file ? await addMaterial(courseId, { ...common, file: draft.file }) : await addMaterial(courseId, { ...common, url: draft.url.trim() })
      onAdded(added)
      setDraft(emptyDraft)
    } catch (failure) {
      setError(apiErrorMessage(failure, 'We couldn’t add this material.'))
    } finally {
      setSaving(false)
    }
  }

  return (
    <form onSubmit={submit} aria-label="Add material" className="flex flex-col gap-3 rounded-2xl border border-dashed border-slate-300 p-4" noValidate>
      <div role="radiogroup" aria-label="Material type" className="flex gap-1 self-start rounded-2xl bg-slate-100 p-1">
        {(['file', 'link'] as const).map((kind) => (
          <button
            key={kind}
            type="button"
            role="radio"
            aria-checked={draft.kind === kind}
            onClick={() => setDraft((current) => ({ ...current, kind }))}
            className={clsx('rounded-xl px-4 py-1.5 text-sm font-medium', draft.kind === kind ? 'bg-white text-primary shadow-sm' : 'text-slate-600')}
          >
            {kind === 'file' ? 'File' : 'Link'}
          </button>
        ))}
      </div>

      <label className="flex flex-col gap-1.5 text-sm font-medium text-slate-700">
        Title
        <input className={field} value={draft.title} onChange={(e) => setDraft({ ...draft, title: e.target.value })} maxLength={255} />
      </label>
      <label className="flex flex-col gap-1.5 text-sm font-medium text-slate-700">
        Description (optional)
        <input className={field} value={draft.description} onChange={(e) => setDraft({ ...draft, description: e.target.value })} maxLength={2000} />
      </label>

      {draft.kind === 'file' ? (
        <div className="flex flex-col gap-1.5">
          <label className="flex flex-col gap-1.5 text-sm font-medium text-slate-700">
            File
            <input
              type="file"
              accept={ACCEPT}
              aria-describedby="material-file-hint"
              onChange={(e) => setDraft({ ...draft, file: e.target.files?.[0] ?? null })}
              className="text-sm text-slate-700 file:mr-3 file:rounded-full file:border-0 file:bg-slate-100 file:px-4 file:py-2 file:text-sm file:font-semibold file:text-slate-900"
            />
          </label>
          <p id="material-file-hint" className="text-xs text-slate-500">
            PDF, Word, PowerPoint, Excel, ZIP, images or MP4 video, up to 10 MB.
          </p>
        </div>
      ) : (
        <label className="flex flex-col gap-1.5 text-sm font-medium text-slate-700">
          Web address
          <input className={field} type="url" inputMode="url" placeholder="https://" value={draft.url} onChange={(e) => setDraft({ ...draft, url: e.target.value })} />
        </label>
      )}

      <label className="flex items-center gap-2 text-sm text-slate-700">
        <input type="checkbox" checked={draft.published} onChange={(e) => setDraft({ ...draft, published: e.target.checked })} className="h-4 w-4 rounded border-slate-300" />
        Visible to students now
      </label>

      {error ? (
        <p role="alert" className="text-sm text-red-700">
          {error}
        </p>
      ) : null}

      <div className="flex gap-3">
        <button type="submit" className={primaryButton} disabled={saving}>
          {saving ? 'Uploading…' : 'Add material'}
        </button>
        <button type="button" className={secondaryButton} onClick={onCancel} disabled={saving}>
          Cancel
        </button>
      </div>
    </form>
  )
}

type State = { status: 'loading' } | { status: 'error'; message: string } | { status: 'ready'; materials: CourseMaterial[] }

export const MaterialsCard = ({ courseId }: { courseId: string }) => {
  const [state, setState] = useState<State>({ status: 'loading' })
  const [busyId, setBusyId] = useState<string | null>(null)
  const [actionError, setActionError] = useState('')
  const [adding, setAdding] = useState(false)

  const load = useCallback(
    (signal?: AbortSignal) => {
      setState({ status: 'loading' })
      listMaterials(courseId, signal)
        .then((materials) => setState({ status: 'ready', materials }))
        .catch((failure) => {
          if (!signal?.aborted)
            setState({
              status: 'error',
              message: apiErrorMessage(failure, 'Please try again.'),
            })
        })
    },
    [courseId]
  )

  useEffect(() => {
    const controller = new AbortController()
    load(controller.signal)
    return () => controller.abort()
  }, [load])

  const materials = state.status === 'ready' ? state.materials : []
  const setMaterials = (next: CourseMaterial[]) => setState({ status: 'ready', materials: next })

  const run = async (id: string, action: () => Promise<void>, fallback: string) => {
    setBusyId(id)
    setActionError('')
    try {
      await action()
    } catch (failure) {
      setActionError(apiErrorMessage(failure, fallback))
    } finally {
      setBusyId(null)
    }
  }

  const replaceOne = (updated: CourseMaterial) => setMaterials(materials.map((m) => (m.id === updated.id ? updated : m)))

  const move = (index: number, direction: -1 | 1) => {
    const next = [...materials]
    const [item] = next.splice(index, 1)
    next.splice(index + direction, 0, item)
    const previous = materials
    setMaterials(next)
    void run(
      item.id,
      async () => {
        try {
          setMaterials(
            await reorderMaterials(
              courseId,
              next.map((m) => m.id)
            )
          )
        } catch (failure) {
          setMaterials(previous)
          throw failure
        }
      },
      'We couldn’t change the order.'
    )
  }

  const published = materials.filter((m) => m.published).length

  return (
    <section aria-labelledby="materials" className={card}>
      <div className="flex flex-wrap items-baseline justify-between gap-2">
        <h2 id="materials" className={cardTitle}>
          Learning materials
        </h2>
        {state.status === 'ready' && materials.length > 0 ? (
          <p className="text-xs text-slate-500">
            {published} of {materials.length} visible to students
          </p>
        ) : null}
      </div>

      {state.status === 'loading' ? <div aria-busy="true" aria-label="Loading materials" className="mt-4 h-24 animate-pulse rounded-2xl bg-slate-100" /> : null}

      {state.status === 'error' ? (
        <div role="alert" className="mt-4 rounded-2xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">
          <p className="font-semibold">We couldn’t load the materials.</p>
          <p className="mt-1">{state.message}</p>
          <button type="button" onClick={() => load()} className="mt-2 rounded-full border border-red-300 bg-white px-4 py-1.5 font-semibold hover:bg-red-100">
            Try again
          </button>
        </div>
      ) : null}

      {state.status === 'ready' ? (
        <div className="mt-4 flex flex-col gap-3">
          {actionError ? (
            <p role="alert" className="rounded-2xl bg-red-50 px-4 py-2.5 text-sm text-red-800">
              {actionError}
            </p>
          ) : null}

          {materials.length === 0 && !adding ? <p className="text-sm text-slate-600">No materials yet. Add slides, handouts, starter files or useful links.</p> : null}

          {materials.length > 0 ? (
            <ol className="flex flex-col gap-2" aria-label="Materials in the order students see them">
              {materials.map((material, index) => (
                <MaterialRow
                  key={material.id}
                  material={material}
                  first={index === 0}
                  last={index === materials.length - 1}
                  busy={busyId !== null}
                  onMove={(direction) => move(index, direction)}
                  onTogglePublished={() =>
                    void run(
                      material.id,
                      async () =>
                        replaceOne(
                          await updateMaterial(courseId, material.id, {
                            published: !material.published,
                          })
                        ),
                      'We couldn’t change who can see this.'
                    )
                  }
                  onReplace={(file) => {
                    const problem = fileProblem(file)
                    if (problem) return setActionError(problem)
                    void run(material.id, async () => replaceOne(await replaceMaterialFile(courseId, material.id, file)), 'We couldn’t replace the file.')
                  }}
                  onRemove={() =>
                    void run(
                      material.id,
                      async () => {
                        await removeMaterial(courseId, material.id)
                        setMaterials(materials.filter((m) => m.id !== material.id))
                      },
                      'We couldn’t remove this material.'
                    )
                  }
                />
              ))}
            </ol>
          ) : null}

          {adding ? (
            <AddMaterialForm
              courseId={courseId}
              onAdded={(material) => {
                setMaterials([...materials, material])
                setAdding(false)
              }}
              onCancel={() => setAdding(false)}
            />
          ) : (
            <button
              type="button"
              onClick={() => setAdding(true)}
              className="rounded-2xl border border-dashed border-slate-300 py-3.5 text-sm font-medium text-primary transition hover:bg-blue-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
            >
              + Add file or link
            </button>
          )}

          <p className="text-xs text-slate-500">Students only see a material once it is published.</p>
        </div>
      ) : null}
    </section>
  )
}
