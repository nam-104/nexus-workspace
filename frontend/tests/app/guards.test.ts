import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { h } from 'vue'
import { createMemoryHistory, createRouter, type RouteRecordRaw } from 'vue-router'
import { installAuthGuard } from '@/app/router/guards'
import { safeRedirect } from '@/app/router/redirect'
import { useAuth } from '@/composables/useAuth'
import { usePermission } from '@/composables/usePermission'
import { useTenant } from '@/composables/useTenant'
import { authApi } from '@/services/api/auth'
import { ApiError } from '@/services/http'
import { permissions, user, workspace } from '../support/auth'

vi.mock('@/services/api/auth', () => ({ authApi: { me: vi.fn(), login: vi.fn(), logout: vi.fn(), workspaces: vi.fn(), myPermissions: vi.fn() } }))

const api = vi.mocked(authApi)
const page = { render: () => h('div') }

const routes: RouteRecordRaw[] = [
  { path: '/', name: 'home', component: page },
  { path: '/login', name: 'login', component: page, meta: { access: 'guest' } },
  { path: '/forgot-password', name: 'forgot', component: page, meta: { access: 'public' } },
  { path: '/workspaces', name: 'workspaces', component: page, meta: { access: 'user' } },
  { path: '/403', name: 'forbidden', component: page, meta: { access: 'user' } },
  { path: '/roles', name: 'roles', component: page, meta: { permission: 'role.view' } },
  { path: '/projects/:id', name: 'project', component: page, meta: { permission: 'project.view' } },
  { path: '/people', name: 'people', component: page, meta: { access: 'tenant', permission: ['employee.view', 'role.view'] } },
]

function setup() {
  const pinia = createPinia()
  setActivePinia(pinia)
  const router = createRouter({ history: createMemoryHistory(), routes })
  installAuthGuard(router, pinia)
  return { router, auth: useAuth(pinia), tenant: useTenant(pinia), permission: usePermission(pinia) }
}

const signedIn = () => api.me.mockResolvedValue(user())
const visitor = () => api.me.mockRejectedValue(new ApiError({ status: 401, code: 'unauthenticated', message: 'x' }))
const where = (router: ReturnType<typeof setup>['router']) => ({ name: router.currentRoute.value.name, query: router.currentRoute.value.query })

beforeEach(() => {
  localStorage.clear()
  vi.resetAllMocks()
})

describe('public routes', () => {
  it('open for anyone without asking who they are', async () => {
    const { router } = setup()
    await router.push('/forgot-password')
    expect(where(router).name).toBe('forgot')
    expect(api.me).not.toHaveBeenCalled()
  })
})

describe('guest routes (sign-in pages)', () => {
  it('open for a visitor', async () => {
    visitor()
    const { router } = setup()
    await router.push('/login')
    expect(where(router).name).toBe('login')
  })

  it('send a person who is already signed in to the home page', async () => {
    signedIn()
    api.workspaces.mockResolvedValue([workspace('a')])
    api.myPermissions.mockResolvedValue(permissions())
    const { router } = setup()
    await router.push('/login')
    expect(where(router).name).toBe('home')
  })
})

describe('routes that need a person', () => {
  it('send a visitor to sign in, remembering where they wanted to go', async () => {
    visitor()
    const { router } = setup()
    await router.push('/roles?page=2')
    expect(where(router)).toEqual({ name: 'login', query: { redirect: '/roles?page=2' } })
  })

  it('send a visitor of the home page to sign in without a redirect to remember', async () => {
    visitor()
    const { router } = setup()
    await router.push('/')
    expect(where(router)).toEqual({ name: 'login', query: {} })
  })

  it('send a visitor to sign in also from a page that needs no workspace', async () => {
    visitor()
    const { router } = setup()
    await router.push('/workspaces')
    expect(where(router).name).toBe('login')
  })

  it('open a no-workspace page for a signed-in person without loading any workspace', async () => {
    signedIn()
    const { router } = setup()
    await router.push('/workspaces')
    expect(where(router).name).toBe('workspaces')
    expect(api.workspaces).not.toHaveBeenCalled()
  })

  it('ask who is signed in only once, however many pages are visited', async () => {
    signedIn()
    const { router } = setup()
    await router.push('/workspaces')
    await router.push('/403')
    await router.push('/workspaces')
    expect(api.me).toHaveBeenCalledOnce()
  })

  it('treat a route that declares nothing as one that needs a workspace', async () => {
    signedIn()
    api.workspaces.mockResolvedValue([])
    const { router } = setup()
    await router.push('/')
    expect(where(router).name).toBe('workspaces')
  })
})

