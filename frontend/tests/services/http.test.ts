import { describe, expect, it, vi } from 'vitest'
import { ApiError, createHttpClient, isApiError, type HttpHooks } from '@/services/http'
import { apiError, fakeFetch, json } from '../support/http'

function client(fetch: typeof globalThis.fetch, cookies = 'XSRF-TOKEN=tok', tenantId: string | null = null) {
  let counter = 0
  const http = createHttpClient({ fetch, cookies: () => cookies, requestId: () => `req-${++counter}` })
  const hooks = {
    tenantId: vi.fn(() => tenantId),
    onUnauthenticated: vi.fn(),
    onNotMember: vi.fn(),
    onTenantInvalid: vi.fn(),
    onForbidden: vi.fn(),
    onRateLimited: vi.fn(),
    onServerError: vi.fn(),
  } satisfies HttpHooks
  http.setHooks(hooks)
  return { http, hooks }
}

const caught = async (promise: Promise<unknown>): Promise<ApiError> => {
  try {
    await promise
  } catch (error) {
    return error as ApiError
  }
  throw new Error('It did not fail.')
}

describe('request basics', () => {
  it('sends a JSON-friendly GET to /api/v1 with the cookie session', async () => {
    const { fetch, calls } = fakeFetch(json(200, { data: 1 }))
    const { http } = client(fetch)
    expect(await http.get('/me')).toEqual({ data: 1 })
    expect(calls[0]).toMatchObject({ url: '/api/v1/me', method: 'GET', credentials: 'include' })
    expect(calls[0]?.headers.Accept).toBe('application/json')
  })

  it('gives every request its own X-Request-ID', async () => {
    const { fetch, calls } = fakeFetch(json(200, {}))
    const { http } = client(fetch)
    await http.get('/a')
    await http.get('/b')
    expect(calls.map((call) => call.headers['X-Request-ID'])).toEqual(['req-1', 'req-2'])
  })

  it('writes the query in the API names, leaving out empty values', async () => {
    const { fetch, calls } = fakeFetch(json(200, {}))
    await client(fetch).http.get('/employees', { query: { page: 2, per_page: 50, sort: '-name', 'filter[status]': 'ACTIVE', skip: undefined, none: null, flag: false } })
    const url = new URL(calls[0]?.url ?? '', 'http://x')
    expect(url.pathname).toBe('/api/v1/employees')
    expect(Object.fromEntries(url.searchParams)).toEqual({ page: '2', per_page: '50', sort: '-name', 'filter[status]': 'ACTIVE', flag: 'false' })
  })

  it('adds no query string when there is nothing to send', async () => {
    const { fetch, calls } = fakeFetch(json(200, {}))
    await client(fetch).http.get('/me', { query: { a: undefined } })
    expect(calls[0]?.url).toBe('/api/v1/me')
  })

  it('sends a body as JSON with its content type, and none without a body', async () => {
    const { fetch, calls } = fakeFetch(json(200, {}))
    const { http } = client(fetch)
    await http.post('/roles', { name: 'HR' })
    await http.post('/auth/logout')
    expect(calls[0]).toMatchObject({ body: { name: 'HR' } })
    expect(calls[0]?.headers['Content-Type']).toBe('application/json')
    expect(calls[1]?.body).toBeUndefined()
    expect(calls[1]?.headers['Content-Type']).toBeUndefined()
  })

  it('answers undefined for 204 and the parsed body otherwise', async () => {
    const { fetch } = fakeFetch(new Response(null, { status: 204 }))
    expect(await client(fetch).http.delete('/roles/1')).toBeUndefined()
  })

  it('uses the verb of each helper', async () => {
    const { fetch, calls } = fakeFetch(json(200, {}))
    const { http } = client(fetch)
    await http.put('/a', {})
    await http.patch('/a', {})
    await http.delete('/a')
    expect(calls.map((call) => call.method)).toEqual(['PUT', 'PATCH', 'DELETE'])
  })

  it('passes the abort signal on', async () => {
    const { fetch } = fakeFetch(json(200, {}))
    const controller = new AbortController()
    await client(fetch).http.get('/me', { signal: controller.signal })
    expect(vi.mocked(fetch).mock.calls[0]?.[1]?.signal).toBe(controller.signal)
  })
})

