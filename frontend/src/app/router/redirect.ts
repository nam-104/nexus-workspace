import type { LocationQueryValue } from 'vue-router'

// Where to go after signing in: the ?redirect= of the sign-in URL, which anyone can write. Only a path inside this
// application is accepted; anything that could leave it (another site, a protocol-relative URL, a backslash trick)
// becomes the home page.
export function safeRedirect(value: LocationQueryValue | LocationQueryValue[] | undefined): string {
  const candidate = Array.isArray(value) ? value[0] : value
  if (typeof candidate !== 'string') return '/'
  // eslint-disable-next-line no-control-regex -- a control character in a URL is never legitimate here
  if (!candidate.startsWith('/') || candidate.startsWith('//') || /[\\\u0000-\u001f]/.test(candidate)) return '/'
  return candidate
}
