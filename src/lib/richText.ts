import DOMPurify from 'dompurify'

/**
 * Course descriptions are stored as a small, fixed subset of HTML: headings, paragraphs, bold,
 * italics and lists. Nothing else survives, and no tag keeps any attribute, so there is nowhere
 * for a script, an event handler or a javascript: link to live.
 *
 * The server sanitises on save (App\Support\RichText). This runs again on every render, so a
 * description written before that existed, or by another client, is still safe to show.
 */
export const RICH_TEXT_TAGS = ['h2', 'h3', 'p', 'br', 'strong', 'em', 'ul', 'ol', 'li'] as const

const BLOCK_OR_INLINE_TAG = /<\/?(h[1-6]|p|br|strong|b|em|i|ul|ol|li|div|span|script|style|iframe|img|a)\b/i

/** True when the value contains markup. Older descriptions are plain text with line breaks. */
export function hasMarkup(value: string | null | undefined): boolean {
  return !!value && BLOCK_OR_INLINE_TAG.test(value)
}

export function sanitizeRichText(html: string): string {
  return DOMPurify.sanitize(html, {
    ALLOWED_TAGS: [...RICH_TEXT_TAGS],
    ALLOWED_ATTR: [],
    // Keep the text of anything we remove, except script and style, which DOMPurify drops whole.
    KEEP_CONTENT: true,
  })
}

const escapeHtml = (text: string) =>
  text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;')

/** Plain text from before the editor existed: blank lines separate paragraphs, single newlines break lines. */
function plainTextToHtml(text: string): string {
  return text
    .split(/\n{2,}/)
    .map((block) => block.trim())
    .filter(Boolean)
    .map((block) => `<p>${escapeHtml(block).replace(/\n/g, '<br>')}</p>`)
    .join('')
}

/** The HTML to put on the page for a stored description. Always sanitised. */
export function toDisplayHtml(value: string | null | undefined): string {
  const text = (value ?? '').replace(/\r\n?/g, '\n')
  if (!text.trim()) return ''
  return sanitizeRichText(hasMarkup(text) ? text : plainTextToHtml(text))
}

/** Plain text for cards, previews and search: no markup, paragraphs and list items separated by a space. */
export function richTextToPlain(value: string | null | undefined): string {
  const text = (value ?? '').replace(/\r\n?/g, '\n')
  if (!text.trim()) return ''
  if (!hasMarkup(text)) return text.replace(/\s+/g, ' ').trim()
  const html = sanitizeRichText(text).replace(/<\/(p|h2|h3|li)>|<br\s*\/?>/gi, ' ')
  const holder = document.createElement('div')
  holder.innerHTML = html
  return (holder.textContent ?? '').replace(/\s+/g, ' ').trim()
}

/** True when the editor holds no visible text, so an empty `<p></p>` is not mistaken for a description. */
export function isRichTextEmpty(value: string | null | undefined): boolean {
  return richTextToPlain(value) === ''
}

/** A short plain-text excerpt that ends on a word, for places that cannot show the full description. */
export function richTextExcerpt(value: string | null | undefined, max = 220): string {
  const plain = richTextToPlain(value)
  if (plain.length <= max) return plain
  const cut = plain.slice(0, max)
  return `${cut.slice(0, Math.max(cut.lastIndexOf(' '), max * 0.6)).trimEnd()}…`
}
