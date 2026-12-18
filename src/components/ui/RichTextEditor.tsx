import { useEffect, useMemo, useState } from 'react'
import { EditorContent, useEditor } from '@tiptap/react'
import StarterKit from '@tiptap/starter-kit'
import Link from '@tiptap/extension-link'
import clsx from 'clsx'
import { Bold, Heading2, Heading3, Italic, Link as LinkIcon, List, ListOrdered } from 'lucide-react'
import { isRichTextEmpty, toDisplayHtml } from '@/lib/richText'

interface RichTextEditorProps {
  id?: string
  /** Stored value: sanitised HTML, or plain text from before the editor existed. */
  value: string
  /** Called with sanitised HTML, or '' when the editor holds no text. */
  onChange: (html: string) => void
  label?: string
  disabled?: boolean
  className?: string
  /** Adds a link button. Lesson content has links; a course description does not. */
  links?: boolean
}

/**
 * Only the formats a description may use are switched on: two heading levels, bold, italics,
 * bullet and numbered lists. Everything else Tiptap offers is off, so pasted tables, images,
 * links and code never reach the document, and the server sanitises again on save.
 */
const baseExtensions = [
  StarterKit.configure({
    heading: { levels: [2, 3] },
    blockquote: false,
    code: false,
    codeBlock: false,
    horizontalRule: false,
    strike: false,
    dropcursor: false,
    gapcursor: false,
  }),
]

/** The addresses a lesson link may have; the server and the page apply the same rule. */
const SAFE_HREF = /^(?:https?:\/\/|mailto:|\/(?!\/))\S+$/i

/** "example.com/guide" is what people type; it needs its scheme. Returns null when the address is not allowed. */
const toHref = (value: string): string | null => {
  const text = value.trim()
  if (!text) return null
  const withScheme = /^(?:[a-z][a-z0-9+.-]*:|\/)/i.test(text) ? text : `https://${text}`
  return SAFE_HREF.test(withScheme) ? withScheme : null
}

function ToolbarButton({ label, active, disabled, onClick, children }: { label: string; active: boolean; disabled?: boolean; onClick: () => void; children: React.ReactNode }) {
  return (
    <button
      type="button"
      aria-label={label}
      title={label}
      aria-pressed={active}
      disabled={disabled}
      // Keep the selection in the editor when a toolbar button is pressed.
      onMouseDown={(e) => e.preventDefault()}
      onClick={onClick}
      className={clsx(
        'inline-flex h-8 w-8 items-center justify-center rounded-lg text-text-soft transition hover:bg-slate-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40 disabled:opacity-40',
        active && 'bg-primary/10 text-primary'
      )}
    >
      {children}
    </button>
  )
}

