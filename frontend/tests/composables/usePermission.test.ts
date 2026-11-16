import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { usePermission } from '@/composables/usePermission'
import { useTenant } from '@/composables/useTenant'
import { authApi } from '@/services/api/auth'
import { ApiError } from '@/services/http'
import type { MyPermissions } from '@/types/auth'
import { deferred, permissions } from '../support/auth'

vi.mock('@/services/api/auth', () => ({ authApi: { me: vi.fn(), login: vi.fn(), logout: vi.fn(), workspaces: vi.fn(), myPermissions: vi.fn() } }))

const myPermissions = vi.mocked(authApi.myPermissions)
const flush = () => new Promise((resolve) => setTimeout(resolve, 0))

// A store whose workspace is already chosen, as after the router has done its work.
function ready(currentId: string | null = 'a') {
  const tenant = useTenant()
  tenant.currentId = currentId
  return { tenant, permission: usePermission() }
}

beforeEach(() => {
  localStorage.clear()
  vi.resetAllMocks()
  setActivePinia(createPinia())
})

describe('usePermission: default deny', () => {
  it('allows nothing before anything is loaded', () => {
    const { permission } = ready()
    expect(permission.status).toBe('idle')
    expect(permission.can('role.view')).toBe(false)
    expect(permission.scopeOf('role.view')).toBeNull()
    expect(permission.isOwner).toBe(false)
  })

  it('allows nothing while the answer is on its way', async () => {
    const pending = deferred<MyPermissions>()
    myPermissions.mockReturnValue(pending.promise)
    const { permission } = ready()
    const loading = permission.load()
    expect(permission.status).toBe('loading')
    expect(permission.can('role.view')).toBe(false)
    pending.resolve(permissions({ 'role.view': 'TENANT' }))
    await loading
  })

  it('does not load without a workspace', async () => {
    const { permission } = ready(null)
    await expect(permission.load()).rejects.toThrow('No workspace')
    expect(myPermissions).not.toHaveBeenCalled()
  })

  it('allows nothing after a failed load, and says it failed', async () => {
    myPermissions.mockRejectedValue(new ApiError({ status: 500, code: 'server_error', message: 'x' }))
    const { permission } = ready()
    await expect(permission.load()).rejects.toBeInstanceOf(ApiError)
    expect(permission.status).toBe('error')
    expect(permission.can('role.view')).toBe(false)
  })

  it('can be loaded again after a failure', async () => {
    myPermissions.mockRejectedValueOnce(new Error('x')).mockResolvedValue(permissions({ 'role.view': 'TENANT' }))
    const { permission } = ready()
    await expect(permission.load()).rejects.toThrow()
    await permission.load()
    expect(permission.status).toBe('ready')
    expect(permission.can('role.view')).toBe(true)
  })
})

describe('usePermission: asking', () => {
  async function loaded(map: Record<string, 'OWN' | 'TEAM' | 'DEPARTMENT' | 'TENANT'>, owner = false) {
    myPermissions.mockResolvedValue(permissions(map, owner))
    const stores = ready()
    await stores.permission.load()
    return stores.permission
  }

  it('says yes for a permission held, and no for any other', async () => {
    const permission = await loaded({ 'role.view': 'TENANT' })
    expect(permission.can('role.view')).toBe(true)
    expect(permission.can('role.delete')).toBe(false)
  })

  it('never takes a name that only exists on every object', async () => {
    const permission = await loaded({ 'role.view': 'TENANT' })
    for (const name of ['constructor', 'toString', '__proto__', 'hasOwnProperty']) expect(permission.can(name)).toBe(false)
  })

  it('gives the scope of a permission held, null otherwise', async () => {
    const permission = await loaded({ 'employee.view': 'DEPARTMENT' })
    expect(permission.scopeOf('employee.view')).toBe('DEPARTMENT')
    expect(permission.scopeOf('employee.delete')).toBeNull()
  })

  it('knows whether the person owns the workspace', async () => {
    expect((await loaded({}, true)).isOwner).toBe(true)
    setActivePinia(createPinia())
    expect((await loaded({}, false)).isOwner).toBe(false)
  })

  it('answers for any or all of a list', async () => {
    const permission = await loaded({ a: 'TENANT', b: 'OWN' })
    expect(permission.canAny(['x', 'a'])).toBe(true)
    expect(permission.canAny(['x', 'y'])).toBe(false)
    expect(permission.canAny([])).toBe(false)
    expect(permission.canAll(['a', 'b'])).toBe(true)
    expect(permission.canAll(['a', 'x'])).toBe(false)
  })

  it.each([
    ['DEPARTMENT', 'TEAM', true],
    ['DEPARTMENT', 'DEPARTMENT', true],
    ['DEPARTMENT', 'TENANT', false],
    ['OWN', 'PARTICIPANT', false],
    ['TENANT', 'OWN', true],
  ] as const)('a reach of %s covers %s: %s', async (held, asked, expected) => {
    const permission = await loaded({ 'employee.view': held })
    expect(permission.covers('employee.view', asked)).toBe(expected)
  })

  it('covers nothing for a permission that is not held', async () => {
    expect((await loaded({})).covers('employee.view', 'OWN')).toBe(false)
  })
})

