import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useAuth } from '@/composables/useAuth'
import { usePermission } from '@/composables/usePermission'
import { useTenant } from '@/composables/useTenant'
import { authApi } from '@/services/api/auth'
import { ApiError } from '@/services/http'
import type { User } from '@/types/auth'
import { deferred, permissions, user, workspace } from '../support/auth'

vi.mock('@/services/api/auth', () => ({ authApi: { me: vi.fn(), login: vi.fn(), logout: vi.fn(), workspaces: vi.fn(), myPermissions: vi.fn() } }))

const api = vi.mocked(authApi)
const unauthenticated = () => new ApiError({ status: 401, code: 'unauthenticated', message: 'x' })

beforeEach(() => {
  localStorage.clear()
  vi.resetAllMocks()
  setActivePinia(createPinia())
})

describe('useAuth: who is signed in', () => {
  it('starts unknown, with nobody', () => {
    const auth = useAuth()
    expect(auth.status).toBe('unknown')
    expect(auth.user).toBeNull()
  })

  it('becomes authed with the profile when /me answers', async () => {
    api.me.mockResolvedValue(user({ full_name: 'Bình' }))
    const auth = useAuth()
    await auth.bootstrap()
    expect(auth.status).toBe('authed')
    expect(auth.user?.full_name).toBe('Bình')
  })

  it('becomes guest when /me says nobody is signed in', async () => {
    api.me.mockRejectedValue(unauthenticated())
    const auth = useAuth()
    await auth.bootstrap()
    expect(auth.status).toBe('guest')
    expect(auth.user).toBeNull()
  })

  it('also ends as guest when the server is in trouble, rather than staying unknown for ever', async () => {
    api.me.mockRejectedValue(new ApiError({ status: 500, code: 'server_error', message: 'x' }))
    const auth = useAuth()
    await auth.bootstrap()
    expect(auth.status).toBe('guest')
  })

  it('does not hide a mistake in the code: an error that is not an ApiError is thrown and the state stays unknown', async () => {
    api.me.mockRejectedValueOnce(new TypeError('bug')).mockResolvedValue(user())
    const auth = useAuth()
    await expect(auth.bootstrap()).rejects.toThrow('bug')
    expect(auth.status).toBe('unknown')
    await auth.bootstrap()
    expect(auth.status).toBe('authed')
  })

  it('asks once: callers at the same time share the request, later callers ask nothing', async () => {
    const pending = deferred<User>()
    api.me.mockReturnValue(pending.promise)
    const auth = useAuth()
    const both = Promise.all([auth.bootstrap(), auth.bootstrap()])
    pending.resolve(user())
    await both
    await auth.bootstrap()
    expect(api.me).toHaveBeenCalledOnce()
  })
})

describe('useAuth: signing in and out', () => {
  it('signs in with the e-mail and password and keeps the profile', async () => {
    api.login.mockResolvedValue(user({ email: 'binh@example.com' }))
    const auth = useAuth()
    const me = await auth.login('binh@example.com', 'secret')
    expect(api.login).toHaveBeenCalledWith('binh@example.com', 'secret')
    expect(me.email).toBe('binh@example.com')
    expect(auth.status).toBe('authed')
    expect(auth.user?.email).toBe('binh@example.com')
  })

  it('stays signed out when the sign-in is refused, and lets the screen read why', async () => {
    api.me.mockRejectedValue(unauthenticated())
    api.login.mockRejectedValue(new ApiError({ status: 422, code: 'invalid_credentials', message: 'x' }))
    const auth = useAuth()
    await auth.bootstrap()
    await expect(auth.login('a@b.c', 'bad')).rejects.toMatchObject({ code: 'invalid_credentials' })
    expect(auth.user).toBeNull()
    expect(auth.status).toBe('guest')
  })

  it('signs out on the server, then drops the person, the workspaces and the permissions', async () => {
    api.me.mockResolvedValue(user())
    api.workspaces.mockResolvedValue([workspace('a')])
    api.myPermissions.mockResolvedValue(permissions({ a: 'TENANT' }))
    api.logout.mockResolvedValue()
    const auth = useAuth()
    const tenant = useTenant()
    const permission = usePermission()
    await auth.bootstrap()
    await tenant.load()
    await permission.load()

    await auth.logout()

    expect(api.logout).toHaveBeenCalledOnce()
    expect(auth.status).toBe('guest')
    expect(auth.user).toBeNull()
    expect(tenant.workspaces).toEqual([])
    expect(permission.can('a')).toBe(false)
  })

  it('forgets the chosen workspace on sign-out, so the next person does not inherit it', async () => {
    api.workspaces.mockResolvedValue([workspace('a')])
    api.logout.mockResolvedValue()
    const tenant = useTenant()
    await tenant.load()
    expect(sessionStorage.getItem('nexus.tenant')).toBe('a')
    await useAuth().logout()
    expect(sessionStorage.getItem('nexus.tenant')).toBeNull()
  })

  it('is signed out here even when the server could not be reached, and says it failed', async () => {
    api.logout.mockRejectedValue(new ApiError({ status: 0, code: 'network_error', message: 'x' }))
    api.login.mockResolvedValue(user())
    const auth = useAuth()
    await auth.login('a@b.c', 'x')
    await expect(auth.logout()).rejects.toMatchObject({ code: 'network_error' })
    expect(auth.status).toBe('guest')
    expect(auth.user).toBeNull()
  })

  it('clear (a 401 from anywhere) drops the person but keeps the remembered workspace for the same person coming back', async () => {
    api.login.mockResolvedValue(user())
    api.workspaces.mockResolvedValue([workspace('a'), workspace('b')])
    const auth = useAuth()
    const tenant = useTenant()
    await auth.login('a@b.c', 'x')
    await tenant.load()
    tenant.select('b')

    auth.clear()

    expect(auth.status).toBe('guest')
    expect(tenant.currentId).toBeNull()
    expect(sessionStorage.getItem('nexus.tenant')).toBe('b')
  })
})