describe('routes that need a workspace', () => {
  it('send a person without any workspace to choose one, remembering the page', async () => {
    signedIn()
    api.workspaces.mockResolvedValue([])
    const { router } = setup()
    await router.push('/roles')
    expect(where(router)).toEqual({ name: 'workspaces', query: { redirect: '/roles' } })
  })

  it('send a person with several workspaces and no choice to choose', async () => {
    signedIn()
    api.workspaces.mockResolvedValue([workspace('a'), workspace('b')])
    const { router } = setup()
    await router.push('/')
    expect(where(router)).toEqual({ name: 'workspaces', query: {} })
    expect(api.myPermissions).not.toHaveBeenCalled()
  })

  it('open for a person with one workspace, choosing it and reading the permissions first', async () => {
    signedIn()
    api.workspaces.mockResolvedValue([workspace('a')])
    api.myPermissions.mockResolvedValue(permissions({ 'role.view': 'TENANT' }))
    const { router, tenant, permission } = setup()
    await router.push('/roles')
    expect(where(router).name).toBe('roles')
    expect(tenant.currentId).toBe('a')
    expect(permission.status).toBe('ready')
    expect(permission.can('role.view')).toBe(true)
  })

  it('open with the remembered workspace, reading its permissions before the page shows', async () => {
    sessionStorage.setItem('nexus.tenant', 'b')
    signedIn()
    api.workspaces.mockResolvedValue([workspace('a'), workspace('b')])
    api.myPermissions.mockResolvedValue(permissions())
    const { router, permission } = setup()
    await router.push('/')
    expect(where(router).name).toBe('home')
    expect(permission.status).toBe('ready')
  })

  it('does not read workspaces or permissions again on the next page', async () => {
    signedIn()
    api.workspaces.mockResolvedValue([workspace('a')])
    api.myPermissions.mockResolvedValue(permissions({ 'role.view': 'TENANT', 'employee.view': 'TENANT' }))
    const { router } = setup()
    await router.push('/roles')
    await router.push('/people')
    expect(api.workspaces).toHaveBeenCalledOnce()
    expect(api.myPermissions).toHaveBeenCalledOnce()
  })

  it('send a person whose remembered workspace was closed to choose again', async () => {
    sessionStorage.setItem('nexus.tenant', 'gone')
    signedIn()
    api.workspaces.mockResolvedValue([workspace('a'), workspace('b')])
    const { router } = setup()
    await router.push('/')
    expect(where(router).name).toBe('workspaces')
  })
})

describe('routes that need a permission', () => {
  async function visit(path: string, held: Record<string, 'TENANT'>) {
    signedIn()
    api.workspaces.mockResolvedValue([workspace('a')])
    api.myPermissions.mockResolvedValue(permissions(held))
    const stores = setup()
    await stores.router.push(path)
    return where(stores.router).name
  }

  it('open for a person who holds it', async () => {
    expect(await visit('/roles', { 'role.view': 'TENANT' })).toBe('roles')
  })

  it('send a person who lacks it to the 403 page', async () => {
    expect(await visit('/roles', { 'employee.view': 'TENANT' })).toBe('forbidden')
  })

  it('send a person with no permission at all to the 403 page', async () => {
    expect(await visit('/roles', {})).toBe('forbidden')
  })

  it('accept any one of a list', async () => {
    expect(await visit('/people', { 'role.view': 'TENANT' })).toBe('people')
    setActivePinia(createPinia())
    vi.resetAllMocks()
    expect(await visit('/people', { 'employee.view': 'TENANT' })).toBe('people')
  })

  it('refuse when none of a list is held', async () => {
    expect(await visit('/people', { 'audit.view': 'TENANT' })).toBe('forbidden')
  })

  it('does not look at permissions for a page that asks for none', async () => {
    expect(await visit('/', {})).toBe('home')
  })
})

