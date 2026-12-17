import { ApiError } from '@/services/http/ApiError'
import { filenameOf } from '@/services/http/disposition'

// The one way the application talks to the API: same-origin /api/v1 with the Sanctum cookie session.
//   - writes carry the CSRF token (X-XSRF-TOKEN from the XSRF-TOKEN cookie); a missing cookie is fetched first, and a
//     419 is answered by fetching a fresh one and sending the request once more;
//   - X-Tenant-ID names the workspace (a request, never a proof: the server checks membership every time);
//   - X-Request-ID lets a user report be found in the server logs;
//   - an answer that is not a success becomes an ApiError, and the hooks below run for the kinds every screen
//     handles the same way (signed out, not a member, forbidden, rate limited, server trouble).
// Nothing here stores a token: the session cookie is HttpOnly and belongs to the browser.
export interface HttpHooks {
  tenantId: () => string | null
  onUnauthenticated: (error: ApiError) => void
  onNotMember: (error: ApiError) => void
  onTenantInvalid: (error: ApiError) => void
  onForbidden: (error: ApiError) => void
  onRateLimited: (error: ApiError) => void
  onServerError: (error: ApiError) => void
}

export interface RequestOptions {
  // A FormData goes as it is (multipart, with the boundary the browser writes); anything else goes as JSON.
  body?: unknown
  query?: Record<string, string | number | boolean | null | undefined>
  signal?: AbortSignal
  // Does not send X-Tenant-ID: for what belongs to the person, not a workspace (sign in, /me, /workspaces).
  tenantless?: boolean
  // Runs no hook, so the caller handles the failure itself (the first /me of a page load, a background refresh).
  silent?: boolean
  // What the caller is ready to read; JSON unless the call is a download.
  accept?: string
}

// A file the API answered with, and the name it suggested (from Content-Disposition), when it gave one.
export interface Download {
  blob: Blob
  filename: string | null
}

export interface HttpClientOptions {
  baseUrl?: string
  fetch?: typeof fetch
  cookies?: () => string
  requestId?: () => string
}

const SAFE_METHODS = new Set(['GET', 'HEAD', 'OPTIONS'])
const CSRF_COOKIE_URL = '/sanctum/csrf-cookie'
const NO_HOOKS: HttpHooks = {
  tenantId: () => null,
  onUnauthenticated: () => {},
  onNotMember: () => {},
  onTenantInvalid: () => {},
  onForbidden: () => {},
  onRateLimited: () => {},
  onServerError: () => {},
}