describe('workspace header', () => {
  it('names the chosen workspace', async () => {
    const { fetch, calls } = fakeFetch(json(200, {}))
    await client(fetch, 'XSRF-TOKEN=t', 'tenant-1').http.get('/roles')
    expect(calls[0]?.headers['X-Tenant-ID']).toBe('tenant-1')
  })

  it('sends none when no workspace is chosen', async () => {
    const { fetch, calls } = fakeFetch(json(200, {}))
    await client(fetch).http.get('/roles')
    expect(calls[0]?.headers['X-Tenant-ID']).toBeUndefined()
  })

  it('sends none for a request of the person, even with a workspace chosen', async () => {
    const { fetch, calls } = fakeFetch(json(200, {}))
    await client(fetch, 'XSRF-TOKEN=t', 'tenant-1').http.get('/workspaces', { tenantless: true })
    expect(calls[0]?.headers['X-Tenant-ID']).toBeUndefined()
  })
})

describe('CSRF', () => {
  it('sends no token and fetches no cookie for a read', async () => {
    const { fetch, calls } = fakeFetch(json(200, {}))
    await client(fetch, '').http.get('/me')
    expect(calls).toHaveLength(1)
    expect(calls[0]?.headers['X-XSRF-TOKEN']).toBeUndefined()
  })

  it('sends no token with a read even when the cookie is there', async () => {
    const { fetch, calls } = fakeFetch(json(200, {}))
    await client(fetch, 'XSRF-TOKEN=tok').http.get('/me')
    expect(calls[0]?.headers['X-XSRF-TOKEN']).toBeUndefined()
  })

  it.each(['post', 'put', 'patch', 'delete'] as const)('sends the decoded token with a %s', async (verb) => {
    const { fetch, calls } = fakeFetch(json(200, {}))
    const { http } = client(fetch, 'other=1; XSRF-TOKEN=a%3Db%2Fc; last=2')
    await (verb === 'delete' ? http.delete('/x') : http[verb]('/x', {}))
    expect(calls[0]?.headers['X-XSRF-TOKEN']).toBe('a=b/c')
  })

  it('keeps an = inside the cookie value', async () => {
    const { fetch, calls } = fakeFetch(json(200, {}))
    await client(fetch, 'XSRF-TOKEN=abc==').http.post('/x', {})
    expect(calls[0]?.headers['X-XSRF-TOKEN']).toBe('abc==')
  })

  it('does not take a cookie whose name only ends the same way', async () => {
    const { fetch, calls } = fakeFetch(json(200, {}), json(200, {}))
    let cookies = 'MY-XSRF-TOKEN=nope'
    const http = createHttpClient({ fetch, cookies: () => cookies })
    const send = http.post('/x', {})
    cookies = 'XSRF-TOKEN=real'
    await send
    expect(calls[0]?.url).toBe('/sanctum/csrf-cookie')
    expect(calls[1]?.headers['X-XSRF-TOKEN']).toBe('real')
  })

  it('fetches the cookie before the first write and uses the token it brings', async () => {
    const { fetch, calls } = fakeFetch(new Response(null, { status: 204 }), json(200, {}))
    let cookies = ''
    vi.mocked(fetch).mockImplementationOnce(async (...args) => {
      cookies = 'XSRF-TOKEN=fresh'
      calls.push({ url: String(args[0]), method: 'GET', headers: {}, body: undefined, credentials: args[1]?.credentials })
      return new Response(null, { status: 204 })
    })
    await createHttpClient({ fetch, cookies: () => cookies }).post('/auth/login', { a: 1 })
    expect(calls.map((call) => call.url)).toEqual(['/sanctum/csrf-cookie', '/api/v1/auth/login'])
    expect(calls[1]?.headers['X-XSRF-TOKEN']).toBe('fresh')
    expect(calls[0]?.credentials).toBe('include')
  })

  it('lets parallel writes share one trip for the cookie', async () => {
    const { fetch, calls } = fakeFetch(json(200, {}))
    const http = createHttpClient({ fetch, cookies: () => '' })
    await Promise.all([http.post('/a', {}), http.post('/b', {}), http.post('/c', {})])
    expect(calls.filter((call) => call.url === '/sanctum/csrf-cookie')).toHaveLength(1)
  })

  it('fetches a fresh cookie after a 419 and sends the request once more', async () => {
    const { fetch, calls } = fakeFetch(apiError(419, 'csrf_mismatch'), json(200, {}), json(200, { data: 'ok' }))
    const { http } = client(fetch)
    expect(await http.post('/roles', { a: 1 })).toEqual({ data: 'ok' })
    expect(calls.map((call) => call.url)).toEqual(['/api/v1/roles', '/sanctum/csrf-cookie', '/api/v1/roles'])
    expect(calls[2]?.body).toEqual({ a: 1 })
  })

  it('gives up after one retry: a second 419 is the answer', async () => {
    const { fetch, calls } = fakeFetch(apiError(419, 'csrf_mismatch'))
    const { http } = client(fetch)
    expect((await caught(http.post('/roles', {}))).status).toBe(419)
    expect(calls).toHaveLength(3)
  })
})