describe('a link that names its workspace (?tenant=)', () => {
  const LINK = '/projects/p1?tab=files&tenant=b#c1'
  const at = (router: ReturnType<typeof setup>['router']) => router.currentRoute.value.fullPath
  const REFUSED = '/403?reason=workspace'

  // In A, with B one click away; what each may do is told by the workspace asked.
  async function inA(workspaces = [workspace('a'), workspace('b')]) {
    signedIn()
    sessionStorage.setItem('nexus.tenant', 'a')
    api.workspaces.mockResolvedValue(workspaces)
    const stores = setup()
    api.myPermissions.mockImplementation(async () => permissions(stores.tenant.currentId === 'b' ? { 'project.view': 'TENANT' } : {}))
    return stores
  }

  it('enters that workspace first, reads the permissions there, and drops the name from the address only', async () => {
    const { router, tenant } = await inA()
    const asked: (string | null)[] = []
    api.myPermissions.mockImplementation(async () => {
      asked.push(tenant.currentId)
      return permissions({ 'project.view': 'TENANT' })
    })
    await router.push(LINK)
    expect(at(router)).toBe('/projects/p1?tab=files#c1')
    expect(tenant.currentId).toBe('b')
    expect(sessionStorage.getItem('nexus.tenant')).toBe('b')
    expect(asked).toEqual(['b'])
  })

  it('switches also when another workspace is already open, dropping what was allowed there', async () => {
    const { router, tenant, permission } = await inA()
    await router.push('/')
    expect(permission.can('project.view')).toBe(false)
    await router.push(LINK)
    expect(at(router)).toBe('/projects/p1?tab=files#c1')
    expect(tenant.currentId).toBe('b')
    expect(api.workspaces).toHaveBeenCalledOnce()
  })

  it('only drops the name when it is the workspace already open', async () => {
    const { router, tenant } = await inA()
    api.myPermissions.mockResolvedValue(permissions({ 'project.view': 'TENANT' }))
    await router.push('/')
    await router.push('/projects/p1?tenant=a')
    expect(at(router)).toBe('/projects/p1')
    expect(tenant.currentId).toBe('a')
    expect(api.workspaces).toHaveBeenCalledOnce()
    expect(api.myPermissions).toHaveBeenCalledOnce()
  })

  it('needs no choice of workspace from a person with several who has chosen none', async () => {
    const { router, tenant } = await inA()
    sessionStorage.clear()
    tenant.reset()
    await router.push(LINK)
    expect(at(router)).toBe('/projects/p1?tab=files#c1')
    expect(tenant.currentId).toBe('b')
  })

  it('reads the list again, once, for a workspace joined since it was read', async () => {
    const { router, tenant } = await inA([workspace('a')])
    await router.push('/')
    api.workspaces.mockResolvedValue([workspace('a'), workspace('b')])
    await router.push(LINK)
    expect(tenant.currentId).toBe('b')
    expect(at(router)).toBe('/projects/p1?tab=files#c1')
    expect(api.workspaces).toHaveBeenCalledTimes(2)
  })

  it.each([
    ['is not theirs', '/projects/p1?tenant=zzz'],
    ['is not an id', "/projects/p1?tenant=%27%3Cscript%3E"],
    ['is empty', '/projects/p1?tenant='],
    ['has no value', '/projects/p1?tenant'],
    ['is given twice', '/projects/p1?tenant=b&tenant=a'],
  ])('refuses one that %s, staying in the workspace they are in', async (_, link) => {
    const { router, tenant } = await inA()
    await router.push(link)
    expect(at(router)).toBe(REFUSED)
    expect(tenant.currentId).toBe('a')
    expect(sessionStorage.getItem('nexus.tenant')).toBe('a')
    expect(api.workspaces).toHaveBeenCalledOnce() // just read: not read twice
    expect(api.myPermissions).not.toHaveBeenCalled()
  })

  it.each([
    ['suspended', { status: 'SUSPENDED' as const }],
    ['one they are only invited to', { membership_status: 'INVITED' as const }],
  ])('refuses a workspace that is %s', async (_, state) => {
    const { router, tenant } = await inA([workspace('a'), workspace('b', state)])
    await router.push(LINK)
    expect(at(router)).toBe(REFUSED)
    expect(tenant.currentId).toBe('a')
  })

  it('asks the permission of the page in the workspace of the link', async () => {
    const { router, tenant } = await inA()
    api.myPermissions.mockImplementation(async () => permissions(tenant.currentId === 'a' ? { 'project.view': 'TENANT' } : {}))
    await router.push(LINK)
    expect(at(router)).toBe('/403')
    expect(tenant.currentId).toBe('b')
  })

  it('goes through signing in whole, and enters the workspace afterwards', async () => {
    visitor()
    const { router, auth, tenant } = setup()
    api.workspaces.mockResolvedValue([workspace('a'), workspace('b')])
    api.myPermissions.mockResolvedValue(permissions({ 'project.view': 'TENANT' }))
    await router.push(LINK)
    expect(where(router)).toEqual({ name: 'login', query: { redirect: LINK } })
    expect(api.workspaces).not.toHaveBeenCalled()

    api.login.mockResolvedValue(user())
    await auth.login('an@example.com', 'x')
    await router.push(safeRedirect(router.currentRoute.value.query.redirect))
    expect(at(router)).toBe('/projects/p1?tab=files#c1')
    expect(tenant.currentId).toBe('b')
  })

  it('goes through the choice of a workspace whole when the list could not be read', async () => {
    signedIn()
    api.workspaces.mockRejectedValueOnce(new ApiError({ status: 500, code: 'server_error', message: 'x' }))
    const { router } = setup()
    await router.push(LINK)
    expect(where(router)).toEqual({ name: 'workspaces', query: { redirect: LINK } })
  })

  it('does nothing on a page that needs no workspace', async () => {
    const { router, tenant } = await inA()
    await router.push('/workspaces?tenant=b')
    expect(at(router)).toBe('/workspaces?tenant=b')
    expect(tenant.currentId).toBe('a')
    expect(api.workspaces).not.toHaveBeenCalled()
  })
})