export function createHttpClient(options: HttpClientOptions = {}) {
  const baseUrl = options.baseUrl ?? '/api/v1'
  const send = options.fetch ?? ((input: RequestInfo | URL, init?: RequestInit) => globalThis.fetch(input, init))
  const readCookies = options.cookies ?? (() => document.cookie)
  const newRequestId = options.requestId ?? (() => crypto.randomUUID())
  let hooks: HttpHooks = NO_HOOKS
  let csrfInFlight: Promise<void> | null = null

  function xsrfToken(): string | null {
    for (const part of readCookies().split(';')) {
      const [name, ...value] = part.trim().split('=')
      if (name === 'XSRF-TOKEN') return decodeURIComponent(value.join('='))
    }
    return null
  }

  // Parallel writes share one trip to the server.
  function refreshCsrf(): Promise<void> {
    csrfInFlight ??= send(CSRF_COOKIE_URL, { credentials: 'include', headers: { Accept: 'application/json' } })
      .then(() => undefined)
      .finally(() => {
        csrfInFlight = null
      })
    return csrfInFlight
  }

  function url(path: string, query: RequestOptions['query']): string {
    const params = new URLSearchParams()
    for (const [key, value] of Object.entries(query ?? {})) {
      if (value !== undefined && value !== null) params.set(key, String(value))
    }
    const text = params.toString()
    return `${baseUrl}${path}${text === '' ? '' : `?${text}`}`
  }

  function attempt(method: string, path: string, opts: RequestOptions): Promise<Response> {
    const headers: Record<string, string> = { Accept: opts.accept ?? 'application/json', 'X-Request-ID': newRequestId() }
    const tenantId = opts.tenantless ? null : hooks.tenantId()
    if (tenantId !== null) headers['X-Tenant-ID'] = tenantId
    const multipart = opts.body instanceof FormData
    // Never set the type of a multipart body: the browser adds it, with the boundary that separates the parts.
    if (opts.body !== undefined && !multipart) headers['Content-Type'] = 'application/json'
    if (!SAFE_METHODS.has(method)) {
      const token = xsrfToken()
      if (token !== null) headers['X-XSRF-TOKEN'] = token
    }
    return send(url(path, opts.query), {
      method,
      headers,
      credentials: 'include',
      signal: opts.signal,
      body: opts.body === undefined ? undefined : multipart ? (opts.body as FormData) : JSON.stringify(opts.body),
    })
  }

  async function toError(response: Response): Promise<ApiError> {
    let code = response.status >= 500 ? 'server_error' : 'request_failed'
    let message = response.statusText
    let fields: Record<string, string[]> = {}
    let details: Record<string, unknown> = {}
    try {
      const body = (await response.json()) as { error?: { code?: string; message?: string; details?: { fields?: Record<string, string[]> } & Record<string, unknown> } }
      code = body.error?.code ?? code
      message = body.error?.message ?? message
      fields = body.error?.details?.fields ?? {}
      details = body.error?.details ?? {}
    } catch {
      // Not JSON (the error page of a proxy, for example): the status alone decides.
    }
    const retryAfter = Number(response.headers.get('Retry-After'))
    return new ApiError({
      status: response.status,
      code,
      message,
      fields,
      details,
      retryAfter: Number.isFinite(retryAfter) && retryAfter > 0 ? retryAfter : null,
      requestId: response.headers.get('X-Request-ID'),
    })
  }

  function runHooks(error: ApiError): void {
    if (error.status === 401) hooks.onUnauthenticated(error)
    else if (error.status === 403 && error.code === 'not_a_member') hooks.onNotMember(error)
    // Only the plain "you may not" (the permission middleware's `forbidden`) is the hook's; a 403 that names a business reason
    // (role_exceeds_your_permissions, role_held_by_you...) is explained by the screen that asked.
    else if (error.status === 403 && error.code === 'forbidden') hooks.onForbidden(error)
    else if (error.status === 400 && error.code === 'tenant_not_identified') hooks.onTenantInvalid(error)
    else if (error.status === 429) hooks.onRateLimited(error)
    else if (error.status === 0 || error.status >= 500) hooks.onServerError(error)
  }

  // Sends the request and answers with the response of a success; anything else is an ApiError, after the hooks of its kind.
  async function exchange(method: string, path: string, opts: RequestOptions): Promise<Response> {
    const verb = method.toUpperCase()
    let response: Response
    try {
      if (!SAFE_METHODS.has(verb) && xsrfToken() === null) await refreshCsrf()
      response = await attempt(verb, path, opts)
      if (response.status === 419) {
        await refreshCsrf()
        response = await attempt(verb, path, opts)
      }
    } catch (cause) {
      if (cause instanceof DOMException && cause.name === 'AbortError') throw cause
      const error = new ApiError({ status: 0, code: 'network_error', message: cause instanceof Error ? cause.message : 'Network error' })
      if (!opts.silent) runHooks(error)
      throw error
    }

    if (response.ok) return response
    const error = await toError(response)
    if (!opts.silent) runHooks(error)
    throw error
  }

  async function request<T>(method: string, path: string, opts: RequestOptions = {}): Promise<T> {
    const response = await exchange(method, path, opts)
    return (response.status === 204 ? undefined : await response.json()) as T
  }

  // A file instead of JSON. A failure is still an ApiError read from the JSON the API sends (a 422 `export_too_large`).
  async function download(path: string, opts: RequestOptions = {}): Promise<Download> {
    const response = await exchange('GET', path, { accept: 'text/csv, application/json', ...opts })
    return { blob: await response.blob(), filename: filenameOf(response.headers.get('Content-Disposition')) }
  }

  return {
    request,
    download,
    get: <T>(path: string, opts?: RequestOptions) => request<T>('GET', path, opts),
    post: <T>(path: string, body?: unknown, opts?: RequestOptions) => request<T>('POST', path, { ...opts, body }),
    put: <T>(path: string, body?: unknown, opts?: RequestOptions) => request<T>('PUT', path, { ...opts, body }),
    patch: <T>(path: string, body?: unknown, opts?: RequestOptions) => request<T>('PATCH', path, { ...opts, body }),
    delete: <T>(path: string, opts?: RequestOptions) => request<T>('DELETE', path, opts),
    setHooks(next: Partial<HttpHooks>): void {
      hooks = { ...NO_HOOKS, ...next }
    },
  }
}

export const http = createHttpClient()