describe('errors', () => {
  it('turns the error format into an ApiError with code, message, fields and request id', async () => {
    const { fetch } = fakeFetch(apiError(422, 'validation_failed', 'Invalid.', { email: ['Required.'] }, { 'X-Request-ID': 'srv-9' }))
    const { http, hooks } = client(fetch)
    const error = await caught(http.post('/x', {}))
    expect(error).toBeInstanceOf(ApiError)
    expect(error).toMatchObject({ status: 422, code: 'validation_failed', message: 'Invalid.', fields: { email: ['Required.'] }, requestId: 'srv-9', retryAfter: null })
    expect(Object.values(hooks).filter((hook) => hook !== hooks.tenantId).every((hook) => hook.mock.calls.length === 0)).toBe(true)
  })

  it('leaves a business error (409) to the screen', async () => {
    const { fetch } = fakeFetch(apiError(409, 'role_code_taken'))
    const { http, hooks } = client(fetch)
    expect((await caught(http.post('/roles', {}))).code).toBe('role_code_taken')
    expect(hooks.onForbidden).not.toHaveBeenCalled()
    expect(hooks.onServerError).not.toHaveBeenCalled()
  })

  it('keeps the rest of the error details, for the screens that explain more (the permissions a change was missing)', async () => {
    const response = new Response(JSON.stringify({ error: { code: 'role_exceeds_your_permissions', message: 'm', details: { permissions: ['role.view'] } } }), { status: 403, headers: { 'Content-Type': 'application/json' } })
    const error = await caught(client(fakeFetch(response).fetch).http.put('/roles/1/permissions', {}))
    expect(error.details).toEqual({ permissions: ['role.view'] })
    expect(error.fields).toEqual({})
  })

  it('leaves a 403 that names a business reason to the screen: no "not allowed" message on top of the explanation', async () => {
    const { fetch } = fakeFetch(apiError(403, 'role_exceeds_your_permissions'), apiError(403, 'role_held_by_you'))
    const { http, hooks } = client(fetch)
    expect((await caught(http.put('/roles/1/permissions', {}))).code).toBe('role_exceeds_your_permissions')
    expect((await caught(http.put('/roles/1/permissions', {}))).code).toBe('role_held_by_you')
    expect(hooks.onForbidden).not.toHaveBeenCalled()
    expect(hooks.onNotMember).not.toHaveBeenCalled()
  })

  it('has no details when the error brings none', async () => {
    const { fetch } = fakeFetch(apiError(404, 'not_found'))
    expect((await caught(client(fetch).http.get('/x'))).details).toEqual({})
  })

  it('has empty fields when the error brings none', async () => {
    const { fetch } = fakeFetch(apiError(404, 'not_found'))
    expect((await caught(client(fetch).http.get('/x'))).fields).toEqual({})
  })

  it('reads an answer that is not JSON by its status', async () => {
    const { fetch } = fakeFetch(new Response('<html>Bad gateway</html>', { status: 502, statusText: 'Bad Gateway' }))
    const { http, hooks } = client(fetch)
    expect(await caught(http.get('/x'))).toMatchObject({ status: 502, code: 'server_error', message: 'Bad Gateway' })
    expect(hooks.onServerError).toHaveBeenCalledOnce()
  })

  it('uses request_failed for a 4xx without the error format', async () => {
    const { fetch } = fakeFetch(new Response('no', { status: 404 }))
    expect((await caught(client(fetch).http.get('/x'))).code).toBe('request_failed')
  })

  it('reports a failure to reach the server as status 0, network_error', async () => {
    const { fetch } = fakeFetch(new TypeError('Failed to fetch'))
    const { http, hooks } = client(fetch)
    expect(await caught(http.get('/x'))).toMatchObject({ status: 0, code: 'network_error', message: 'Failed to fetch' })
    expect(hooks.onServerError).toHaveBeenCalledOnce()
  })

  it('lets an abort through as it is, without a hook', async () => {
    const abort = new DOMException('Aborted', 'AbortError')
    const { fetch } = fakeFetch(abort)
    const { http, hooks } = client(fetch)
    await expect(http.get('/x')).rejects.toBe(abort)
    expect(hooks.onServerError).not.toHaveBeenCalled()
  })

  it('treats a failed trip for the CSRF cookie as a network failure', async () => {
    const { fetch } = fakeFetch(new TypeError('offline'))
    const http = createHttpClient({ fetch, cookies: () => '' })
    const onServerError = vi.fn()
    http.setHooks({ onServerError })
    expect(await caught(http.post('/x', {}))).toMatchObject({ status: 0, code: 'network_error' })
    expect(onServerError).toHaveBeenCalledOnce()
  })
})

