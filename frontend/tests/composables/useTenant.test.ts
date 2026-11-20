import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { isEligible, useTenant } from '@/composables/useTenant'
import { authApi } from '@/services/api/auth'
import { ApiError } from '@/services/http'
import { deferred, workspace } from '../support/auth'

vi.mock('@/services/api/auth', () => ({ authApi: { me: vi.fn(), login: vi.fn(), logout: vi.fn(), workspaces: vi.fn(), myPermissions: vi.fn() } }))

const workspaces = vi.mocked(authApi.workspaces)

beforeEach(() => {
  localStorage.clear()
  vi.resetAllMocks()
  setActivePinia(createPinia())
})

describe('isEligible', () => {
  it('needs an active workspace and an active membership', () => {
    expect(isEligible(workspace('a'))).toBe(true)
    expect(isEligible(workspace('a', { status: 'SUSPENDED' }))).toBe(false)
    expect(isEligible(workspace('a', { membership_status: 'INVITED' }))).toBe(false)
    expect(isEligible(workspace('a', { membership_status: 'SUSPENDED' }))).toBe(false)
  })
})

describe('useTenant', () => {
  it('starts with nothing loaded, remembering the stored choice', () => {
    sessionStorage.setItem('nexus.tenant', 'a')
    const tenant = useTenant()
    expect(tenant.workspaces).toEqual([])
    expect(tenant.status).toBe('idle')
    expect(tenant.currentId).toBe('a')
    expect(tenant.current).toBeNull()
  })

  it('loads the workspaces and offers only the ones that can be entered', async () => {
    workspaces.mockResolvedValue([workspace('a'), workspace('b', { status: 'SUSPENDED' }), workspace('c', { membership_status: 'INVITED' })])
    const tenant = useTenant()
    await tenant.load()
    expect(tenant.status).toBe('ready')
    expect(tenant.workspaces).toHaveLength(3)
    expect(tenant.eligible.map((w) => w.id)).toEqual(['a'])
  })

  it('picks the workspace itself when there is only one, and remembers it', async () => {
    workspaces.mockResolvedValue([workspace('a')])
    const tenant = useTenant()
    await tenant.load()
    expect(tenant.currentId).toBe('a')
    expect(tenant.current?.id).toBe('a')
    expect(sessionStorage.getItem('nexus.tenant')).toBe('a')
  })

  it('does not choose for a person with several', async () => {
    workspaces.mockResolvedValue([workspace('a'), workspace('b')])
    const tenant = useTenant()
    await tenant.load()
    expect(tenant.currentId).toBeNull()
    expect(tenant.current).toBeNull()
  })

  it('does not count a workspace that cannot be entered when deciding there is only one', async () => {
    workspaces.mockResolvedValue([workspace('a'), workspace('b', { status: 'SUSPENDED' })])
    const tenant = useTenant()
    await tenant.load()
    expect(tenant.currentId).toBe('a')
  })

  it('does not choose when the only workspace cannot be entered', async () => {
    workspaces.mockResolvedValue([workspace('a', { membership_status: 'INVITED' })])
    const tenant = useTenant()
    await tenant.load()
    expect(tenant.currentId).toBeNull()
  })

  it('keeps a remembered choice that is still allowed', async () => {
    sessionStorage.setItem('nexus.tenant', 'b')
    workspaces.mockResolvedValue([workspace('a'), workspace('b')])
    const tenant = useTenant()
    await tenant.load()
    expect(tenant.currentId).toBe('b')
    expect(tenant.current?.id).toBe('b')
  })

  it('forgets a remembered choice that is no longer allowed', async () => {
    sessionStorage.setItem('nexus.tenant', 'gone')
    workspaces.mockResolvedValue([workspace('a'), workspace('b')])
    const tenant = useTenant()
    await tenant.load()
    expect(tenant.currentId).toBeNull()
    expect(sessionStorage.getItem('nexus.tenant')).toBeNull()
  })

  it('forgets a remembered workspace the person can no longer enter', async () => {
    sessionStorage.setItem('nexus.tenant', 'a')
    workspaces.mockResolvedValue([workspace('a', { status: 'SUSPENDED' }), workspace('b')])
    const tenant = useTenant()
    await tenant.load()
    expect(tenant.currentId).toBe('b')
  })

  it('selects a workspace that can be entered', async () => {
    workspaces.mockResolvedValue([workspace('a'), workspace('b')])
    const tenant = useTenant()
    await tenant.load()
    expect(tenant.select('b')).toBe(true)
    expect(tenant.currentId).toBe('b')
    expect(sessionStorage.getItem('nexus.tenant')).toBe('b')
  })

  it('refuses a workspace that is unknown or cannot be entered', async () => {
    workspaces.mockResolvedValue([workspace('a'), workspace('b'), workspace('c', { status: 'SUSPENDED' })])
    const tenant = useTenant()
    await tenant.load()
    tenant.select('a')
    expect(tenant.select('c')).toBe(false)
    expect(tenant.select('zzz')).toBe(false)
    expect(tenant.currentId).toBe('a')
  })

  it('forgets the choice, in memory and in storage', async () => {
    workspaces.mockResolvedValue([workspace('a')])
    const tenant = useTenant()
    await tenant.load()
    tenant.forget()
    expect(tenant.currentId).toBeNull()
    expect(sessionStorage.getItem('nexus.tenant')).toBeNull()
  })

  it('drops everything from memory on reset but keeps the remembered choice, which load reads back', async () => {
    workspaces.mockResolvedValue([workspace('a'), workspace('b')])
    const tenant = useTenant()
    await tenant.load()
    tenant.select('b')
    tenant.reset()
    expect(tenant.workspaces).toEqual([])
    expect(tenant.status).toBe('idle')
    expect(tenant.currentId).toBeNull()
    expect(sessionStorage.getItem('nexus.tenant')).toBe('b')
    await tenant.load()
    expect(tenant.currentId).toBe('b')
  })

  it('shares one request between callers that load at the same time', async () => {
    const pending = deferred<ReturnType<typeof workspace>[]>()
    workspaces.mockReturnValue(pending.promise)
    const tenant = useTenant()
    const both = Promise.all([tenant.load(), tenant.load()])
    expect(tenant.status).toBe('loading')
    pending.resolve([workspace('a')])
    await both
    expect(workspaces).toHaveBeenCalledOnce()
  })

  it('fails loudly when the list cannot be read, and can be tried again', async () => {
    workspaces.mockRejectedValueOnce(new ApiError({ status: 500, code: 'server_error', message: 'x' })).mockResolvedValue([workspace('a')])
    const tenant = useTenant()
    await expect(tenant.load()).rejects.toBeInstanceOf(ApiError)
    expect(tenant.status).toBe('idle')
    await tenant.load()
    expect(tenant.status).toBe('ready')
    expect(tenant.currentId).toBe('a')
  })

  it('keeps a remembered choice when the list could not be read', async () => {
    sessionStorage.setItem('nexus.tenant', 'a')
    workspaces.mockRejectedValue(new Error('offline'))
    const tenant = useTenant()
    await expect(tenant.load()).rejects.toThrow()
    expect(sessionStorage.getItem('nexus.tenant')).toBe('a')
  })

  it('works when storage is blocked', async () => {
    vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
      throw new Error('blocked')
    })
    vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
      throw new Error('blocked')
    })
    workspaces.mockResolvedValue([workspace('a')])
    const tenant = useTenant()
    await tenant.load()
    expect(tenant.currentId).toBe('a')
    vi.restoreAllMocks()
  })
})

