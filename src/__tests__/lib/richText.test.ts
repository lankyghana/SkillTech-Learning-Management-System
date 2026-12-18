import { describe, expect, it } from 'vitest'
import { canonicalLessonHtml, isRichTextEmpty, richTextExcerpt, richTextToPlain, sanitizeRichText, toDisplayHtml } from '@/lib/richText'

describe('sanitizeRichText', () => {
  it('keeps the formats the editor offers', () => {
    const html = '<h2>Overview</h2><h3>Who</h3><p>A <strong>bold</strong> and <em>italic</em> line<br>next</p><ul><li>One</li></ul><ol><li>First</li></ol>'
    expect(sanitizeRichText(html)).toBe(html)
  })

  it.each([
    ['a script block', '<p>Hi</p><script>alert(1)</script>', '<p>Hi</p>'],
    ['an event handler on an image', '<img src=x onerror=alert(1)><p>a</p>', '<p>a</p>'],
    ['an event handler on an allowed tag', '<p onclick="steal()" style="color:red">a</p>', '<p>a</p>'],
    ['a javascript: link', '<p><a href="javascript:alert(1)">Click</a></p>', '<p>Click</p>'],
    ['an iframe', '<iframe src="https://evil.test"></iframe><p>a</p>', '<p>a</p>'],
    ['an svg with onload', '<svg onload=alert(1)><circle></circle></svg><p>a</p>', '<p>a</p>'],
    ['a style block', '<style>body{display:none}</style><p>a</p>', '<p>a</p>'],
    ['a form', '<form action="https://evil.test"><input name=x></form><p>a</p>', '<p>a</p>'],
  ])('removes %s', (_name, input, expected) => {
    expect(sanitizeRichText(input)).toBe(expected)
  })
})

describe('toDisplayHtml', () => {
  it('shows older plain-text descriptions as paragraphs and escapes them', () => {
    expect(toDisplayHtml('First line\nsecond line\n\nNew paragraph <chips> & more')).toBe('<p>First line<br>second line</p><p>New paragraph &lt;chips&gt; &amp; more</p>')
  })

  it('sanitises stored markup again on the way out', () => {
    expect(toDisplayHtml('<p>Hi</p><script>alert(1)</script><img src=x onerror=alert(1)>')).toBe('<p>Hi</p>')
  })

  it('returns nothing for empty values', () => {
    expect(toDisplayHtml(null)).toBe('')
    expect(toDisplayHtml('  \n ')).toBe('')
  })
})

describe('plain text helpers', () => {
  it('turns markup into spaced plain text', () => {
    expect(richTextToPlain('<h2>Title</h2><p>One<br>two</p><ul><li>a</li><li>b</li></ul>')).toBe('Title One two a b')
    expect(richTextToPlain('Plain   words\nhere')).toBe('Plain words here')
  })

  it('never returns markup from a script', () => {
    expect(richTextToPlain('<p>Safe</p><script>alert(1)</script>')).toBe('Safe')
  })

  it('tells an empty editor from a description', () => {
    expect(isRichTextEmpty('<p></p>')).toBe(true)
    expect(isRichTextEmpty('<p> </p><ul><li></li></ul>')).toBe(true)
    expect(isRichTextEmpty(null)).toBe(true)
    expect(isRichTextEmpty('<p>Hello</p>')).toBe(false)
  })

  it('cuts an excerpt on a word and leaves a short one alone', () => {
    expect(richTextExcerpt('<p>short</p>')).toBe('short')
    const long = `<p>${'word '.repeat(100)}</p>`
    const excerpt = richTextExcerpt(long, 50)
    expect(excerpt.endsWith('…')).toBe(true)
    expect(excerpt.length).toBeLessThanOrEqual(51)
    expect(excerpt).not.toMatch(/wor…$/)
  })
})

describe('lesson content (links allowed)', () => {
  it('keeps a safe link and opens it in a new tab without handing over the page', () => {
    const html = sanitizeRichText('<p>See <a href="https://example.com/guide" onclick="x()" style="color:red">the guide</a>.</p>', { links: true })
    expect(html).toBe('<p>See <a href="https://example.com/guide" target="_blank" rel="noopener noreferrer">the guide</a>.</p>')
  })

  it('keeps a link to a file on this site', () => {
    expect(sanitizeRichText('<a href="/api/course-files/abc/notes.pdf">notes</a>', { links: true })).toContain('href="/api/course-files/abc/notes.pdf"')
  })

  it.each(['javascript:alert(1)', 'data:text/html,x', '//evil.example/x', 'vbscript:x'])('drops the address %s but keeps the words', (href) => {
    const html = sanitizeRichText(`<p><a href="${href}">click</a></p>`, { links: true })
    expect(html).not.toContain('href')
    expect(html).toContain('click')
  })

  it('still removes links from a course description', () => {
    expect(sanitizeRichText('<p><a href="https://example.com">guide</a></p>')).toBe('<p>guide</p>')
  })

  it('does not let the link rule leak into the next description', () => {
    sanitizeRichText('<a href="https://example.com">x</a>', { links: true })
    expect(sanitizeRichText('<a href="https://example.com" target="_blank">x</a>')).toBe('x')
  })

  it('reads the same text as the same whatever order a link writes its attributes', () => {
    const fromEditor = '<p>Read <a target="_blank" rel="noopener noreferrer nofollow" href="https://example.com">this</a></p>'
    const fromServer = '<p>Read <a href="https://example.com" target="_blank" rel="noopener noreferrer">this</a></p>'
    expect(canonicalLessonHtml(fromEditor)).toBe(canonicalLessonHtml(fromServer))
    expect(canonicalLessonHtml(fromEditor)).not.toBe(canonicalLessonHtml('<p>Read <a href="https://example.org">this</a></p>'))
  })
})