describe('when something fails while the guard reads', () => {
  it('keeps the person where they are if the workspaces cannot be read (the hooks already told them)', async () => {
    signedIn()
    api.workspaces.mockRejectedValue(new ApiError({ status: 500, code: 'server_error', message: 'x' }))
    const { router } = setup()
    await router.push('/workspaces')
    await router.push('/roles')
    expect(where(router).name).toBe('workspaces')
  })

  it('sends the person to sign in if the session ended while the workspaces were read', async () => {
    signedIn()
    const { router, auth } = setup()
    api.workspaces.mockImplementation(async () => {
      auth.clear()
      throw new ApiError({ status: 401, code: 'unauthenticated', message: 'x' })
    })
    await router.push('/roles')
    expect(where(router)).toEqual({ name: 'login', query: { redirect: '/roles' } })
  })

  it('sends the person to choose a workspace if the permissions say they are not a member', async () => {
    signedIn()
    api.workspaces.mockResolvedValue([workspace('a')])
    const { router, tenant } = setup()
    // The refusal arrives after the guard has seen a workspace is chosen, and the hook forgets that workspace.
    api.myPermissions.mockImplementation(async () => {
      await new Promise((resolve) => setTimeout(resolve, 0))
      tenant.forget()
      throw new ApiError({ status: 403, code: 'not_a_member', message: 'x' })
    })
    await router.push('/roles')
    expect(where(router)).toEqual({ name: 'workspaces', query: { redirect: '/roles' } })
  })

  it('keeps the person where they are if only the permissions cannot be read', async () => {
    signedIn()
    api.workspaces.mockResolvedValue([workspace('a')])
    api.myPermissions.mockRejectedValue(new ApiError({ status: 500, code: 'server_error', message: 'x' }))
    const { router } = setup()
    await router.push('/workspaces')
    await router.push('/roles')
    expect(where(router).name).toBe('workspaces')
  })

  it('lets the next navigation read again after a failure', async () => {
    signedIn()
    api.workspaces.mockRejectedValueOnce(new ApiError({ status: 500, code: 'server_error', message: 'x' })).mockResolvedValue([workspace('a')])
    api.myPermissions.mockResolvedValue(permissions({ 'role.view': 'TENANT' }))
    const { router } = setup()
    await router.push('/workspaces')
    await router.push('/roles')
    expect(where(router).name).toBe('workspaces')
    await router.push('/roles')
    expect(where(router).name).toBe('roles')
  })

  it('sends a person who signed out to sign in on the next navigation', async () => {
    signedIn()
    api.workspaces.mockResolvedValue([workspace('a')])
    api.myPermissions.mockResolvedValue(permissions())
    api.logout.mockResolvedValue()
    const { router, auth } = setup()
    await router.push('/')
    await auth.logout()
    await router.push('/roles')
    expect(where(router)).toEqual({ name: 'login', query: { redirect: '/roles' } })
  })
})