describe('usePermission: loading', () => {
  it('shares one request between callers, and does not read again once known', async () => {
    myPermissions.mockResolvedValue(permissions({ a: 'TENANT' }))
    const { permission } = ready()
    await Promise.all([permission.load(), permission.load()])
    await permission.load()
    expect(myPermissions).toHaveBeenCalledOnce()
  })

  it('reads again when forced, keeping the old answer until the new arrives', async () => {
    myPermissions.mockResolvedValueOnce(permissions({ a: 'TENANT' }))
    const { permission } = ready()
    await permission.load()
    const pending = deferred<MyPermissions>()
    myPermissions.mockReturnValueOnce(pending.promise)
    const refresh = permission.load({ force: true })
    expect(permission.status).toBe('ready')
    expect(permission.can('a')).toBe(true)
    pending.resolve(permissions({ b: 'TENANT' }))
    await refresh
    expect(permission.can('a')).toBe(false)
    expect(permission.can('b')).toBe(true)
  })

  it('keeps what it knew when a forced read fails', async () => {
    myPermissions.mockResolvedValueOnce(permissions({ a: 'TENANT' })).mockRejectedValueOnce(new Error('offline'))
    const { permission } = ready()
    await permission.load()
    await expect(permission.load({ force: true })).rejects.toThrow()
    expect(permission.status).toBe('ready')
    expect(permission.can('a')).toBe(true)
  })

  it('reset forgets everything at once', async () => {
    myPermissions.mockResolvedValue(permissions({ a: 'TENANT' }, true))
    const { permission } = ready()
    await permission.load()
    permission.reset()
    expect(permission.status).toBe('idle')
    expect(permission.can('a')).toBe(false)
    expect(permission.isOwner).toBe(false)
  })

  it('ignores an answer that arrives after a reset', async () => {
    const pending = deferred<MyPermissions>()
    myPermissions.mockReturnValue(pending.promise)
    const { permission } = ready()
    const loading = permission.load()
    permission.reset()
    pending.resolve(permissions({ a: 'TENANT' }))
    await loading
    expect(permission.can('a')).toBe(false)
    expect(permission.status).toBe('idle')
  })
})

describe('usePermission: another workspace', () => {
  it('drops the permissions the moment the workspace changes, then reads the new ones', async () => {
    myPermissions.mockResolvedValueOnce(permissions({ a: 'TENANT' })).mockResolvedValueOnce(permissions({ b: 'TENANT' }))
    const { tenant, permission } = ready('one')
    await permission.load()
    expect(permission.can('a')).toBe(true)

    tenant.currentId = 'two'
    expect(permission.can('a')).toBe(false)
    expect(permission.status).toBe('loading')
    await flush()
    expect(permission.can('b')).toBe(true)
    expect(permission.can('a')).toBe(false)
  })

  it('ignores the answer of the workspace that was left', async () => {
    const first = deferred<MyPermissions>()
    myPermissions.mockReturnValueOnce(first.promise).mockResolvedValueOnce(permissions({ second: 'TENANT' }))
    const { tenant, permission } = ready('one')
    const loading = permission.load()
    tenant.currentId = 'two'
    await flush()
    first.resolve(permissions({ first: 'TENANT' }))
    await loading
    await flush()
    expect(permission.can('first')).toBe(false)
    expect(permission.can('second')).toBe(true)
  })

  it('drops the permissions and reads nothing when the workspace is forgotten', async () => {
    myPermissions.mockResolvedValue(permissions({ a: 'TENANT' }))
    const { tenant, permission } = ready('one')
    await permission.load()
    tenant.currentId = null
    await flush()
    expect(permission.can('a')).toBe(false)
    expect(permission.status).toBe('idle')
    expect(myPermissions).toHaveBeenCalledOnce()
  })

  it('does not fail loudly when the read of the new workspace fails: the state says so', async () => {
    myPermissions.mockResolvedValueOnce(permissions({ a: 'TENANT' })).mockRejectedValueOnce(new Error('offline'))
    const { tenant, permission } = ready('one')
    await permission.load()
    tenant.currentId = 'two'
    await flush()
    expect(permission.status).toBe('error')
    expect(permission.can('a')).toBe(false)
  })
})
