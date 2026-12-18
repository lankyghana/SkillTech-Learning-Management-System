import { useState } from 'react'
import { describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { RichText } from '@/components/ui/RichText'
import { RichTextEditor } from '@/components/ui/RichTextEditor'

function Harness({ initial = '', onChange }: { initial?: string; onChange: (html: string) => void }) {
  const [value, setValue] = useState(initial)
  return (
    <RichTextEditor
      id="desc"
      label="Description"
      value={value}
      onChange={(html) => {
        setValue(html)
        onChange(html)
      }}
    />
  )
}

const last = (fn: ReturnType<typeof vi.fn>) => fn.mock.calls.at(-1)?.[0] as string

describe('RichTextEditor', () => {
  it('offers exactly the formats a description may use', () => {
    render(<Harness onChange={vi.fn()} />)
    const names = screen.getAllByRole('button').map((b) => b.getAttribute('aria-label'))
    expect(names).toEqual(['Heading', 'Subheading', 'Bold', 'Italic', 'Bullet list', 'Numbered list'])
  })

  it('applies bold and italics', async () => {
    const user = userEvent.setup()
    const onChange = vi.fn()
    render(<Harness onChange={onChange} />)

    await user.click(screen.getByRole('textbox', { name: 'Description' }))
    await user.click(screen.getByRole('button', { name: 'Bold' }))
    await user.keyboard('strong')
    await user.click(screen.getByRole('button', { name: 'Bold' }))
    await user.click(screen.getByRole('button', { name: 'Italic' }))
    await user.keyboard(' soft')

    await waitFor(() => expect(last(onChange)).toBe('<p><strong>strong</strong><em> soft</em></p>'))
  })

  it('makes headings and both kinds of list', async () => {
    const user = userEvent.setup()
    const onChange = vi.fn()
    render(<Harness onChange={onChange} />)

    await user.click(screen.getByRole('textbox', { name: 'Description' }))
    await user.click(screen.getByRole('button', { name: 'Heading' }))
    await user.keyboard('Title{Enter}')
    await user.click(screen.getByRole('button', { name: 'Bullet list' }))
    await user.keyboard('one{Enter}two{Enter}{Enter}')
    await user.click(screen.getByRole('button', { name: 'Numbered list' }))
    await user.keyboard('first')

    await waitFor(() => expect(last(onChange)).toBe('<h2>Title</h2><ul><li><p>one</p></li><li><p>two</p></li></ul><ol><li><p>first</p></li></ol>'))
  })

  it('reports an empty editor as an empty string, not <p></p>', async () => {
    const user = userEvent.setup()
    const onChange = vi.fn()
    render(<Harness initial="<p>x</p>" onChange={onChange} />)

    await user.click(screen.getByRole('textbox', { name: 'Description' }))
    await user.keyboard('{Control>}a{/Control}{Backspace}')

    await waitFor(() => expect(last(onChange)).toBe(''))
  })

  it('opens an old plain-text description as paragraphs', () => {
    render(<Harness initial={'Line one\n\nLine two'} onChange={vi.fn()} />)
    const box = screen.getByRole('textbox', { name: 'Description' })
    expect(box.querySelectorAll('p')).toHaveLength(2)
  })

  it('does not let a pasted script into the document', () => {
    render(<Harness initial={'<p>Hi</p><script>window.__pwned = 1</script><img src=x onerror="window.__pwned = 1">'} onChange={vi.fn()} />)
    const box = screen.getByRole('textbox', { name: 'Description' })
    expect(box.querySelector('script, img')).toBeNull()
    expect((window as unknown as { __pwned?: number }).__pwned).toBeUndefined()
  })
})

describe('RichText', () => {
  it('renders the formatting', () => {
    const { container } = render(<RichText value="<h2>Plan</h2><p>Learn <strong>a lot</strong></p><ul><li>One</li></ul><ol><li>Two</li></ol>" />)
    expect(container.querySelector('h2')).toHaveTextContent('Plan')
    expect(container.querySelector('strong')).toHaveTextContent('a lot')
    expect(container.querySelectorAll('ul li, ol li')).toHaveLength(2)
  })

  it('strips script, handlers and unsafe links before they reach the page', () => {
    const { container } = render(
      <RichText value={'<p onclick="x()">Hi</p><script>window.__pwned = 1</script><img src=x onerror="window.__pwned = 1"><a href="javascript:alert(1)">go</a><iframe src="https://evil.test"></iframe>'} />
    )
    expect(container.innerHTML).toBe('<div class="rich-text"><p>Hi</p>go</div>')
    expect((window as unknown as { __pwned?: number }).__pwned).toBeUndefined()
  })

  it('escapes plain text from before the editor', () => {
    const { container } = render(<RichText value={'Fish & <chips>'} />)
    expect(container.querySelector('chips')).toBeNull()
    expect(container).toHaveTextContent('Fish & <chips>')
  })

  it('renders nothing for an empty description', () => {
    const { container } = render(<RichText value="" />)
    expect(container).toBeEmptyDOMElement()
  })
})

describe('RichTextEditor: untouched content', () => {
  it('does not report a change just for opening a description', async () => {
    const onChange = vi.fn()
    render(<RichTextEditor value="Plain words" onChange={onChange} />)
    await new Promise((resolve) => setTimeout(resolve, 50))
    expect(onChange).not.toHaveBeenCalled()
  })
})

describe('RichTextEditor: links (lesson content)', () => {
  function LinkHarness({ onChange }: { onChange: (html: string) => void }) {
    const [value, setValue] = useState('')
    return (
      <RichTextEditor
        id="lesson"
        label="Lesson content"
        links
        value={value}
        onChange={(html) => {
          setValue(html)
          onChange(html)
        }}
      />
    )
  }

  it('adds a link button only when links are allowed', () => {
    const { unmount } = render(<Harness onChange={vi.fn()} />)
    expect(screen.queryByRole('button', { name: 'Link' })).not.toBeInTheDocument()
    unmount()

    render(<LinkHarness onChange={vi.fn()} />)
    expect(screen.getByRole('button', { name: 'Link' })).toBeInTheDocument()
  })

  it('adds a link from an address typed into the link field', async () => {
    const user = userEvent.setup()
    const onChange = vi.fn()
    render(<LinkHarness onChange={onChange} />)

    await user.click(screen.getByRole('textbox', { name: 'Lesson content' }))
    await user.click(screen.getByRole('button', { name: 'Link' }))
    await user.type(screen.getByLabelText('Link address'), 'example.com/guide{Enter}')

    await waitFor(() => expect(last(onChange)).toContain('href="https://example.com/guide"'))
    expect(last(onChange)).toContain('>https://example.com/guide</a>')
  })

  it('refuses an address that is not a web, email or site link', async () => {
    const user = userEvent.setup()
    const onChange = vi.fn()
    render(<LinkHarness onChange={onChange} />)

    await user.click(screen.getByRole('textbox', { name: 'Lesson content' }))
    await user.click(screen.getByRole('button', { name: 'Link' }))
    await user.type(screen.getByLabelText('Link address'), 'javascript:alert(1){Enter}')

    expect(await screen.findByRole('alert')).toHaveTextContent('Use a web address')
    expect(onChange).not.toHaveBeenCalled()
  })
})
