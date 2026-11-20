import { QueryClient } from '@tanstack/vue-query'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { h } from 'vue'
import { createMemoryHistory, createRouter, type RouteRecordRaw } from 'vue-router'
import { setupHttp } from '@/app/setupHttp'
import { useAuth } from '@/composables/useAuth'
import { usePermission } from '@/composables/usePermission'
import { useTenant } from '@/composables/useTenant'
import { useToast } from '@/composables/useToast'
import { i18n } from '@/i18n'
import { authApi } from '@/services/api/auth'
import { createHttpClient } from '@/services/http'
import { apiError, fakeFetch, json } from '../support/http'
import { permissions, user, workspace } from '../support/auth'

vi.mock('@/services/api/auth', () => ({ authApi: { me: vi.fn(), login: vi.fn(), logout: vi.fn(), workspaces: vi.fn(), myPermissions: vi.fn() } }))

const api = vi.mocked(authApi)
const page = { render: () => h('div') }
const flush = () => new Promise((resolve) => setTimeout(resolve, 0))

const routes: RouteRecordRaw[] = [
  { path: '/', name: 'home', component: page },
  { path: '/roles', name: 'roles', component: page },
  { path: '/login', name: 'login', component: page, meta: { access: 'guest' } },
  { path: '/forgot-password', name: 'forgot-password', component: page, meta: { access: 'public' } },
  { path: '/reset-password', name: 'reset-password', component: page, meta: { access: 'public' } },
  { path: '/workspaces', name: 'workspaces', component: page, meta: { access: 'user' } },
]

// The application wired the way main.ts does it, over a fake network: the page being shown is `at`.
async function setup(at: string, ...answers: Parameters<typeof fakeFetch>) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const router = createRouter({ history: createMemoryHistory(), routes })
  await router.push(at)
  const queryClient = new QueryClient()
  const net = fakeFetch(...answers)
  const client = createHttpClient({ fetch: net.fetch, cookies: () => 'XSRF-TOKEN=t' })
  setupHttp({ router, pinia, queryClient, t: (key, params) => i18n.global.t(key, params ?? {}), client })
  return { router, queryClient, client, net, auth: useAuth(pinia), tenant: useTenant(pinia), permission: usePermission(pinia), toast: useToast() }
}

const messages = () => useToast().toasts.value.map((toast) => `${toast.variant}:${toast.message}`)
const attempt = (promise: Promise<unknown>) => promise.catch(() => undefined)

beforeEach(() => {
  localStorage.clear()
  vi.resetAllMocks()
  // Choosing a workspace makes the permission store read its permissions, as in the application.
  api.myPermissions.mockResolvedValue(permissions())
  useToast().clear()
})

describe('the workspace header', () => {
  it('names the workspace the person chose, and nothing when none is chosen', async () => {
    const { client, net, tenant } = await setup('/roles', json(200, {}))
    await client.get('/roles')
    tenant.currentId = 'tenant-9'
    await client.get('/roles')
    expect(net.calls[0]?.headers['X-Tenant-ID']).toBeUndefined()
    expect(net.calls[1]?.headers['X-Tenant-ID']).toBe('tenant-9')
  })
})

describe('401: the session ended', () => {
  it('clears the person and sends them to sign in, remembering the page', async () => {
    const { client, auth, router } = await setup('/roles', apiError(401, 'unauthenticated'))
    api.login.mockResolvedValue(user())
    await auth.login('a@b.c', 'x')
    await attempt(client.get('/roles'))
    await flush()
    expect(auth.status).toBe('guest')
    expect(router.currentRoute.value.name).toBe('login')
    expect(router.currentRoute.value.query.redirect).toBe('/roles')
  })

  it('does nothing for the 401 of the very first /me, when nobody is signed in yet', async () => {
    const { client, auth, router } = await setup('/roles', apiError(401, 'unauthenticated'))
    await attempt(client.get('/me'))
    await flush()
    expect(auth.status).toBe('unknown')
    expect(router.currentRoute.value.name).toBe('roles')
  })

  it('clears the person but does not move a visitor who is on a public page', async () => {
    const { client, auth, router } = await setup('/forgot-password', apiError(401, 'unauthenticated'))
    api.login.mockResolvedValue(user())
    await auth.login('a@b.c', 'x')
    await attempt(client.get('/roles'))
    await flush()
    expect(auth.status).toBe('guest')
    expect(router.currentRoute.value.name).toBe('forgot-password')
  })

  it('drops the workspaces and permissions of the person who was signed out', async () => {
    const { client, auth, tenant, permission } = await setup('/roles', apiError(401, 'unauthenticated'))
    api.login.mockResolvedValue(user())
    api.workspaces.mockResolvedValue([workspace('a')])
    api.myPermissions.mockResolvedValue(permissions({ 'role.view': 'TENANT' }))
    await auth.login('a@b.c', 'x')
    await tenant.load()
    await permission.load()
    await attempt(client.get('/roles'))
    expect(tenant.workspaces).toEqual([])
    expect(permission.can('role.view')).toBe(false)
  })

  it('shows no toast: going to the sign-in page is the message', async () => {
    const { client, auth } = await setup('/roles', apiError(401, 'unauthenticated'))
    api.login.mockResolvedValue(user())
    await auth.login('a@b.c', 'x')
    await attempt(client.get('/roles'))
    expect(messages()).toEqual([])
  })
})

