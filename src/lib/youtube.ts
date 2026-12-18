// Lesson videos are YouTube links. The server stores one canonical address
// (https://www.youtube.com/watch?v=ID); this reads the id back out of any usual form so the
// editor can show a preview straight away and the lesson page can build the player address
// itself, never trusting the stored text as a URL to embed.

const ID = /^[A-Za-z0-9_-]{11}$/

/** The video id in a pasted YouTube link, or null when it is not one. */
export function youtubeId(value: string | null | undefined): string | null {
  let text = (value ?? '').trim()
  if (!text) return null
  if (!/^[a-z][a-z0-9+.-]*:\/\//i.test(text)) text = `https://${text}`

  let url: URL
  try {
    url = new URL(text)
  } catch {
    return null
  }
  if (url.protocol !== 'https:' && url.protocol !== 'http:') return null

  const host = url.hostname.toLowerCase().replace(/^(www|m|music)\./, '')
  let id: string | null = null

  if (host === 'youtu.be') {
    id = url.pathname.replace(/^\/|\/$/g, '')
  } else if (host === 'youtube.com' || host === 'youtube-nocookie.com') {
    if (/^\/watch\/?$/.test(url.pathname)) id = url.searchParams.get('v')
    else id = /^\/(?:embed|shorts|live|v)\/([^/]+)\/?$/.exec(url.pathname)?.[1] ?? null
  }

  return id && ID.test(id) ? id : null
}

/** The privacy-friendly player address for a video id. */
export const youtubeEmbedUrl = (id: string) => `https://www.youtube-nocookie.com/embed/${id}?rel=0`

/** The watch page, for the "open on YouTube" link. */
export const youtubeWatchUrl = (id: string) => `https://www.youtube.com/watch?v=${id}`

/** True when the link box is empty or holds a YouTube link. */
export const isYoutubeLinkOrEmpty = (value: string) => value.trim() === '' || youtubeId(value) !== null
