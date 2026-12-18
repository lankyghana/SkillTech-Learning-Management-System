import { useMemo } from 'react'
import clsx from 'clsx'
import { toDisplayHtml } from '@/lib/richText'

interface RichTextProps {
  /** A stored course description: sanitised HTML, or plain text from before the editor existed. */
  value: string | null | undefined
  className?: string
}

/** Shows a rich-text description. The only place a description is turned into markup, and it is sanitised first. */
export function RichText({ value, className }: RichTextProps) {
  const html = useMemo(() => toDisplayHtml(value), [value])
  if (!html) return null
  // html comes from toDisplayHtml, which runs DOMPurify with a fixed tag list and no attributes.
  return <div className={clsx('rich-text', className)} dangerouslySetInnerHTML={{ __html: html }} />
}
