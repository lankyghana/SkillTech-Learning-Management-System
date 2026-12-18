import { describe, expect, it } from 'vitest'
import { isYoutubeLinkOrEmpty, youtubeEmbedUrl, youtubeId, youtubeWatchUrl } from '@/lib/youtube'

describe('youtubeId', () => {
  it.each([
    'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
    'https://www.youtube.com/watch?feature=share&v=dQw4w9WgXcQ&t=42s',
    'https://youtu.be/dQw4w9WgXcQ',
    'https://youtu.be/dQw4w9WgXcQ?t=10',
    'https://m.youtube.com/watch?v=dQw4w9WgXcQ',
    'https://www.youtube.com/embed/dQw4w9WgXcQ',
    'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ',
    'https://www.youtube.com/shorts/dQw4w9WgXcQ',
    'youtu.be/dQw4w9WgXcQ',
    '  https://youtu.be/dQw4w9WgXcQ  ',
  ])('reads the id from %s', (link) => {
    expect(youtubeId(link)).toBe('dQw4w9WgXcQ')
  })

  it.each([
    '',
    'https://vimeo.com/123456789',
    'javascript:alert(1)',
    'https://youtube.com.evil.example/watch?v=dQw4w9WgXcQ',
    'https://evil.example/youtube.com/watch?v=dQw4w9WgXcQ',
    'https://www.youtube.com/watch',
    'https://www.youtube.com/@someone',
    'https://youtu.be/short',
    'not a link',
  ])('refuses %j', (link) => {
    expect(youtubeId(link)).toBeNull()
  })

  it('builds the player and watch addresses from the id alone', () => {
    expect(youtubeEmbedUrl('dQw4w9WgXcQ')).toBe('https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ?rel=0')
    expect(youtubeWatchUrl('dQw4w9WgXcQ')).toBe('https://www.youtube.com/watch?v=dQw4w9WgXcQ')
  })

  it('treats an empty box as fine and anything that is not YouTube as not', () => {
    expect(isYoutubeLinkOrEmpty('')).toBe(true)
    expect(isYoutubeLinkOrEmpty('   ')).toBe(true)
    expect(isYoutubeLinkOrEmpty('https://youtu.be/dQw4w9WgXcQ')).toBe(true)
    expect(isYoutubeLinkOrEmpty('https://vimeo.com/1')).toBe(false)
  })
})