describe('the workspace was refused', () => {
  it.each([
    ['403 not_a_member', apiError(403, 'not_a_member'), 'removed'],
    ['400 tenant_not_identified', apiError(400, 'tenant_not_identified'), 'unavailable'],
  ])('%s: forgets it and sends the person to choose again, saying why', async (_name, answer, reason) => {
    const { client, tenant, router } = await setup('/roles', answer)
    tenant.currentId = 'closed'
    await attempt(client.get('/roles'))
    await flush()
    expect(tenant.currentId).toBeNull()
    expect(sessionStorage.getItem('nexus.tenant')).toBeNull()
    expect(router.currentRoute.value.name).toBe('workspaces')
    expect(router.currentRoute.value.query.redirect).toBe('/roles')
    expect(router.currentRoute.value.query.reason).toBe(reason)
  })

  it('does not move a person who is already choosing a workspace', async () => {
    const { client, tenant, router } = await setup('/workspaces', apiError(403, 'not_a_member'))
    tenant.currentId = 'closed'
    await attempt(client.get('/roles'))
    await flush()
    expect(router.currentRoute.value.name).toBe('workspaces')
    expect(tenant.currentId).toBeNull()
  })
})

describe('403 forbidden', () => {
  it('says so and reads the permissions again, in case the roles just changed', async () => {
    const { client, tenant, permission } = await setup('/roles', apiError(403, 'forbidden'))
    api.myPermissions.mockResolvedValueOnce(permissions({ 'role.view': 'TENANT' })).mockResolvedValueOnce(permissions({}))
    tenant.currentId = 'a'
    await flush()
    expect(permission.can('role.view')).toBe(true)

    await attempt(client.delete('/roles/1'))
    await flush()

    expect(messages()).toEqual(['error:Bạn không có quyền thực hiện thao tác này.'])
    expect(api.myPermissions).toHaveBeenCalledTimes(2)
    expect(permission.can('role.view')).toBe(false)
  })

  it('does not read permissions when no workspace is chosen', async () => {
    const { client } = await setup('/roles', apiError(403, 'forbidden'))
    await attempt(client.get('/x'))
    await flush()
    expect(api.myPermissions).not.toHaveBeenCalled()
    expect(messages()).toHaveLength(1)
  })
})

describe('429, 5xx and no network', () => {
  it('tells how long to wait', async () => {
    const { client } = await setup('/roles', apiError(429, 'too_many_requests', 'm', undefined, { 'Retry-After': '30' }))
    await attempt(client.get('/x'))
    expect(messages()).toEqual(['warning:Bạn thao tác quá nhanh. Thử lại sau 30 giây.'])
  })

  it('still warns when the server did not say how long', async () => {
    const { client } = await setup('/roles', apiError(429, 'too_many_requests'))
    await attempt(client.get('/x'))
    expect(messages()).toEqual(['warning:Bạn thao tác quá nhanh. Vui lòng thử lại sau ít phút.'])
  })

  it.each(['/login', '/forgot-password', '/reset-password'])('leaves %s to show its own countdown', async (path) => {
    const { client } = await setup(path, apiError(429, 'too_many_requests', 'm', undefined, { 'Retry-After': '30' }))
    await attempt(client.get('/x'))
    expect(messages()).toEqual([])
  })

  it('apologises for a server error', async () => {
    const { client } = await setup('/roles', apiError(500, 'server_error'))
    await attempt(client.get('/x'))
    expect(messages()).toEqual(['error:Máy chủ gặp sự cố. Vui lòng thử lại.'])
  })

  it('tells the person when the network is down', async () => {
    const { client } = await setup('/roles', new TypeError('Failed to fetch'))
    await attempt(client.get('/x'))
    expect(messages()).toEqual(['error:Không kết nối được tới máy chủ. Kiểm tra mạng rồi thử lại.'])
  })
})

describe('errors the screen handles itself', () => {
  it.each([
    ['422 validation', apiError(422, 'validation_failed', 'm', { email: ['Required.'] })],
    ['409 business rule', apiError(409, 'role_code_taken')],
    ['404 not found', apiError(404, 'not_found')],
  ])('%s: no toast, no move', async (_name, answer) => {
    const { client, router } = await setup('/roles', answer)
    await attempt(client.post('/x', {}))
    await flush()
    expect(messages()).toEqual([])
    expect(router.currentRoute.value.name).toBe('roles')
  })
})

describe('what was fetched for one workspace or person', () => {
  it('is dropped when the workspace changes, and what is on its way is stopped', async () => {
    const { queryClient, tenant } = await setup('/roles')
    queryClient.setQueryData(['roles'], [1])
    const cancel = vi.spyOn(queryClient, 'cancelQueries')
    tenant.currentId = 'other'
    expect(cancel).toHaveBeenCalledOnce()
    expect(queryClient.getQueryData(['roles'])).toBeUndefined()
  })

  it('is dropped when the person signs out', async () => {
    const { queryClient, auth } = await setup('/roles')
    api.login.mockResolvedValue(user())
    await auth.login('a@b.c', 'x')
    queryClient.setQueryData(['employees'], [1])
    auth.clear()
    expect(queryClient.getQueryData(['employees'])).toBeUndefined()
  })

  it('is kept when the person signs in', async () => {
    const { queryClient, auth } = await setup('/roles')
    api.login.mockResolvedValue(user())
    queryClient.setQueryData(['public'], [1])
    await auth.login('a@b.c', 'x')
    expect(queryClient.getQueryData(['public'])).toEqual([1])
  })
})
