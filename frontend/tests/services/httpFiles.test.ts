import { afterEach, describe, expect, it, vi } from 'vitest'
import { createHttpClient, type HttpHooks } from '@/services/http'
import { filenameOf } from '@/services/http/disposition'
import { saveFile } from '@/utils/saveFile'
import { apiError, fakeFetch, json } from '../support/http'

function client(fetch: typeof globalThis.fetch, cookies = 'XSRF-TOKEN=tok', tenantId: string | null = 'tenant-1') {
  const http = createHttpClient({ fetch, cookies: () => cookies, requestId: () => 'req-1' })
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

const csv = (body = 'a,b\r\n', headers: Record<string, string> = {}) =>
  new Response(body, { status: 200, headers: { 'Content-Type': 'text/csv; charset=UTF-8', 'Content-Disposition': 'attachment; filename="employees-20261217.csv"', ...headers } })

afterEach(() => vi.restoreAllMocks())

describe('a multipart body (FormData)', () => {
  const form = () => {
    const data = new FormData()
    data.append('mode', 'dry_run')
    data.append('file', new Blob(['a,b\r\n'], { type: 'text/csv' }), 'staff.csv')
    return data
  }

  it('is sent as it is: no JSON text, and no Content-Type, so the browser writes the boundary', async () => {
    const { fetch, calls } = fakeFetch(json(202, { data: {} }))
    const body = form()
    await client(fetch).http.post('/employees/imports', body)
    expect(calls[0]?.body).toBe(body)
    expect(calls[0]?.headers['Content-Type']).toBeUndefined()
  })

  it('still carries the CSRF token, the workspace and the request id', async () => {
    const { fetch, calls } = fakeFetch(json(202, { data: {} }))
    await client(fetch).http.post('/employees/imports', form())
    expect(calls[0]?.headers['X-XSRF-TOKEN']).toBe('tok')
    expect(calls[0]?.headers['X-Tenant-ID']).toBe('tenant-1')
    expect(calls[0]?.headers['X-Request-ID']).toBe('req-1')
    expect(calls[0]?.headers.Accept).toBe('application/json')
  })

  it('answers a 419 with a fresh CSRF cookie and sends the same form once more', async () => {
    const { fetch, calls } = fakeFetch(apiError(419, 'csrf_mismatch'), new Response(null, { status: 204 }), json(202, { data: {} }))
    const body = form()
    await client(fetch).http.post('/employees/imports', body)
    expect(calls.map((call) => call.url)).toEqual(['/api/v1/employees/imports', '/sanctum/csrf-cookie', '/api/v1/employees/imports'])
    expect(calls[2]?.body).toBe(body)
  })

  it('turns a refusal into an ApiError with its code, its fields and its details', async () => {
    const { fetch } = fakeFetch(json(403, { error: { code: 'import_columns_forbidden', message: 'm', details: { groups: ['salary'] } } }))
    await expect(client(fetch).http.post('/employees/imports', form())).rejects.toMatchObject({ status: 403, code: 'import_columns_forbidden', details: { groups: ['salary'] } })
  })

  it('leaves a plain object as JSON, as before', async () => {
    const { fetch, calls } = fakeFetch(json(200, { data: {} }))
    await client(fetch).http.post('/teams', { name: 'Backend' })
    expect(calls[0]?.headers['Content-Type']).toBe('application/json')
    expect(calls[0]?.body).toEqual({ name: 'Backend' })
  })
})

describe('a download', () => {
  it('asks for a CSV (JSON for a failure), with the cookie session and the workspace, and hands back the file and its name', async () => {
    const { fetch, calls } = fakeFetch(csv('\uFEFFa,b\r\n'))
    const file = await client(fetch).http.download('/employees/export', { query: { 'filter[status]': 'ACTIVE', sort: 'employee_code' } })
    expect(calls[0]).toMatchObject({ url: '/api/v1/employees/export?filter%5Bstatus%5D=ACTIVE&sort=employee_code', method: 'GET', credentials: 'include' })
    expect(calls[0]?.headers.Accept).toBe('text/csv, application/json')
    expect(calls[0]?.headers['X-Tenant-ID']).toBe('tenant-1')
    expect(file.filename).toBe('employees-20261217.csv')
    expect(await file.blob.text()).toContain('a,b')
  })

  it('has no name when the answer gives none', async () => {
    const { fetch } = fakeFetch(new Response('x', { status: 200, headers: { 'Content-Type': 'text/csv' } }))
    expect((await client(fetch).http.download('/employees/export')).filename).toBeNull()
  })

  it('reads a failure as an ApiError from its JSON, details included (422 export_too_large)', async () => {
    const { fetch } = fakeFetch(json(422, { error: { code: 'export_too_large', message: 'm', details: { limit: 10000, count: 12000 } } }))
    await expect(client(fetch).http.download('/employees/export')).rejects.toMatchObject({ status: 422, code: 'export_too_large', details: { limit: 10000, count: 12000 } })
  })

  it('runs the hook of the failure: a plain 403 announces itself, a business 403 is left to the screen', async () => {
    const { fetch } = fakeFetch(apiError(403, 'forbidden'))
    const { http, hooks } = client(fetch)
    await expect(http.download('/employees/export')).rejects.toMatchObject({ status: 403 })
    expect(hooks.onForbidden).toHaveBeenCalledTimes(1)
  })

  it('treats a failure that is not JSON as a plain failure of its status', async () => {
    const { fetch } = fakeFetch(new Response('<html>bad gateway</html>', { status: 502, headers: { 'Content-Type': 'text/html' } }))
    const { http, hooks } = client(fetch)
    await expect(http.download('/employees/export')).rejects.toMatchObject({ status: 502, code: 'server_error' })
    expect(hooks.onServerError).toHaveBeenCalledTimes(1)
  })

  it('does not run a hook for a silent call', async () => {
    const { fetch } = fakeFetch(apiError(403, 'forbidden'))
    const { http, hooks } = client(fetch)
    await expect(http.download('/employees/export', { silent: true })).rejects.toMatchObject({ status: 403 })
    expect(hooks.onForbidden).not.toHaveBeenCalled()
  })

  it('reports a lost network as an ApiError of status 0', async () => {
    const { fetch } = fakeFetch(new TypeError('Failed to fetch'))
    await expect(client(fetch).http.download('/employees/export')).rejects.toMatchObject({ status: 0, code: 'network_error' })
  })
})

describe('filenameOf', () => {
  it.each([
    ['attachment; filename="employees-20261217.csv"', 'employees-20261217.csv'],
    ['attachment; filename=employees.csv', 'employees.csv'],
    ["attachment; filename*=UTF-8''nh%C3%A2n-vi%C3%AAn.csv", 'nhân-viên.csv'],
    ['attachment; filename="fallback.csv"; filename*=UTF-8\'\'r%C3%A9al.csv', 'réal.csv'],
    ['attachment; filename="a\\"b.csv"', 'ab.csv'],
  ])('reads %s', (header, name) => {
    expect(filenameOf(header)).toBe(name)
  })

  it.each([
    [null],
    [''],
    ['attachment'],
    ['attachment; filename=""'],
    ['attachment; filename=".."'],
    ['attachment; filename="/"'],
  ])('has no name in %s', (header) => {
    expect(filenameOf(header)).toBeNull()
  })

  it('keeps only the last part of a path and drops what a file system refuses, so a name cannot leave the download folder', () => {
    expect(filenameOf('attachment; filename="../../etc/passwd"')).toBe('passwd')
    expect(filenameOf('attachment; filename="C:\\Windows\\evil.csv"')).toBe('evil.csv')
    expect(filenameOf('attachment; filename="a:b*c?.csv"')).toBe('abc.csv')
    expect(filenameOf("attachment; filename*=UTF-8''..%2F..%2Fx.csv")).toBe('x.csv')
  })

  it('falls back to the plain name when the encoded one is broken', () => {
    expect(filenameOf('attachment; filename="ok.csv"; filename*=UTF-8\'\'%E0%A4%A')).toBe('ok.csv')
  })
})

describe('saveFile', () => {
  it('clicks a temporary link that carries the name, then removes it and drops the address', async () => {
    const create = vi.fn(() => 'blob:fake')
    const revoke = vi.fn()
    vi.stubGlobal('URL', Object.assign(URL, { createObjectURL: create, revokeObjectURL: revoke }))
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})
    saveFile(new Blob(['x']), 'employees.csv')
    expect(click).toHaveBeenCalledTimes(1)
    const link = click.mock.contexts[0] as HTMLAnchorElement
    expect(link.download).toBe('employees.csv')
    expect(link.href).toBe('blob:fake')
    expect(document.querySelector('a[download]')).toBeNull()
    await new Promise((resolve) => setTimeout(resolve, 5))
    expect(revoke).toHaveBeenCalledWith('blob:fake')
    vi.unstubAllGlobals()
  })
})