export function RichTextEditor({ id, value, onChange, label, disabled, className, links = false }: RichTextEditorProps) {
  const extensions = useMemo(
    () => (links ? [...baseExtensions, Link.configure({ openOnClick: false, autolink: false, HTMLAttributes: { target: '_blank', rel: 'noopener noreferrer' } })] : baseExtensions),
    [links]
  )
  const [linkOpen, setLinkOpen] = useState(false)
  const [linkValue, setLinkValue] = useState('')
  const [linkError, setLinkError] = useState(false)
  const editor = useEditor({
    extensions,
    content: toDisplayHtml(value, { links }),
    editable: !disabled,
    editorProps: {
      attributes: {
        ...(id ? { id } : {}),
        role: 'textbox',
        'aria-multiline': 'true',
        ...(label ? { 'aria-label': label } : {}),
        class: 'rich-text min-h-[180px] px-4 py-3 text-sm text-text focus:outline-none',
      },
    },
    onUpdate: ({ editor: ed }) => {
      const html = ed.getHTML()
      onChange(isRichTextEmpty(html) ? '' : html)
    },
  })

  // Load a value that arrives after the first render (an existing course finishes loading).
  // Typing already matches `value`, so this does not fight the cursor.
  useEffect(() => {
    if (!editor) return
    const current = editor.getHTML()
    const incoming = toDisplayHtml(value, { links })
    if (incoming !== current && !(isRichTextEmpty(current) && !incoming)) {
      editor.commands.setContent(incoming, false)
    }
  }, [editor, value, links])

  useEffect(() => {
    // Without `false`, setEditable reports an update, and an untouched description would look edited.
    if (editor && editor.isEditable === !!disabled) editor.setEditable(!disabled, false)
  }, [editor, disabled])

  const can = !!editor && !disabled

  const openLink = () => {
    setLinkValue((editor?.getAttributes('link').href as string | undefined) ?? '')
    setLinkError(false)
    setLinkOpen(true)
  }

  const applyLink = () => {
    if (!editor) return
    if (!linkValue.trim()) {
      editor.chain().focus().extendMarkRange('link').unsetLink().run()
      setLinkOpen(false)
      return
    }
    const href = toHref(linkValue)
    if (!href) {
      setLinkError(true)
      return
    }
    // With nothing selected, the link's own text is its address.
    if (editor.state.selection.empty && !editor.isActive('link')) {
      editor.chain().focus().insertContent({ type: 'text', text: href, marks: [{ type: 'link', attrs: { href } }] }).run()
    } else {
      editor.chain().focus().extendMarkRange('link').setLink({ href }).run()
    }
    setLinkOpen(false)
  }

  const removeLink = () => {
    editor?.chain().focus().extendMarkRange('link').unsetLink().run()
    setLinkOpen(false)
  }

  return (
    <div className={clsx('overflow-hidden rounded-2xl border border-slate-200 bg-white/70 shadow-inner focus-within:border-primary', className)}>
      <div role="toolbar" aria-label="Formatting" className="flex flex-wrap gap-1 border-b border-slate-200 bg-slate-50/70 px-2 py-1.5">
        <ToolbarButton label="Heading" active={!!editor?.isActive('heading', { level: 2 })} disabled={!can} onClick={() => editor?.chain().focus().toggleHeading({ level: 2 }).run()}>
          <Heading2 className="h-4 w-4" />
        </ToolbarButton>
        <ToolbarButton label="Subheading" active={!!editor?.isActive('heading', { level: 3 })} disabled={!can} onClick={() => editor?.chain().focus().toggleHeading({ level: 3 }).run()}>
          <Heading3 className="h-4 w-4" />
        </ToolbarButton>
        <ToolbarButton label="Bold" active={!!editor?.isActive('bold')} disabled={!can} onClick={() => editor?.chain().focus().toggleBold().run()}>
          <Bold className="h-4 w-4" />
        </ToolbarButton>
        <ToolbarButton label="Italic" active={!!editor?.isActive('italic')} disabled={!can} onClick={() => editor?.chain().focus().toggleItalic().run()}>
          <Italic className="h-4 w-4" />
        </ToolbarButton>
        <ToolbarButton label="Bullet list" active={!!editor?.isActive('bulletList')} disabled={!can} onClick={() => editor?.chain().focus().toggleBulletList().run()}>
          <List className="h-4 w-4" />
        </ToolbarButton>
        <ToolbarButton label="Numbered list" active={!!editor?.isActive('orderedList')} disabled={!can} onClick={() => editor?.chain().focus().toggleOrderedList().run()}>
          <ListOrdered className="h-4 w-4" />
        </ToolbarButton>
        {links && (
          <ToolbarButton label="Link" active={!!editor?.isActive('link') || linkOpen} disabled={!can} onClick={() => (linkOpen ? setLinkOpen(false) : openLink())}>
            <LinkIcon className="h-4 w-4" />
          </ToolbarButton>
        )}
      </div>
      {links && linkOpen && (
        <div className="flex flex-wrap items-center gap-2 border-b border-slate-200 bg-white px-3 py-2">
          <label className="sr-only" htmlFor={`${id ?? 'rte'}-link`}>
            Link address
          </label>
          <input
            id={`${id ?? 'rte'}-link`}
            type="text"
            inputMode="url"
            autoFocus
            value={linkValue}
            onChange={(e) => {
              setLinkValue(e.target.value)
              setLinkError(false)
            }}
            onKeyDown={(e) => {
              if (e.key === 'Enter') {
                e.preventDefault()
                applyLink()
              }
              if (e.key === 'Escape') setLinkOpen(false)
            }}
            placeholder="Paste a link, then press Enter"
            aria-invalid={linkError}
            className="min-w-[200px] flex-1 rounded-lg border border-slate-200 px-3 py-1.5 text-sm focus:border-primary focus:outline-none"
          />
          <button type="button" onClick={applyLink} className="rounded-lg bg-primary px-3 py-1.5 text-sm font-semibold text-white hover:opacity-90">
            Add link
          </button>
          {editor?.isActive('link') && (
            <button type="button" onClick={removeLink} className="rounded-lg px-3 py-1.5 text-sm font-semibold text-slate-600 hover:bg-slate-100">
              Remove link
            </button>
          )}
          {linkError && (
            <p role="alert" className="w-full text-xs text-red-600">
              Use a web address (https://…), an email (mailto:…) or a file link from this site.
            </p>
          )}
        </div>
      )}
      <EditorContent editor={editor} />
    </div>
  )
}

