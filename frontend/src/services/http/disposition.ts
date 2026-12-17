// The file name a download suggests, from the Content-Disposition header: `filename*=UTF-8''...` (RFC 5987) when it is there,
// else `filename="..."`. Only the last part of a path is kept and the characters a file system refuses are dropped, so a name
// the server sent can never point outside the folder the browser saves to. Null when there is no usable name.
const REFUSED = new Set(['\\', '/', ':', '*', '?', '"', '<', '>', '|'])

const isControl = (char: string): boolean => char.charCodeAt(0) < 32 || char.charCodeAt(0) === 127

function clean(name: string): string | null {
  const last = name.split(/[\\/]/).pop() ?? ''
  const safe = [...last].filter((char) => !REFUSED.has(char) && !isControl(char)).join('').trim()
  return safe === '' || safe === '.' || safe === '..' ? null : safe
}

export function filenameOf(header: string | null): string | null {
  if (header === null) return null
  const encoded = /filename\*\s*=\s*([^']*)'[^']*'([^;]+)/i.exec(header)
  if (encoded?.[2] !== undefined) {
    try {
      const name = clean(decodeURIComponent(encoded[2].trim()))
      if (name !== null) return name
    } catch {
      // A bad escape: fall through to the plain name.
    }
  }
  const plain = /filename\s*=\s*(?:"((?:[^"\\]|\\.)*)"|([^;]+))/i.exec(header)
  const value = plain?.[1] ?? plain?.[2]
  return value === undefined ? null : clean(value.replace(/\\(["\\])/g, '$1').trim())
}