describe('where the choice is remembered', () => {
  it('keeps it in this tab only (sessionStorage), never in localStorage that every tab shares', async () => {
    workspaces.mockResolvedValue([workspace('a'), workspace('b')])
    const tenant = useTenant()
    await tenant.load()
    tenant.select('b')
    expect(sessionStorage.getItem('nexus.tenant')).toBe('b')
    expect(localStorage.getItem('nexus.tenant')).toBeNull()
  })

  it('does not let another tab (another sessionStorage) change this one', async () => {
    workspaces.mockResolvedValue([workspace('a'), workspace('b')])
    const tabOne = useTenant()
    await tabOne.load()
    tabOne.select('a')
    // A second tab starts with its own, empty sessionStorage and chooses another workspace.
    const mine = sessionStorage.getItem('nexus.tenant')
    sessionStorage.clear()
    setActivePinia(createPinia())
    const tabTwo = useTenant()
    await tabTwo.load()
    expect(tabTwo.currentId).toBeNull()
    tabTwo.select('b')
    expect(mine).toBe('a')
    expect(tabOne.currentId).toBe('a')
  })

  it('drops the copy an earlier version left in localStorage and does not read it', async () => {
    localStorage.setItem('nexus.tenant', 'old')
    vi.resetModules()
    const { useTenant: fresh } = await import('@/composables/useTenant')
    setActivePinia(createPinia())
    expect(localStorage.getItem('nexus.tenant')).toBeNull()
    expect(fresh().currentId).toBeNull()
  })
})