describe('hooks', () => {
  const cases: Array<[string, Response, keyof Omit<HttpHooks, 'tenantId'>]> = [
    ['401 signed out', apiError(401, 'unauthenticated'), 'onUnauthenticated'],
    ['403 not a member', apiError(403, 'not_a_member'), 'onNotMember'],
    ['403 forbidden', apiError(403, 'forbidden'), 'onForbidden'],
    ['400 tenant not identified', apiError(400, 'tenant_not_identified'), 'onTenantInvalid'],
    ['429 too many requests', apiError(429, 'too_many_requests'), 'onRateLimited'],
    ['500 server error', apiError(500, 'server_error'), 'onServerError'],
    ['503 unavailable', new Response('', { status: 503 }), 'onServerError'],
  ]

  it.each(cases)('%s runs exactly its hook', async (_name, response, expected) => {
    const { fetch } = fakeFetch(response)
    const { http, hooks } = client(fetch)
    await caught(http.get('/x'))
    for (const [name, hook] of Object.entries(hooks)) {
      if (name === 'tenantId') continue
      expect(hook.mock.calls.length, name).toBe(name === expected ? 1 : 0)
    }
  })

  it('runs the hook with the error, before the caller sees it', async () => {
    const { fetch } = fakeFetch(apiError(401, 'unauthenticated'))
    const { http, hooks } = client(fetch)
    const order: string[] = []
    hooks.onUnauthenticated.mockImplementation(() => order.push('hook'))
    await http.get('/x').catch(() => order.push('caller'))
    expect(order).toEqual(['hook', 'caller'])
    expect(hooks.onUnauthenticated.mock.calls[0]?.[0]).toBeInstanceOf(ApiError)
  })

  it('does not run a 400 that is not about the workspace through the hook', async () => {
    const { fetch } = fakeFetch(apiError(400, 'bad_request'))
    const { http, hooks } = client(fetch)
    await caught(http.get('/x'))
    expect(hooks.onTenantInvalid).not.toHaveBeenCalled()
  })

  it('runs no hook for a silent request, and still fails', async () => {
    const { fetch } = fakeFetch(apiError(401, 'unauthenticated'))
    const { http, hooks } = client(fetch)
    expect((await caught(http.get('/me', { silent: true }))).status).toBe(401)
    expect(hooks.onUnauthenticated).not.toHaveBeenCalled()
  })

  it('runs no hook for a silent network failure either', async () => {
    const { fetch } = fakeFetch(new TypeError('x'))
    const { http, hooks } = client(fetch)
    await caught(http.get('/x', { silent: true }))
    expect(hooks.onServerError).not.toHaveBeenCalled()
  })

  it('works before any hook is set', async () => {
    const { fetch } = fakeFetch(apiError(401, 'unauthenticated'))
    const http = createHttpClient({ fetch, cookies: () => '' })
    expect((await caught(http.get('/x'))).status).toBe(401)
  })

  it('keeps the hooks it was not given as no-ops', async () => {
    const { fetch } = fakeFetch(apiError(429, 'too_many_requests'))
    const http = createHttpClient({ fetch, cookies: () => '' })
    http.setHooks({ onUnauthenticated: vi.fn() })
    expect((await caught(http.get('/x'))).status).toBe(429)
  })
})

describe('Retry-After', () => {
  it('reads the seconds to wait', async () => {
    const { fetch } = fakeFetch(apiError(429, 'too_many_requests', 'm', undefined, { 'Retry-After': '42' }))
    expect((await caught(client(fetch).http.get('/x'))).retryAfter).toBe(42)
  })

  it.each([undefined, 'soon', '0', '-3'])('is null for %s', async (value) => {
    const { fetch } = fakeFetch(apiError(429, 'too_many_requests', 'm', undefined, value === undefined ? {} : { 'Retry-After': value }))
    expect((await caught(client(fetch).http.get('/x'))).retryAfter).toBeNull()
  })
})

describe('isApiError', () => {
  it('recognises an ApiError, optionally by code', () => {
    const error = new ApiError({ status: 403, code: 'forbidden', message: 'x' })
    expect(isApiError(error)).toBe(true)
    expect(isApiError(error, 'forbidden')).toBe(true)
    expect(isApiError(error, 'not_a_member')).toBe(false)
  })

  it('rejects anything else', () => {
    expect(isApiError(new Error('x'))).toBe(false)
    expect(isApiError({ status: 403, code: 'forbidden' })).toBe(false)
    expect(isApiError(null)).toBe(false)
  })
})
