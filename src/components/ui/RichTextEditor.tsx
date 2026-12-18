import { useEffect } from 'react'
import { EditorContent, useEditor } from '@tiptap/react'
import StarterKit from '@tiptap/starter-kit'
import clsx from 'clsx'
import { Bold, Heading2, Heading3, Italic, List, ListOrdered } from 'lucide-react'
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
}

/**
 * Only the formats a description may use are switched on: two heading levels, bold, italics,
 * bullet and numbered lists. Everything else Tiptap offers is off, so pasted tables, images,
 * links and code never reach the document, and the server sanitises again on save.
 */
const extensions = [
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

export function RichTextEditor({ id, value, onChange, label, disabled, className }: RichTextEditorProps) {
  const editor = useEditor({
    extensions,
    content: toDisplayHtml(value),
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
    const incoming = toDisplayHtml(value)
    if (incoming !== current && !(isRichTextEmpty(current) && !incoming)) {
      editor.commands.setContent(incoming, false)
    }
  }, [editor, value])

  useEffect(() => {
    // Without `false`, setEditable reports an update, and an untouched description would look edited.
    if (editor && editor.isEditable === !!disabled) editor.setEditable(!disabled, false)
  }, [editor, disabled])

  const can = !!editor && !disabled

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
      </div>
      <EditorContent editor={editor} />
    </div>
  )
}

